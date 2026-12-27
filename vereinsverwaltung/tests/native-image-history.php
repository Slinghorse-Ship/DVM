<?php declare(strict_types=1);
require dirname(__DIR__).'/native/bootstrap.php';
use Kulturhus\Native\TestSupport;
use Kulturhus\Native\Shared\{Access,Db,Identity};
use Kulturhus\Native\Communication\{Images,ImageHistory,Workspace,PublicationSnapshot};

$db=TestSupport::db();$directory=dirname(getenv('KH_NATIVE_TEST_CONFIG')).'/image-history-runtime';
if(($argv[1]??'')==='--small-memory'){
 $f=json_decode(file_get_contents($directory.'/control.json'),true,32,JSON_THROW_ON_ERROR);$a=new Access($db,'admin');$history=new ImageHistory($db,$a);$page=$history->page($f['item'],2);$documents=$history->documents($f['item'],'post');$publication=PublicationSnapshot::social($db,$a,$f['item'],$directory.'/media');$recent=(new Images($db,$a,$directory.'/media'))->history($f['item']);
 echo json_encode(['total'=>$page['total'],'rows'=>count($page['rows']),'large_payload'=>isset($page['rows'][0]['metadata_json']),'documents'=>count($documents),'approved'=>array_column($publication['images'],'id'),'recent'=>count($recent),'peak'=>memory_get_peak_usage(true)],JSON_THROW_ON_ERROR);exit;
}
TestSupport::seed($db);Kulturhus\Native\Cms\Schema::install($db);Kulturhus\Native\Communication\Schema::install($db);mkdir($directory,0700,true);
$a=new Access($db,'admin');$club=$a->club();$identity=(new Identity($db,$a))->save(['name'=>'Own original club','origin'=>'https://example.invalid','logo_id'=>'','address'=>''],0);$workspace=new Workspace($db,$a,'social');$store=new Images($db,$a,$directory.'/media');$history=new ImageHistory($db,$a);
$count=0;function check(bool $ok,string $label):void{global $count;if(!$ok)throw new RuntimeException($label);++$count;echo 'PASS '.$label."\n";}function denied(callable $call,string $label):void{try{$call();}catch(DomainException){check(true,$label);return;}throw new RuntimeException($label);}
$item=$workspace->save(['title'=>'Exact original','body'=>'Human original body','channels'=>['instagram']]);$doc=['schema'=>1,'width'=>1080,'height'=>1350,'background'=>'#176141','layers'=>[['id'=>'title','type'=>'text','x'=>80,'y'=>180,'width'=>900,'height'=>300,'rotation'=>0,'opacity'=>1,'color'=>'#ffffff','font'=>'Georgia','font_size'=>64,'text'=>'Exact original']]];
$image=imagecreatetruecolor(1080,1350);imagefill($image,0,0,imagecolorallocate($image,30,120,80));imagepng($image,$directory.'/canvas.png');unset($image);
$first=$store->saveCanvas($item['id'],$item['version'],$identity['version'],0,$doc,$directory.'/canvas.png');$original=Db::run($db,'SELECT * FROM native_social_images WHERE id=?',[$first])->fetch();$meta=json_decode($original['metadata_json'],true);check(preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/D',$meta['generated_at'])===1,'actual database generation stamp retains precise creation time');
$copy=static function(string $id,array $metadata,int $version,string $created)use($db,$club,$item,$original,$directory,$first):void{copy($directory.'/communication-images/'.$first.'.png',$directory.'/communication-images/'.$id.'.png');copy($directory.'/communication-images/'.$first.'.jpg',$directory.'/communication-images/'.$id.'.jpg');chmod($directory.'/communication-images/'.$id.'.png',0600);chmod($directory.'/communication-images/'.$id.'.jpg',0600);Db::run($db,'INSERT INTO native_social_images(id,club_id,item_id,item_version,content_hash,slide,kind,sha256,metadata_json,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)',[$id,$club,$item['id'],$version,$original['content_hash'],0,'post',$original['sha256'],json_encode($metadata,JSON_THROW_ON_ERROR),$created]);};
$latest=$store->saveCanvas($item['id'],$item['version'],$identity['version'],0,$doc,$directory.'/canvas.png');$latestRow=Db::run($db,'SELECT * FROM native_social_images WHERE id=?',[$latest])->fetch();$copy(str_repeat('f',32),$meta,1,$latestRow['created_at']);
check($history->page($item['id'])['rows'][0]['id']===$latest,'actual newest image wins even when an older same-second original has a greater ID');
check($history->documents($item['id'],'post')[0]['id']===$latest,'editable document uses same precise original creation order');
$item=$workspace->approve($item['id'],$item['version']);check($item['approved_image_ids']===[$latest],'actual approval binds latest generated original rather than random ID order');
$large=$meta;$large['synthetic_original_note']=str_repeat('Exact preserved historical metadata ä ',9000);
for($i=0;$i<120;++$i){$id=sprintf('%032x',1000+$i);$large['generated_at']=sprintf('2020-01-01 12:00:00.%06d',$i);$copy($id,$large,1,'2020-01-01 12:00:00');}
for($i=0;$i<8;++$i){$id=sprintf('%032x',5000+$i);$large['generated_at']=sprintf('2030-01-01 12:00:00.%06d',$i);$copy($id,$large,2,'2030-01-01 12:00:00');}
$firstPage=$history->page($item['id']);check($firstPage['total']===131&&count($firstPage['rows'])===6&&$firstPage['pages']===22,'complete original history is counted into bounded six-metadata pages');check(!isset($firstPage['rows'][0]['metadata_json']),'history list never loads large original documents');
$reader=new ImageHistory($db,new Access($db,'reader'));check($reader->page($item['id'],22)['rows'][0]['id']!==''&&$reader->originals($item['id'],[$latest])[0]['id']===$latest,'current read-only role reaches exact old pages and approved originals');
$ids=[];for($page=1;$page<=$firstPage['pages'];++$page){$part=$history->page($item['id'],$page,$firstPage['anchor'],$firstPage['total']);check(!$part['reset']&&$part['page']===$page,'unchanged original history retains requested page '.$page);$ids=[...$ids,...array_column($part['rows'],'id')];}
check(count($ids)===131&&count(array_unique($ids))===131,'all original frames remain reachable once across page boundaries');check(!in_array($latest,array_column($firstPage['rows'],'id'),true),'approved exact original is deliberately beyond first history page');
$publication=PublicationSnapshot::social($db,$a,$item['id'],$directory.'/media');check(array_column($publication['images'],'id')===[$latest],'publication resolves exact approved original without scanning or replacing historical frames');
// Sort only compact proof rows in PHP. MySQL may otherwise carry the entire JSON
// document through a filesort when comparing a later history to the originals.
$proof=static function()use($db,$club,$item):array {
    $rows=Db::run($db,"SELECT id,sha256,SHA2(CAST(metadata_json AS CHAR),256) AS metadata_hash
        FROM native_social_images WHERE club_id=? AND item_id=?",[$club,$item['id']])->fetchAll();
    $byId=array_column($rows,null,'id');
    ksort($byId,SORT_STRING);
    return $byId;
};
$reads=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
foreach ([1,10] as $slides) {
    $start=$reads();
    $winners=$history->newest($item['id'],1,$original['content_hash'],'post',$slides);
    $queries=$reads()-$start;
    if ($slides===1) $single=$queries;
    check($queries===$single && array_column($winners,'id')===[$latest],
        "newest original remains exact with $slides requested frames and $queries reads");
}
$originalRows=$proof();
$originalHashes=[];foreach($ids as$id)$originalHashes[$id]=[hash_file('sha256',$store->file($id)['path']),hash_file('sha256',$store->jpeg($id)['path'])];
$control=['item'=>$item['id']];file_put_contents($directory.'/control.json',json_encode($control,JSON_THROW_ON_ERROR));chmod($directory.'/control.json',0600);$process=proc_open([...TestSupport::phpCommand(),'-d','memory_limit=16M',__FILE__,'--small-memory'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$output=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($process);$bounded=json_decode($output,true);
check($exit===0&&$errors===''&&$bounded['total']===131&&$bounded['rows']===6&&!$bounded['large_payload'],'actual 16 MiB process lists more than 38 MiB of original metadata');check($bounded['documents']===1&&$bounded['recent']===6&&$bounded['approved']===[$latest]&&$bounded['peak']<16*1048576,'actual low-memory editor and publication load bounded exact originals');
foreach([0,[],false,'01',1000001,'1e2']as$page)denied(fn()=>$history->page($item['id'],$page),'invalid image page is rejected');foreach([[],true,'01','-1',4294967296]as$total)denied(fn()=>$history->page($item['id'],1,$firstPage['anchor'],$total),'invalid original history generation is rejected');
denied(fn()=>(new ImageHistory($db,new Access($db,'outsider')))->page($item['id']),'other club cannot inspect private image history');denied(fn()=>$history->originals($item['id'],[$latest,$latest]),'duplicate approved image IDs are rejected');denied(fn()=>$history->originals($item['id'],array_fill(0,11,$latest)),'more than ten approved originals are rejected');denied(fn()=>$history->originals($item['id'],[str_repeat('e',32)]),'missing approved original cannot be substituted');denied(fn()=>$history->originals($item['id'],[[]]),'non-scalar original ID is rejected without warnings');
$last=$history->page($item['id'],999999);check($last['page']===22&&count($last['rows'])===5,'excessive valid page clamps to final original page');
$older=$meta;$older['generated_at']='2019-01-01 00:00:00.000000';$copy(sprintf('%032x',8000),$older,1,'2019-01-01 00:00:00');$changed=$history->page($item['id'],2,$firstPage['anchor'],$firstPage['total']);check($changed['reset']&&$changed['page']===1&&$changed['total']===132,'added older or same-second frame resets stale page generation without losing originals');
$thumbnail=$store->thumbnail($latest);$info=getimagesizefromstring($thumbnail);check($info[0]===320&&$info[1]===400&&$info['mime']==='image/png','private image preview contains real bounded PNG pixels');denied(fn()=>(new Images($db,new Access($db,'outsider'),$directory.'/media'))->thumbnail($latest),'foreign club cannot obtain original preview');
$race=$workspace->save(['title'=>'Current snapshot','body'=>'Human original']);$db->beginTransaction();$db->query('SELECT COUNT(*) FROM native_social_images')->fetchColumn();$other=TestSupport::db();$otherStore=new Images($other,new Access($other,'admin'),$directory.'/media');$new=$otherStore->saveCanvas($race['id'],$race['version'],$identity['version'],0,$doc,$directory.'/canvas.png');$approved=$workspace->approve($race['id'],$race['version']);check($approved['approved_image_ids']===[$new],'approval current reads see real separately committed image after older RR snapshot');$db->rollBack();
check(Db::run($db,'SELECT * FROM native_social_images WHERE id=?',[$first])->fetch()===$original,'earlier original row and metadata stay byte-exact');$afterRows=$proof();
check(isset($afterRows[sprintf('%032x',8000)]),'the one added history row remains present');
unset($afterRows[sprintf('%032x',8000)]);
check($afterRows===$originalRows,'all large historical metadata remains unchanged');foreach($originalHashes as$id=>$hashes)if(hash_file('sha256',$store->file($id)['path'])!==$hashes[0]||hash_file('sha256',$store->jpeg($id)['path'])!==$hashes[1])throw new RuntimeException('Original pixels changed.');check(true,'all 131 earlier PNG and JPEG originals remain byte-exact');
echo "$count native image history checks passed; exact originals and actual 16 MiB process, no external services.\n";
