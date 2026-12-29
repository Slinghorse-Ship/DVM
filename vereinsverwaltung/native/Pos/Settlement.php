<?php declare(strict_types=1);
namespace Kulturhus\Native\Pos;

use Kulturhus\Native\Shared\Db;
use Kulturhus\Verein\Finance;
use PDO;

/** Only the captured sale determines tax and sphere. Never infer VAT from charitable status. */
final class Settlement
{
    private const CENTRES=['ideell'=>'1','vermoegen'=>'2','zweck'=>'3','wirtschaftlich'=>'4'];

    public static function lines(array $receipt):array
    {
        $benefit=$receipt['benefit_cents'];
        // Before POS 2, the benefit named no product. Keep the sale, but do not guess its tax split.
        if($benefit&&empty($receipt['benefit_product']))return [];
        $remaining=$receipt['total_cents'];
        $basis=$remaining+$receipt['discount_cents'];
        $out=[];
        foreach($receipt['lines'] as $line){
            $price=$line['amount_cents'];
            if($benefit&&$line['id']===($receipt['benefit_product']??null)){
                $deduction=min($price,$benefit);
                $price-=$deduction;
                $benefit-=$deduction;
            }
            // Distribute a whole-cart discount proportionally, conserving the last cent.
            $gross=$basis?intdiv($price*$remaining+intdiv($basis,2),$basis):0;
            $basis-=$price;
            $remaining-=$gross;
            $mode=$line['kind']==='value-voucher'?'voucher':($line['tax_mode']??'review');
            $rate=in_array($mode,['7','19'],true)?(int)$mode:0;
            $tax=intdiv($gross*$rate+intdiv(100+$rate,2),100+$rate);
            $account=match($mode){
                '7'=>'430','19'=>'440','exempt'=>'410',default=>'',
            };
            $account=$mode==='small'?'41840':($account===''?'':$account.($line['kind']==='admission'?'10':'00'));
            $out[]=['label'=>$line['label'],'quantity'=>$line['quantity'],'kind'=>$line['kind'],
                'sphere'=>self::CENTRES[$line['sphere']]??'','mode'=>$mode,'gross'=>$gross,'tax'=>$tax,
                'rate'=>$rate,'account'=>$account];
        }
        if($remaining!==0||$basis!==0||$benefit!==0)throw new \DomainException('Aufteilung des Rabatts prüfen.');
        return $out;
    }

    /** Fetch the financial snapshot without QR codes, logos or provider information. */
    private static function sales(PDO $db,array $shift,bool $all):\Generator
    {
        $cursor='';
        do{
            $rows=Db::run($db,"SELECT id,state,total_cents,cash_cents,voucher_cents,created_at,
                JSON_UNQUOTE(JSON_EXTRACT(receipt_json,'$.created_at')) paid_at,
                JSON_EXTRACT(receipt_json,'$.tax') tax_lines
                FROM pos_sales WHERE club_id=? AND shift_id=? AND id>? AND state IN ".
                ($all?"('paid','refunded')":"('paid') AND cash_cents>0")." ORDER BY id LIMIT 200".($all?'':' FOR SHARE'),
                [$shift['club_id'],$shift['id'],$cursor])->fetchAll();
            foreach($rows as$row){
                $cursor=$row['id'];
                $row['lines']=json_decode($row['tax_lines']??'[]',true,32,JSON_THROW_ON_ERROR);
                yield $row;
            }
        }while(count($rows)===200);
    }

    public static function post(PDO $db,array $shift,string $actor,int $cash,int $difference,string $reason):array
    {
        // Register::close already holds the shift FOR UPDATE. Decode only
        // its captured cash receipts before touching the shared cash account.
        $lines=[];
        foreach(self::sales($db,$shift,false)as$sale){
            if((int)$sale['cash_cents']!==(int)$sale['total_cents'])continue;
            foreach($sale['lines']as$line){
                if(!$line['gross']||!$line['sphere']||!$line['account'])continue;
                $lines[]=['description'=>$line['quantity'].' × '.$line['label'].' · KH-'.$sale['id'],
                    'amount'=>Finance::decimal($line['gross']),'tax_rate'=>(string)$line['rate'],
                    'sphere'=>$line['sphere'],'account'=>$line['account'],'gross'=>$line['gross'],'tax'=>$line['tax']];
            }
        }
        Db::run($db,'SELECT id FROM finance_accounts WHERE club_id=? AND id=? FOR UPDATE',
            [$shift['club_id'],$shift['cash_account']]);
        $finance=new Finance($db,$actor);
        $day=Finance::today();
        $year=(int)substr($day,0,4);
        $positions=[];$groups=[];$assigned=0;$accounts=null;
        foreach($lines as$line){
            $accounts??=$finance->taxAccounts($year);
            $account=$accounts[$line['account']]??null;
            if(!$account||!$account['active']||$account['category']!=='revenue'||$account['custom'])continue;
            $key=$line['sphere'].'/'.$line['account'];
            $groups[$key]??=['gross'=>0,'tax'=>0];
            $groups[$key]['gross']+=$line['gross'];
            $groups[$key]['tax']+=$line['tax'];
            $assigned+=$line['gross'];
            unset($line['gross'],$line['tax']);
            $positions[]=$line;
        }
        unset($lines);
        if($assigned>$cash)throw new \DomainException('Baranteile des Abschlusses prüfen.');
        $transfer=$adjustment=null;$entries=[];
        $base=['account'=>$shift['cash_account'],'booked_on'=>$day,'counterparty'=>'Veranstaltungskasse'];
        $key=static fn(string $purpose)=>substr(hash('sha256','pos-'.$purpose.':'.$shift['id']),0,32);
        if($cash){
            $title='Veranstaltungskasse '.$shift['id'];
            $transfer=$finance->recordRegisterMovementLocked($base+['direction'=>'income','amount'=>Finance::decimal($cash),'description'=>$title],$key('close'));
            // Keep individual rounded tax amounts. Finance supports 50 positions per original.
            foreach(array_chunk($positions,50)as$i=>$chunk){
                $entry=$finance->createOutgoingEntryLocked(['kind'=>'income','category'=>'general','description'=>$title,
                    'document_date'=>$day,'due_date'=>$day,'counterparty'=>'Veranstaltungskasse','positions'=>$chunk],$key('receipt-'.$i));
                $sum=array_sum(array_map(static fn($p)=>Finance::cents($p['amount']),$chunk));
                $finance->allocateWithinTransaction($transfer,$i+1,$entry,1,Finance::decimal($sum),$key('allocation-'.$i));
                $entries[]=$entry;
            }
        }
        if($difference){
            $adjustment=$finance->recordRegisterMovementLocked($base+['direction'=>$difference>0?'income':'expense',
                'amount'=>Finance::decimal(abs($difference)),'description'=>'Kassendifferenz '.$shift['id'].' · '.mb_substr($reason,0,420)],$key('difference'));
        }
        $report=['groups'=>$groups,'entries'=>$entries,'unassigned'=>$cash-$assigned,'transfer'=>$transfer];
        Db::run($db,"INSERT INTO pos_closings(club_id,shift_id,actor_id,expected_cents,counted_cents,variance_cents,reason,adjustment_id,report_json,closed_at)
            VALUES(?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())",[$shift['club_id'],$shift['id'],$actor,$shift['opening_cents']+$cash,
            $shift['opening_cents']+$cash+$difference,$difference,$reason,$adjustment,json_encode($report,JSON_THROW_ON_ERROR)]);
        return $report;
    }

    /** Internal reconciliation only. No secret codes or customer identities. */
    public static function export(PDO $db,array $shift):\Generator
    {
        yield ['Kasse','Beleg','Beginn UTC','Ausgestellt','Status','Artikel','Menge','Sphäre','Steuerregel','SKR42 Vorschlag',
            'Brutto Cent','USt Cent','Bar Cent je Beleg','Gutschein Cent je Beleg','Karte Cent je Beleg'];
        foreach(self::sales($db,$shift,true)as$sale){
            $first=true;
            foreach($sale['lines']?:[null]as$l){
                $label=$l['label']??'Altbeleg prüfen';
                if(preg_match('/^[\s\p{C}]*[=+@-]/u',$label))$label="'".$label;
                yield [$shift['id'],'KH-'.$sale['id'],$sale['created_at'],$sale['paid_at'],$sale['state']==='paid'?'bezahlt':'erstattet',
                    $label,$l['quantity']??'',$l['sphere']??'',$l['mode']??'review',$l['account']??'',
                    $l['gross']??$sale['total_cents'],isset($l)&&!in_array($l['mode'],['review','voucher'],true)?$l['tax']:'',
                    $first?$sale['cash_cents']:'',$first?$sale['voucher_cents']:'',
                    $first?$sale['total_cents']-$sale['cash_cents']-$sale['voucher_cents']:''];
                $first=false;
            }
        }
    }
}
