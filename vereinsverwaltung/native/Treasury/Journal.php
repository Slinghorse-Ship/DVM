<?php declare(strict_types=1);
namespace Kulturhus\Native\Treasury;

use DomainException;
use Kulturhus\Verein\Finance;

/** One journal for both readers of the same authorised annual report. */
final class Journal
{
    public static function capture(array $facts):array
    {
        ['payments'=>$payments,'links'=>$links,'entries'=>$entries,'files'=>$files]=$facts;
        $rows=[];
        foreach($payments as $t){
            if(isset($rows[$t['id']]))continue;
            $receipts=[];
            foreach($links[$t['id']]??[] as $l){
                $entry=$entries[$l['entry_id']];
                $originals=[];
                foreach($files[$l['entry_id']]??[] as $file){
                    $originals[]=['id'=>$file['id'],'revision'=>(int)$file['revision'],'sha256'=>$file['sha256']];
                }
                $receipts[]=['originals'=>$originals,'id'=>$l['entry_id'],'number'=>$entry['display_number'],
                    'date'=>$entry['document_date'],'amount'=>(int)$entry['amount_cents'],
                    'paid'=>($l['reversal_of']?-1:1)*(int)$l['cents']];
            }
            $rows[$t['id']]=['id'=>$t['id'],'account'=>$t['account_id'],'date'=>$t['booked_on'],
                'description'=>$t['description'],'cents'=>(int)$t['cents'],'counterparty'=>$t['counterparty'],
                'reversal'=>$t['reversal_of']!==null,'reversed_on'=>$t['reversed_on'],
                'allocated_cents'=>(int)$t['allocated_cents'],
                'source'=>$t['source']??$t['recorded_source'],'bank_proved_cents'=>$t['bank_proved_cents']??0,
                'receipts'=>$receipts];
        }
        return array_values($rows);
    }

    public static function pack(array $rows):string
    {
        // No binary originals, credentials or customer banking data in the report.
        return base64_encode(gzdeflate(Report::json($rows)));
    }

    public static function verify(array $data):void
    {
        $basis=$data;
        unset($basis['basis']);
        $basis['checks']=[];
        if(!hash_equals($data['basis'],Report::hash($basis)))
            throw new DomainException('Die eingereichte Fassung ist beschädigt. Bitte die Finanzverwaltung informieren.');
    }

    public static function submitted(array $data):array
    {
        self::verify($data);
        return json_decode(gzinflate(base64_decode($data['journal'],true)),true,16,JSON_THROW_ON_ERROR);
    }

    /** Older submissions can establish changes to money and receipts, but not bank evidence. */
    public static function changed(array $submitted,array $current):bool
    {
        if(count($submitted)!==count($current))return true;
        foreach($submitted as $i=>$row){
            $now=$current[$i];
            if(!array_key_exists('bank_proved_cents',$row))unset($now['source'],$now['bank_proved_cents']);
            if($row!==$now)return true;
        }
        return false;
    }

    public static function state(array $r):string
    {
        return $r['reversal']||$r['reversed_on']?'reversal':($r['remaining_cents']===0?'assigned':($r['allocated_cents']>0?'partial':'open'));
    }

    public const FILTERS=['account','bank_q','assignment','bank_from','bank_to','bank_amount','bank_direction'];

    // Each payment can link to several receipts. Keep the URL self-contained
    // without repeating an encoded return_journal[...] around every field.
    public static function receiptContext(array $filters,int $year,string $mode,int $page):array
    {
        $context=['return_journal'=>$mode,'jr_year'=>$year];
        foreach(self::FILTERS as $key){
            if(isset($filters[$key]))$context['jr_'.$key]=$filters[$key];
        }
        if($page>1)$context['jr_bank_page']=$page;
        return $context;
    }

    /** Navigation only. The report authorises the year and checks the filters against its own accounts. */
    public static function receiptReturn(array $query):?array
    {
        // Old bookmarks carry a nested array. Never mix the two formats.
        $source=$query['return_journal']??null;
        if(is_string($source)){
            $source=['journal'=>$source];
            foreach(['year',...self::FILTERS,'bank_page'] as $key){
                if(isset($query['jr_'.$key]))$source[$key]=$query['jr_'.$key];
            }
        }
        if(!is_array($source)||!isset($source['year'])||!in_array($source['journal']??null,['submitted','current'],true))return null;
        try{
            $route=Books::OFFICE+['treasury'=>'1','year'=>Page::year($source),'journal'=>$source['journal']];
            foreach(self::FILTERS as $key){
                if(!array_key_exists($key,$source))continue;
                $value=Report::text($source,$key,150);
                if($value!=='')$route[$key]=$value;
            }
            if(isset($source['bank_page'])){
                $number=Report::text($source,'bank_page',10);
                if(!preg_match('/^[1-9][0-9]*$/D',$number))return null;
                $route['bank_page']=$number;
            }
            return $route;
        }catch(DomainException){return null;}
    }

    public static function filter(array $rows,array $accounts,int $year,array $query):array
    {
        $account=Report::text($query,'account',128);
        $status=Report::text($query,'assignment',16);
        $direction=Report::text($query,'bank_direction',10);
        $search=Report::text($query,'bank_q',150);
        $amount=Report::text($query,'bank_amount',32);
        $cents=$amount===''?null:Finance::cents($amount);
        $from=Report::text($query,'bank_from',10);
        if($from==='')$from=$year.'-01-01';
        $to=Report::text($query,'bank_to',10);
        if($to==='')$to=$year.'-12-31';
        foreach([$from,$to] as $date){
            if(!preg_match('/^'.$year.'-(\d\d)-(\d\d)$/D',$date,$m)||!checkdate((int)$m[1],(int)$m[2],$year))
                throw new DomainException('Bitte ein gültiges Datum im gewählten Geschäftsjahr eingeben.');
        }
        if($from>$to)throw new DomainException('Das Anfangsdatum liegt nach dem Enddatum.');
        if(($account!==''&&!isset($accounts[$account]))||!in_array($direction,['','income','expense'],true)
            ||!in_array($status,['','pending','open','partial','assigned','reversal'],true))
            throw new DomainException('Bitte Konto, Zahlungsrichtung und Status prüfen.');
        $matches=[];$counts=['open'=>0,'partial'=>0,'assigned'=>0,'reversal'=>0];
        foreach($rows as $r){
            if(($account!==''&&$r['account']!==$account)||$r['date']<$from||$r['date']>$to
                ||($direction==='income'&&$r['cents']<=0)||($direction==='expense'&&$r['cents']>=0)
                ||($cents!==null&&abs($r['cents'])!==$cents))continue;
            if($search!==''&&$r['id']!==$search&&mb_stripos($r['description'],$search)===false&&mb_stripos((string)$r['counterparty'],$search)===false
                &&mb_stripos($accounts[$r['account']]['name']??'',$search)===false)continue;
            $r+=['transaction_id'=>$r['id'],'account_name'=>$accounts[$r['account']]['name']??'–','day'=>$r['date'],
                'remaining_cents'=>($r['reversal']||$r['reversed_on'])?0:abs($r['cents'])-$r['allocated_cents']];
            $r['status']=self::state($r);
            $counts[$r['status']]++;
            if($status===''||$status===$r['status']||($status==='pending'&&in_array($r['status'],['open','partial'],true)))
                $matches[]=$r;
        }
        $total=count($matches);
        $pages=max(1,(int)ceil($total/40));
        $number=min($pages,max(1,(int)Report::text($query,'bank_page',10)));
        $visible=array_slice(array_reverse($matches),40*($number-1),40);
        return compact('counts','visible','total','pages')+['page'=>$number];
    }
}
