<?php declare(strict_types=1);
use Kulturhus\Verein\DocumentPreview;
require_once __DIR__.'/../src/Finance/Banking/Iban.php';
require_once __DIR__.'/../src/Documents/DocumentPreview.php';
require_once __DIR__.'/../src/Settings/SettingsSchema.php';
function e(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function sampleHtml(array $document):string{
    ob_start();require __DIR__.'/../views/Documents/document-preview.php';return ob_get_clean();
}
function verifySample(bool $ok):void{if(!$ok)throw new RuntimeException('Sample preview check failed');}
$values=['RECHNUNGSNUMMER'=>'VORSCHAU','VEREINS_IBAN'=>'DE09 '.str_repeat('0',17).'1','VEREINS_BIC'=>'COBADEFFXXX',
    'KONTOINHABER'=>'Verein für Bühne & Musik e.V.','ZAHLBETRAG'=>'120,00 €','MITGLIEDSNUMMER'=>'M1','RECHNUNGSDATUM'=>'01.01.2026','LIEFERDATUM'=>''];
$sample=['preview_group'=>'texts_invoices','preview_template'=>'invoice','payment_reference'=>'VORSCHAU','values'=>$values,
    'gross'=>'120,00 €','net'=>'120,00 €','tax'=>'0,00 €','positions'=>[],'title'=>'Rechnung',
    'paper'=>array_fill_keys(explode(' ','logo sender_name sender_street sender_address2 sender_city footer_left footer_middle footer_right header_text show_contact show_delivery'),''),'text'=>['intro'=>'','closing'=>'','message'=>'']];
foreach(['texts_invoices','texts_contributions'] as $group){
    foreach(['invoice','reminder','debit'] as $type){
        $d=array_replace($sample,['preview_group'=>$group,'preview_template'=>$type,'payment_reference'=>$type==='debit'?'':'VORSCHAU']);
        $html=sampleHtml($d);
        verifySample(substr_count($html,'data:image/png;base64,')===1);
        verifySample(str_contains($html,'data-preview-payment-reference hidden')===($type==='debit'));
        verifySample(str_contains($html,'Bühne &amp; Musik')&&str_contains($html,'Bitte nicht überweisen'));
    }
}
foreach([['kind'=>'letter'],['draft'=>true],['preview_group'=>'texts_donations'],['payment_reference'=>'Other']] as $change)
    verifySample(DocumentPreview::transferSample(array_replace($sample,$change))===null);
foreach([['VEREINS_IBAN'=>''],['VEREINS_IBAN'=>'DE00'.str_repeat('0',18)],['KONTOINHABER'=>''],['KONTOINHABER'=>"a\nb"]] as $change){
    $d=array_replace($sample,['values'=>array_replace($values,$change)]);
    verifySample(!str_contains(sampleHtml($d),'data:image/png;base64,'));
}
if(($argv[1]??'')==='--image')echo DocumentPreview::transferSample($sample)['image'];
else echo "Transfer samples passed\n";
