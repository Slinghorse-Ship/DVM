<?php declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';
use Kulturhus\Verein\{Database,Inventory,Finance,Documents,InvoicePositionReview,InvoiceInventoryDraft,Settings};
$db=\Kulturhus\Verein\Tests\MySqlFixture::connect(':memory:');Database::migrate($db);$db->exec("INSERT INTO clubs VALUES('a','Synthetic A'),('b','Synthetic B');INSERT INTO actors(id,club_id,role,is_superuser) VALUES('admin','a','member',1),('foreign','b','member',1),('reader','a','member',0)");
$n=0;function check($ok,$label){global $n;if(!$ok)throw new RuntimeException($label);++$n;echo "PASS $label\n";}function denied($f,$label){try{$f();}catch(DomainException){check(true,$label);return;}throw new RuntimeException($label);}
$key=fn()=>bin2hex(random_bytes(16));$i=new Inventory($db,'admin');$f=new Finance($db,'admin');$docs=new Documents($db,'admin');$place=$i->saveLocation('',0,['name'=>'Synthetic store'],$key());
$rows=[['description'=>'Synthetic platform','amount'=>'897.00','tax_rate'=>'19','quantity'=>'3','unit'=>'Stück','unit_price'=>'299.00','price_basis'=>'gross'],['description'=>'Synthetic feet','amount'=>'107.70','tax_rate'=>'19','quantity'=>'3','unit'=>'Satz','unit_price'=>'35.90','price_basis'=>'gross']];
$review=InvoicePositionReview::form(['use_invoice_positions'=>'1','positions_reviewed'=>'1','amount'=>'1004.70','invoice_positions'=>$rows]);
$entry=$f->createEntry(['kind'=>'expense','category'=>'inventory','description'=>'Synthetic invoice','counterparty'=>'Fictional Supplier','amount'=>'1004.70','document_date'=>'2026-09-01','due_date'=>'2026-09-30','positions'=>$review['positions']],$key(),function($id)use($db,$review){InvoicePositionReview::save($db,'admin',$id,$review);});
$doc=$docs->upload('invoice.xml','<Invoice xmlns="urn:synthetic:test"/>',['title'=>'Synthetic original','kind'=>'receipt','scope'=>'finance','links'=>['entry:'.$entry]],$key());
$details=InvoicePositionReview::details($db,'admin',$entry);
$available=static fn(array $lines,array $linked=[])=>InvoiceInventoryDraft::availablePositions($db,'admin',$entry,$lines,$linked);
check($available($details)===[1=>true,2=>true] && $available($details,[1=>true])===[2=>true],'display eligibility respects existing links');
$changed=$details;
$changed[0]['details']['gross_cents']++;
$changed[1]['details']['reviewed']=false;
check($available($changed)===[],'unreviewed and changed amounts cannot open new drafts');
check(InvoiceInventoryDraft::availablePositions($db,'reader',$entry,$details,[])===[],'display requires finance and inventory writes');
denied(fn()=>InvoiceInventoryDraft::availablePositions($db,'foreign',$entry,$details,[]),'foreign receipt cannot be used for display');
$db->beginTransaction();
try{
 $db->prepare("INSERT INTO document_files SELECT club_id,document_id,2,name,mime,'Synthetic mismatch',sha256,created_at,created_by,snapshot
    FROM document_files WHERE club_id='a' AND document_id=? AND revision=1")->execute([$doc]);
 check($available($details)===[] && $db->inTransaction(),'an invalid original hides all create links without committing the caller');
}finally{$db->rollBack();}
$draft=InvoiceInventoryDraft::position($db,'admin',$entry,1);check($draft['defaults']['name']==='Synthetic platform'&&$draft['defaults']['initial_quantity']==='3'&&$draft['defaults']['unit_value']==='299.00','reviewed quantity and gross price prefilled');check($draft['documents'][0]['id']===$doc&&count($i->items())===0,'draft preserves original and creates nothing');
$data=$draft['defaults'];unset($data['source']);$data+=['source_kind'=>'expense','source_id'=>$entry,'home_location'=>$place];
$id=$i->saveItem('',0,$data,$key());check($i->item($id)['stock'][0]['shelf']===3&&$i->item($id)['unit_value_cents']===29900,'confirmed item uses three units, not invoice total per unit');check($i->item($id)['source_entry']===$entry,'same source invoice retained');check(count(InvoicePositionReview::forEntry($db,'admin',$entry))===1,'position linked atomically');
check($i->saveItem('',0,$data,$key())===$id&&count($i->items())===1,'new click/new request key cannot duplicate same position');denied(fn()=>$i->saveItem('',0,array_replace($data,['name'=>'Changed replay']),$key()),'changed replay rejected');check(InvoiceInventoryDraft::position($db,'admin',$entry,1)['existing']===$id,'reopening offers existing item');
check($available($details)===[2=>true],'the original request key prevents another creation even without a displayed link');
$next=InvoiceInventoryDraft::position($db,'admin',$entry,2)['defaults'];unset($next['source']);$next+=['source_kind'=>'expense','source_id'=>$entry,'home_location'=>$place];$second=$i->saveItem('',0,$next,$key());check($second!==$id&&$i->item($second)['unit']==='Satz'&&count($i->items())===2,'another position creates independent quantity item');
check(count($f->entries())===1&&$f->entry($entry)['amount_cents']===100470&&$docs->file($doc)['bytes']==='<Invoice xmlns="urn:synthetic:test"/>','invoice amount and original unchanged');
denied(fn()=>InvoiceInventoryDraft::position($db,'foreign',$entry,1),'foreign club blocked');denied(fn()=>InvoiceInventoryDraft::position($db,'reader',$entry,1),'missing rights blocked');denied(fn()=>$i->saveItem('',0,array_replace($data,['invoice_entry_version'=>'999']),$key()),'stale invoice blocked');
$db->exec("CREATE TRIGGER fail_position_link BEFORE INSERT ON invoice_position_items FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic link failure'; END");
// A separate invoice uses the same two positions, to test failure after stock creation.
$other=$f->createEntry(['kind'=>'expense','category'=>'inventory','description'=>'Other synthetic invoice','counterparty'=>'Fictional Supplier','amount'=>'1004.70','document_date'=>'2026-09-01','due_date'=>'2026-09-30','positions'=>$review['positions']],$key(),function($id)use($db,$review){InvoicePositionReview::save($db,'admin',$id,$review);});
$docs->upload('other.xml','<Invoice xmlns="urn:synthetic:other"/>',['title'=>'Other original','kind'=>'receipt','scope'=>'finance','links'=>['entry:'.$other]],$key());$bad=InvoiceInventoryDraft::position($db,'admin',$other,1)['defaults'];unset($bad['source']);$bad+=['source_kind'=>'expense','source_id'=>$other,'home_location'=>$place];$before=count($i->items());try{$i->saveItem('',0,$bad,$key());throw new RuntimeException('expected rollback');}catch(PDOException){check(count($i->items())===$before,'position link failure rolls back item, stock and event');}
$review=InvoicePositionReview::form(['use_invoice_positions'=>'1','positions_reviewed'=>'1','amount'=>'50.00',
 'invoice_positions'=>array_fill(0,50,['description'=>'Synthetic batch','amount'=>'1.00','tax_rate'=>'0'])]);
$batch=$f->createEntry(['kind'=>'expense','category'=>'inventory','description'=>'Large synthetic invoice',
 'counterparty'=>'Fictional Supplier','amount'=>'50.00','document_date'=>'2026-09-01','due_date'=>'2026-09-30',
 'positions'=>$review['positions']],$key(),function($id)use($db,$review){InvoicePositionReview::save($db,'admin',$id,$review);});
$lines=InvoicePositionReview::details($db,'admin',$batch);
check(InvoiceInventoryDraft::availablePositions($db,'admin',$batch,$lines,[])===[],'a missing original cannot create inventory');
$docs->upload('batch.xml','<Invoice xmlns="urn:synthetic:batch"/>',['title'=>'Batch original','kind'=>'receipt','scope'=>'finance','links'=>['entry:'.$batch]],$key());
$selects=static fn():int=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
$before=$selects();
$first=InvoiceInventoryDraft::availablePositions($db,'admin',$batch,[$lines[0]],[]);
$single=$selects()-$before;
$before=$selects();
$all=InvoiceInventoryDraft::availablePositions($db,'admin',$batch,$lines,[]);
check($first===[1=>true] && array_keys($all)===range(1,50) && $selects()-$before===$single,
 'fifty reviewed lines need the same display queries as one');
check(\Kulturhus\Verein\Tests\MySqlFixture::integrity($db)==='ok'&&!(\Kulturhus\Verein\Tests\MySqlFixture::foreignKeyErrors($db)[0]??false),'database integrity');echo "$n invoice inventory checks passed; no network or mail\n";
