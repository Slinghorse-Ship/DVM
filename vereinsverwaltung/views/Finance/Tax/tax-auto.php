<?php declare(strict_types=1);
use Kulturhus\Verein\{TaxAutoPreparation,TaxAutoMapping2025,TaxFilings,TaxFilingScope,TaxPreparation,TaxUsability};
require_once __DIR__.'/../../../src/Finance/Tax/TaxUsability.php';
if($taxAutoPackageDisplay??false){require __DIR__.'/tax-auto-package.php';return;}
$taxText=static fn(string$source,array$values=[]):string=>\Kulturhus\Native\Language\TaxAutoDraftMessages::text($source,$annualTaxMessages??[],$values);
$auto=new TaxAutoPreparation($db,(string)$_SESSION['actor']);
$autoYearRaw=$_GET['tax_year']??(string)((int)date('Y')-1);$autoYear=is_string($autoYearRaw)&&preg_match('/\A[0-9]{4}\z/D',$autoYearRaw)?(int)$autoYearRaw:0;
$taxDraftHandled??=false;$taxDraftError??='';$taxDraftOutcome??=null;$taxDraftRead??=false;$draftMalformed=false;
$draftRoute=['view'=>'finance','tab'=>'tax','tax_auto'=>'1','tax_year'=>(string)$autoYear];
$draftRaw=$taxDraftHandled?\Kulturhus\Verein\Web\TaxAutoDraftForm::original($_POST):($taxDraftRead?['tax_draft_outcome'=>$_GET['tax_draft_outcome']]:[]);
if($taxDraftHandled)try{\Kulturhus\Verein\Web\TaxAutoDraftForm::source($_GET);\Kulturhus\Verein\Web\TaxAutoDraftForm::fields($_POST);}catch(DomainException){$draftMalformed=true;}
$draftFields=$taxDraftState['fields']??($taxDraftHandled?$draftRaw:[]);
$draftKey=$draftFields['tax_draft_key']??($taxDraftRead?$_GET['tax_draft_outcome']:null);$draftKey=is_string($draftKey)&&preg_match('/\A[a-f0-9]{32}\z/D',$draftKey)?$draftKey:null;
?>
<link rel="stylesheet" href="annual-tax-native.css?v=1">
<div class="page-heading annual-tax-heading"><h1><?=e($taxText('Steuererklärung vorbereiten'))?></h1></div>
<div class="content tax-preparation annual-tax-native" data-tax-draft-outcome>
<?php require __DIR__.'/tax-auto-draft-outcome.php';if($taxDraftRead||$draftMalformed){echo '</div>';return;}?>
</div>
<?php
try{
 if($autoYear<2000||$autoYear>(int)date('Y'))throw new DomainException('Ursprüngliches Erklärungsjahr vollständig prüfen.',422);
 if(!$taxDraftHandled){$opened=\Kulturhus\Verein\Web\TaxAutoDraftForm::open($db,(string)$_SESSION['actor'],$autoYear,$_SESSION);$draftFields=$opened['fields'];}
 $autoPreview=$auto->preview($autoYear);$autoCase=$autoPreview['case'];$autoMap=$autoPreview['mapping'];$autoInput=array_intersect_key($draftFields,array_flip(['from_year','to_year','activity_report','tax_documents','tax_year_notes','tax_guide','auto_answers']));$autoInput+=['tax_documents'=>[],'tax_year_notes'=>[],'tax_guide'=>[]];
 $autoProfile=(new TaxFilings($db,(string)$_SESSION['actor']))->profile($autoYear);$autoWrite=(new TaxFilings($db,(string)$_SESSION['actor']))->canWrite();try{$draftDifferent=!\Kulturhus\Verein\TaxAutoRequests::sameDraft($autoYear,$autoInput,$autoCase['input'])||\Kulturhus\Verein\TaxFilingScope::normalize($draftFields['answers'])!==$autoProfile['scope']['answers'];}catch(DomainException){$draftDifferent=true;}
}catch(Throwable$ex){http_response_code($ex instanceof DomainException&&in_array($ex->getCode(),[403,409,422,503],true)?$ex->getCode():503);echo '<div class="content tax-preparation annual-tax-native"><p role="alert">'.e($taxText($ex instanceof DomainException?$ex->getMessage():'Steuerstand derzeit nicht lesbar. Bekannte Eingaben bleiben erhalten.')).'</p><pre>'.e(json_encode($draftFields,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE)).'</pre></div>';return;}
$autoAnswers=is_array($autoInput['auto_answers'])?$autoInput['auto_answers']:[];
$taxNotesFrom=(int)$autoInput['from_year'];$taxNotesTo=$autoYear;
$taxNotesInput=is_array($autoInput['tax_year_notes'])?$autoInput['tax_year_notes']:[];$taxGuideInput=is_array($autoInput['tax_guide'])?$autoInput['tax_guide']:[];
$autoMoney=static fn(int $c)=>number_format($c/100,2,',','.').' €';
$autoStep=input($draftFields,'tax_step',input($_GET,'tax_step','tax-step-basics'));
if(isset($draftFields['annual_tax_rows'])||isset($draftFields['annual_tax_browse']))$autoStep='tax-step-records';
if(!in_array($autoStep,['tax-step-basics','tax-step-records','tax-step-review'],true))$autoStep='tax-step-basics';
?>
<link rel="stylesheet" href="tax-preparation.css?v=2"><link rel="stylesheet" href="tax-filings.css?v=1"><link rel="stylesheet" href="tax-guided.css?v=1">
<div class="page-heading annual-tax-heading"><a class="btn btn-outline theme-secondary button secondary" href="<?= e(url(['view'=>'finance','tab'=>'tax','tax_year'=>(string)$autoYear])) ?>"><?=e($taxText('Jahresabschluss & Steuern'))?></a></div>
<div class="content tax-filings tax-preparation annual-tax-native" data-tax-guided data-tax-draft>
<p>Mit dem Hauptformular KSt 1 und der Anlage Gem macht der Verein Angaben zur Gemeinnützigkeit. Ob eine Erklärung ansteht, richtet sich nach dem Prüfungszeitraum und den Vorgaben des Finanzamts. Die Jahresauswahl allein bedeutet keine Abgabepflicht oder Steuerzahlung.</p>
<p><?=e($taxText('Körperschaftsteuer und Gemeinnützigkeit'))?> · <?= $autoYear ?> · <?= e($autoPreview['bundle']['snapshot']['club_data']['name']??'') ?></p>
<p><a class="btn btn-outline theme-secondary" target="_blank" rel="noopener" href="<?= e(url(['view'=>'finance','tab'=>'tax','tax_year'=>$autoYear,'tax_preview'=>'return']).'#tax-preview') ?>">Steuererklärung ansehen · gespeicherter Stand</a></p>
<nav class="tax-flow-nav" aria-label="<?=e($taxText('Jahresabschluss vorbereiten'))?>"><a href="#tax-step-basics"><?=e($taxText('1. Vereinsangaben'))?></a><a href="#tax-step-records"><?=e($taxText('2. Buchführung & Nachweise'))?></a><a href="#tax-step-review"><?=e($taxText('3. Ergebnis prüfen'))?></a></nav>
<form method="post" action="<?=e(url($draftRoute))?>" id="tax-auto-draft-form" data-tax-auto-form><?= csrf().hidden('tax_year',(string)$autoYear).hidden('to_year',(string)$autoYear).hidden('tax_draft_token',$draftFields['tax_draft_token']).hidden('tax_draft_key',$draftFields['tax_draft_key']).hidden('tax_step',$autoStep) ?>
<fieldset <?= !$autoWrite?'disabled':'' ?>><legend><?=e($taxText('Angaben für {year}',['year'=>$autoYear]))?></legend>
<details class="card" id="tax-step-basics" data-tax-step <?= (!$autoWrite||$autoStep==='tax-step-basics')?'open':'' ?>><summary><?=e($taxText('1. Vereinsangaben'))?></summary>
<label><?=e($taxText('Erstes Jahr des vom Finanzamt angeforderten Zeitraums'))?><input class="form-control" type="number" name="from_year" min="<?= max(2000,$autoYear-2) ?>" max="<?= $autoYear ?>" value="<?= e($autoInput['from_year']) ?>" required></label>
<p><?=e($taxText('Für ein einzelnes Jahr das Erklärungsjahr stehen lassen.'))?></p><button class="btn btn-outline" name="action" value="tax-draft-period" formnovalidate><?=e($taxText('Zeitraum übernehmen'))?></button>
<?php $scopeAnswers=$draftFields['answers'];$scopeText=$taxText;$scopeProfile=$autoProfile;$scopeYear=$autoYear;$scopeCanWrite=$autoWrite;require __DIR__.'/tax-scope-fields.php'; ?>
<?php foreach(TaxUsability::autoGroups() as $autoGroup=>[$autoTitle,$autoKeys]):if($autoGroup==='review')continue; ?>
<?php
$autoKnown=[];$autoMissing=[];
foreach($autoKeys as $field){
 $value=input($autoAnswers,$field);
 if($value===''||($field==='tax_number'&&!preg_match('/^\d{13}$/D',$value))||($autoCase['version']==0&&in_array($field,['seat','management'],true)))$autoMissing[]=$field;
 else $autoKnown[]=$field;
}
foreach([false,true] as $hasValue):$autoKeys=$hasValue?$autoKnown:$autoMissing;if(!$autoKeys)continue; ?>
<details class="tax-question-group" <?= $hasValue?'':'open' ?>><summary><?= e($taxText($autoTitle)) ?> · <?= count($autoKeys) ?> <?= $hasValue?'vorhanden · ansehen oder ändern':'offen oder zu prüfen' ?></summary>
<?php foreach($autoKeys as $key):[$label,$type]=TaxAutoMapping2025::questions()[$key];$v=input($autoAnswers,$key); ?>
<div class="tax-question" id="tax-auto-<?= e($key) ?>"><label><?= e($taxText($label)) ?>
<?php if(in_array($type,['choice','purpose'],true)):$options=$type==='choice'?[''=>'Weiß ich nicht – prüfen lassen','yes'=>'Ja','no'=>'Nein']:[''=>'Weiß ich nicht – prüfen lassen','51'=>'Kunst und Kultur · Beiträge abziehbar','52'=>'Kunst und Kultur · Beiträge nicht abziehbar','other'=>'Andere / mehrere Zwecke']; ?><select class="form-control" name="auto_answers[<?= e($key) ?>]"><?php foreach($options as $value=>$name): ?><option value="<?= e((string)$value) ?>" <?= $v===(string)$value?'selected':'' ?>><?= e($taxText($name)) ?></option><?php endforeach ?></select>
<?php else: ?><input class="form-control" type="<?= e($type) ?>" name="auto_answers[<?= e($key) ?>]" value="<?= e($v) ?>" maxlength="180"><?php endif ?></label>
<?php if(in_array($key,['purpose','fully_exempt'],true)): ?><p class="tax-source"><?=e($taxText('Aus den Steuerunterlagen übernehmen. Bei Unsicherheit mit der Steuerberatung klären.'))?></p><?php endif ?>
<?php if($key==='tax_number'&&$v===''): ?><p class="tax-source">Für dieses Feld fehlt eine vollständige 13-stellige ELSTER-Steuernummer in den Einstellungen. Bitte mit den Steuerunterlagen abgleichen.</p><?php endif ?>
</div><?php endforeach ?></details><?php endforeach;endforeach ?>
<p><a class="btn btn-outline theme-secondary button secondary" href="#tax-step-records"><?=e($taxText('Weiter: Buchführung & Nachweise'))?></a></p></details>
<details class="card" id="tax-step-records" data-tax-step <?= (!$autoWrite||$autoStep==='tax-step-records')?'open':'' ?>><summary><?=e($taxText('2. Buchführung & Nachweise'))?></summary>
<?php $taxNotesAutoCase=true;$annualTaxRoute=$draftRoute;$taxNotesExpand=[];if(is_string($draftFields['annual_tax_rows']??null)&&preg_match('/\A(?:add|remove):(reserves|corrections):([0-9]{4})(?::[0-9]+)?\z/D',$draftFields['annual_tax_rows'],$expanded))$taxNotesExpand[(int)$expanded[2]][$expanded[1]]=true;require __DIR__.'/tax-year-notes.php';unset($taxNotesAutoCase,$annualTaxRoute,$taxNotesExpand); ?>
<details><summary><?=e($taxText('Vereinsarbeit im Prüfungszeitraum'))?></summary><?php require __DIR__.'/tax-declaration-guide.php'; ?></details>
<details><summary><?=e($taxText('Tätigkeitsbericht und PDF-Nachweise'))?></summary>
<p><a class="btn btn-outline theme-secondary button secondary" href="<?= e(url(['view'=>'documents','tab'=>'activity-reports','report_kind'=>'tax']+(!empty($autoPreview['bundle']['snapshot']['activity_review']['id'])?['report_id'=>$autoPreview['bundle']['snapshot']['activity_review']['id']]:[]))) ?>"><?=e($taxText('Tätigkeitsbericht prüfen lassen'))?></a></p>
<label><?=e($taxText('Ergänzungen zum Tätigkeitsbericht'))?><textarea class="form-control" name="activity_report" rows="4" maxlength="40000"><?= e($autoInput['activity_report']) ?></textarea></label>
<?php $draftPreparation=new TaxPreparation($db,(string)$_SESSION['actor']);?>
<?php $taxSelected=is_array($draftFields['tax_documents']??null)?$draftFields['tax_documents']:[];$taxSearch=is_string($draftFields['annual_tax_attachment_search']??null)?$draftFields['annual_tax_attachment_search']:'';$taxPage=is_string($draftFields['annual_tax_attachment_page']??null)?(int)$draftFields['annual_tax_attachment_page']:1;try{$taxCatalogue=$draftPreparation->attachmentsPage($taxSearch,$taxPage);$taxCatalogueUnavailable=false;}catch(Throwable){$taxCatalogue=['rows'=>[],'page'=>1,'pages'=>1,'count'=>0];$taxCatalogueUnavailable=true;}$taxFiles=$taxCatalogue['rows'];$knownTaxFiles=array_column($taxFiles,'id'); ?>
<fieldset data-annual-tax-attachments><legend><?=e($taxText('PDF-Nachweise beifügen · höchstens zehn'))?></legend>
<label><?=e($taxText('Nachweis suchen'))?><input class="form-control" type="search" name="annual_tax_attachment_search" data-annual-tax-attachment-search maxlength="200" value="<?=e($taxSearch)?>" placeholder="<?=e($taxText('Titel oder Datum eingeben'))?>"></label>
<?=hidden('annual_tax_attachment_page',(string)$taxCatalogue['page'])?><button class="btn btn-outline" name="annual_tax_browse" value="1" formnovalidate><?=e($taxText('Nachweise suchen'))?></button>
<?php if($taxCatalogueUnavailable):?><p role="alert"><?=e($taxText('Nachweise derzeit nicht lesbar. Die bisherige Auswahl bleibt erhalten.'))?></p><?php else:?><p><?=e($taxText('{count} Nachweise · Seite {page} von {pages}',$taxCatalogue))?></p><?php endif?>
<div class="tax-attachment-list" data-tax-attachment-list>
<?php foreach($taxFiles as$taxFile):?><label class="check" data-tax-attachment-row><input type="checkbox" name="tax_documents[]" value="<?=e($taxFile['id'])?>" <?=in_array($taxFile['id'],$taxSelected,true)?'checked':''?>><span><?=e($taxFile['title'].' · '.$taxFile['document_date'])?></span></label><?php endforeach?>
<?php foreach($taxSelected as$taxChosen):if(!is_string($taxChosen)||in_array($taxChosen,$knownTaxFiles,true))continue;$taxOffPage=null;try{$taxOffPage=$draftPreparation->attachmentChoice($taxChosen);}catch(Throwable){}?>
<label class="check" data-annual-tax-selected><input type="checkbox" name="tax_documents[]" value="<?=e($taxChosen)?>" checked><span><?php if($taxOffPage):?><?=e($taxOffPage['title'].' · '.$taxOffPage['document_date'])?> · <?=e($taxText('Bereits ausgewählter Nachweis auf einer anderen Seite'))?><?php else:?><?=e($taxText('Eine zuvor gewählte Anlage ist nicht mehr als aktives Finanz-PDF verfügbar. Auswahl entfernen und den passenden Nachweis erneut wählen.'))?> · <?=e($taxChosen)?><?php endif?></span></label><?php endforeach?>
</div><?php if(!$taxFiles):?><p><?=e($taxText('Kein passender Nachweis gefunden. Bereits gewählte Anlagen bleiben angehängt.'))?></p><?php endif?>
<div class="annual-tax-pages"><?php foreach([-1=>'Vorherige',1=>'Nächste']as$offset=>$label):$page=$taxCatalogue['page']+$offset;if($page>=1&&$page<=$taxCatalogue['pages']):?><button class="btn btn-outline" name="annual_tax_browse" value="<?=$page?>" formnovalidate><?=e($taxText($label))?></button><?php endif;endforeach?></div>
<p><?=e($taxText('Suche und Seitenwechsel erhalten Jahresangaben und ausgewählte Nachweise. Danach die vollständige Vorschau erneut prüfen.'))?></p></fieldset><p><?=e($taxText('Die ausgewählten PDFs und den freigegebenen Tätigkeitsbericht vor der Abgabe gemeinsam prüfen.'))?></p></details>
<?php if($autoPreview['extra']['claims']): ?><section><h3><?=e($taxText('Privat bezahlte Rechnungen prüfen'))?></h3><ul><?php foreach($autoPreview['extra']['claims'] as $claim): ?><li><a href="<?= e(url(['view'=>'finance','tab'=>'receipts','entry'=>$claim['entry_id']])) ?>"><?= e($claim['description'].' · '.$claim['document_date'].' · '.$autoMoney((int)$claim['amount_cents'])) ?></a></li><?php endforeach ?></ul></section><?php endif ?>
<p><a class="btn btn-outline theme-secondary button secondary" href="#tax-step-review"><?=e($taxText('Weiter: Ergebnis prüfen'))?></a></p></details>
<details class="card" id="tax-step-review" data-tax-step <?= $autoStep==='tax-step-review'?'open':'' ?>><summary><?=e($taxText('3. Ergebnis prüfen'))?></summary>
<h2><?=e($taxText('Aus der Buchführung übernommen'))?></h2>
<?php $autoIncomplete=false;foreach($autoPreview['bundle']['snapshot']['year_notes'] as $note)if(($note['record_completeness']??'unknown')!=='complete')$autoIncomplete=true; ?>
<?php if($autoIncomplete): ?><p class="tax-status"><?=e($taxText('Buchführung noch nicht als vollständig bestätigt. Die Beträge sind ein ungeprüfter Zwischenstand; 0 € beweist nicht, dass keine Vorgänge fehlen.'))?></p><?php endif ?>
<div class="table-scroll" tabindex="0" role="region" aria-label="<?=e($taxText('Jahreszahlen'))?>"><table class="table"><thead><tr><th><?=e($taxText('Jahr'))?></th><th><?=e($taxText('Einnahmen'))?></th><th><?=e($taxText('Ausgaben'))?></th><th><?=e($taxText('Zahlungsüberschuss'))?></th><th><?=e($taxText('Geldbestand 31.12.'))?></th><th><?=e($taxText('Einnahmen · volle Euro für ELSTER'))?></th></tr></thead><tbody>
<?php foreach($autoPreview['bundle']['snapshot']['reports'] as $y=>$report):$tot=$report['annual']['totals']; ?><tr><th><?= (int)$y ?></th><td><?= e($autoMoney($tot['income_cents'])) ?></td><td><?= e($autoMoney($tot['expense_cents'])) ?></td><td><?= e($autoMoney($tot['result_cents'])) ?></td><td><?= e($autoMoney($report['cash_cents'])) ?></td><td><?= e(isset($autoMap['rounding'][$y]['euros'])?(string)$autoMap['rounding'][$y]['euros']:$taxText('Offen')) ?></td></tr><?php endforeach ?></tbody></table></div>
<p><?=e($taxText('Der Zahlungsüberschuss ist nicht automatisch der steuerpflichtige Gewinn.'))?></p>
<details><summary><?=e($taxText('Jahresauswertung und Tätigkeitsbericht ansehen'))?></summary><?= TaxPreparation::summaryHtml($autoPreview['bundle']['snapshot'],$taxText) ?></details>
<?php foreach(['source_reviewed','rounding'] as $key): ?><div class="tax-question" id="tax-auto-<?= e($key) ?>"><label><?= e($taxText(TaxAutoMapping2025::questions()[$key][0])) ?><select class="form-control" name="auto_answers[<?= e($key) ?>]"><?php foreach([''=>'Noch nicht geprüft','yes'=>'Ja, geprüft','no'=>'Nein, es sind noch Punkte offen'] as $value=>$label): ?><option value="<?= e($value) ?>" <?= input($autoAnswers,$key)===$value?'selected':'' ?>><?= e($taxText($label)) ?></option><?php endforeach ?></select></label></div><?php endforeach ?>
<?php if($autoMap['issues']):$autoIssueGroups=TaxUsability::issueGroups($autoMap['issues']); ?><section><h3><?=e($taxText('Noch zu erledigen'))?></h3><p><?=e($taxText('{count} Aufgabenbereiche sind noch offen.',['count'=>count($autoIssueGroups)]))?></p><?php foreach($autoIssueGroups as $group): ?><details><summary><?= e($taxText($group['title'])) ?> · <?= count($group['items']) ?> <?=e($taxText(count($group['items'])===1?'Punkt':'Punkte'))?></summary><ul><?php foreach($group['items'] as $issue): ?><li><a href="#<?= e($issue['target']) ?>"><?= e($taxText($issue['text'])) ?></a></li><?php endforeach ?></ul></details><?php endforeach ?></section><?php endif ?>
</details>
<?php if($autoWrite): ?><div class="tax-draft-actions"><button class="btn btn-solid theme-primary" name="action" value="tax-draft-save" data-tax-draft-save formnovalidate><?=e($taxText('Zwischenstand speichern'))?></button><span><?=e($taxText('Speichert alle Schritte. Noch keine Abgabe.'))?></span></div><?php endif ?></fieldset><p><a class="btn btn-outline" data-tax-draft-read-first target="_blank" rel="noopener" href="<?=e(url($draftRoute+['tax_draft_outcome'=>$draftFields['tax_draft_key']]))?>"><?=e($taxText('Gespeicherten Steuerentwurf in neuem Tab lesen'))?></a></p>
<section class="card"><h2><?=e($taxText('Weiter zur Steuererklärung'))?></h2>
<p class="tax-status" data-tax-unsaved <?=!$draftDifferent?'hidden':''?>><?=e($taxText('Angaben geändert. Zuerst den Zwischenstand speichern und das neu berechnete Ergebnis prüfen.'))?></p>
<?php if($autoMap['issues']): ?><p><?=e($taxText('Offene Aufgaben unter'))?> <a href="#tax-step-review"><?=e($taxText('„Ergebnis prüfen“'))?></a> <?=e($taxText('klären und den Zwischenstand speichern.'))?></p>
<?php elseif((int)$autoCase['version']===0): ?><p><?=e($taxText('Angaben zuerst speichern.'))?></p>
<?php elseif($autoWrite): ?>
<?php if(TaxAutoPreparation::testMode()): ?><input type="hidden" form="tax-auto-draft-form" name="environment" value="test"><label class="check"><input class="check" type="checkbox" name="synthetic" form="tax-auto-draft-form" value="1" <?=input($draftFields,'synthetic')==='1'?'checked':''?>><?=e($taxText('Ausschließlich erfundene Testdaten'))?></label><?php else: ?><input type="hidden" form="tax-auto-draft-form" name="environment" value="production"><?php endif ?>
<button class="btn btn-solid theme-primary" form="tax-auto-draft-form" name="action" value="tax-draft-create" formnovalidate><?=e($taxText('Weiter: Steuererklärung prüfen'))?></button><p><?=e($taxText('Die verbindliche Abgabe erfolgt erst nach Prüfung und ausdrücklicher Freigabe.'))?></p><?php endif ?>
<?php if($autoCase['filing_id']): ?><p><a class="btn btn-outline theme-secondary button secondary" href="<?= e(url(['view'=>'finance','tab'=>'tax','tax_filings'=>'1','filing'=>$autoCase['filing_id']])) ?>"><?=e($taxText('Vorhandene Steuererklärung öffnen'))?></a></p><?php endif ?>
<?php $autoOther=array_filter($autoPreview['scope']['families'],static fn($f,$key)=>!in_array($key,['kst','message','receipts'],true)&&$f['state']==='needed',ARRAY_FILTER_USE_BOTH);if($autoOther): ?><h3><?=e($taxText('Weitere Erklärungen laut Ihren Angaben'))?></h3><ul><?php foreach($autoOther as $f): ?><li><?= e($taxText($f['label'])) ?></li><?php endforeach ?></ul><a href="<?= e(url(['view'=>'finance','tab'=>'tax','tax_filings'=>'1','tax_year'=>(string)$autoYear])) ?>"><?=e($taxText('Weitere Erklärungen bearbeiten'))?></a><?php endif ?>
<details><summary><?=e($taxText('Unterlagen ablegen und Buchhaltungsdetails'))?></summary>
<?php if($autoWrite&&(int)$autoCase['version']>0&&!$autoPreview['extra']['unavailable_documents']): ?><button form="tax-auto-draft-form" name="action" value="tax-draft-package" class="btn btn-outline theme-secondary secondary" formnovalidate data-tax-auto-package-start><?=e($taxText('Jahresunterlagen als Paket prüfen'))?></button><?php endif ?>
<ul><?php foreach($autoMap['origins'] as $key=>$origin): ?><li><?= e($taxText($origin['source'])) ?>: <?= e($autoMap['fields'][$key]) ?></li><?php endforeach ?></ul>
<?php if($autoPreview['extra']['assets']): ?><h3><?=e($taxText('Bestätigte Abschreibungswerte'))?></h3><ul><?php foreach($autoPreview['extra']['assets'] as $asset): ?><li><?= (int)$asset['year'] ?> · <?=e($taxText('Buchwert'))?> <?= e($autoMoney((int)$asset['closing_cents'])) ?> · <?=e($taxText('Abschreibung'))?> <?= e($autoMoney((int)$asset['depreciation_cents'])) ?></li><?php endforeach ?></ul><?php endif ?>
</details></section><?=hidden(\Kulturhus\Verein\Web\TaxAutoDraftForm::COMPLETE,'1')?></form><?php require __DIR__.'/tax-auto-draft-history.php';?></div><script defer src="tax-guided.js?v=1"></script>
