<?php declare(strict_types=1);
$structuredInvoice=($inspection['state']??'')==='recognized'&&in_array($inspection['source']??'xml',['xml','embedded_xml'],true);
$invalidXml=($inboxSelected['mime']??'')==='application/xml'&&($inspection['state']??'')==='invalid';
$recognition=null;
if(!$structuredInvoice&&$inboxSelected['mime']!=='application/xml'&&class_exists(\Kulturhus\Verein\InvoiceRecognition::class)){
    if($inboxSelected['mime']==='application/pdf'&&array_key_exists('recognition',$pdfPreview??[])){
        $recognition=$pdfPreview['recognition'];
    }else{
        try{$recognition=(new \Kulturhus\Verein\InvoiceRecognition($db,(string)$_SESSION['actor']))->result($inboxId);}catch(DomainException){}
    }
}
$recognitionSeed=$structuredInvoice?['fields'=>$inspection['fields']??[],'items'=>$inspection['items']??[],'bank_accounts'=>$inspection['bank_accounts']??[],'warnings'=>$inspection['warnings']??[],'state'=>'ready','method'=>'xml','source'=>$inspection['source']??'xml']:($recognition??[]);
$recognitionSeed['tax_hint']=\Kulturhus\Verein\InvoiceInbox::taxHint($recognitionSeed);
if(!$guidedPost){
    $guided['classification_vat_rate']=$recognitionSeed['tax_hint']['rate'];
    if($recognitionSeed['tax_hint']['mixed'])$guided['classification_special']='mixed';
    if($recognitionSeed['tax_hint']['check'])$guided['classification_special']='unclear';
}
$positionDraft=$guidedPost&&is_array($_POST['invoice_positions']??null)?$_POST['invoice_positions']:[];
$invoiceInventoryOptions=['can_create'=>$itemInventory->canWrite(),'units'=>array_map($invoiceEntryText,\Kulturhus\Verein\Inventory::UNITS),'locations'=>[],'categories'=>[]];
if($invoiceInventoryOptions['can_create']){$invoiceInventoryOptions['locations']=array_values(array_map(static fn($place)=>['id'=>$place['id'],'name'=>$place['name'],'version'=>(int)$place['version']],array_filter($itemInventory->locations(),static fn($place)=>(bool)$place['active'])));$invoiceInventoryOptions['categories']=$itemInventory->categories();}
$invoiceTaxYear=\Kulturhus\Verein\TaxCatalog::documentYear((string)($guided['document_date']??''));
$invoiceTaxCatalogYear=\Kulturhus\Verein\TaxCatalog::assignmentYear($invoiceTaxYear);
$invoiceTaxAccounts=$invoiceTaxYear?$finance->invoiceAccounts($invoiceTaxCatalogYear,true):[];
$invoiceAccountingOptions=['sphere'=>array_map($invoiceEntryText,\Kulturhus\Verein\TaxCatalog::costCenters()),'account'=>array_map(static fn($a)=>$a['code'].' · '.$a['name'],$invoiceTaxAccounts),'booking_key'=>array_map(static fn($k)=>$k['name'],$invoiceTaxYear?\Kulturhus\Verein\TaxCatalog::supportedKeys($invoiceTaxCatalogYear):[]),'catalog_year'=>$invoiceTaxCatalogYear,'fallback'=>\Kulturhus\Verein\TaxCatalog::assignmentUsesFallback($invoiceTaxYear)];
if($invoiceTaxYear&&\Kulturhus\Verein\TaxCatalog::assignmentUsesFallback($invoiceTaxYear))$invoiceAccountingOptions['account_help']=$invoiceEntryText('Für die Zuordnung dieses historischen Belegs wird der aktuelle geprüfte SKR42-Katalog {year} verwendet. Das Rechnungsjahr bleibt erhalten; ein Export für das historische Jahr wird separat geprüft.',['year'=>$invoiceTaxCatalogYear]);
elseif($invoiceTaxYear)$invoiceAccountingOptions['account_help']=$invoiceEntryText('Die Auswahl enthält die häufigsten Vereinskonten. Weitere Konten können in den Finanz-Einstellungen freigeschaltet werden.');
else $invoiceAccountingOptions['account_help']='';
?>
<section class="iv-piece-editor" data-invoice-recognition data-inventory-unavailable="<?=e($invoiceDraftText('Ursprüngliche Inventarzuordnung derzeit nicht verfügbar'))?>" data-input-tax-default="<?= e($finance->inputTaxDefault()) ?>" data-input-tax-eligibility="<?= e($finance->inputTaxEligibility()) ?>" data-inventory-options="<?= e(json_encode($invoiceInventoryOptions,JSON_THROW_ON_ERROR)) ?>" data-accounting-options="<?= e(json_encode($invoiceAccountingOptions,JSON_THROW_ON_ERROR)) ?>" data-accounting-year="<?= e((string)$invoiceTaxYear) ?>" data-accounting-url="<?= e(url(['view'=>'finance','tab'=>'inbox','invoice_accounting_suggestions'=>1])) ?>" data-posted="<?= $guidedPost?'1':'0' ?>" data-url="<?= e(url(['view'=>'finance','tab'=>'inbox','invoice_recognition'=>1])) ?>" data-doc="<?= e($inboxId) ?>" data-revision="<?= (int)$inboxSelected['revision'] ?>" data-seed="<?= e(json_encode($recognitionSeed,JSON_THROW_ON_ERROR)) ?>" data-position-draft="<?= e(json_encode($positionDraft,JSON_THROW_ON_ERROR)) ?>" data-item-options="<?= e(json_encode(array_values($invoiceItemOptions),JSON_THROW_ON_ERROR)) ?>">
<?php if($structuredInvoice): ?><p><?=e($invoiceEntryText('XML-Daten übernommen. Am Original prüfen.'))?></p><?php else: ?><p><strong><?=e($invoiceEntryText('Rechnung auslesen'))?></strong> <?=e($invoiceEntryText('füllt die Felder aus, die erkannt wurden.'))?></p><?php endif ?>
<p><?=e($invoiceEntryText('Vergleichen Sie Firma, Rechnungsnummer, Datum und Betrag mit dem Original. „Rechnung speichern“ löst keine Zahlung aus.'))?></p>
<?php if(!$invalidXml&&(!$structuredInvoice||$inboxSelected['mime']==='application/xml')): ?><button type="button" hidden class="btn btn-outline theme-secondary secondary" data-recognition-run><?=e($invoiceEntryText('Rechnung auslesen'))?></button><?php endif ?>
<p role="status" data-recognition-status></p><div data-recognition-fields></div>
<details class="invoice-review-positions" <?= $guidedPost&&$positionDraft?'open':'' ?>><summary><?=e($invoiceEntryText('Positionen / Inventar (optional)'))?></summary><p><?=e($invoiceEntryText('Für Artikelvorschläge übernehmen Sie die Positionen oder geben Sie sie einzeln ein. Prüfen Sie jeden Vorschlag. Sie können ihn anpassen oder offenlassen.'))?></p><?php if($invoiceItemChoiceError!==''):?><p role="status"><?=e($invoiceItemChoiceError)?></p><?php endif?><?php if($invoiceItemPage!==null):$choiceKind='item';$choicePage=$invoiceItemPage;$choiceTitle='Vorhandenes Inventar suchen';require __DIR__.'/invoice-choice-navigation.php';endif?><div data-recognition-lines></div><button type="button" class="btn btn-outline theme-secondary secondary" data-position-adopt hidden><?=e($invoiceEntryText('Erkannte Positionen übernehmen'))?></button>
<label class="invoice-choice-card"><input class="check" type="checkbox" name="use_invoice_positions" value="1" data-positions-enabled <?= $guidedPost&&input($_POST,'use_invoice_positions')==='1'?'checked':'' ?>> <?=e($invoiceEntryText('Einzelne Artikel prüfen und zuordnen'))?></label>
<label><?=e($invoiceEntryText('Umsatzsteuer-Gesamtsumme laut Original (€, falls ausgewiesen)'))?><input class="form-control" name="positions_tax_total" inputmode="decimal" value="<?= e($guidedPost?input($_POST,'positions_tax_total'):'') ?>"></label><div data-position-editor></div><noscript><?php require __DIR__.'/invoice-native-positions.php';?></noscript><button type="button" hidden class="btn btn-outline theme-secondary secondary" data-position-add><?=e($invoiceEntryText('Weitere Position'))?></button><p role="status" data-position-sum></p>
<label class="invoice-choice-card" data-tax-rounding-label hidden><input class="check" type="checkbox" name="positions_rounding_reviewed" value="1" data-tax-rounding disabled <?= $guidedPost&&input($_POST,'positions_rounding_reviewed')==='1'?'checked':'' ?>><span data-tax-rounding-text></span></label>
<label class="invoice-choice-card"><input class="check" type="checkbox" name="positions_reviewed" value="1" data-positions-reviewed <?= $guidedPost&&input($_POST,'positions_reviewed')==='1'?'checked':'' ?>> <?=e($invoiceEntryText('Ich habe Artikel, Preise und Gesamtsumme am Original geprüft. Meine steuerlichen Zuordnungen sind geprüft oder noch offen.'))?></label>
</details>

</section><script defer src="invoice-position-inventory.js?v=3"></script><script defer src="invoice-recognition.js?v=36"></script><script defer src="invoice-classification.js?v=9"></script>
