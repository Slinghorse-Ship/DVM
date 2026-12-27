<?php declare(strict_types=1);
namespace Kulturhus\Native\Pos;

use Kulturhus\Native\Events\Tickets\Offers;
use Kulturhus\Native\Shared\Db;
use Kulturhus\Verein\{Finance,TaxCatalog};

/** Project the original SumUp records without changing them or publishing accounting entries. */
final class Review
{
    public function __construct(private Desk $desk){}
    private function records(string $merchant,string $kind,string $day):\Generator
    {
        $cursor='';
        do{
            $rows=Db::run($this->desk->db,"SELECT source_id,fingerprint,summary FROM pos_imports
                WHERE club_id=? AND merchant=? AND kind=? AND day=? AND source_id>? ORDER BY source_id LIMIT 100",
                [$this->desk->club,$merchant,$kind,$day,$cursor])->fetchAll();
            foreach($rows as$row){
                $cursor=$row['source_id'];
                yield $cursor=>json_decode($row['summary'],true,32,JSON_THROW_ON_ERROR)+['hash'=>$row['fingerprint']];
            }
        }while(count($rows)===100);
    }
    public function map(int $version,string $item,string $sphere,string $tax,bool $admission,int $prior):void
    {
        if(!isset(Offers::SPHERES[$sphere],Offers::TAX_MODES[$tax])||!preg_match('/^[a-f0-9]{64}$/D',$item))
            throw new \DomainException('Artikelzuordnung prüfen.');
        $d=$this->desk;
        Db::atomic($d->db,function()use($d,$version,$item,$sphere,$tax,$admission,$prior){
            $cfg=$d->current($version);
            if($cfg['mode']!=='sumup')throw new \DomainException('SumUp auswählen.');
            $key=[$d->club,$cfg['merchant'],$item];
            $old=Db::run($d->db,'SELECT version FROM pos_rules WHERE club_id=? AND merchant=? AND item=? FOR UPDATE',$key)->fetchColumn();
            if((int)$old!==$prior)throw new \DomainException('Zuordnung geändert. Bitte neu öffnen.');
            Db::run($d->db,'INSERT INTO pos_rules VALUES(?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE sphere=VALUES(sphere),
                tax_mode=VALUES(tax_mode),admission=VALUES(admission),actor=VALUES(actor),version=VALUES(version)',
                [...$key,$sphere,$tax,(int)$admission,$d->actor,$prior+1]);
        });
    }
    public static function position(array $item,array $rule,array $accounts):?array
    {
        $mode=$rule['tax_mode']??'review';
        $expected=match($mode){'small','exempt'=>'zero',default=>$mode};
        if($mode==='review'||$expected!==$item['rate']||$item['amount']<=0)return null;
        $line=Settlement::lines(['total_cents'=>$item['amount'],'discount_cents'=>0,'benefit_cents'=>0,'lines'=>[
            ['id'=>'','amount_cents'=>$item['amount'],'label'=>$item['name'],'kind'=>$rule['admission']?'admission':'goods',
             'quantity'=>1,'tax_mode'=>$mode,'sphere'=>$rule['sphere']]
        ]])[0];
        $account=$accounts[$line['account']]??null;
        if(!$account||!$account['active']||$account['custom']||$account['category']!=='revenue'||
            !$line['sphere']||($item['tax']??$line['tax'])!==$line['tax'])return null;
        return ['description'=>$item['name'],'amount'=>Finance::decimal($line['gross']),'tax_rate'=>(string)$line['rate'],
            'sphere'=>$line['sphere'],'account'=>$line['account']];
    }
    public function sales(string $merchant,string $day):array
    {
        $d=$this->desk;
        $rules=Db::run($d->db,'SELECT item,sphere,tax_mode,admission,version FROM pos_rules WHERE club_id=? AND merchant=?',[$d->club,$merchant])->fetchAll(\PDO::FETCH_UNIQUE|\PDO::FETCH_ASSOC);
        $accounts=$d->finance->taxAccounts(TaxCatalog::assignmentYear((int)substr($day,0,4)));
        $cash=$card=$other=$gross=$outside=$tax=$refunds=0;
        $items=$issues=$positions=$proof=$payments=$transactions=$credits=[];
        foreach($this->records($merchant,'transactions',$day)as$id=>$t){
            if($t['code']!=='')$transactions[$t['code']]=$t;
        }
        foreach($this->records($merchant,'sales',$day)as$id=>$row){
            if($row['channel']!=='POS'){$outside++;continue;}
            $proof[$id]=$row['hash'];
            $gross+=$row['gross'];$cash+=$row['cash'];$card+=$row['card'];$other+=$row['other'];
            if($row['gross']<0)$refunds-=$row['gross'];
            foreach($row['refs']as$p){
                $ref=$p['ref'];
                if(in_array($p['method'],['card','apple_pay','google_pay'],true)){
                    $t=$transactions[$ref]??null;
                    if(!$t||$t['refunded']!==0||$t['status']!=='SUCCESSFUL'||$t['amount']!==$p['amount']||isset($payments[$ref]))
                        $row['issues'][]='Kartenreferenz oder Erstattung prüfen';
                    elseif($ref!==''&&$p['amount']>0)$credits[$ref]=$p['amount'];
                    $payments[$ref]=true;
                }
            }
            if($row['issues'])foreach($row['refs']as$p)unset($credits[$p['ref']]);
            foreach($row['issues']as$issue)$issues[$issue]=($issues[$issue]??0)+1;
            foreach($row['lines']as$line){
                $key=$line['key'];$rule=$rules[$key]??[];
                $tax+=$line['tax'];
                $position=self::position($line,$rule,$accounts);
                $items[$key]??=['name'=>$line['name'],'rate'=>$line['rate'],'amount'=>0,'tax'=>0,'rule'=>$rule,'account'=>$position['account']??'','catalog'=>$line['catalog']];
                $items[$key]['amount']+=$line['amount'];$items[$key]['tax']+=$line['tax'];
                if(!$position||$row['issues'])continue;
                $position['description'].=' · '.$id;
                $positions[]=$position;
            }
        }
        foreach($transactions as$ref=>$t)if($t['payment']==='POS'&&!isset($payments[$ref])&&in_array($t['status'],['SUCCESSFUL','REFUNDED'],true))
            $issues['Kartenvorgang ohne passenden Vor-Ort-Verkauf']=($issues['Kartenvorgang ohne passenden Vor-Ort-Verkauf']??0)+1;
        $assigned=array_sum(array_map(static fn($p)=>Finance::cents($p['amount']),$positions));
        if($cash>0&&$card>0&&$assigned>0&&$assigned!==$cash+$card){
            $issues['Gemischte Zahlungsarten mit offenen Artikeln. Gesamte Zuordnung im Finanzbereich prüfen']=1;
            $positions=[];$assigned=0;
        }
        if($assigned>$cash+$card){$positions=[];$assigned=0;}
        $unassigned=$cash+$card-$assigned;
        return compact('cash','card','other','tax','gross','outside','items','issues','positions','proof','refunds','unassigned','credits');
    }
    public function payouts(string $merchant,string $day,string $clearing):array
    {
        $fees=$net=0;$proof=$refs=$blocked=$credits=$reported=$actual=[];
        foreach($this->records($merchant,'payouts',$day)as$id=>$row){
            $proof[$id]=$row['hash'];
            if($row['status']!=='SUCCESSFUL'||$row['type']!=='PAYOUT'||$row['amount']<=0||$row['fee']<0){
                $blocked[]=$row['type'].' · '.$row['status'];continue;
            }
            $code=$row['code'];
            if(!$code||isset($credits[$code]))$blocked[]='Mehrfacher oder fehlender Zahlungsbezug';
            $credits[$code]=$row['amount']+$row['fee'];
            $ref=$row['reference'];
            if($ref!==''){
                $actual[$ref]??=['net'=>0,'fees'=>0];
                $actual[$ref]['net']+=$row['amount'];
                $actual[$ref]['fees']+=$row['fee'];
            }
            $fees+=$row['fee'];$net+=$row['amount'];$refs[$row['reference']]=true;
        }
        foreach(array_chunk($credits,100,true)as$chunk){
            $marks=implode(',',array_fill(0,count($chunk),'?'));
            $found=Db::run($this->desk->db,"SELECT c.code,c.cents FROM pos_card_credits c
                JOIN pos_statement s ON s.club_id=c.club_id AND s.merchant=c.merchant AND s.day=c.day AND s.scope='sales'
                WHERE c.club_id=? AND c.merchant=? AND c.clearing=? AND c.settled IS NULL AND s.changed=0 AND c.code IN ($marks)",
                [$this->desk->club,$merchant,$clearing,...array_keys($chunk)])->fetchAll(\PDO::FETCH_KEY_PAIR);
            if(array_diff_assoc($chunk,$found))$blocked[]='Nicht mit gebuchten Kartenzahlungen abgeglichen';
        }
        $candidates=[];
        if($net>0&&!$blocked){
            $rows=Db::run($this->desk->db,"SELECT t.id,t.account_id,t.booked_on,t.description,t.counterparty,a.name,t.version
                FROM finance_transactions t JOIN finance_accounts a ON a.club_id=t.club_id AND a.id=t.account_id
                WHERE t.club_id=? AND t.account_id<>? AND a.kind='offline' AND t.cents=? AND t.reversal_of IS NULL
                AND t.booked_on BETWEEN DATE_SUB(?,INTERVAL 1 DAY) AND DATE_ADD(?,INTERVAL 10 DAY)
                ORDER BY t.booked_on,t.id LIMIT 30",[$this->desk->club,$clearing,$net,$day,$day])->fetchAll();
            foreach($rows as$row){
                $text=$row['counterparty'].' '.$row['description'];
                $match=array_filter(array_keys($refs),static fn($r)=>strlen((string)$r)>4&&stripos($text,(string)$r)!==false);
                if(!$match&&stripos($text,'sumup')===false)continue;
                $candidates[$row['id']]=$row;
            }
        }
        $reports=Db::run($this->desk->db,"SELECT id,summary FROM pos_reports WHERE club_id=? AND merchant=? AND day=?
            AND JSON_UNQUOTE(JSON_EXTRACT(summary,'$.kind'))='payout' ORDER BY id",[$this->desk->club,$merchant,$day]);
        foreach($reports as$row){
            $meta=json_decode($row['summary'],true,16,JSON_THROW_ON_ERROR);
            $reported[$row['id']]=PayoutFile::compare($meta['items'],$actual);
        }
        $references=array_keys($refs);
        return compact('net','fees','proof','blocked','candidates','credits','references','reported');
    }
    public static function hash(array $review):string
    {
        return hash('sha256',json_encode($review,JSON_THROW_ON_ERROR));
    }
}
