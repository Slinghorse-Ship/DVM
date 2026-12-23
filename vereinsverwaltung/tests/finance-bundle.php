<?php declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';
use Kulturhus\Verein\{Database,Finance,Documents,FinanceBundle};
$db=\Kulturhus\Verein\Tests\MySqlFixture::connect(':memory:');Database::migrate($db);
$db->exec("INSERT INTO clubs VALUES('a','A'),('b','B');INSERT INTO actors(id,club_id,role,is_superuser) VALUES('admin','a','members',1),('other','b','members',1),('member','a','member',0)");
$n=0;function check($ok,$label){global $n;if(!$ok)throw new RuntimeException($label);echo 'PASS '.$label."\n";++$n;}
$key=fn()=>bin2hex(random_bytes(16));$f=new Finance($db,'admin');$d=new Documents($db,'admin');
$bill=['kind'=>'expense','description'=>'=TEST()','amount'=>'42.50','document_date'=>'2026-09-01','due_date'=>'2026-09-10','category'=>'culture'];
$one=$f->createEntry($bill,$key());$two=$f->createEntry(array_replace($bill,['description'=>'No file','document_date'=>'2026-08-01']),$key());
$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
$doc=$d->upload('rechnung.png',$png,['title'=>'Original invoice','kind'=>'invoice','document_date'=>'2026-09-01','links'=>['entry:'.$one]],$key());
(new \Kulturhus\Verein\InvoicePaymentReports($db,'admin'))->save($one,1,0,'2026-09-01','Synthetic reported transfer',$key());
$bundle=new FinanceBundle($db,'admin');$out=$bundle->build([]);check($out['count']===2&&$out['missing']===1,'missing originals counted');
$unzip=function($bytes){$p=tempnam(sys_get_temp_dir(),'kh-test-');file_put_contents($p,$bytes);$z=new ZipArchive();try{check($z->open($p)===true,'valid ZIP');$files=[];for($i=0;$i<$z->numFiles;$i++)$files[$z->getNameIndex($i)]=$z->getFromIndex($i);$z->close();return $files;}finally{unlink($p);}};
$files=$unzip($out['bytes']);$manifest=json_decode($files['zuordnung.json'],true,512,JSON_THROW_ON_ERROR);$entry=array_column($manifest['entries'],null,'id')[$one];$meta=$entry['documents'][0];
check($entry['payment_report']['state']==='reported'&&$entry['payment_state']==='open'&&count($entry['payment_report']['history'])===1,'payment report exported separately without false paid state');
check($files[$meta['path']]===$png,'original bytes preserved');check($meta['sha256']===hash('sha256',$png),'hash matches original');check($meta['revision']===1,'document version traced');check(str_contains($files['finanzliste.csv'],"'=TEST()"),'CSV formula injection escaped');
check($bundle->build(['from'=>'2026-09-01'])['count']===1,'date filter applied');
check((new FinanceBundle($db,'other'))->build([])['count']===0,'other club excluded');
try{(new FinanceBundle($db,'member'))->build([]);throw new RuntimeException('member access allowed');}catch(DomainException){check(true,'finance rights required');}
check(!$db->inTransaction(),'denied export leaves transaction closed');check($bundle->build([])['count']===2,'repeat export leaves entries unchanged');
$approval=new \Kulturhus\Verein\InvoiceApprovals($db,'admin');
$approved=$mail=[];
for($i=0;$i<12;++$i){
    $id=$f->createEntry(['description'=>'Synthetic export '.$i]+$bill,$key());
    $file=$d->upload('receipt.png',$png,['title'=>'Original '.$i,'kind'=>'invoice','links'=>['entry:'.$id]],$key());
    $approved[$id]=$file;
    if(!$i)continue;
    // Two files share one message. Different mailboxes can also reuse the same UID.
    $source=$i===2?1:$i;
    $box='box-'.($source%2);
    $uid='100:'.intdiv($source+1,2);
    $bytes="From: synthetic@example.invalid\r\nSubject: Test $source\r\n\r\nInvoice";
    if($i!==2)$db->prepare('INSERT INTO invoice_mail_originals VALUES(?,?,?,?,?,?)')
        ->execute(['a',$box,$uid,hash('sha256',$bytes),$bytes,gmdate('c')]);
    $db->prepare('INSERT INTO invoice_mail_original_links VALUES(?,?,?,?)')->execute(['a',$file,$box,$uid]);
    $mail[$id]=$bytes;
}
foreach($approved as $id=>$file)$approval->approve($id,$approval->state($id)['hash'],'',$key(),true);
$selects=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
$before=$selects();
$many=$bundle->build([]);
$count=$selects()-$before;
check($count>0&&$count<80,'approved uploads share bounded export reads ('.$count.' SELECTs)');
$contents=$unzip($many['bytes']);
$rows=array_column(json_decode($contents['zuordnung.json'],true,512,JSON_THROW_ON_ERROR)['entries'],null,'id');
foreach($approved as $id=>$file){
    $row=$rows[$id];$review=$row['approval_documents'][0];
    if(isset($mail[$id])){
        $message=$review['mail_origin']['original_messages'][0];
        check($message['state']==='included'&&$contents[$message['path']]===$mail[$id]
            &&$review['mail_origin']===$row['documents'][0]['mail_origin'],'matched the exact mailbox, message and approved attachment');
    }
    check($row['approval_status']==='approved'&&$review['document_id']===$file
        &&$review['path']===$row['documents'][0]['path']&&$contents[$review['path']]===$png,
        'approval matches its exact file and current revision');
}
check(count(preg_grep('~^emails/~',array_keys($contents)))===10,'shared originals appear only once');
check($contents['finanzliste.csv']===$f->export([]),'manifest selection uses the same CSV as the separate export');
$id=array_key_first($approved);
$file=$approved[$id];
$image=imagecreatetruecolor(2,2);
ob_start();imagepng($image);$replacement=ob_get_clean();
$d->newVersion($file,1,'corrected.png',$replacement,'Synthetic correction');
$changed=$unzip($bundle->build([])['bytes']);
$rows=array_column(json_decode($changed['zuordnung.json'],true,512,JSON_THROW_ON_ERROR)['entries'],null,'id');
check($rows[$id]['approval_status']==='changed'&&$rows[$id]['approval_status']===$approval->state($id)['status']
    &&$changed[$rows[$id]['documents'][0]['path']]===$replacement
    &&$changed[$rows[$id]['approval_documents'][0]['path']]===$png,
    'new bytes invalidate only the affected decision and preserve the original');
check(count(array_filter($rows,fn($row)=>$row['approval_status']==='approved'))===11,'unrelated approvals remain valid');
$shared=array_keys($mail);
$d->newVersion($approved[$shared[0]],1,'second.png',$replacement,'Shared source revision');
$second=$unzip($bundle->build([])['bytes']);
$rows=array_column(json_decode($second['zuordnung.json'],true,512,JSON_THROW_ON_ERROR)['entries'],null,'id');
check($rows[$shared[1]]['approval_status']==='changed'&&$approval->state($shared[1])['status']==='changed'
    &&$rows[$shared[2]]['approval_status']==='approved','a revised sibling invalidates only reviews of its own original message');
$bad="From: synthetic@example.invalid\r\nSubject: Damaged\r\n\r\nChanged";
$db->prepare('INSERT INTO invoice_mail_originals VALUES(?,?,?,?,?,?)')
    ->execute(['a','bad','1:1',hash('sha256','prior'),$bad,gmdate('c')]);
$db->prepare('INSERT INTO invoice_mail_original_links VALUES(?,?,?,?)')->execute(['a',$file,'bad','1:1']);
$damaged=$bundle->build([]);
$exported=$unzip($damaged['bytes']);
check($damaged['mail_missing']===1&&!in_array($bad,$exported,true),'a damaged original is marked missing and excluded from the ZIP');
$db->beginTransaction();
try{
    try{$d->financeDownloads([$file],strlen($replacement)-1);throw new RuntimeException('budget ignored');}
    catch(DomainException $e){check(str_contains($e->getMessage(),'50 MB'),'remaining attachment byte budget enforced');}
    check($d->financeDownloads([$file,'unavailable'],strlen($replacement))[$file]['bytes']===$replacement,
        'missing document does not suppress permitted files in the same page');
}finally{$db->rollBack();}
$parts=['belege/prüfdatei.bin'=>random_bytes(4096),'leere-datei.txt'=>'','nachweis.json'=>'{}'];
$hashes=array_map(static fn($bytes)=>hash('sha256',$bytes),$parts);
$archive=\Kulturhus\Verein\FinanceArchive::consume($parts);
check($parts===[],'shared archive writer releases all input buffers');
check(array_map(static fn($bytes)=>hash('sha256',$bytes),$unzip($archive))===$hashes,
    'shared archive writer preserves filenames, order and all bytes including empty files');
echo "$n bundle checks passed\n";
