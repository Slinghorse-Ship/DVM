<?php declare(strict_types=1);
use Kulturhus\Verein\InvoiceSupplierContacts;
use Kulturhus\Verein\Web\InvoiceEntryChoices;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try{
    if(input($_GET,'view')!=='finance'||input($_GET,'tab')!=='inbox'){
        throw new DomainException('Firmenauswahl hier nicht verfügbar.');
    }
    require_once __DIR__.'/InvoiceSupplierContacts.php';
    $service=new InvoiceSupplierContacts($db,(string)$_SESSION['actor']);
    if(input($_GET,'exact')==='1'&&input($_GET,'page','1')==='1'&&input($_GET,'selected')===''){
        $result=$service->issuerMatches(input($_GET,'q'));
    }else{
        $page=$service->page([
            'contact_query'=>input($_GET,'q'),
            'contact_page'=>input($_GET,'page','1'),
            'contact_id'=>input($_GET,'selected'),
            'contact_exact'=>input($_GET,'exact')==='1',
        ]);
        $result=['suppliers'=>InvoiceEntryChoices::companyOptions($page)]
            +array_intersect_key($page,array_flip(['page','pages','total','query']));
    }
}catch(DomainException $e){
    http_response_code(403);
    $result=['error'=>$e->getMessage()];
}finally{
    // exit skips the outer page cleanup. Release the read before serialising the response.
    if($finishPageRead!==null)$finishPageRead();
}
echo json_encode($result,JSON_THROW_ON_ERROR);
exit;
