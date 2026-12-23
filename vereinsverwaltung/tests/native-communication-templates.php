<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');require dirname(__DIR__).'/native/bootstrap.php';require dirname(__DIR__).'/src/bootstrap.php';require __DIR__.'/support/original-database-hash.php';
use Kulturhus\Native\TestSupport;
use Kulturhus\Native\Shared\{Access,Db};
use Kulturhus\Native\Communication\{Workspace,TemplateCatalogue,Schema};
use Kulturhus\Native\Web\Communication\{Actions,Templates,TemplateFormState};
$db=TestSupport::db();
if(($argv[1]??'')==='--race'){$data=json_decode(stream_get_contents(STDIN),true,16,JSON_THROW_ON_ERROR);try{(new Workspace($db,new Access($db,'admin'),'press'))->restoreTemplate($data['id'],2,1);echo'changed';}catch(DomainException){echo'stale';}exit;}
\Kulturhus\Native\Installer\SchemaRegistry::install($db);TestSupport::seed($db);$access=new Access($db,'admin');$reader=new Access($db,'reader');$n=0;$root=dirname(getenv('KH_NATIVE_TEST_CONFIG')).'/templates-'.TestSupport::config()['database'];mkdir($root,0700);mkdir($root.'/media',0700);file_put_contents($root.'/private.key',random_bytes(32));chmod($root.'/private.key',0600);putenv('KH_NATIVE_PRIVATE_KEY_FILE='.$root.'/private.key');
function templateCheck(bool $ok,string $label):void{global$n;if(!$ok)throw new RuntimeException($label);++$n;echo'PASS '.$label."\n";}
function templateReject(callable $f,string $label):void{try{$f();}catch(DomainException){templateCheck(true,$label);return;}throw new RuntimeException($label);}
$ids=[];
foreach(['press','newsletter']as$module){
    Db::run($db,"INSERT IGNORE INTO native_grants VALUES('reader',?,'read')",[$module]);$w=new Workspace($db,$access,$module,$root.'/media');$table=Schema::table($module,'templates');$history=Schema::table($module,'template_revisions');
    $t=$w->saveTemplate(['name'=>'Own %_! original '.$module,'title'=>'Original actual subject','body_html'=>'<p>Human <strong>original</strong> 🎶</p>','blocks'=>[['type'=>'heading','text'=>'Original block'],['type'=>'text','text'=>'Second human block']]]);
    $ids[$module]=$t['id'];$foreign=(new Workspace($db,new Access($db,'outsider'),$module))->saveTemplate(['name'=>'Foreign private template','title'=>'Foreign secret','body'=>'Foreign human original']);
    templateReject(fn()=>$w->getTemplate($foreign['id']),$module.' foreign template cannot become an own readable original');
    templateReject(fn()=>(new Workspace($db,$reader,$module))->saveTemplate(['name'=>'Denied template','title'=>'Denied']),$module.' read-only role cannot create a template');
    templateCheck(TemplateCatalogue::page($db,$reader,$module,['query'=>'%_!','page'=>1])['total']===1,$module.' literal wildcard search finds only original human names');
    $draft=$w->draftFromTemplate($t['id'],1);$draftRaw=Db::run($db,'SELECT payload FROM '.Schema::table($module,'items').' WHERE id=?',[$draft['id']])->fetchColumn();
    $first=Db::run($db,"SELECT payload FROM $history WHERE item_id=? AND version=1",[$t['id']])->fetchColumn();
    $changed=$w->saveTemplate(['id'=>$t['id'],'name'=>'Human renamed '.$module,'title'=>'Human corrected subject','body_html'=>'<p>Changed human text</p>','blocks'=>[['type'=>'text','text'=>'Changed block']]],1);
    templateCheck($changed['version']===2&&$w->getTemplate($t['id'])['name']==='Human renamed '.$module,$module.' actual original ID accepts one complete versioned template edit');
    templateCheck(Db::run($db,'SELECT payload FROM '.Schema::table($module,'items').' WHERE id=?',[$draft['id']])->fetchColumn()===$draftRaw&&Db::run($db,"SELECT payload FROM $history WHERE item_id=? AND version=1",[$t['id']])->fetchColumn()===$first,$module.' earlier draft and exact first historical payload remain unchanged after rename');
    $before=ownOriginalDatabaseHash($db,[$table,$history,Schema::table($module,'items')]);
    templateReject(fn()=>$w->draftFromTemplate($t['id'],1),$module.' stale selected template cannot create a newer unintended draft');
    templateReject(fn()=>$w->restoreTemplate($t['id'],1,1),$module.' stale current original cannot restore a historical template');
    templateReject(fn()=>$w->restoreTemplate($t['id'],2,900),$module.' absent historical version cannot be reconstructed from current content');
    templateCheck(ownOriginalDatabaseHash($db,[$table,$history,Schema::table($module,'items')])===$before,$module.' rejected draft and historical restore leave all original bytes exact');
    Db::run($db,"INSERT IGNORE INTO native_grants VALUES('reader',?,'edit')",[$module]);$editor=new Workspace($db,$reader,$module,$root.'/media');$editorDraft=$editor->draftFromTemplate($t['id'],2);templateCheck($editorDraft['template_snapshot']['version']===2&&$editorDraft['status']==='draft',$module.' a current editor without management authority can use exactly the selected template');
    templateReject(fn()=>$editor->restoreTemplate($t['id'],2,1),$module.' an editor without management authority cannot restore a template');Db::run($db,"DELETE FROM native_grants WHERE actor_id='reader' AND module=? AND capability='edit'",[$module]);
    $restored=$w->restoreTemplate($t['id'],2,1);
    templateCheck($restored['version']===3&&$restored['body_html']===$t['body_html']&&$restored['blocks']===$t['blocks']&&count($w->templateRevisions($t['id']))===3,$module.' original history becomes a new current revision with rich text and all typed blocks');
    $ui=new Templates($db,$reader,$root.'/media','own-csrf');$_GET=['template_focus'=>$t['id']];$view=$ui->manager($module);templateCheck(str_contains($view,'Original actual subject')&&!str_contains($view,'name="template_action"')&&!str_contains($view,'Neuen Entwurf erstellen'),$module.' actual reader sees original content without save copy restore or draft controls');$_GET=[];
    $post=['csrf'=>'own-csrf','operation'=>'communication-template-manage','template_focus'=>$t['id'],'template_current_version'=>'3','template_form_complete'=>'1','id'=>$t['id'],'version'=>'3','name'=>'Human editor '.$module,'title'=>'Human actual subject','body_html'=>$t['body_html'],'blocks_json'=>json_encode($t['blocks'],JSON_THROW_ON_ERROR),'block_text'=>'Human first block edit','template_browse'=>'block:next'];
    $actions=new Actions($db,$access,$root.'/media','own-csrf');$before=ownOriginalDatabaseHash($db,[$table,$history]);$r=$actions->action($module,$post,[]);$s=$r['compose_state']['templates'];
    templateCheck($s['block_index']===1&&$s['profile']['name']==='Human editor '.$module&&json_decode($s['profile']['blocks_json'],true)[0]['text']==='Human first block edit'&&ownOriginalDatabaseHash($db,[$table,$history])===$before,$module.' real selected-block form changes preserve unsaved human text and leave all database bytes exact');
    $post['template_browse']='add:button';$r=$actions->action($module,$post,[]);$s=$r['compose_state']['templates'];templateCheck($s['block_index']===2&&count(json_decode($s['profile']['blocks_json'],true))===3,$module.' real no-script add action creates an unsaved single selected block');
    unset($post['template_browse']);$post['template_action']='save';$post['body']='Actually human no-script main text 🎶';$r=$actions->action($module,$post,[]);$saved=$w->getTemplate($t['id']);templateCheck($saved['version']===4&&$saved['body']==='Actually human no-script main text 🎶'&&$saved['blocks'][0]['text']==='Human first block edit'&&$saved['blocks'][1]['text']==='Second human block',$module.' real no-script original save updates human body and selected block while retaining unseen blocks');
    $before=ownOriginalDatabaseHash($db,[$table,$history]);templateReject(fn()=>$actions->action($module,$post,[]),$module.' original submitted version remains stale after save and cannot overwrite current content');
    $state=TemplateFormState::restore($post);templateCheck($state['profile']['version']==='3'&&$state['profile']['name']==='Human editor '.$module,$module.' error restoration keeps actual stale version and human fields');
    $post['version']='4';$post['template_current_version']='4';unset($post['title']);templateReject(fn()=>$actions->action($module,$post,[]),$module.' truncated form cannot clear an original title');
    templateCheck(ownOriginalDatabaseHash($db,[$table,$history])===$before,$module.' all rejected original submissions preserve every current and historical byte');
    $copy=$actions->action($module,['csrf'=>'own-csrf','operation'=>'communication-template-manage','template_focus'=>$t['id'],'template_current_version'=>'4','template_action'=>'copy'],[])['compose_state']['templates'];templateCheck($copy['new']&&$copy['profile']['id']===''&&$copy['profile']['version']==='0'&&$copy['profile']['body_html']===$saved['body_html']&&ownOriginalDatabaseHash($db,[$table,$history])===$before,$module.' explicit template copy remains a new unsaved human-editable original');
    templateReject(fn()=>$w->saveTemplate(['id'=>$t['id'],'name'=>'Invalid original','title'=>'Original','blocks'=>[['type'=>'button','text'=>'Human link','url'=>'javascript:alert(1)']]],4),$module.' invalid historical or edited block links cannot execute or replace original content');
    $source=$w->save(['title'=>'Own current source','body_html'=>'<p>First source original</p>','blocks'=>[['type'=>'text','text'=>'First source block']]]);$source=$w->save(['id'=>$source['id'],'title'=>'Actual current source','body_html'=>'<p>Actual human source correction</p>','blocks'=>[['type'=>'text','text'=>'Actual corrected block']]],1);
    $beforeCopy=ownOriginalDatabaseHash($db,[$table,$history,Schema::table($module,'items')]);templateReject(fn()=>$w->templateFromItem($source['id'],1,'Stale copied source'),$module.' an earlier source edition cannot silently create a template from newer text');templateCheck(ownOriginalDatabaseHash($db,[$table,$history,Schema::table($module,'items')])===$beforeCopy,$module.' rejected source copy keeps every template and source item byte exact');$sourceTemplate=$w->templateFromItem($source['id'],2,'Human exact source template');templateCheck($sourceTemplate['body_html']===$source['body_html']&&$sourceTemplate['blocks']==$source['blocks'],$module.' current source copy keeps exact saved rich text and typed original blocks');
    $invalidSource=['csrf'=>'own-csrf','operation'=>'communication-template','id'=>$source['id'],'version'=>'2','name'=>['Invalid array']];templateReject(fn()=>$actions->action($module,$invalidSource,[]),$module.' an array cannot be converted into an unintended copied template name');$invalidSource['name']='Human copied source';$invalidSource['version']='2junk';templateReject(fn()=>$actions->action($module,$invalidSource,[]),$module.' a malformed source version cannot be cast to a current accepted copy');
    for($i=0;$i<12;$i++)$w->saveTemplate(['id'=>$t['id'],'name'=>'Human revision '.$i,'title'=>'Subject','body'=>'History '.$i],4+$i);
    $hp=TemplateCatalogue::history($db,$reader,$module,$t['id'],1000);templateCheck($hp['total']===16&&$hp['pages']===3&&count($hp['rows'])===4&&TemplateCatalogue::revision($db,$reader,$module,$t['id'],1)['body_html']===$t['body_html'],$module.' all original history stays reachable in six-row metadata pages');
}
$social=new Workspace($db,$access,'social',$root.'/media');
$other=new Workspace($db,new Access($db,'outsider'),'social',$root.'/media');
$other->saveTemplate(['name'=>'Catalogue preview foreign','title'=>'Foreign original','body'=>'Other club']);
for($i=0;$i<7;$i++)$social->saveTemplate(['name'=>'Catalogue preview '.$i,'title'=>'Visible '.$i,'body'=>'Own club']);
$cards=TemplateCatalogue::socialPage($db,$reader,['query'=>'Catalogue preview']);
$last=TemplateCatalogue::socialPage($db,$reader,['query'=>'Catalogue preview','page'=>99]);
$ownCards=array_merge($cards['rows'],$last['rows']);
templateCheck($cards['total']===7&&count($cards['rows'])===6&&$last['page']===2&&count(array_unique(array_column($ownCards,'id')))===7,'social cards load six visible originals and exclude the other club');
foreach($ownCards as $card)templateCheck($card==$social->getTemplate($card['id']),'visible version and full card match the stored original');
$metadata=TemplateCatalogue::page($db,$reader,'social',['query'=>'Catalogue preview']);
templateCheck(!isset($metadata['rows'][0]['body'])&&array_column($metadata['rows'],'id')===array_column($cards['rows'],'id'),'ordinary catalogue still returns only metadata in the same order');
$_GET=['template_query'=>'Catalogue preview','template_preview'=>$last['rows'][0]['id']];
$html=(new Templates($db,$reader,$root.'/media','own-csrf'))->manager('social');
templateCheck(str_contains($html,'data-social-template-preview')&&str_contains($html,$last['rows'][0]['title'])&&!str_contains($html,'Foreign original')&&!str_contains($html,'communication-from-template'),'reader can preview an off-page original without editing or exposing foreign data');
$_GET=[];
// The production path may reuse only media-free, supplied graphics. It must
// never bypass access, expose another club's branding or retain draft bytes.
$mode=getenv('VEREIN_MODE');$private=getenv('VEREIN_PRIVATE_ROOT');
try{
    putenv('VEREIN_MODE=production');putenv('VEREIN_PRIVATE_ROOT='.$root);
    $builtIn=$social->getTemplate('social-story');
    $cache=new \Kulturhus\Native\Web\Communication\BuiltinPreviewCache('synthetic-a');
    $otherCache=new \Kulturhus\Native\Web\Communication\BuiltinPreviewCache('synthetic-b');
    $brand=['name'=>'Synthetic A','origin'=>'https://example.invalid'];
    $renderCount=0;
    $render=static function()use(&$renderCount):string{
        ++$renderCount;
        $canvas=imagecreatetruecolor(5,5);imagefill($canvas,0,0,$renderCount);
        ob_start();imagepng($canvas);return ob_get_clean();
    };
    $first=$cache->png($builtIn,$brand,270,false,$render);
    templateCheck($first===$cache->png($builtIn,$brand,270,false,$render)&&$renderCount===1,'same built-in card reuses identical PNG without rendering');
    templateCheck($first!==$otherCache->png($builtIn,$brand,270,false,$render),'identical inputs in a different club use a separate store');
    $cache->png($builtIn,$brand,540,false,$render);
    $cache->png($builtIn,array_replace($brand,['name'=>'Changed']),270,false,$render);
    $cache->png($builtIn,array_replace($brand,['origin'=>'https://changed.invalid']),270,false,$render);
    $cache->png(array_replace($builtIn,['title'=>'New original']),$brand,270,false,$render);
    templateCheck($renderCount===6,'size, club name, destination and template changes render fresh previews');
    $records=glob($root.'/social-previews/*/*.cache.json');
    $hashes=array_map(static fn($file)=>hash_file('sha256',$file),$records);
    foreach([1,2] as $attempt){
        $cache->png($cards['rows'][0],$brand,270,false,$render);
        $cache->png($builtIn,$brand,270,true,$render);
        $cache->png($builtIn,$brand+['logo_id'=>'private'],270,false,$render);
    }
    templateCheck($renderCount===12&&count($records)===3&&$records===glob($root.'/social-previews/*/*.cache.json')
        &&$hashes===array_map(static fn($file)=>hash_file('sha256',$file),$records),'custom draft, picture and logo previews bypass the store entirely');
    foreach($records as $record)file_put_contents($record,'incomplete');
    $cache->png(array_replace($builtIn,['title'=>'New original']),$brand,270,false,$render);
    templateCheck($renderCount===13,'broken cache records are replaced by a fresh render');
    $unavailable=$root.'/unavailable';mkdir($unavailable,0700);file_put_contents($unavailable.'/social-previews','not a directory');
    putenv('VEREIN_PRIVATE_ROOT='.$unavailable);
    (new \Kulturhus\Native\Web\Communication\BuiltinPreviewCache('synthetic-c'))->png($builtIn,$brand,270,false,$render);
    templateCheck($renderCount===14,'a missing writable store still permits previews');
}finally{
    putenv($mode===false?'VEREIN_MODE':'VEREIN_MODE='.$mode);
    putenv($private===false?'VEREIN_PRIVATE_ROOT':'VEREIN_PRIVATE_ROOT='.$private);
}
$w=new Workspace($db,$access,'press');for($i=0;$i<507;$i++)$w->saveTemplate(['name'=>'Own paged template '.str_pad((string)$i,4,'0',STR_PAD_LEFT),'title'=>'Subject','body'=>'Actual original body']);$p=TemplateCatalogue::page($db,$reader,'press',['query'=>'','page'=>1000000]);templateCheck($p['total']===510&&$p['pages']===85&&count($p['rows'])===6,'actual own template originals beyond 500 remain reachable without full-payload catalogue reads');
require __DIR__.'/support/template-usability.php';
$race=$w->saveTemplate(['name'=>'Own simultaneous original','title'=>'First','body'=>'First human body']);$w->saveTemplate(['id'=>$race['id'],'name'=>'Own simultaneous edit','title'=>'Second','body'=>'Second human body'],1);
$children=[];foreach([0,1]as$i){$process=proc_open([...TestSupport::phpCommand(),__FILE__,'--race'],[0=>['pipe','r'],1=>['pipe','w']],$pipes);if(!is_resource($process))throw new RuntimeException('Own race unavailable.');fwrite($pipes[0],json_encode($race,JSON_THROW_ON_ERROR));fclose($pipes[0]);$children[]=[$process,$pipes[1]];}$results=[];foreach($children as[$process,$out]){$results[]=stream_get_contents($out);fclose($out);if(proc_close($process)!==0)throw new RuntimeException('Own race failed.');}sort($results);templateCheck($results===['changed','stale']&&$w->getTemplate($race['id'])['version']===3&&count($w->templateRevisions($race['id']))===3,'two actual concurrent processes restore exactly one new original revision');
Db::run($db,"DELETE FROM native_grants WHERE actor_id='admin' AND module='press' AND capability='manage'");templateReject(fn()=>$w->restoreTemplate($race['id'],3,1),'revoked current management right stops a previously shown historical restore');
if(getenv('DVM_COMMUNICATION_TEMPLATES_BROWSER')==='1'){
    require __DIR__.'/support/communication-templates-browser-fixture.php';$browser=ownCommunicationTemplatesBrowser($db,file_get_contents($root.'/private.key'));
    try{$process=proc_open(['node',__DIR__.'/communication-templates-browser.mjs'],[0=>['pipe','r'],1=>['pipe','w']],$pipes);if(!is_resource($process))throw new RuntimeException('Own templates browser unavailable.');fwrite($pipes[0],json_encode($browser['input'],JSON_THROW_ON_ERROR));fclose($pipes[0]);while(($line=fgets($pipes[1]))!==false)echo$line;fclose($pipes[1]);if(proc_close($process)!==0)throw new RuntimeException('Actual templates browser failed.');}
    finally{proc_terminate($browser['process']);proc_close($browser['process']);fclose($browser['log']);}
}
echo json_encode(['checks'=>$n,'new_tables'=>0,'external_actions'=>0],JSON_THROW_ON_ERROR)."\n";
