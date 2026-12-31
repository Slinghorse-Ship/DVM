<?php declare(strict_types=1);
$receiptReturnRoute=$invoiceReceiptReturn['back']??\Kulturhus\Verein\Web\InvoiceReceiptReturn::without($base);$receiptReturnLabel=match($invoiceReceiptReturn['state']??'none'){'valid'=>'Zur Ausgangsrechnung','invalid'=>'Belegliste öffnen',default=>'Zurück zur Liste'}; ?>
<?php
$receiptReturnAnchor='';$receiptReturnSuffix='';
if(($nativeManagerEnabled??false)&&($invoiceReceiptReturn['state']??'none')==='none'
    &&($_SERVER['REQUEST_METHOD']??'')==='GET'&&isset($_GET['return_journal'])&&input($_GET,'entry')===$r['id']){
    $journalRoute=\Kulturhus\Native\Treasury\Journal::receiptReturn($_GET);
    if($journalRoute!==null){
        $receiptReturnRoute=$journalRoute;
        $receiptReturnAnchor='#bank-journal';
        $receiptReturnSuffix=' · '.$financeFrameText('Bank & Kasse').' '.$journalRoute['year'];
    }
}
if(($invoiceReceiptReturn['state']??'none')==='none'&&!isset($_GET['return_journal'])
    &&($_SERVER['REQUEST_METHOD']??'')==='GET'&&isset($_GET['return_cashbook'])&&input($_GET,'entry')===$r['id']){
    $cashRoute=cashbookReceiptReturn($_GET);
    if($cashRoute!==null){
        $receiptReturnRoute=$cashRoute;
        $receiptReturnAnchor='#cashbook-'.input($_GET,'return_cashbook');
        $receiptReturnSuffix=' · '.$financeFrameText('Bank & Kasse');
    }
}
$receiptPaymentLabel=match(true){
 !empty($r['past_settled'])=>'Vor Beginn der Kontoführung bezahlt',
 $r['kind']==='expense'&&$r['payment_state']==='open'=>'Zahlungszuordnung offen',
 $r['kind']==='expense'&&$r['payment_state']==='partial'=>'Zahlung teilweise zugeordnet',
 default=>paymentLabel($r['payment_state']),
};
?>
<div class="page-heading finance-receipt-heading" id="receipt-overview"><a class="icon-button" data-invoice-receipt-back href="<?= e(url($receiptReturnRoute).$receiptReturnAnchor) ?>" aria-label="<?=e($financeFrameText($receiptReturnLabel).$receiptReturnSuffix)?>"><?= icon('arrow') ?></a><h1><?=e($financeFrameText('Beleg'))?> <?= e(($r['display_number']??sprintf('KH-%05d',$r['number']))) ?></h1><span class="status <?= $r['status']==='paid'?'aktiv':'' ?>"><?= e(!empty($receiptAdvance)?$reimbursementText($reimbursementStatus):$financeFrameText($receiptPaymentLabel)) ?></span></div><div class="content" data-finance-receipt><?php if(!empty($receiptAdvance)): ?>
<p class="notice" data-receipt-advance><strong><?=e($financeFrameText('Privat bezahlt von'))?> <?=e($receiptAdvance['contact_name'])?></strong><br>
<?=e($financeFrameText('Privat bezahlt. Bitte nicht erneut an den Lieferanten zahlen.'))?>
<a class="btn btn-outline" href="#reimbursement"><?=e($financeFrameText('Auslage öffnen'))?></a></p>
<?php endif ?><?php if(($invoiceReceiptReturn['state']??'none')==='invalid'): ?><section class="card" data-invoice-return-invalid><p class="notice" role="alert"><?=e($financeFrameText('Der Rückweg zur Ausgangsrechnung ist unvollständig oder gehört nicht zu diesem Beleg. Bitte den Rechnungsbezug erneut prüfen.'))?></p><?php if($invoiceReceiptReturn['reset']!==null): ?><p><a class="btn btn-outline theme-secondary" data-invoice-return-reset href="<?=e(url($invoiceReceiptReturn['reset']))?>"><?=e($financeFrameText('Ausgangsrechnung ohne bisherige Listenauswahl öffnen'))?></a></p><?php endif ?></section><?php endif ?><section class="card" data-finance-receipt-summary><div class="section-heading"><h2><?= e($receiptIsCredit?\Kulturhus\Native\Language\TransferMessages::text('Ausgestellte Gutschrift',$transferMessages??[]):($r['kind']==='expense'?$financeFrameText('Rechnung'):$r['description'])) ?></h2><strong class="amount-large"><?= e(euro((int)$r['amount_cents'])) ?></strong></div><dl class="data-list"><dt><?=e($financeFrameText('Empfänger'))?></dt><dd><?= e($r['counterparty']!==''?$r['counterparty']:'–') ?></dd><dt><?=e($financeFrameText('Rechnungsdatum'))?></dt><dd><?= e(dateDe($r['document_date'])) ?></dd><dt><?=e($financeFrameText('Fälligkeit'))?></dt><dd><?= e($dueDateMissing?$financeFrameText('Nicht angegeben'):dateDe($r['due_date'])) ?></dd></dl><?php if($r['kind']==='expense'){$supplierEntryId=$r['id'];if(!$receiptIsCredit){require __DIR__.'/../Invoices/invoice-supplier-contact.php';}require __DIR__.'/../Invoices/invoice-event-assignment.php';} ?></section>
