<?php declare(strict_types=1);
$invoiceInboxSourceState??=\Kulturhus\Verein\Web\InvoiceInboxSource::prepare($db,(string)$_SESSION['actor'],$_GET,$_POST,$_SERVER['REQUEST_METHOD']??'GET');
if(isset($invoiceDraftReadState)&&$invoiceDraftReadState['state']!=='ready'){http_response_code($invoiceDraftReadState['status']);require __DIR__.'/invoice-draft-recovery.php';return;}
if(!in_array($invoiceInboxSourceState['state'],['list','selected'],true)){http_response_code($invoiceInboxSourceState['status']);require __DIR__.'/invoice-inbox-unavailable.php';return;}
require __DIR__.'/../../../src/Web/invoice-overview-labels.php';
$inboxFilter=$invoiceInboxSourceState['filter'];$inboxLabels=['open'=>$invoiceOverviewText('Noch zu prüfen'),'assigned'=>$invoiceOverviewText('Zugeordnet'),'archived'=>$invoiceOverviewText('Archiviert')];
$inboxId=$invoiceInboxSourceState['id'];$inboxSelected=$invoiceInboxSourceState['selected'];$inboxCatalogue=$invoiceInboxSourceState['catalogue'];$inboxCanCreate=$inboxSelected&&$inboxSelected['inbox_status']==='open'&&$finance->canWrite()&&$documents->canEdit($inboxId);
?>
<link rel="stylesheet" href="finance-intake.css?v=2"><script defer src="finance-intake.js?v=1"></script>

<div data-invoice-overview class="content finance-intake" data-invoice-inbox-state="<?=e($invoiceInboxSourceState['state'])?>" data-invoice-inbox-selected="<?=e($inboxId)?>"><section class="card"><h2><?=e($invoiceOverviewText($inboxSelected?'Rechnung prüfen':'Eingegangene Rechnungen'))?></h2><?php if(!$inboxSelected): ?><p class="intake-intro"><?=e($invoiceOverviewText('Rechnung öffnen, prüfen und zuordnen.'))?></p><?php endif ?>
<?php if($finance->canWrite()&&(!$inboxSelected||input($_POST,'action')==='document-upload-many')): ?>
<details class="intake-secondary" id="invoice-inbox-upload" <?= input($_POST,'action')==='document-upload-many'?'open':'' ?>>
<summary><?=e($invoiceOverviewText('Rechnung hochladen'))?></summary>
<?php require __DIR__.'/invoice-inbox-upload.php'; ?>
</details>
<div class="doc-actions inbox-options"><form method="post"><?= csrf().hidden('action','invoice-inbox-fetch') ?><button class="btn btn-outline theme-secondary"><?=e($invoiceOverviewText('Neue E-Mails abrufen'))?></button></form>
<?php else: ?><div class="doc-actions inbox-options"><?php endif ?>
<a class="btn btn-outline theme-secondary" href="?view=documents&amp;state=trash"><?=e($invoiceOverviewText('Papierkorb'))?></a></div>
<?php if(!$inboxSelected): ?><nav class="module-tabs" data-invoice-overview-tabs aria-label="<?=e($invoiceOverviewText('Rechnungseingang filtern'))?>"><?php foreach($inboxLabels as $state=>$label): ?><a href="<?= e(url(['view'=>'finance','tab'=>'inbox','status'=>$state,'inbox_q'=>$inboxCatalogue['query'],'inbox_year'=>$inboxCatalogue['year']])) ?>" <?= $inboxFilter===$state?'aria-current="page"':'' ?>><?= e($label) ?> · <?= $inboxCatalogue['counts'][$state] ?></a><?php endforeach ?></nav><p class="intake-count" data-invoice-overview-counter-help><?=e($invoiceOverviewText('Die Zähler zeigen alle zugänglichen Rechnungen. Suche und Jahr gelten für die Liste.'))?></p><?php endif ?>
<?php if(!$inboxSelected):require __DIR__.'/invoice-inbox-list.php';else: ?>
<?php if(\Kulturhus\Verein\Web\InvoiceAssignment::requested($_GET,$_POST)){require __DIR__.'/invoice-assignment.php';echo '</section></div>';return;}?>
<p><a class="btn btn-outline theme-secondary button secondary" href="<?= e(url(['view'=>'finance','tab'=>'inbox','status'=>$inboxFilter,'inbox_q'=>input($_GET,'inbox_q'),'inbox_year'=>input($_GET,'inbox_year'),'inbox_page'=>input($_GET,'inbox_page','1')])) ?>" data-invoice-inbox-back>← <?=e($invoiceOverviewText('Zurück zur Rechnungsliste'))?></a></p>
<?php $priorReceipt=$inboxCanCreate?(new \Kulturhus\Verein\InvoiceInbox($db,(string)$_SESSION['actor']))->existingReceipt($inboxId):null;
if($priorReceipt): $inboxCanCreate=false; ?>
<div class="notice" role="alert"><strong>Dieses PDF ist bereits als <?= e($priorReceipt['display_number']) ?> erfasst.</strong>
<p><?= $priorReceipt['paid_on']?'Bezahlt am '.e(dateDe($priorReceipt['paid_on'])).'. ':'' ?>Keine weitere Ausgabe erfassen. Du kannst die hochgeladene Kopie in den Papierkorb legen.</p>
<a class="btn btn-outline theme-secondary" href="<?= e(url(['view'=>'finance','tab'=>'receipts','entry'=>$priorReceipt['id']])) ?>">Vorhandenen Beleg öffnen</a></div>
<?php elseif(preg_match('/^Bar erstattet laut Verein · [^\r\n]+/mu',(string)($inboxSelected['notes']??''),$cashNote)): ?>
<p class="notice" role="status"><?=e($cashNote[0])?></p>
<?php else: require __DIR__.'/invoice-next-step.php'; endif ?>
<h3><?=e($invoiceOverviewText('Rechnung prüfen'))?> · <?= e($inboxSelected['title']) ?></h3><p><strong><?= e($inboxLabels[$inboxSelected['inbox_status']]) ?></strong> · <?=e($invoiceOverviewText('Dokumentdatum'))?> <?= e(dateDe($inboxSelected['document_date'])) ?></p><p><a class="btn btn-outline theme-secondary button secondary" href="<?= e(url(['document_file'=>$inboxId,'revision'=>$inboxSelected['revision']])) ?>"><?=e($invoiceOverviewText('Originalrechnung öffnen / herunterladen'))?></a> <a href="<?= e(url(['view'=>'documents','doc'=>$inboxId])) ?>"><?=e($invoiceOverviewText('Dateiversionen und Ablage bearbeiten'))?></a></p>
<?php require __DIR__.'/invoice-inbox-archive.php';$deleteReceipt=$inboxSelected;$deleteReturn='invoice-inbox';require __DIR__.'/../../Documents/document-delete.php'; ?>
<?php require __DIR__.'/invoice-inbox-acquisitions.php'; ?>
<link rel="stylesheet" href="invoice-inbox-workspace.css?v=7"><nav class="invoice-mobile-switch" aria-label="<?=e($invoiceOverviewText('Rechnung prüfen'))?>"><?php if($inboxCanCreate): ?><a href="#rechnung-erfassen"><?=e($invoiceOverviewText('Zweck & Angaben'))?></a><?php elseif($inboxSelected['entry_links']): ?><a href="#invoice-belegdaten"><?=e($invoiceOverviewText('Belegdaten ansehen'))?></a><?php endif ?><a href="#invoice-original"><?=e($invoiceOverviewText('Original ansehen'))?></a></nav><div class="invoice-workspace"><aside id="invoice-original" class="invoice-workspace-original" aria-label="<?=e($invoiceOverviewText('Originalrechnung'))?>"><?php require __DIR__.'/invoice-inbox-preview.php'; ?></aside><div class="invoice-workspace-fields" id="invoice-belegdaten">
<?php $mailDocumentId=$inboxId;require __DIR__.'/invoice-mail-messages.php'; ?>
<?php foreach($inboxSelected['mail_origins'] as $origin): ?><dl class="data-list"><dt><?=e($invoiceOverviewText('Absender laut E-Mail'))?></dt><dd class="doc-path"><?= e($origin['sender']) ?></dd><dt><?=e($invoiceOverviewText('Betreff'))?></dt><dd><?= e($origin['subject']) ?></dd><dt><?=e($invoiceOverviewText('Eingegangen'))?></dt><dd><?= e(dateDe(substr($origin['received_at'],0,10))) ?></dd></dl><?php endforeach ?>
<?php foreach($inboxSelected['entry_links'] as $link): $supplierEntryId=$link['source_id'];require __DIR__.'/invoice-supplier-contact.php';require __DIR__.'/invoice-event-assignment.php';require __DIR__.'/invoice-inbox-payments.php'; ?><p><a class="btn btn-solid theme-primary button" href="<?= e(url(['view'=>'finance','tab'=>'receipts','entry'=>$link['source_id']])) ?>"><?=e($invoiceOverviewText('Zugeordneten Beleg öffnen:'))?> <?= e($link['label']) ?></a></p><?php if(!$positionDetails&&(new \Kulturhus\Verein\Inventory($db,(string)$_SESSION['actor']))->canWrite()): ?><p><?=e($invoiceOverviewText('Eine Neuanschaffung?'))?> <a href="<?= e(url(['view'=>'inventory','tab'=>'items','new_item'=>1,'source'=>'expense:'.$link['source_id']])) ?>"><?=e($invoiceOverviewText('Gegenstand mit dieser Rechnung im Inventar anlegen'))?></a></p><?php endif ?><?php endforeach ?>
<?php if($inboxCanCreate): ?><?php require __DIR__.'/invoice-inbox-create.php'; ?><?php require __DIR__.'/invoice-assignment-launcher.php'; ?><?php endif ?>



</div></div><?php endif ?></section></div>
