<?php declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';
use Kulturhus\Verein\Tests\MySqlFixture;
use Kulturhus\Verein\{Database,Documents,InvoiceRecognition};
$db=MySqlFixture::connect();Database::migrate($db);
$db->exec("INSERT INTO clubs VALUES('test','Synthetic');INSERT INTO actors(id,club_id,role,is_superuser) VALUES('test','test','member',1)");
$docs=new Documents($db,'test');$original='<Invoice xmlns="urn:synthetic">'.str_repeat(' ',1048576).'</Invoice>';
$id=$docs->upload('synthetic.xml',$original,['title'=>'Synthetic parser cache','kind'=>'receipt','scope'=>'finance','links'=>[]],bin2hex(random_bytes(16)));
$hash=hash('sha256',$original);$prior=['state'=>'ready','fields'=>[],'items'=>[['name'=>'Incomplete old result']]];
$db->prepare("INSERT INTO invoice_recognition(club_id,document_id,revision,sha256,parser_version,state,result_json,lease_token,lease_until,updated_at,actor_id) VALUES(?,?,1,?,?,'ready',?,'',0,?,'test')")
 ->execute(['test',$id,$hash,(string)((int)InvoiceRecognition::VERSION-1),json_encode($prior),gmdate('c')]);
$service=new InvoiceRecognition($db,'test');
if($service->result($id)!==null)throw new RuntimeException('Old incomplete parser cache is still offered');
$db->prepare('UPDATE invoice_recognition SET parser_version=?')->execute([InvoiceRecognition::VERSION]);
if(($service->result($id)['items'][0]['name']??'')!=='Incomplete old result')throw new RuntimeException('Current matching cache cannot be read');
$db->exec("UPDATE invoice_recognition SET sha256='changed'");
if($service->result($id)!==null)throw new RuntimeException('Changed original was accepted');
if($docs->file($id)['bytes']!==$original||(int)$db->query('SELECT count(*) FROM finance_entries')->fetchColumn()!==0)throw new RuntimeException('Cache inspection changed original or finances');
echo "PASS outdated parser result invalidated; current exact cache reusable; changed original rejected; no financial writes\n";

$db->prepare("UPDATE invoice_recognition SET sha256=?")->execute([$hash]);
$status=static fn()=>$db->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_select','Bytes_sent')")->fetchAll(PDO::FETCH_KEY_PAIR);
$before=$status();
$ready=$service->result($id);
if(($ready['state']??'')!=='ready'||$service->run($id,1)!==$ready)throw new RuntimeException('Cache miss');
$after=$status();
if($after['Bytes_sent']-$before['Bytes_sent']>131072||$after['Com_select']-$before['Com_select']>24)
    throw new RuntimeException('Repeated lookup transferred the original or repeated access queries');
echo "PASS bounded database traffic on both read and repeated recognition\n";

$denied=static function(callable $fn,?int $code=null){
    try{$fn();}catch(DomainException $e){if($code!==null&&$e->getCode()!==$code)throw $e;return;}
    throw new RuntimeException('Expected recognition refusal');
};
$denied(fn()=>$service->run($id,2));
$db->exec("INSERT INTO clubs VALUES('other','Synthetic second');
    INSERT INTO actors(id,club_id,role,is_superuser) VALUES('other','other','member',1),('viewer','test','member',0)");
$other=MySqlFixture::existing(MySqlFixture::dsn($db));
$other->bindManagerClub('other');
$foreign=new InvoiceRecognition($other,'other');
$denied(fn()=>$foreign->result($id));
$denied(fn()=>$foreign->run($id));
$denied(fn()=>(new InvoiceRecognition($db,'viewer'))->run($id));
$upload=static fn($docs)=>$docs->upload('other.xml','<Invoice xmlns="urn:synthetic"/>',
    ['title'=>'Synthetic uncached','kind'=>'receipt','scope'=>'finance','links'=>[]],bin2hex(random_bytes(16)));
$second=$upload($docs);
$third=$upload(new Documents($other,'other'));
$db->bindManagerClub('test');
$holder=MySqlFixture::existing(MySqlFixture::dsn($db));
$holder->bindManagerClub('test');
$holder->beginTransaction();
try{
    $holder->prepare('SELECT id FROM documents WHERE club_id=? AND id=? FOR UPDATE')->execute(['test',$id]);
    $reader=new InvoiceRecognition($holder,'test');
    if($reader->result($id)!==$ready||!$holder->inTransaction())throw new RuntimeException('Outer transaction lost');
    try{$reader->run($id);throw new RuntimeException('Worker ran in caller transaction');}
    catch(LogicException){}
    $db->exec("UPDATE invoice_recognition SET parser_version='old'");
    $denied(fn()=>$service->run($id),409);
    if($db->inTransaction())throw new RuntimeException('Lock conflict left transaction open');
    foreach([[$service,$second],[$foreign,$third]] as [$worker,$doc]){
        $r=$worker->run($doc,1);
        if($r['state']!=='failed'||!str_contains($r['error'],'XML')||$worker->result($doc)!==$r)
            throw new RuntimeException('Other work blocked by unrelated document');
    }
}finally{$holder->rollBack();}
echo "PASS one locked document, independent jobs in both clubs, read transaction preserved, stale and foreign access rejected\n";

$db->prepare("UPDATE invoice_recognition SET state='running',lease_token='prior',lease_until=? WHERE document_id=?")->execute([time()+90,$id]);
$denied(fn()=>$service->run($id),409);
$db->prepare('UPDATE invoice_recognition SET lease_until=1 WHERE document_id=?')->execute([$id]);
if($service->run($id)['state']!=='failed'||$db->query("SELECT COUNT(*) FROM invoice_recognition WHERE lease_token<>'' OR lease_until<>0")->fetchColumn())
    throw new RuntimeException('Expired job not recovered');
$db->prepare("UPDATE invoice_recognition SET state='ready',result_json=? WHERE document_id=?")->execute([json_encode($prior),$id]);
if($service->result($id)!==$ready)throw new RuntimeException('Failed to restore synthetic cache');

// Simulate storage damage with unchanged metadata only in the disposable test database.
MySqlFixture::dsn($db);
$definition=$db->query('SHOW CREATE TRIGGER document_files_no_update')->fetch()['SQL Original Statement'];
$db->exec('DROP TRIGGER document_files_no_update');
try{
    $change=$db->prepare('UPDATE document_files SET bytes=? WHERE club_id=? AND document_id=? AND revision=1');
    $change->execute(['corrupt synthetic proof','test',$id]);
    if($service->result($id)!==null)throw new RuntimeException('Metadata alone accepted as evidence');
    $denied(fn()=>$service->run($id));
    if($db->query("SELECT count(*) FROM invoice_recognition WHERE lease_token<>'' OR lease_until<>0")->fetchColumn())
        throw new RuntimeException('Failed verification kept its lease');
}finally{
    try{$change->execute([$original,'test',$id]);}
    finally{$db->exec($definition);}
}
if((int)$db->query('SELECT count(*) FROM finance_entries')->fetchColumn()!==0)throw new RuntimeException('Unexpected financial writes');
echo "PASS active lease protected, expired lease reclaimed and changed bytes rejected even with unchanged metadata\n";

$inventory=new \Kulturhus\Verein\Inventory($db,'test');
$key=static fn()=>bin2hex(random_bytes(16));
$item=$inventory->saveItem('',0,['name'=>'Synthetic receipt'],$key());
$upload=new \Kulturhus\Verein\InventoryInvoiceUpload($db,'test');
$doc=$upload->upload($item,[['name'=>'synthetic.xml','bytes'=>$original]],['document_date'=>'2025-03-14'],$key())[0];
$db->prepare("INSERT INTO invoice_recognition(club_id,document_id,revision,sha256,parser_version,state,result_json,lease_token,lease_until,updated_at,actor_id)
    VALUES('test',?,1,?,?,'ready',?,'',0,?,'test')")->execute([$doc,$hash,InvoiceRecognition::VERSION,json_encode($prior),gmdate('c')]);
$query=['view'=>'inventory','tab'=>'items','item'=>$item,'invoice_recognition'=>'1','doc'=>$doc,'revision'=>'1'];
$body=['inventory_item'=>$item,'inventory_version'=>(string)$inventory->item($item)['version'],
    'inventory_ocr_source'=>'document','doc'=>$doc,'revision'=>'1','inventory_ocr_complete'=>'1'];
$before=$status();
$read=\Kulturhus\Verein\Web\InventoryRecognitionForm::result($db,'test',$query+['inventory_ocr_read'=>'1']);
$replay=\Kulturhus\Verein\Web\InventoryRecognitionForm::run($db,'test',$body,$query);
$after=$status();
if($read!==$ready||$replay!==$ready||$after['Bytes_sent']-$before['Bytes_sent']>262144||$after['Com_select']-$before['Com_select']>60)
    throw new RuntimeException('Inventory receipt cache or read budget changed');
// Unavailable worker makes every fallback deterministic. Only an exact, current
// plain PDF result may bypass the embedded XML inspection.
$pdfBytes="%PDF-1.4\n% synthetic\n%%EOF";
$pdf=$docs->upload('plain.pdf',$pdfBytes,['title'=>'Synthetic plain PDF','kind'=>'receipt','scope'=>'finance'],$key());
$oldRuntime=getenv('VEREIN_OCR_RUNTIME');
putenv('VEREIN_OCR_RUNTIME='.__DIR__.'/missing-synthetic-runtime.json');
try{
    $preview=static function()use($db,$pdf,$service){
        $db->beginPageRead();
        try{return $service->pdfPreview($pdf);}finally{$db->rollBack();}
    };
    $plain=['method'=>'text','fields'=>['Rechnungssteller'=>'Test GmbH']];
    $db->prepare("INSERT INTO invoice_recognition(club_id,document_id,revision,sha256,parser_version,state,result_json,lease_token,lease_until,updated_at,actor_id)
        VALUES('test',?,1,?,?,'ready',?,'',0,?,'test')")->execute([$pdf,hash('sha256',$pdfBytes),InvoiceRecognition::VERSION,json_encode($plain),gmdate('c')]);
    $view=$preview();
    if($view['inspection']!==null||$view['recognition']['fields']!==$plain['fields'])throw new RuntimeException('Plain PDF cache lost its issuer');
    $update=$db->prepare('UPDATE invoice_recognition SET result_json=?,parser_version=?,sha256=?,state=? WHERE document_id=?');
    foreach([['xml',InvoiceRecognition::VERSION,true,'ready'],['ocr','old',true,'ready'],['mixed',InvoiceRecognition::VERSION,false,'ready'],['text',InvoiceRecognition::VERSION,true,'failed']] as [$method,$parser,$valid,$state]){
        $update->execute([json_encode(['method'=>$method]),$parser,$valid?hash('sha256',$pdfBytes):str_repeat('0',64),$state,$pdf]);
        $view=$preview();
        if(($view['inspection']['state']??null)!=='invalid')throw new RuntimeException('Skipped original PDF XML inspection');
    }
}finally{putenv($oldRuntime===false?'VEREIN_OCR_RUNTIME':'VEREIN_OCR_RUNTIME='.$oldRuntime);}
echo "PASS plain PDF cache preserves issuer, hybrid, old, mismatched and failed results still inspect the original\n";
$db->exec("UPDATE actors SET active=0 WHERE id='test'");
$denied(fn()=>\Kulturhus\Verein\Web\InventoryRecognitionForm::run($db,'test',$body,$query),403);
echo "PASS inventory read and replay bounded, inactive actor cannot reuse cached authorization\n";
