<?php declare(strict_types=1);
namespace Kulturhus\Native\Pos;

use Kulturhus\Native\Payments\Money;

final class SumUpRecords
{
    /** Sales use minor units. Transactions and payouts use major units. */
    public static function major(mixed $value):int
    {
        if(is_string($value)&&str_starts_with($value,'-'))return -Money::cents(substr($value,1));
        if((is_float($value)||is_int($value))&&$value<0)return -Money::cents(-$value);
        return Money::cents($value);
    }
    private static function minor(mixed $value):int
    {
        if(!is_int($value)||abs($value)>100000000)throw new \DomainException('Ungültiger Centbetrag bei SumUp.');
        return $value;
    }
    private static function date(mixed $value):string
    {
        if(!is_string($value)||!preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)$/D',$value))
            throw new \DomainException('SumUp-Zeitstempel fehlt.');
        return Desk::day((new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d'));
    }
    public static function normalize(string $kind,array $data,string $merchant):array
    {
        if(isset($data['merchant_code'])&&$data['merchant_code']!==$merchant)throw new \DomainException('Fremdes Händlerkonto.');
        $id=$data['id']??$data['transaction_id']??null;
        if((!is_string($id)&&!is_int($id))||!preg_match('/^[a-zA-Z0-9._:-]{1,192}$/D',(string)$id))throw new \DomainException('SumUp-Kennung fehlt.');
        if($kind==='sales'){
            if(($data['state']??null)!=='CLOSED'||($data['currency']['code']??'')!=='EUR'||($data['currency']['scale']??null)!==2
                ||!is_array($data['payments']??null)||!is_array($data['items']??null))throw new \DomainException('Vollständigen SumUp-Verkauf in Euro prüfen.');
            $day=self::date($data['closed_at']??null);
            $summary=self::sale($data);
        }else{
            if(($data['currency']??null)!=='EUR')throw new \DomainException('Nur Abrechnung in Euro möglich.');
            $day=$kind==='payouts'?Desk::day($data['date']??''):self::date($data['timestamp']??null);
            $summary=['amount'=>self::major($data['amount']??null),'status'=>$data['status']??'','type'=>$data['type']??'',
                'code'=>$data['transaction_code']??'','payment'=>$data['payment_type']??'','reference'=>$data['reference']??'',
                'refunded'=>self::major($data['refunded_amount']??0),'fee'=>self::major($kind==='payouts'?($data['fee']??null):($data['fee_amount']??0))];
        }
        return [(string)$id,$day,$summary];
    }
    private static function sale(array $sale):array
    {
        $gross=self::minor($sale['price']['gross_amount']??null);
        $channel=$sale['source']['channel']??'';
        $cash=$card=$other=0;$lines=$refs=$issues=[];
        foreach($sale['payments']as$p){
            if(($p['status']??'')!=='SUCCESSFUL'){
                if(!in_array($p['status']??'',['FAILED','CANCELED'],true))$issues[]='Zahlungsstatus prüfen';
                continue;
            }
            $cents=self::minor($p['amount']??null);
            $method=$p['method']??'';
            if($method==='cash')$cash+=$cents;
            elseif(in_array($method,['card','apple_pay','google_pay'],true))$card+=$cents;
            else{$other+=$cents;$issues[]='Gutschein oder weitere Zahlungsart separat zuordnen';}
            $refs[]=['method'=>$method,'amount'=>$cents,'ref'=>$p['reference']??''];
        }
        $tip=$card+$cash+$other-$gross;
        if($tip!==0)$issues[]='Zahlung und Warenwert weichen ab. Trinkgeld oder Erstattung prüfen';
        foreach($sale['items'] as$item){
            $price=$item['price']??[];
            $amount=self::minor($price['total_gross_amount_final']??null);
            $taxes=$price['taxes_final']??[];
            $tax=0;
            foreach($taxes as$t)$tax+=self::minor($t['tax_amount']??null);
            $rate=match($taxes[0]['percentage']??null){
                7000=>'7',19000=>'19',0=>'zero',default=>!$taxes&&$tax===0?'zero':'review'
            };
            if(count($taxes)>1||($price['total_net_amount_final']??null)!==$amount-$tax||
                !in_array($item['type']??null,['CATALOG','CUSTOM'],true))$rate='review';
            $name=trim((string)($item['name']??''));
            $ref=$item['references']['catalog_reference']??'';
            $key=hash('sha256',json_encode([$item['type']??'', $ref?:$name,$rate],JSON_THROW_ON_ERROR));
            $lines[]=['key'=>$key,'name'=>mb_substr($name,0,120),'rate'=>$rate,'amount'=>$amount,'tax'=>$tax,
                'qty'=>$item['quantity']??null,'catalog'=>$ref!=='' ];
        }
        if(array_sum(array_column($lines,'amount'))!==$gross||array_sum(array_column($lines,'tax'))!==$gross-($sale['price']['net_amount']??0))
            $issues[]='Artikel und Steuerbeträge mit dem Original abgleichen';
        if($channel!=='POS')$issues[]='Verkauf außerhalb der Vor-Ort-Kasse';
        if($gross<0||$cash<0||$card<0||array_filter($lines,fn($l)=>$l['amount']<0))$issues[]='Rückgabe separat zuordnen';
        return compact('gross','cash','card','other','channel','lines','refs','issues')+['cashier'=>$sale['user_id']??null];
    }
}
