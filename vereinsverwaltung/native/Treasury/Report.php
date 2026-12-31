<?php declare(strict_types=1);
namespace Kulturhus\Native\Treasury;

use Kulturhus\Verein\Finance;
use DomainException;

final class Report
{
    public const TEXT=['explain'=>'Erläuterungen zum Geschäftsjahr','reserves'=>'Rücklagen und ihr Zweck',
        'assets'=>'Sachvermögen und größere Anschaffungen','outlook'=>'Ausblick auf das nächste Jahr'];
    public const PLAN=['income'=>'Geplante Einnahmen','expense'=>'Geplante Ausgaben',
        'next_income'=>'Einnahmen im Folgejahr','next_expense'=>'Ausgaben im Folgejahr'];
    public const OPEN=['contribution'=>'Offene Beiträge','income'=>'Sonstige Forderungen','expense'=>'Offene Rechnungen'];
    public static function json(array $data):string
    {
        return json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }
    public static function hash(array $data):string{return hash('sha256',self::json($data));}
    public static function euro(?int $cents):string{return $cents===null?'–':number_format($cents/100,2,',','.').' €';}
    public static function input(?int $cents):string{return $cents===null?'':number_format($cents/100,2,',','');}
    public static function text(array $data,string $key,int $limit=1600):string
    {
        $s=$data[$key]??'';
        if(!is_string($s)||!mb_check_encoding($s,'UTF-8')||mb_strlen($s)>$limit||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/',$s))
            throw new DomainException("Text prüfen. Höchstens $limit Zeichen verwenden.");
        return trim(str_replace(["\r\n","\r"],"\n",$s));
    }
    private static function amount(array $data,string $key,bool $signed=false):?int
    {
        $text=self::text($data,$key,22);
        if($text==='')return null;
        return $signed&&str_starts_with($text,'-')?-Finance::cents(substr($text,1)):Finance::cents($text);
    }

    public static function capture(array $source,array $post):array
    {
        $input=['balances'=>[],'plan'=>[],'texts'=>[]];
        foreach($source['accounts']as$id=>$a){
            $input['balances'][$id]=self::amount($post,'actual_'.$id,$a['kind']!=='cash');
        }
        foreach(self::PLAN as$key=>$label)$input['plan'][$key]=self::amount($post,'plan_'.$key);
        foreach(self::TEXT as$key=>$label)$input['texts'][$key]=self::text($post,$key);
        $input['place']=self::text($post,'place',100);
        foreach(['audit_from','audit_until']as$key)$input[$key]=self::text($post,$key,16);
        $input['auditors']=array_values(array_filter([self::text($post,'first',128),self::text($post,'second',128)],'strlen'));
        return $input;
    }

    public static function hasUnassignedPayments(array $source):bool
    {
        foreach($source['lines']as$rows)if(!empty($rows['Noch zuzuordnen'][0]))return true;
        return false;
    }

    public static function issues(array $source,array $input):array
    {
        $issues=[];$a=$source['accounts'];
        if($source['year']>=(int)Finance::today())$issues[]='Das Geschäftsjahr läuft noch. Du kannst einen Zwischenstand speichern.';
        if(!$a)$issues[]='Es fehlen Konten oder Kassen für dieses Jahr.';
        foreach($a as$id=>$r){
            $actual=$input['balances'][$id]??null;
            if($actual===null)$issues[]=$r['name'].' · Endbestand mit dem Original abgleichen.';
            elseif($r['end']!==$actual)$issues[]=$r['name'].' · Differenz '.self::euro($actual-$r['end']).' klären.';
        }
        if(array_sum(array_column($a,'start'))+array_sum(array_column($a,'added'))+$source['totals'][0]['result_cents']!==array_sum(array_column($a,'end')))
            $issues[]='Die Veränderung der Geldbestände passt nicht zum Ergebnis. Umbuchungen über den Jahreswechsel prüfen.';
        if($source['carry_issue'])$issues[]='Vorjahresabschluss und Anfangsbestände weichen voneinander ab. Konten oder Vorjahr berichtigen.';
        if(self::hasUnassignedPayments($source))$issues[]='Zahlungen unter Bank & Kasse vollständig zuordnen.';
        if(!($input['auditors']??[]))$issues[]='Mindestens eine unabhängige Person für die Prüfung wählen.';
        if(empty($input['place']))$issues[]='Ort ergänzen.';
        return array_unique($issues);
    }

    public static function highlights(array $source):array
    {
        $changes=[];
        foreach($source['lines']as$side=>$lines)foreach($lines as$label=>[$now,$before]){
            $delta=$now-$before;
            if(abs($delta)>=10000&&(!$before||abs($delta)*5>=abs($before))){
                $text=($side==='income'?'Einnahmen':'Ausgaben').' · '.$label.' · '.self::euro(abs($delta)).($delta>0?' mehr':' weniger').' als im Vorjahr';
                $changes[$text]=abs($delta);
            }
        }
        arsort($changes);
        return array_slice(array_keys($changes),0,4);
    }

    /** Positive list for the projector and portal. No notes, names, IDs, bank labels or signatures. */
    public static function member(array $data):array
    {
        $s=$data['source'];$accounts=[];$n=['cash'=>0,'offline'=>0];
        foreach($s['accounts']as$a){
            $name=($a['kind']==='cash'?'Barkasse ':'Konto ').(++$n[$a['kind']]);
            $accounts[]=compact('name')+array_intersect_key($a,array_flip(['start','added','end']));
        }
        $view=array_intersect_key($s,array_flip(['name','year','totals','lines','open']));
        return ['source'=>$view+['accounts'=>$accounts],'input'=>['plan'=>$data['input']['plan']??[]],
            'edition'=>$data['edition']??null,'approved'=>$data['approved']??null,'checks'=>count($data['checks']??[]),'member'=>true];
    }
}
