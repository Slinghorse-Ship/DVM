<?php declare(strict_types=1);
$invoiceDocuments=$documents->listing(['source_type'=>'entry','source_id'=>$r['id']]);
$mailLinks=count($invoiceDocuments)>1 && ($receiptRead??false)
    ?(new \Kulturhus\Verein\InvoiceMailView($db,(string)$_SESSION['actor']))->withMail(array_column($invoiceDocuments,'id'))
    :null;
$receiptXml=($receiptRead??false)
    ?(new \Kulturhus\Verein\EInvoiceValidator($db,(string)$_SESSION['actor']))->receiptPreviews($r['id'])
    :null;
foreach($invoiceDocuments as $xmlDocument){
    $mailDocumentId=$xmlDocument['id'];
    if($mailLinks===null || isset($mailLinks[$mailDocumentId]))require __DIR__.'/../Invoices/invoice-mail-messages.php';
    if($xmlDocument['mime']!=='application/xml')continue;
    $xmlDocumentId=$xmlDocument['id'];
    $xmlPreview=$receiptXml?->key()===$xmlDocumentId?$receiptXml->current():null;
    require __DIR__.'/../Invoices/einvoice-inspection.php';
    if($xmlPreview!==null){
        unset($xmlPreview,$inspection,$validation);
        $receiptXml->next();
    }
}
