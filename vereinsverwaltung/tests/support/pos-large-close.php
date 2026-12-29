<?php declare(strict_types=1);
use Kulturhus\Native\{TestSupport,Pos\Register,Pos\Settlement,Pos\Web};
use Kulturhus\Verein\{Database,Finance};

/** Observe contention immediately before commit without depending on machine speed. */
final class ClosingProbe extends PDOStatement
{
    protected function __construct(private Closure $probe){}
    public function execute(?array $params=null):bool
    {
        $ok=parent::execute($params);
        if(str_contains($this->queryString,'INSERT INTO pos_closings'))($this->probe)();
        return $ok;
    }
}

(static function(PDO $db,string $event){
    $config=TestSupport::config();
    $manager=static function()use($config){
        $conn=Database::connect('mysql:host=127.0.0.1;port=13371;dbname='.$config['database'],$config['username'],$config['password']);
        $conn->exec('SET SESSION sql_log_bin=0');
        $conn->bindManagerClub('pos-club');
        return $conn;
    };
    $ledger=new Finance($db,'cashier');
    $account=$ledger->createAccount('Dorffest','cash','0','2026-01-01');
    $shift=(new Register($db,'cashier'))->open($event,$account,0,['name'=>'Festkasse']);
    $receipt=['total_cents'=>103,'benefit_cents'=>0,'discount_cents'=>0,'lines'=>[
        ['amount_cents'=>103,'label'=>'Getränk','quantity'=>1,'kind'=>'goods','sphere'=>'wirtschaftlich','tax_mode'=>'19']]];
    $receipt['tax']=Settlement::lines($receipt);
    $stmt=$db->prepare("INSERT INTO pos_sales(club_id,id,shift_id,state,payload,total_cents,cash_cents,voucher_cents,
        request_key,fingerprint,actor_id,version,created_at,receipt_json)
        VALUES('pos-club',?,?,'paid','{}',103,103,0,?,?,'cashier',1,UTC_TIMESTAMP(),?)");
    $db->beginTransaction();
    for($i=0;$i<1001;$i++)$stmt->execute([bin2hex(random_bytes(16)),$shift,bin2hex(random_bytes(16)),str_repeat('a',64),json_encode($receipt)]);
    $db->commit();
    $connection=$manager();$other=$manager();$attempts=0;
    $connection->setAttribute(PDO::ATTR_STATEMENT_CLASS,[ClosingProbe::class,[static function()use($other,&$attempts){
        $start=hrtime(true);
        check($other->tryBeginClubTransaction(),'another manager writer can start while all closing entries are uncommitted');
        $other->rollBack();
        echo json_encode(['writer_probe_ms'=>(hrtime(true)-$start)/1e6]).PHP_EOL;
        if(++$attempts===1)throw new DomainException('Synthetic failure after posting');
    }]]);
    $register=new Register($connection,'cashier');
    $token=str_repeat('b',64);
    $web=new Web($connection,$register,'cashier',$token);
    $post=['csrf'=>$token,'operation'=>'close','shift'=>$shift,'counted'=>Finance::decimal(103103)];
    reject(fn()=>$web->action($post),'late failure rolls back closure');
    $count=$db->prepare("SELECT COUNT(*) FROM finance_transactions WHERE club_id='pos-club' AND account_id=?");
    $count->execute([$account]);
    check($attempts===1&&!$connection->inTransaction()&&$register->shift($shift)['state']==='open'
        &&$register->closing($shift)===null&&(int)$count->fetchColumn()===0,'no partial transfer or closing after failure');
    $start=hrtime(true);
    $web->action($post);
    echo json_encode(['sales'=>1001,'close_ms'=>(hrtime(true)-$start)/1e6]).PHP_EOL;
    $web->action($post);
    $count->execute([$account]);
    $report=$register->closing($shift)['report'];
    check($attempts===2&&(int)$count->fetchColumn()===1&&count($report['entries'])===21,'21 chunks, one transfer and safe repeat');
    $rows=$db->prepare('SELECT COUNT(*),SUM(gross_cents),SUM(tax_cents) FROM accounting_positions WHERE club_id=? AND entry_id IN ('
        .implode(',',array_fill(0,21,'?')).')');
    $rows->execute(['pos-club',...$report['entries']]);
    check(array_map('intval',$rows->fetch(PDO::FETCH_NUM))===[1001,103103,16016],'per-sale VAT rounding survives all chunk boundaries');
})($db,$event);
