<?php declare(strict_types=1);
namespace Kulturhus\Native\Pos;

use Kulturhus\Verein\{Finance,InvoiceRecognition};
use ZipArchive;

/** Read the day from the original, never from a ZIP member name or the upload time. */
final class ClosingFile
{
    public const LIMIT=8388608;
    private array $days=[];
    private PayoutFile $payout;
    private function __construct(private ?string $merchant){$this->payout=new PayoutFile();}
    private bool $unknownPdf=false;
    private int $pdfs=0;
    private function add(string $day,string $id,int $cash,int $total):void
    {
        Desk::day($day);
        if(strlen($id)>160||!mb_check_encoding($id,'UTF-8')||isset($this->days[$day][$id])||count($this->days[$day]??[])>=100)
            throw new \DomainException('Z-Nummern und Kassen im Bericht prüfen.');
        $this->days[$day][$id]=compact('cash','total');
        if(count($this->days)>62)throw new \DomainException('Höchstens 62 Tage je Datei wählen.');
    }
    private static function amount(string $value):int
    {
        if(!preg_match('/^(-?)(\d+)(?:[,.](\d{1,2})0*)?$/D',trim($value),$m))
            throw new \DomainException('Centbeträge im Z-Bericht prüfen.');
        return ($m[1]==='-'?-1:1)*Finance::cents($m[2].'.'.($m[3]??'0'));
    }
    private function csv(string $text):void
    {
        $f=fopen('php://temp','w+b');
        fwrite($f,preg_replace('/^\xEF\xBB\xBF/','',$text));rewind($f);
        try{
            $first=fgets($f,8192)?:'';
            $sep=str_contains($first,';')?';':',';
            $titles=array_map(static fn($v)=>mb_strtoupper(trim($v??'')),str_getcsv($first,$sep,'"',''));
            $map=array_flip($titles);
            if(!isset($map['Z_NR'],$map['Z_BUCHUNGSTAG'],$map['Z_SE_BARZAHLUNGEN'],$map['Z_SE_ZAHLUNGEN'])){
                $this->payout->csv($titles,$f,$sep,$this->merchant);
                return;
            }
            if(count($titles)!==count($map))throw new \DomainException('Doppelte Berichtsspalten prüfen.');
            $read=false;
            while(($row=fgetcsv($f,0,$sep,'"',''))!==false){
                if($row===[null])continue;
                if(count($row)!==count($map))throw new \DomainException('Z-Bericht unvollständig.');
                $data=array_combine($titles,$row);
                PayoutFile::checkMerchant($this->merchant,$data['MERCHANT_CODE']??$data['HÄNDLERKENNUNG']??$data['HÄNDLER-ID']??'');
                if(trim($data['Z_NR'])==='')throw new \DomainException('Z-Nummer fehlt.');
                $this->add($data['Z_BUCHUNGSTAG'],($data['Z_KASSE_ID']??'').'/'.$data['Z_NR'],
                    self::amount($data['Z_SE_BARZAHLUNGEN']),self::amount($data['Z_SE_ZAHLUNGEN']));
                $read=true;
            }
            if(!$read)throw new \DomainException('Keine Z-Abschlüsse enthalten.');
        }finally{fclose($f);}
    }
    /** Only unique, labelled fields in a digital text layer may suggest an amount. */
    public static function pdfFields(string $text):?array
    {
        $text=preg_replace('/\h+/u',' ',str_replace(["\r\n","\r"],"\n",$text));
        if(!$text||!preg_match('/\bSumUp\b/iu',$text)||!preg_match('/Tagesabschluss|Z[- ]?Bericht/iu',$text))return null;
        $amount='(?:EUR|€)? *(-?(?:\d{1,3}(?:\.\d{3})+,\d{2}|\d+[,.]\d{2})) *(?:EUR|€)?';
        $fields=[
            'date'=>'(?:Berichtsdatum|Geschäftstag|Buchungstag|Datum|Tagesabschlussbericht) *:? *(\d{2}\.\d{2}\.\d{4}|\d{4}-\d\d-\d\d)',
            'number'=>'Z[- ]?(?:Nummer|Nr\.?|Bericht(?:snummer)?) *[:#]? *([A-Z0-9._/-]*\d[A-Z0-9._/-]*)',
            'cash'=>'(?:Bar|Bargeld|Barzahlungen?) *:? *'.$amount,
            'total'=>'(?:Gesamtzahlungen|Zahlungen gesamt|Zahlungen insgesamt|Gesamtbetrag|Bruttoumsatz|Gesamt \(brutto\)) *:? *'.$amount
        ];
        foreach($fields as$key=>$pattern){
            if(preg_match_all('~^ *'.$pattern.' *$~imu',$text,$matches)!==1)return null;
            $values[$key]=$matches[1][0];
        }
        $date=$values['date'];
        if(str_contains($date,'.'))$date=implode('-',array_reverse(explode('.',$date)));
        foreach(['cash','total']as$key){
            $raw=$values[$key];
            $values[$key]=self::amount(str_contains($raw,',')?str_replace('.','',$raw):$raw);
        }
        return [$date,$values['number'],$values['cash'],$values['total']];
    }
    private function pdf(string $bytes):void
    {
        if(++$this->pdfs>31)throw new \DomainException('Höchstens 31 Tages-PDFs je Archiv wählen.');
        $fields=null;$text='';
        if(str_starts_with($bytes,'%PDF-')&&strlen($bytes)<=self::LIMIT){
            try{
                $result=InvoiceRecognition::extract($bytes,'application/pdf','report_text');
                if(($result['state']??null)==='ready')$text=$result['text'];
            }catch(\DomainException){ /* Keep manual entry available when the isolated reader is unavailable. */ }
        }
        $text=preg_replace('/\h+/u',' ',str_replace(["\r\n","\r"],"\n",$text));
        if(preg_match_all('/^ *(?:Händlerkennung|Händler-ID|Merchant code) *:? *([A-Z0-9_-]+) *$/imu',$text,$matches))
            foreach($matches[1]as$code)PayoutFile::checkMerchant($this->merchant,$code);
        if($this->payout->pdf($text))return;
        $fields=self::pdfFields($text);
        if($fields)$this->add(...$fields);
        else $this->unknownPdf=true;
    }
    private function zip(string $bytes):void
    {
        $tmp=tmpfile();
        if(!$tmp||fwrite($tmp,$bytes)!==strlen($bytes))throw new \DomainException('Archiv konnte nicht gelesen werden.');
        $zip=new ZipArchive();
        if($zip->open(stream_get_meta_data($tmp)['uri'],ZipArchive::RDONLY)!==true)throw new \DomainException('ZIP-Archiv nicht lesbar.');
        try{
            if($zip->numFiles>400)throw new \DomainException('Kleineren Berichtszeitraum wählen.');
            $budget=32*1024*1024;
            foreach(['csv','pdf']as$ext){
                if($this->days||$this->payout->summaries('zip'))break;
                for($i=0;$i<$zip->numFiles;$i++){
                    $info=$zip->statIndex($i);
                    if(!str_ends_with(strtolower($info['name']),'.'.$ext))continue;
                    if(($budget-=$info['size'])<0)throw new \DomainException('Zu viele Daten. Kürzeren Zeitraum wählen.');
                    $content=$zip->getFromIndex($i,$info['size']+1);
                    if(!is_string($content)||strlen($content)!==$info['size'])throw new \DomainException('Datei im Archiv nicht lesbar.');
                    if($ext==='csv')$this->csv($content);
                    else $this->pdf($content);
                }
            }
        }finally{$zip->close();fclose($tmp);}
    }
    public static function read(string $bytes,?string $merchant=null):array
    {
        if(!$bytes||strlen($bytes)>self::LIMIT)throw new \DomainException('Bitte eine Datei bis 8 MiB je Upload wählen.');
        $reader=new self($merchant);
        if(str_starts_with($bytes,"PK\x03\x04")){$ext='zip';$reader->zip($bytes);}
        elseif(str_starts_with($bytes,'%PDF-')){$ext='pdf';$reader->pdf($bytes);}
        elseif(substr($bytes,257,5)==='ustar')$ext='tar';
        elseif(!str_contains($bytes,"\0")&&preg_match('/[;,]/',$bytes)){$ext='csv';$reader->csv($bytes);}
        else throw new \DomainException('PDF, CSV, ZIP oder TSE-TAR auswählen.');
        if($reader->payout->incomplete&&$ext==='zip')
            throw new \DomainException('Auszahlungen im Archiv nicht eindeutig. Bitte Originale einzeln hochladen.');
        if($reader->unknownPdf&&$reader->pdfs>1)
            throw new \DomainException('Nicht alle Z-Berichte im ZIP sind eindeutig lesbar. Bitte einzeln oder als DSFinV-K hochladen.');
        $days=$reader->payout->summaries($ext);
        if($days&&$reader->days)throw new \DomainException('Z-Berichte und Auszahlungen getrennt hochladen.');
        foreach($reader->days as$day=>$found)$days[$day]=['ext'=>$ext,'numbers'=>array_keys($found),
            'cash'=>array_sum(array_column($found,'cash')),'total'=>array_sum(array_column($found,'total'))];
        ksort($days);
        $manual=['ext'=>$ext,'numbers'=>[],'cash'=>null,'total'=>null];
        if($reader->payout->incomplete)$manual+=['kind'=>'payout','items'=>[]];
        return [$days,$manual];
    }
}
