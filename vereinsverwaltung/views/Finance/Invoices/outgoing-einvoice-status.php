<?php declare(strict_types=1);
if($r['kind']!=='income')return;
require_once __DIR__.'/../../../src/Finance/Invoices/OutgoingEInvoice.php';
$outgoingElectronicMessages=isset($nativeAccess)?(new \Kulturhus\Native\Language\Catalog($db,$nativeAccess))->messages():[];$outgoingElectronicText=static fn(string$s,array$v=[]):string=>\Kulturhus\Native\Language\OutgoingElectronicMessages::text($s,$outgoingElectronicMessages,$v);
$outgoingReady=false;$outgoingReason='';
$outgoingIssued=null;
if($finance->canWrite())try{
    $outgoingIssued=(new \Kulturhus\Verein\OutgoingEInvoice($db,(string)$_SESSION['actor']))->source($r['id'])['issued']!==null;
    $outgoingReady=true;}catch(DomainException $ex){$outgoingReason=$ex->getMessage();}
?>
<section class="card" data-outgoing-electronic-status="xml"><link rel="stylesheet" href="outgoing-electronic.css?v=1"><h2><?=e($outgoingElectronicText('Elektronische Ausgangsrechnung'))?></h2>
<?php if($outgoingReady): ?><p><?=e($outgoingElectronicText('Benötigt der Empfänger eine XRechnung? Prüfen Sie die vorhandenen Rechnungsangaben und erstellen Sie die passende XML-Datei.'))?></p><a class="btn btn-outline theme-secondary button secondary" href="<?= e(url(['view'=>'finance','tab'=>'receipts','entry'=>$r['id'],'outgoing_einvoice'=>1])) ?>"><?=e($outgoingElectronicText('XRechnung vorbereiten'))?></a><?php elseif($outgoingReason): ?><details><summary><?=e($outgoingElectronicText('Wann ist die Erstellung einer XRechnung möglich?'))?></summary><p><?= e($outgoingElectronicText($outgoingReason)) ?></p></details><?php endif ?>
<?php $outgoingRows=$documents->receiptWithoutLinks($r['id'])?[]:\Kulturhus\Verein\DocumentCatalog::query($db,"SELECT DISTINCT d.id,d.title,d.created_at FROM documents d JOIN document_links l ON l.club_id=d.club_id AND l.document_id=d.id JOIN einvoice_validations v ON v.club_id=d.club_id AND v.document_id=d.id WHERE l.club_id=? AND l.source_type='entry' AND l.source_id=? AND d.kind='export' AND d.state='active' AND v.state='valid' ORDER BY d.created_at DESC",[$r['club_id'],$r['id']])->fetchAll();foreach($outgoingRows as $outgoingRow):try{$outgoingDoc=$documents->document($outgoingRow['id']);$outgoingCheck=(new \Kulturhus\Verein\EInvoiceValidator($db,(string)$_SESSION['actor']))->latest($outgoingDoc['id']);if(!$outgoingCheck||!$outgoingCheck['current']||$outgoingCheck['state']!=='valid')continue;}catch(DomainException){continue;} ?>
<p><strong><?= e($outgoingRow['title']) ?></strong> · <?=e($outgoingElectronicText('Formatprüfung bestanden'))?><br><a class="btn btn-outline theme-secondary button secondary" href="<?= e(url(['document_file'=>$outgoingDoc['id'],'revision'=>$outgoingDoc['revision']])) ?>"><?=e($outgoingElectronicText('XML herunterladen'))?></a> <a href="<?= e(url(['view'=>'documents','doc'=>$outgoingDoc['id']])) ?>"><?=e($outgoingElectronicText('Datei und Prüfbericht ansehen'))?></a></p>
<?php endforeach ?></section>
<?php require __DIR__.'/outgoing-hybrid-status.php'; ?>
