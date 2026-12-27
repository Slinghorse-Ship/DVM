<?php declare(strict_types=1);
$guidedPost=input($_POST,'action')==='create-entry'&&input($_POST,'inbox_guided')==='1'&&input($_POST,'inbox_doc')===$inboxId;
$structuredInvoice=($inspection['state']??'')==='recognized'&&in_array($inspection['source']??'xml',['xml','embedded_xml'],true);
$proposals=$structuredInvoice?\Kulturhus\Verein\InvoiceInbox::suggestions($inspection['fields']??[]):[];
$inputTaxEligibility=$finance->inputTaxEligibility();
$inputTaxDefault=$inputTaxEligibility==='no'?'none':$finance->inputTaxDefault();
$guided=$guidedPost?scalarFields($_POST,['supplier_contact','supplier_version','supplier_reference','description','counterparty','amount','document_date','due_date','category','notes','purpose','payment_source','club_paid_on','club_payment_note','reimbursement_contact','invoice_recipient','classification_area','classification_event_kind','classification_asset_kind','classification_special','classification_input_tax','classification_vat_rate']):$proposals;
$guided+=['supplier_contact'=>'','supplier_version'=>'0','supplier_reference'=>'','description'=>$inboxSelected['title'],'counterparty'=>'','amount'=>'','document_date'=>$inboxSelected['document_date'],'due_date'=>'','category'=>'general','notes'=>'','purpose'=>'general','payment_source'=>'none','club_paid_on'=>'','club_payment_note'=>'','reimbursement_contact'=>'','invoice_recipient'=>'club','classification_area'=>'','classification_event_kind'=>'','classification_asset_kind'=>'','classification_special'=>'none','classification_input_tax'=>$inputTaxDefault,'classification_vat_rate'=>''];
if($inputTaxEligibility==='no')$guided['classification_input_tax']='none';
// The invoice alone cannot tell us what the club bought it for.
if(!$guidedPost)$guided['classification_area']='uncertain';
$invoiceChoicePost=$guidedPost?$_POST:[];$invoiceCompanyPage=null;$supplierOptions=[];$supplierReadable=false;
if(isset($invoiceDraftReadState)){$invoiceCompanyPage=$invoiceDraftReadState['company_page']??null;$supplierOptions=$invoiceDraftReadState['companies']??[];$supplierReadable=$invoiceDraftReadState['companies']!==null;}
else try{$invoiceCompanyPage=\Kulturhus\Verein\Web\InvoiceEntryChoices::companies($db,(string)$_SESSION['actor'],$invoiceChoicePost);$supplierOptions=\Kulturhus\Verein\Web\InvoiceEntryChoices::companyOptions($invoiceCompanyPage);$supplierReadable=$invoiceCompanyPage!==null;}catch(DomainException){}
require __DIR__.'/../../../src/Web/invoice-draft-labels.php';
$reimbursementMembers=[];try{$reimbursementMembers=(new \Kulturhus\Verein\ExpenseReimbursements($db,(string)$_SESSION['actor']))->members();}catch(DomainException){}
$selectedReimbursementMember='';foreach($reimbursementMembers as $member)if((string)$member['id']===(string)$guided['reimbursement_contact']){$selectedReimbursementMember=(string)$member['name'];break;}
$purposeOptions=\Kulturhus\Verein\InvoiceInbox::purposeOptions();foreach($purposeOptions as&$fixedPurpose){$fixedPurpose['label']=$invoiceEntryText($fixedPurpose['label']);$fixedPurpose['hint']=$invoiceEntryText($fixedPurpose['hint']);}unset($fixedPurpose);$purposes=['general'=>$invoiceEntryText('Keine besondere Vorgangsverknüpfung')];foreach(['insurance','new_item','mixed'] as $purposeType)$purposes[$purposeType]=$purposeOptions[$purposeType]['label'];
$itemChoices=[];$itemInventory=new \Kulturhus\Verein\Inventory($db,(string)$_SESSION['actor']);$invoiceItemPage=null;$invoiceItemChoiceError='';
try{$invoiceItemPage=\Kulturhus\Verein\Web\InvoiceEntryChoices::items($db,(string)$_SESSION['actor'],$invoiceChoicePost);$itemChoices=$invoiceItemPage['rows']??[];}catch(DomainException){$invoiceItemChoiceError=$invoiceEntryText('Inventarauswahl konnte nicht geladen werden. Die ursprünglichen Zuordnungen bleiben erhalten.');}
$invoiceItemOptions=\Kulturhus\Verein\Web\InvoiceEntryChoices::itemOptions($db,(string)$_SESSION['actor'],$invoiceChoicePost,$invoiceItemPage);
foreach($invoiceItemOptions as&$option)if(isset($option['source_version'],$option['current_version'])&&$option['source_version']!==$option['current_version'])$option['label'].=$invoiceEntryText(' · ursprüngliche Version {version} – derzeit nicht aktuell',['version'=>$option['source_version']]);unset($option);
$invoicePreferences=(new \Kulturhus\Verein\FinancePreferences($db,(string)$_SESSION['actor']))->data();
$invoiceSpherePreferences=$invoicePreferences['category_spheres'];
$invoiceLineRules=\Kulturhus\Verein\InvoiceLineRules::definitions($invoicePreferences);
$allocationRules=\Kulturhus\Verein\InvoiceInbox::allocationRules($invoiceSpherePreferences);
$rulesVersion=\Kulturhus\Verein\InvoiceInbox::rulesVersion($allocationRules);
foreach($allocationRules as $index=>$rule)$allocationRules[$index]['title']=$invoiceEntryText($rule['title']);
$eventNotice='';$invoiceEventPage=null;
if($documents->canScope('orga',true)){try{$invoiceEventPage=\Kulturhus\Verein\Web\InvoiceEntryChoices::events($registry,$invoiceChoicePost);foreach($invoiceEventPage['rows']as$event){$eventLabel=(new \DateTimeImmutable($event['starts_at']))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d.m.Y').' · '.$event['title'];$purposes['appointment|'.$event['id']]=$invoiceEntryText('Veranstaltungsausgabe: {event}',['event'=>$eventLabel]);$purposes['artist|'.$event['id']]=$invoiceEntryText('Künstler / Band: {event}',['event'=>$eventLabel]);}
 $chosenPurpose=\Kulturhus\Verein\InvoiceInbox::purposeData($guided['purpose']);if(in_array($chosenPurpose['type'],['appointment','artist','gema'],true)&&!isset($purposes[$guided['purpose']])){try{$chosenEvent=$registry->appointment($chosenPurpose['reference']);$purposes[$guided['purpose']]=$invoiceEntryText(match($chosenPurpose['type']){'artist'=>'Künstler / Band: {event}','gema'=>'GEMA / Musikrechte: {event}',default=>'Veranstaltungsausgabe: {event}'},['event'=>$chosenEvent['title']]);}catch(DomainException){}}
 $eventNotice=$registry->calendarNotice();}catch(DomainException){$eventNotice=$invoiceEntryText('Veranstaltungen konnten nicht geladen werden. Bitte vor einer Zuordnung erneut versuchen.');}}
if(!isset($purposes[$guided['purpose']]))$purposes[$guided['purpose']]=$invoiceEntryText('Bisherige Auswahl nicht mehr aktuell – bitte neu auswählen');
$invoiceEntryKey=$guidedPost?input($_POST,'request_key'):bin2hex(random_bytes(16));
$internalDescription=(string)($guided['description']??'');if(!$guidedPost&&($internalDescription===''||$internalDescription===$inboxSelected['title']))$internalDescription=trim((string)($guided['supplier_reference']??''))!==''?'Rechnung '.trim((string)$guided['supplier_reference']):($guided['counterparty']!==''?(string)$guided['counterparty']:'Eingangsrechnung');
?>
<link rel="stylesheet" href="invoice-draft-read.css?v=5"><script defer src="invoice-entry-text.js?v=1"></script>
<section class="card invoice-review" id="rechnung-erfassen"><h3><?=e($invoiceEntryText('Rechnung erfassen'))?></h3>
<?php if($proposals): ?><p><strong><?=e($invoiceEntryText('XML-Daten übernommen.'))?></strong> <?=e($invoiceEntryText('Bitte am Original prüfen.'))?></p><?php endif ?>
<?php if($structuredInvoice&&($inspection['fields']['Währung']??'')!=='EUR'): ?><p><strong><?=e($invoiceEntryText('Währung nicht eindeutig EUR:'))?></strong> <?=e($invoiceEntryText('Ein Betrag wird deshalb nicht vorgeschlagen. Eine Fremdwährungsrechnung vor einer Erfassung in Euro mit dem Kassenwart klären.'))?></p><?php endif ?>
<?php if($structuredInvoice&&($inspection['fields']['Belegart']??'')!=='Rechnung'): ?><p><strong><?=e($invoiceEntryText('Keine eindeutig erkannte Rechnung:'))?></strong> <?=e($invoiceEntryText('Eine Gutschrift oder ein unbekannter Beleg darf nicht als normale positive Ausgabe übernommen werden. Deshalb wird kein Betrag vorgeschlagen. Bitte die richtige Erfassung mit dem Kassenwart klären.'))?></p><?php endif ?>
<form method="post" data-invoice-review-form data-invoice-entry-messages="<?=e(json_encode(\Kulturhus\Native\Language\InvoiceEntryMessages::client($invoiceEntryMessages),JSON_THROW_ON_ERROR))?>">
<?= csrf().hidden('invoice_form_version',\Kulturhus\Verein\Web\InvoiceEntryDraft::VERSION).hidden('action','create-entry').hidden('inbox_guided','1').hidden('inbox_doc',$inboxId).hidden('inbox_version',$guidedPost?input($_POST,'inbox_version'):$inboxSelected['version']).hidden('request_key',$invoiceEntryKey) ?>
<?php if($guidedPost):foreach(\Kulturhus\Verein\Web\InvoiceDraftRead::controls(array_intersect_key($_POST,array_flip(['item_positions'])))as[$draftName,$draftValue])echo hidden($draftName,$draftValue);endif?>
<?php foreach(['company'=>$invoiceCompanyPage,'item'=>$invoiceItemPage,'event'=>$invoiceEventPage]as$kind=>$page)if($page===null&&isset($invoiceChoicePost['invoice_choices'][$kind]))foreach(\Kulturhus\Verein\Web\InvoiceDraftRead::controls(['invoice_choices'=>[$kind=>$invoiceChoicePost['invoice_choices'][$kind]]])as[$name,$value])echo hidden($name,$value);?>
<?php if($guidedPost&&!empty($_POST['item_refs'])):$seenLegacyIds=[];?><details data-invoice-legacy-items open><summary><?=e($invoiceEntryText('Weitere ursprüngliche Inventarzuordnungen'))?></summary><p><?=e($invoiceEntryText('Diese Verknüpfungen stammen aus dem ursprünglichen Entwurf. Nimm nur die falsche oder doppelte Zuordnung ausdrücklich zurück. Vorhandene Gegenstände werden nicht gelöscht.'))?></p>
<?php foreach($_POST['item_refs']as$reference):$legacyId=explode('|',$reference,2)[0];$number=($seenLegacyIds[$legacyId]??0)+1;$seenLegacyIds[$legacyId]=$number;$label=$invoiceItemOptions[$reference]['label']??$invoiceEntryText('Bisherige Zuordnung {reference} – bitte prüfen',['reference'=>$reference]);if($number>1)$label.=$invoiceEntryText(' · ursprüngliche Mehrfachzuordnung {number}',['number'=>$number]);?><label class="invoice-choice-card"><input class="check" type="checkbox" name="item_refs[]" value="<?=e($reference)?>" checked><?=e($label)?></label><?php endforeach?></details><?php endif?>
<nav class="invoice-review-progress" aria-label="<?=e($invoiceEntryText('Arbeitsschritte dieser Rechnung'))?>"><ol>
<li><a href="#invoice-review-data"><strong><?=e($invoiceEntryText('1. Rechnungsdaten'))?></strong><span data-review-data-status><?=e($invoiceEntryText('Beleg erfassen'))?></span></a></li>
<li><a href="#invoice-review-purpose"><strong><?=e($invoiceEntryText('2. Zuordnung'))?></strong><span data-review-purpose-status><?=e($invoiceEntryText('Angaben prüfen'))?></span></a></li>
<li><a href="#invoice-review-payment"><strong><?=e($invoiceEntryText('3. Zahlungsstatus'))?></strong><span data-review-payment-status><?=e($invoiceEntryText('Bereits bezahlt oder noch offen'))?></span></a></li>
</ol></nav>
<section class="invoice-review-step" id="invoice-review-data" data-review-step="data"><h3><?=e($invoiceEntryText('Rechnungsangaben'))?></h3>
<?php require __DIR__.'/invoice-recognition.php'; ?>
<?php if($supplierReadable):
$issuerMatches=null;$supplierNotice='';
if(!$guidedPost && $guided['supplier_contact']===''){
    [$issuerMatches,$matched,$supplierNotice]=\Kulturhus\Verein\Web\InvoiceEntryChoices::issuerProposal(
        $db,(string)$_SESSION['actor'],$recognitionSeed,$registry->canWrite()
    );
    if($matched!==null){
        $guided['supplier_contact']=$matched['id'];
        $guided['supplier_version']=(string)$matched['version'];
        $guided['counterparty']=$matched['name'];
    }
    if($issuerMatches!==null)$supplierOptions=array_values(array_column([...$supplierOptions,...$issuerMatches['suppliers']],null,'id'));
}
?>
<div data-invoice-supplier data-options-url="<?= e(url(['view'=>'finance','tab'=>'inbox','invoice_supplier_options'=>1])) ?>"
 <?php if($issuerMatches!==null&&!$guided['supplier_contact']):?>data-issuer-matches="<?=e(json_encode($issuerMatches,JSON_THROW_ON_ERROR))?>"<?php endif?>>
<p data-supplier-status role="status"><?=e($supplierNotice!==''?$invoiceEntryText($supplierNotice):'')?></p>
<?php if($invoiceCompanyPage!==null):$choiceKind='company';$choicePage=$invoiceCompanyPage;$choiceTitle='Firma suchen';require __DIR__.'/invoice-choice-navigation.php';endif?>
<label><?=e($invoiceEntryText('Welche Firma hat die Rechnung ausgestellt?'))?><select class="form-control" name="supplier_contact" required><option value=""><?=e($invoiceEntryText('Firma suchen oder neu anlegen'))?></option><?php foreach($supplierOptions as $company): ?><option value="<?= e($company['id']) ?>" data-name="<?= e($company['name']) ?>" data-iban="<?= e($company['iban']??'') ?>" data-bic="<?= e($company['bic']??'') ?>" data-version="<?= $company['version'] ?>" <?= $guided['supplier_contact']===$company['id']?'selected':'' ?>><?=e($company['name'].(empty($company['address'])?'':' · '.$company['address']))?></option><?php endforeach ?></select></label>
<?= hidden('supplier_version',$guided['supplier_version']) ?><p data-supplier-bank-status role="status"><?=e($invoiceEntryText('Firma auswählen. IBAN am Original prüfen.'))?></p>
<?php if($registry->canWrite()): ?><button class="btn btn-solid theme-primary" type="button" hidden data-supplier-create data-create-url="<?= e(url(['view'=>'finance','tab'=>'inbox','invoice_supplier_create'=>1])) ?>"><?=e($invoiceEntryText('+ Neue Firma anlegen'))?></button><?php endif ?>
<details data-invoice-company-options><summary><?=e($invoiceDraftText('Firma auswählen oder Liste aktualisieren'))?></summary><div class="invoice-draft-controls"><button type="submit" name="invoice_read" value="supplier" formnovalidate class="btn btn-outline theme-secondary"><?=e($invoiceDraftText('Gewählte Firma im aktuellen Stand lesen'))?></button><button type="submit" name="invoice_read" value="refresh" formnovalidate class="btn btn-outline theme-secondary" data-supplier-refresh><?=e($invoiceDraftText('Firmenliste neu lesen – Entwurf behalten'))?></button></div>
<p><?=e($invoiceDraftText('Ohne JavaScript die Firma auswählen und zuerst im aktuellen Stand lesen. Danach die Rechnung bewusst speichern.'))?></p>
<?php if($registry->canWrite()):?><a class="btn btn-outline theme-secondary" target="_blank" rel="noopener" href="<?=e(url(['view'=>'members','new'=>1,'create_as'=>'contact']))?>"><?=e($invoiceDraftText('Firma in der Kontaktverwaltung anlegen'))?></a><p><?=e($invoiceDraftText('Der Kontaktbereich öffnet separat. Nur Kontakt und Firma wählen. Anschließend hier die Firmenliste neu lesen; die Rechnungsangaben bleiben erhalten.'))?></p><?php endif?></details></div><?php endif ?>
<?php if($supplierReadable): ?><?= hidden('counterparty',$guided['counterparty']) ?><?php else: ?><label><?=e($invoiceEntryText('Rechnungssteller'))?><input class="form-control" name="counterparty" maxlength="200" value="<?= e($guided['counterparty']) ?>" placeholder="<?=e($invoiceEntryText('Name laut Rechnung'))?>"></label><p><?=e($invoiceEntryText('Zur Auswahl oder Neuanlage von Firmenkontakten sind zusätzlich Kontaktrechte erforderlich.'))?></p><?php endif ?>
<label><?=e($invoiceEntryText('Rechnungsnummer des Lieferanten'))?><input class="form-control" name="supplier_reference" maxlength="120" value="<?= e($guided['supplier_reference']) ?>"></label>
<?= hidden('description',$internalDescription) ?>
<label><?=e($invoiceEntryText('Rechnungsdatum'))?><input class="form-control" type="date" name="document_date" required value="<?= e($guided['document_date']) ?>"></label>
<?php $invoiceDocumentDate=(string)$guided['document_date'];require __DIR__.'/invoice-document-year.php'; ?>
<label><?=e($invoiceEntryText('Zahlbar bis (optional)'))?><input class="form-control" type="date" name="due_date" value="<?= e($guided['due_date']) ?>"></label>
<label><?=e($invoiceEntryText('Gesamtbetrag einschließlich Steuern (€)'))?><input class="form-control" name="amount" inputmode="decimal" required value="<?= e($guided['amount']) ?>" placeholder="<?=e($invoiceEntryText('z. B. 119,00'))?>"></label>
<details><summary><?=e($invoiceEntryText('Notiz ergänzen'))?></summary><label><?=e($invoiceEntryText('Notiz'))?><textarea class="form-control" name="notes" maxlength="9000"><?= e($guided['notes']) ?></textarea></label></details>
</section>
<?php $purposeLinked=$guided['purpose']!=='general'; ?>
<section class="invoice-review-step" id="invoice-review-purpose" data-review-step="purpose"><h3><?=e($invoiceEntryText('Zuordnung'))?></h3>
<details class="invoice-purpose-optional" data-purpose-wrapper <?= $purposeLinked?'open':'' ?>><summary><strong><?=e($invoiceEntryText('Veranstaltung oder Inventar verknüpfen'))?></strong><small><?=e($invoiceEntryText('Nur bei Bedarf'))?></small></summary>
<div class="invoice-purpose-start" data-invoice-purpose data-posted="<?= $guidedPost?'1':'0' ?>" data-purpose-options="<?= e(json_encode($purposeOptions,JSON_THROW_ON_ERROR)) ?>">
<?php if($invoiceEventPage!==null):$choiceKind='event';$choicePage=$invoiceEventPage;$choiceTitle='Veranstaltung suchen';require __DIR__.'/invoice-choice-navigation.php';endif?>
<label><?=e($invoiceEntryText('Vorgang verknüpfen (optional)'))?><select class="form-control" name="purpose" required><?php foreach($purposes as $value=>$label): ?><option value="<?= e($value) ?>" <?= $guided['purpose']===$value?'selected':'' ?>><?= e($label) ?></option><?php endforeach ?></select></label>
<p data-purpose-hint role="status"><?=e($invoiceEntryText('Bei mehreren Steuersätzen oder verschiedenen Verwendungen die Artikel einzeln erfassen.'))?></p>
<?php if($eventNotice): ?><p role="status"><?= e($eventNotice) ?></p><?php endif ?>
</div>
<?= hidden('category',$guided['category']) ?>
</details><details class="invoice-accounting-secondary" data-invoice-accounting open><summary><strong><?=e($invoiceEntryText('Wofür war die Ausgabe?'))?></strong><small><?=e($invoiceEntryText('Zuordnung und Steuersatz prüfen'))?></small></summary><section class="invoice-classification-wizard" data-invoice-classification data-input-tax-default="<?= e($inputTaxDefault) ?>" data-input-tax-eligibility="<?= e($inputTaxEligibility) ?>" data-line-rules="<?=e(json_encode($invoiceLineRules,JSON_THROW_ON_ERROR))?>" data-allocation-rules="<?= e(json_encode($allocationRules,JSON_THROW_ON_ERROR)) ?>" data-sphere-labels="<?= e(json_encode(array_map($invoiceEntryText,\Kulturhus\Verein\TaxCatalog::costCenters()),JSON_THROW_ON_ERROR)) ?>">
<?=hidden('classification_rules',$rulesVersion)?>
<p class="muted"><?=e($invoiceEntryText('Wählen Sie, wofür der Verein den Einkauf nutzt. Bei „Noch nicht sicher“ bleibt die Zuordnung zur Prüfung offen.'))?></p>
<details class="invoice-use-help"><summary><?=e($invoiceEntryText('Beispiele zur Auswahl'))?></summary>
<ul>
<li><?=e($invoiceEntryText('Druckerpapier fürs Vereinsbüro gehört zum Bürobedarf. Flyer für neue Mitglieder gehören zur Mitgliederwerbung.'))?></li>
<li><?=e($invoiceEntryText('Bei einer Veranstaltung zählt, wofür Sie den Einkauf nutzen. Wählen Sie „Zweckbetrieb“ nur, wenn der Verein diese Einordnung bereits bestätigt hat.'))?></li>
<li><?=e($invoiceEntryText('Bei Büchern und anderem Material auf derselben Rechnung kann der Steuersatz unterschiedlich sein. Öffnen Sie dann die Artikel und prüfen Sie jeden Steuersatz einzeln.'))?></li>
</ul></details>
<div class="invoice-classification-grid">
<label><?=e($invoiceEntryText('Verwendung im Verein'))?>
<select class="form-control" name="classification_area" data-classification-area required>
<option value=""><?=e($invoiceEntryText('Bitte auswählen'))?></option>
<option value="membership" <?= input($guided,'classification_area')==='membership'?'selected':'' ?>><?=e($invoiceEntryText('Mitglieder gewinnen und über den Verein informieren'))?></option>
<option value="event" <?= input($guided,'classification_area')==='event'?'selected':'' ?>><?=e($invoiceEntryText('Werbung für eine Veranstaltung'))?></option>
<option value="club" <?= input($guided,'classification_area')==='club'?'selected':'' ?>><?=e($invoiceEntryText('Allgemeine Vereinsarbeit und Bürobedarf'))?></option>
<option value="asset" <?= input($guided,'classification_area')==='asset'?'selected':'' ?>><?=e($invoiceEntryText('Material oder Ausstattung anschaffen'))?></option>
<option value="rent" <?= input($guided,'classification_area')==='rent'?'selected':'' ?>><?=e($invoiceEntryText('Vermietung / Geldanlage'))?></option>
<option value="sales" <?= input($guided,'classification_area')==='sales'?'selected':'' ?>><?=e($invoiceEntryText('Werbung für den Verkauf oder für Sponsoren'))?></option>
<option value="event_cost" <?= input($guided,'classification_area')==='event_cost'?'selected':'' ?>><?=e($invoiceEntryText('Andere Kosten einer Veranstaltung'))?></option>
<option value="goods" <?= input($guided,'classification_area')==='goods'?'selected':'' ?>><?=e($invoiceEntryText('Waren zum Weiterverkauf'))?></option>
<option value="uncertain" <?= input($guided,'classification_area')==='uncertain'?'selected':'' ?>><?=e($invoiceEntryText('Noch nicht sicher oder mehrere Zwecke'))?></option>
</select></label>
<noscript><p><button name="invoice_read" value="refresh" formnovalidate class="btn btn-outline theme-secondary"><?=e($invoiceEntryText('Auswahl anzeigen'))?></button></p><p><?=e($invoiceEntryText('Nach einer geänderten Auswahl die zugehörigen Felder anzeigen. Es wird noch nichts gespeichert.'))?></p></noscript>
<label data-classification-event <?=in_array(input($guided,'classification_area'),['event','event_cost'],true)?'':'hidden'?>><?=e($invoiceEntryText('Welche Art Veranstaltung?'))?>
<select class="form-control" name="classification_event_kind" data-classification-event-kind>
<option value=""><?=e($invoiceEntryText('Bitte auswählen'))?></option>
<option value="ideell" <?= input($guided,'classification_event_kind')==='ideell'?'selected':'' ?>><?=e($invoiceEntryText('Kostenlose Vereinsveranstaltung ohne Verkauf'))?></option>
<option value="purpose" <?= input($guided,'classification_event_kind')==='purpose'?'selected':'' ?>><?=e($invoiceEntryText('Veranstaltung im bestätigten Zweckbetrieb'))?></option>
<option value="business" <?= input($guided,'classification_event_kind')==='business'?'selected':'' ?>><?=e($invoiceEntryText('Verkauf bei einer Veranstaltung'))?></option>
</select></label>
<label data-classification-asset <?=input($guided,'classification_area')==='asset'?'':'hidden'?>><?=e($invoiceEntryText('Was wurde angeschafft?'))?>
<select class="form-control" name="classification_asset_kind" data-classification-asset-kind>
<option value=""><?=e($invoiceEntryText('Bitte auswählen'))?></option>
<option value="consumable" <?= input($guided,'classification_asset_kind')==='consumable'?'selected':'' ?>><?=e($invoiceEntryText('Verbrauchsmaterial / Büromaterial'))?></option>
<option value="equipment" <?= input($guided,'classification_asset_kind')==='equipment'?'selected':'' ?>><?=e($invoiceEntryText('Ausstattung / langlebiger Gegenstand'))?></option>
</select></label>
<?php if($inputTaxEligibility==='no'): ?>
<?= hidden('classification_input_tax','none') ?><input type="hidden" data-classification-input-tax value="none"><p class="muted"><strong><?=e($invoiceEntryText('Vorsteuerabzug: Nein'))?></strong> <?=e($invoiceEntryText('– durch die Vereinseinstellung festgelegt.'))?></p>
<?php else: ?><label><?=e($invoiceEntryText('Darf der Verein die Steuer für diesen Einkauf zurückfordern?'))?>
<select class="form-control" name="classification_input_tax" data-classification-input-tax required>
<?php foreach(\Kulturhus\Verein\InputTaxTreatment::OPTIONS as $value=>$label): ?>
<option value="<?= e($value) ?>" <?= input($guided,'classification_input_tax')===$value?'selected':'' ?>><?= e($invoiceEntryText(match($value){'none'=>'Nein, der volle Betrag zählt als Kosten','deductible'=>'Ja, für diesen Einkauf geprüft',default=>'Noch klären'})) ?></option>
<?php endforeach; ?>
</select></label><?php endif; ?>
<label data-total-rate><?=e($invoiceEntryText('Welcher Steuersatz steht auf der Rechnung?'))?>
<select class="form-control" name="classification_vat_rate" data-classification-vat-rate <?=input($_POST,'use_invoice_positions')==='1'?'':'required'?>>
<option value=""><?=e($invoiceEntryText('Bitte auswählen'))?></option><option value="0" <?= input($guided,'classification_vat_rate')==='0'?'selected':'' ?>><?=e($invoiceEntryText('0 % / keine Steuer'))?></option><option value="7" <?= input($guided,'classification_vat_rate')==='7'?'selected':'' ?>>7 %</option><option value="19" <?= input($guided,'classification_vat_rate')==='19'?'selected':'' ?>>19 %</option>
</select></label>
<label><?=e($invoiceEntryText('Sonderfall'))?>
<select class="form-control" name="classification_special" data-classification-special>
<option value="none" <?= input($guided,'classification_special','none')==='none'?'selected':'' ?>><?=e($invoiceEntryText('Keiner'))?></option><option value="mixed" <?= input($guided,'classification_special')==='mixed'?'selected':'' ?>><?=e($invoiceEntryText('Gemischte Rechnung'))?></option><option value="foreign" <?= input($guided,'classification_special')==='foreign'?'selected':'' ?>><?=e($invoiceEntryText('Ausland / Fremdwährung'))?></option><option value="credit" <?= input($guided,'classification_special')==='credit'?'selected':'' ?>><?=e($invoiceEntryText('Gutschrift / Korrektur'))?></option><option value="longterm" <?= input($guided,'classification_special')==='longterm'?'selected':'' ?>><?=e($invoiceEntryText('Längerfristig / unklar'))?></option><option value="unclear" <?= input($guided,'classification_special')==='unclear'?'selected':'' ?>><?=e($invoiceEntryText('Sonstiger unklarer Fall'))?></option>
</select></label>
</div>
<p data-tax-hint role="status"><?php if($recognitionSeed['tax_hint']['mixed']):?><?=e($invoiceEntryText('Mehrere Steuersätze erkannt. Prüfen Sie die Artikel einzeln und übernehmen Sie den jeweiligen Satz vom Original.'))?><?php elseif($recognitionSeed['tax_hint']['check']):?><?=e($invoiceEntryText('Die Steuerangaben sind nicht eindeutig. Bitte mit dem Original vergleichen.'))?><?php endif?></p>
<p data-classification-status role="status"><?=e($invoiceEntryText('Bei einzelnen Artikeln gelten die Angaben je Artikel. Fehlende Zuordnungen finden Sie unter „Steuer · Offene Belegzuordnung“.'))?></p>
<button type="button" class="btn btn-outline theme-secondary" data-open-lines hidden><?=e($invoiceEntryText('Artikel und Steuersätze prüfen'))?></button>
<details data-tax-explanation hidden><summary><?=e($invoiceEntryText('Details für die Buchhaltung'))?></summary><p></p></details>
</section></details><script defer src="invoice-purpose.js?v=9"></script>
</section>
<section class="invoice-review-step" id="invoice-review-payment" data-review-step="payment"><h3><?=e($invoiceEntryText('Bereits bezahlt?'))?></h3><div class="form-grid"><label><?=e($invoiceEntryText('Bezahlt von'))?><select class="form-control" name="payment_source" data-reimbursement-source><option value="none" <?= input($guided,'payment_source','none')==='none'?'selected':'' ?>><?=e($invoiceEntryText('Noch offen oder teilweise bezahlt'))?></option><option value="club" <?= input($guided,'payment_source')==='club'?'selected':'' ?>><?=e($invoiceEntryText('Verein hat vollständig bezahlt'))?></option><option value="private_advance" <?= input($guided,'payment_source')==='private_advance'?'selected':'' ?>><?=e($invoiceEntryText('Mitglied privat'))?></option></select></label></div><noscript><p><button name="invoice_read" value="refresh" formnovalidate class="btn btn-outline theme-secondary"><?=e($invoiceEntryText('Auswahl anzeigen'))?></button></p><p><?=e($invoiceEntryText('Nach einer geänderten Auswahl die zugehörigen Felder anzeigen. Es wird noch nichts gespeichert.'))?></p></noscript>
<p class="muted" data-payment-open <?=input($guided,'payment_source','none')==='none'?'':'hidden'?>><?=e($invoiceEntryText('Bei Teilzahlung zuerst den bereits gezahlten Betrag zuordnen. Danach bleibt nur der Rest offen.'))?></p>
<div data-payment-club <?=input($guided,'payment_source')==='club'?'':'hidden'?>>
<p><?=e($invoiceEntryText('Damit melden Sie die Zahlung. Ordnen Sie anschließend die Abbuchung zu oder erfassen Sie eine Barzahlung in der Kasse. Überweisen Sie kein zweites Mal.'))?></p>
<div class="form-grid">
<label><?=e($invoiceEntryText('Wann hat der Verein bezahlt?'))?><input type="date" name="club_paid_on" class="form-control" value="<?=e($guided['club_paid_on'])?>" max="<?=e(date('Y-m-d'))?>" <?=input($guided,'payment_source')==='club'?'required':''?>></label>
<label><?=e($invoiceEntryText('Wie wurde bezahlt? Zum Beispiel mit der Vereinskarte'))?><input name="club_payment_note" class="form-control" maxlength="1000" value="<?=e($guided['club_payment_note'])?>" <?=input($guided,'payment_source')==='club'?'required':''?>></label>
</div></div>
<div data-reimbursement-panel <?= input($guided,'payment_source','none')==='private_advance'?'':'hidden' ?>><div class="form-grid"><label><?=e($invoiceEntryText('Erstattung an Mitglied'))?><select class="form-control" name="reimbursement_contact" data-reimbursement-contact><option value=""><?=e($invoiceEntryText('Bitte auswählen'))?></option><?php if($guided['reimbursement_contact']!==''&&!in_array($guided['reimbursement_contact'],array_column($reimbursementMembers,'id'),true)):?><option value="<?=e($guided['reimbursement_contact'])?>" selected><?=e($invoiceEntryText('Ursprüngliche Auswahl derzeit nicht verfügbar'))?></option><?php endif?><?php foreach($reimbursementMembers as $member): ?><option value="<?= e($member['id']) ?>" <?= input($guided,'reimbursement_contact')===$member['id']?'selected':'' ?>><?= e($member['name']) ?></option><?php endforeach ?></select></label><label><?=e($invoiceEntryText('Rechnung steht auf'))?><select class="form-control" name="invoice_recipient" data-invoice-recipient><option value="club" <?= input($guided,'invoice_recipient','club')==='club'?'selected':'' ?>><?=e($invoiceEntryText('Verein'))?></option><option value="member" <?= input($guided,'invoice_recipient')==='member'?'selected':'' ?>><?=e($invoiceEntryText('Mitglied'))?></option><option value="other" <?= input($guided,'invoice_recipient')==='other'?'selected':'' ?>><?=e($invoiceEntryText('Andere Person'))?></option><option value="unknown" <?= input($guided,'invoice_recipient')==='unknown'?'selected':'' ?>><?=e($invoiceEntryText('Noch unklar'))?></option></select></label></div><p><?=e($invoiceEntryText('Der Verein erstattet dem Mitglied die Auslage. Bitte die Firma nicht erneut bezahlen.'))?></p><p class="muted" data-reimbursement-note></p></div></section>
<section class="invoice-payment-summary" data-reimbursement-summary aria-live="polite"><h3><?=e($invoiceEntryText('Zahlungsstatus'))?></h3><p data-reimbursement-summary-text><?php if(input($guided,'payment_source','none')==='private_advance'): ?><?=e($invoiceEntryText('Privat bezahlt'))?><?php if($selectedReimbursementMember!==''): ?> <?=e($invoiceEntryText('von'))?> <strong><?= e($selectedReimbursementMember) ?></strong><?php else: ?><?=e($invoiceEntryText(': Mitglied auswählen'))?><?php endif ?><?php elseif(input($guided,'payment_source','none')==='club'): ?><?=e($invoiceEntryText('Vom Verein bezahlt'))?><?php else: ?><?=e($invoiceEntryText('Noch offen oder teilweise bezahlt'))?><?php endif ?></p></section>
<div class="invoice-review-actions" id="invoice-review-save">
<div class="invoice-review-check" data-review-check hidden><h4><?=e($invoiceEntryText('Offene Pflichtfelder'))?></h4><p data-review-summary role="status"></p><ul data-review-issues></ul><p data-review-accounting-note></p></div>
<button class="btn btn-solid theme-primary" data-invoice-save><?=e($invoiceEntryText('Rechnung speichern'))?></button>
</div><?=hidden('invoice_form_complete',$invoiceEntryKey)?></form></section><script defer src="invoice-review-progress.js?v=8"></script>
<?php if($supplierReadable): ?><script defer src="invoice-supplier.js?v=18"></script><?php endif ?><script defer src="invoice-reimbursement.js?v=6"></script><script defer src="invoice-save-label.js?v=2"></script>
