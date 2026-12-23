<?php declare(strict_types=1);

require __DIR__.'/../src/bootstrap.php';
use Kulturhus\Verein\{Database,Documents,Finance,Inventory,InvoiceAcquisitionLinks,InvoicePositionReview,Permissions,Settings};
use Kulturhus\Verein\Tests\MySqlFixture;

$db=MySqlFixture::connect();
Database::migrate($db);
$db->exec("INSERT INTO clubs VALUES('a','Synthetic'),('b','Other');
    INSERT INTO actors(id,club_id,role,is_superuser) VALUES('admin','a','member',1),('other','b','member',1),('finance','a','member',0)");
$role=(new Settings($db,'admin'))->saveRole('',0,['name'=>'Finance only','members_access'=>'none','finance_access'=>'read','inventory_access'=>'none','loans_access'=>'none']);
$db->prepare("INSERT INTO settings_role_assignments(actor_id,club_id,role_id,version) VALUES('finance','a',?,1)")->execute([$role]);
$key=static fn()=>bin2hex(random_bytes(16));
$db->bindManagerClub('a');
$inventory=new Inventory($db,'admin');
$item=$inventory->saveItem('',0,['name'=>'Synthetic series'],$key());
$second=$inventory->saveItem('',0,['name'=>'Other own item'],$key());
$connection=MySqlFixture::existing(MySqlFixture::dsn($db));
$foreign=(new Inventory($connection,'other'))->saveItem('',0,['name'=>'Foreign item'],$key());

$bytes="%PDF-1.4\n".str_repeat(' ',1048576)."\n%%EOF";
$upload=static fn($connection,$actor)=>(new Documents($connection,$actor))->upload('synthetic.pdf',$bytes,
    ['title'=>'Synthetic receipt','kind'=>'receipt','scope'=>'finance','links'=>[]],$key());
$id=$upload($db,'admin');
$otherId=$upload($connection,'other');
$put=$db->prepare('INSERT INTO inventory_acquisition_sources(club_id,item_id,document_id,revision,sha256,source_ordinal,gross_cents,acquired_on)
    VALUES(?,?,?,1,?,?,11900,?)');
$sha=hash('sha256',$bytes);
$put->execute(['b',$foreign,$otherId,$sha,1,'2025-03-14']);
$positions=[];
for($n=1;$n<=40;$n++){
    $put->execute(['a',$item,$id,$sha,$n,'2025-03-14']);
    $positions[]=['description'=>'Synthetic '.$n,'amount'=>'119','tax_rate'=>'19'];
}
$review=InvoicePositionReview::form(['invoice_positions'=>$positions,'positions_reviewed'=>'1','use_invoice_positions'=>'1',
    'amount'=>'4760','positions_tax_total'=>'760']);
$entry=(new Finance($db,'admin'))->createEntry(['kind'=>'expense','description'=>'Synthetic series','amount'=>'4760',
    'counterparty'=>'Synthetic','document_date'=>'2025-03-14','due_date'=>'2025-04-04','category'=>'general','positions'=>$review['positions']],$key());

function check(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
}
function e(string $s):string{return htmlspecialchars($s,ENT_QUOTES,'UTF-8');}
function url(array $query):string{return '?'.http_build_query($query);}
$view=static function()use($db,$id){
    $_SESSION=['actor'=>'admin'];
    $inboxId=$id;
    $inboxSelected=['entry_links'=>[]];
    ob_start();
    require __DIR__.'/../views/Finance/Invoices/invoice-inbox-acquisitions.php';
    return ob_get_clean();
};
$status=static fn()=>$db->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_select','Com_insert','Bytes_sent')")->fetchAll(PDO::FETCH_KEY_PAIR);
$before=$status();
$html=Permissions::lockedRead($db,'admin',$view);
$data=[];
$sources=InvoiceAcquisitionLinks::prepare($db,'admin',$id,$data,$review);
$after=$status();
check(count($sources)===40&&substr_count($html,'Synthetic series')===40&&!str_contains($html,'Foreign item'),
    'all positions shown in order without leaking another club with the same original');
check(array_column($sources,'source_ordinal')===range(1,40)&&count($review['links'])===40,'position order and repeated item preserved');
check($after['Com_select']-$before['Com_select']<=32&&$after['Bytes_sent']-$before['Bytes_sent']<131072,
    'view and preparation read bounded metadata without the document body');

$reject=static function(array $draft,int $code=0)use($db,$entry){
    $db->beginTransaction();
    try{
        try{InvoicePositionReview::save($db,'admin',$entry,$draft);throw new RuntimeException('Unexpected position write');}
        catch(DomainException $error){if($code&&$error->getCode()!==$code)throw $error;}
        foreach(['invoice_position_items','invoice_position_details'] as $table){
            if($db->query("SELECT COUNT(*) FROM ".$table)->fetchColumn())throw new RuntimeException('Partial data written');
        }
    }finally{$db->rollBack();}
};
$stale=$review;
$stale['links'][40]=[$item=>2];
$reject($stale);
$cross=$review;
$cross['links'][40]=[$foreign=>1];
$reject($cross);
check(true,'late stale version and foreign item rejected before either batch');
$connection->bindManagerClub('a');
$connection->exec('START TRANSACTION');
try{
    $hold=$connection->prepare("SELECT id FROM inventory_items WHERE club_id='a' AND id=? FOR UPDATE");
    $hold->execute([$item]);
    $reject($review,409);
    $hold->closeCursor();
}finally{$connection->rollBack();}
$connection->exec('START TRANSACTION');
try{
    $hold->execute([$second]);
    $db->beginTransaction();
    try{
        $before=$status();
        InvoicePositionReview::save($db,'admin',$entry,$review);
        $rows=InvoicePositionReview::forEntry($db,'admin',$entry);
        $after=$status();
        check(count($rows)===40&&$rows[39]['description']==='Synthetic 40'&&$rows[39]['can_open'],
            'unrelated item lock permits saving and reading every assignment');
        check($after['Com_select']-$before['Com_select']<=28&&$after['Com_insert']-$before['Com_insert']===2,
            'bounded validation and two inserts for forty positions');
        $limited=InvoicePositionReview::forEntry($db,'finance',$entry);
        check(count($limited)===40&&!array_filter(array_column($limited,'can_open'))&&!str_contains(json_encode($limited),'Synthetic series'),
            'finance readers without inventory rights get no names or links');
        $db->commit();
    }finally{if($db->inTransaction())$db->rollBack();}
}finally{$connection->rollBack();}
check((int)$db->query('SELECT COUNT(*) FROM invoice_position_details')->fetchColumn()===40&&
    (int)$db->query('SELECT COUNT(*) FROM invoice_position_items')->fetchColumn()===40&&
    (new Documents($db,'admin'))->file($id)['bytes']===$bytes,'all details committed and original unchanged');
