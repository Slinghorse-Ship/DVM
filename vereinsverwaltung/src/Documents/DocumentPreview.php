<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use DomainException;
final class DocumentPreview
{
    public static function letter(Settings $settings,array $input):array
    {
        foreach(['recipient'=>600,'subject'=>200,'body'=>20000,'date'=>10] as $key=>$limit){if(!is_string($input[$key]??null)||trim($input[$key])===''||strlen($input[$key])>$limit)throw new DomainException('Bitte Empfänger, Datum, Betreff und Brieftext prüfen.');}
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$input['date']);if(!$date||$date->format('Y-m-d')!==$input['date'])throw new DomainException('Briefdatum prüfen.');
        $document=self::build($settings);$document['kind']='letter';$document['recipient']=trim($input['recipient']);$document['date']=$date->format('d.m.Y');$document['title']=trim($input['subject']);$document['text']=['message'=>trim($input['body'])];unset($document['positions'],$document['net'],$document['tax'],$document['gross']);return $document;
    }
    public static function build(Settings $settings,?array $paper=null,string $group='texts_invoices',string $template='invoice',?array $templates=null,?array $valuesOverride=null):array
    {
        if(!in_array($group,['texts_invoices','texts_contributions','texts_donations'],true))throw new DomainException('Ungültige Textgruppe.');
        $paper=$settings->paperForDocument($paper);$values=$valuesOverride??$settings->previewValues();
        $contribution=$group==='texts_contributions';$values['BEZEICHNUNG']=$contribution?'Vereinsbeitrag · Muster':($group==='texts_donations'?'Geldspende · Muster':'Vereinsleistung · Muster');
        $templates=SettingsSchema::normalize($group,$templates??$settings->section($group)['data']);if(!isset($templates[$template]))throw new DomainException('Textbaustein nicht verfügbar.');
        $text=$templates[$template];foreach(['subject','message','intro','closing'] as $f)$text[$f]=SettingsSchema::interpolate($text[$f],$values);
        foreach(['footer_left','footer_middle','footer_right'] as $f)$paper[$f]=SettingsSchema::interpolate($paper[$f],$values);
        $assets=[];foreach(['logo'] as $kind)if($paper[$kind]!==''){$asset=$settings->asset($paper[$kind]);$assets[$kind]=['mime'=>$asset['mime'],'base64'=>base64_encode($asset['bytes'])];}
        return ['payment_reference'=>$group!=='texts_donations'&&$template!=='debit'?$values['RECHNUNGSNUMMER']:'','preview_group'=>$group,'preview_template'=>$template,'preview_style'=>in_array($template,['reminder','debit','donation','collective'],true)?'message':'positions','paper'=>$paper,'values'=>$values,'text'=>$text,'assets'=>$assets,'title'=>match($template){'reminder'=>$contribution?'Beitragserinnerung':'Rechnungserinnerung','debit'=>$contribution?'Lastschriftvorankündigung zum Vereinsbeitrag':'Lastschriftvorankündigung','donation'=>'Spendenbegleitschreiben','collective'=>'Sammelspendenbegleitschreiben',default=>$contribution?'Beitragsrechnung':'Rechnung'},'positions'=>[['description'=>$values['BEZEICHNUNG'],'quantity'=>'1','unit'=>'Stück','tax'=>'0 %','gross'=>'120,00 €']],'net'=>'120,00 €','tax'=>'0,00 €','gross'=>'120,00 €'];
    }
    /** Settings only. Use the same amount-free EPC sample as the PDF.
     * Prepare the hidden block too when the editor starts on a debit notice.
     */
    public static function transferSample(array $document):?array
    {
        if(array_key_exists('kind',$document)||array_key_exists('draft',$document)
            ||!in_array($document['preview_group']??'', ['texts_invoices','texts_contributions'],true)
            ||!in_array($document['preview_template']??'', ['invoice','reminder','debit'],true))return null;
        $v=$document['values']??[];
        if(($v['RECHNUNGSNUMMER']??'')!=='VORSCHAU'||($document['gross']??'')!=='120,00 €'||($v['ZAHLBETRAG']??'')!==$document['gross'])return null;
        if(($document['preview_template']!=='debit')&&($document['payment_reference']??'')!=='VORSCHAU')return null;
        $holder=trim($v['KONTOINHABER']??'');
        if($holder===''||mb_strlen($holder)>70||preg_match('/[\p{Cc}\x{2028}\x{2029}]/u',$holder))return null;
        try{$iban=Iban::normalize($v['VEREINS_IBAN']??'');}catch(DomainException){return null;}
        if($iban==='')return null;
        $country=substr($iban,0,2);
        $bic=strtoupper(trim($v['VEREINS_BIC']??''));
        if(!preg_match('/^[A-Z]{6}[A-Z0-9]{2}(?:[A-Z0-9]{3})?$/D',$bic)||substr($bic,4,2)!==$country)$bic='';
        if($bic===''&&!in_array($country,explode(' ','AT BE BG HR CY CZ DK EE FI FR DE GR HU IS IE IT LV LI LT LU MT NL NO PL PT RO SK SI ES SE'),true))return null;
        $payload=implode("\n",['BCD','002','1','SCT',$bic,$holder,$iban,'','','','VORSCHAU']);
        if(strlen($payload)>331)return null;
        require_once dirname(__DIR__,2).'/native/Shared/Qr.php';
        return ['holder'=>$holder,'iban'=>implode(' ',str_split($iban,4)),
                'image'=>base64_encode(\Kulturhus\Native\Shared\Qr::png($payload,5,true))];
    }

    public static function protectedDonation(string $bytes):string
    {
        return self::render([], $bytes);
    }

    public static function checkDonationScan(string $scan,string $original):void
    {
        if(!str_starts_with($scan,'%PDF-')||!str_contains(substr($scan,-2048),'%%EOF')||$scan===$original)
            throw new DomainException('Bitte das unterschriebene PDF auswählen. Die unveränderte Druckvorlage reicht nicht.');
        try{self::render(['check_scan'=>true],pack('N',strlen($original)).$original.$scan);}
        catch(DomainException $ex){throw new DomainException('Bitte den vollständigen unterschriebenen PDF-Scan mit allen Seiten prüfen. Die Druckvorlage kann nicht als Scan verwendet werden.',422,$ex);}
    }

    public static function pdf(array $document):string
    {
        return self::render($document, null);
    }

    public static function python(bool $generalInvoice=false):string
    {
        $root=dirname(dirname(__DIR__, 1),2).'/.local/vereinsverwaltung';$config=$root.'/pdf-runtime.json';
        $python='';
        if($generalInvoice){
            $python=getenv('VEREIN_INVOICE_PYTHON')?:'';
            $invoiceConfig=$root.'/invoice-pdf-runtime.json';
            if($python===''&&is_file($invoiceConfig)){
                $python=json_decode((string)file_get_contents($invoiceConfig),true,512,JSON_THROW_ON_ERROR)['python']??'';
                if($python!==''&&!str_starts_with($python,'/')&&!preg_match('~^[A-Za-z]:[\\\\/]~',$python))$python=dirname($invoiceConfig).'/'.$python;
            }
        }
        $python=$python?:getenv('VEREIN_PYTHON');$python=$python?:'';if($python===''&&is_file($config))$python=json_decode((string)file_get_contents($config),true)['python']??'';
        if($python===''||!is_file($python))throw new DomainException('PDF-Laufzeit fehlt. VEREIN_PYTHON auf Python mit ReportLab setzen.');
        return $python;
    }

    private static function render(array $document,?string $original):string
    {
        $python=self::python(!empty($document['general_invoice']));
        $root=dirname(__DIR__,3).'/.local/vereinsverwaltung';
        $dir=$root.'/pdf-tmp';if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))throw new DomainException('PDF-Arbeitsordner fehlt.');$base=$dir.'/'.bin2hex(random_bytes(16));
        $input=$original??json_encode($document,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);if(strlen($input)>($original===null?6500000:15000000))throw new DomainException('Dokument zu groß.');
        $process=null;$pipes=[];
        try{
            $renderer=isset($document['volunteer_general'])?'render-volunteer-general.py':(isset($document['collection'])?'render-donation-collection.py':(isset($document['volunteer_form'])?'render-volunteer-form.py':(isset($document['invitation_batch'])?'render-invitations.py':(isset($document['donation_form'])?'render-donation-form.py':(isset($document['record'])?'render-record.py':'render-document.py')))));
            if(isset($document['treasury']))$renderer='render-treasury.py';
            if(isset($document['activity_review']))$renderer='render-activity-report.py';
            if(isset($document['event_voucher_cards']))$renderer='render-event-vouchers.py';
            if(isset($document['balance_report']))$renderer='render-balance-report.py';
            if(isset($document['document_workflow']))$renderer='render-document-workflow.py';
            if($original!==null)$renderer='protect_donation.py';
            $command=[$python,'-X','utf8',dirname(__DIR__, 1).'/../tools/'.$renderer];
            if($original!==null&&!empty($document['check_scan']))$command[]='--check-scan';
            $process=proc_open($command,[0=>['pipe','r'],1=>['file',$base.'.pdf','w'],2=>['file',$base.'.err','w']],$pipes,dirname(__DIR__, 1),null,['bypass_shell'=>true]);if(!is_resource($process))throw new DomainException('PDF-Erstellung nicht gestartet.');
            $written=0;while($written<strlen($input)){$n=fwrite($pipes[0],substr($input,$written,65536));if($n===false||$n===0)throw new DomainException('PDF-Daten konnten nicht übergeben werden.');$written+=$n;}fclose($pipes[0]);unset($pipes[0]);
            $deadline=microtime(true)+20;do{$status=proc_get_status($process);if(!$status['running'])break;if(microtime(true)>$deadline){proc_terminate($process);throw new DomainException('PDF-Erstellung dauerte zu lange.');}usleep(50000);}while(true);
            proc_close($process);$process=null;$bytes=(string)file_get_contents($base.'.pdf');
            if($status['exitcode']!==0||!str_starts_with($bytes,'%PDF-')||strlen($bytes)>15000000)throw new DomainException('PDF konnte nicht erstellt werden. Bitte Textlängen, Bilder und PDF-Laufzeit prüfen.');return $bytes;
        }finally{foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);if(is_resource($process)){proc_terminate($process);proc_close($process);}foreach(['.pdf','.err'] as $ext)if(is_file($base.$ext))unlink($base.$ext);}
    }
}
