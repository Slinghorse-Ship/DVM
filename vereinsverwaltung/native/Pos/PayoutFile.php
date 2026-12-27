<?php declare(strict_types=1);
namespace Kulturhus\Native\Pos;

use Kulturhus\Verein\Finance;

/** An imported payout report is independent evidence, never a bank transaction. */
final class PayoutFile
{
    private array $days=[];
    public bool $incomplete=false;

    public static function money(string $value):int
    {
        $raw=trim(preg_replace('/^(?:EUR|€)\h*|\h*(?:EUR|€)$/iu','',trim($value)));
        if(preg_match('/^\d{1,3}(?:\.\d{3})+,\d{2}$/D',$raw))$raw=str_replace('.','',$raw);
        return Finance::cents($raw);
    }

    private function add(string $date,string $ref,string $net,?string $fee):void
    {
        $date=trim($date);
        if(preg_match('/^\d{2}\.\d{2}\.\d{4}$/D',$date))$date=implode('-',array_reverse(explode('.',$date)));
        Desk::day($date);
        $ref=trim($ref);
        if(!preg_match('/^[\pL\pN][\pL\pN\/._ -]{0,119}$/uD',$ref)||isset($this->days[$date][$ref])
            ||count($this->days[$date]??[])>=500)throw new \DomainException('Auszahlungsreferenzen prüfen.');
        $this->days[$date][$ref]=['net'=>self::money($net),'fees'=>$fee!==null?self::money($fee):null];
        if(count($this->days)>62)throw new \DomainException('Höchstens 62 Tage je Datei wählen.');
    }

    public static function checkMerchant(?string $expected,string $actual):void
    {
        if($expected!==null&&trim($actual)!==''&&strcasecmp($expected,trim($actual))!==0)
            throw new \DomainException('Händlerkennung im Bericht gehört nicht zu diesem SumUp-Zugang.');
    }

    public function pdf(string $text):bool
    {
        if(!preg_match('/\bSumUp\b/iu',$text)||!preg_match('/Auszahlungsbericht|Payout report/iu',$text))return false;
        $amount='((?:EUR|€)? *[0-9.,]+ *(?:EUR|€)?)';
        $patterns=[
            'date'=>'(?:Auszahlungsdatum|Datum der Auszahlung|Payout date|Datum) *:? *(\d\d\.\d\d\.\d{4}|\d{4}-\d\d-\d\d)',
            'ref'=>'(?:Auszahlungs(?:referenz|nummer|-ID|-Nr\.?)|Referenz|Payout (?:ID|reference)) *[:#]? *(.+)',
            'net'=>'(?:Auszahlungsbetrag|Ausgezahlter Betrag|Nettoauszahlung|Ausgezahlt|Payout amount|Net payout) *:? *'.$amount,
            'fee'=>'(?:Gebühren|SumUp-Gebühren|Gebühren gesamt|Fees|Total fees) *:? *'.$amount
        ];
        foreach($patterns as$key=>$pattern){
            $count=preg_match_all('~^ *'.$pattern.' *$~imu',$text,$matches);
            if($key==='fee'&&!$count&&!preg_match('/^(?:SumUp-)?(?:Gebühren|Fees)/imu',$text))continue;
            if($count!==1){$this->incomplete=true;return true;}
            $values[$key]=$matches[1][0];
        }
        $this->add($values['date'],$values['ref'],$values['net'],$values['fee']??null);
        return true;
    }

    public function csv(array $titles,$stream,string $sep,?string $merchant):bool
    {
        $fields=[];
        foreach($titles as$i=>$title){
            $key=match(mb_strtolower(trim($title))){
                'auszahlungsdatum','payout date','payout_date'=>'date',
                'auszahlungsreferenz','auszahlungs-id','auszahlungsnummer','payout reference','payout id','payout_reference','referenz','reference'=>'ref',
                'nettoauszahlung','auszahlungsbetrag','ausgezahlter betrag','net payout','payout amount','payout_amount'=>'net',
                'gebühren','gebühr','fee','fees','sumup-gebühren'=>'fee',
                'währung','currency'=>'currency',
                'händlerkennung','händler-id','merchant code','merchant_code'=>'merchant',
                default=>null
            };
            if(!$key)continue;
            if(isset($fields[$key]))$duplicate=true;
            $fields[$key]=$i;
        }
        if(!isset($fields['date'],$fields['ref'],$fields['net'])){
            if(isset($fields['date'])||isset($fields['net']))$this->incomplete=true;
            return false;
        }
        if(!empty($duplicate))throw new \DomainException('Doppelte Berichtsspalten prüfen.');
        $read=false;
        while(($row=fgetcsv($stream,0,$sep,'"',''))!==false){
            if($row===[null])continue;
            if(count($row)!==count($titles))throw new \DomainException('Auszahlungsbericht unvollständig.');
            if(isset($fields['currency'])&&trim($row[$fields['currency']])!=='EUR')throw new \DomainException('Nur Euro-Berichte verwenden.');
            if(isset($fields['merchant']))self::checkMerchant($merchant,$row[$fields['merchant']]);
            $this->add($row[$fields['date']],$row[$fields['ref']],$row[$fields['net']],isset($fields['fee'])?$row[$fields['fee']]:null);
            $read=true;
        }
        if(!$read)throw new \DomainException('Auszahlungsbericht ist leer.');
        return true;
    }

    public function summaries(string $ext):array
    {
        $days=[];
        foreach($this->days as$day=>$items)$days[$day]=['ext'=>$ext,'kind'=>'payout','items'=>$items,'cash'=>null,'total'=>null,'numbers'=>[]];
        return $days;
    }

    /** Reconcile dynamically, including reports received before the provider feed. */
    public static function compare(array $items,array $actual):bool
    {
        if(!$items)return false;
        foreach($items as$ref=>$values){
            $row=$actual[$ref]??null;
            if(!$row||$row['net']!==$values['net']||($values['fees']!==null&&$row['fees']!==$values['fees']))return false;
        }
        return true;
    }
}
