<?php declare(strict_types=1);

use Kulturhus\Native\TestSupport;
use Kulturhus\Verein\{Database,PaymentTags};

// The only subprocess mode is a single catalogue operation in the parent suite's disposable schema.
if(PHP_SAPI==='cli' && realpath($_SERVER['SCRIPT_FILENAME'])===__FILE__){
    ini_set('zend.exception_ignore_args','1');
    require dirname(__DIR__,2).'/native/bootstrap.php';
    require dirname(__DIR__,2).'/src/bootstrap.php';
    $cfg=TestSupport::config();
    if(($cfg['owner']??'')!=='isolated-native-ci' || ($cfg['label']??'')!=='native-payment-tags-interface'){
        throw new RuntimeException('An isolated tag fixture is required.');
    }
    $db=Database::connect('mysql:host=127.0.0.1;port=13371;dbname='.$cfg['database'].';charset=utf8mb4',$cfg['username'],$cfg['password']);
    $db->bindManagerClub('tag-race');
    [$id,$name,$key]=json_decode(trim(fgets(STDIN)),true,16,JSON_THROW_ON_ERROR);
    $tags=new PaymentTags($db,'tag-editor');
    echo "ready\n";
    fflush(STDOUT);
    if(fgets(STDIN)!=="go\n")exit(2);
    try{
        $result=$tags->saveTag($id,$id===null?0:1,$name,true,$key);
        $reply=[$result['replayed']?201:200,$result['event']['id']];
    }catch(DomainException $e){
        $reply=[$e->getCode(),$e->getMessage()];
    }
    if($db->inTransaction())throw new RuntimeException('Unfinished catalogue transaction.');
    echo json_encode($reply,JSON_THROW_ON_ERROR)."\n";
    exit;
}

/** Release two independent, connected processes at the same time. */
function paymentTagRace(array $left,array $right):array
{
    $jobs=[];
    try{
        foreach([$left,$right] as $input){
            $process=proc_open([PHP_BINARY,__FILE__],[0=>['pipe','r'],1=>['pipe','w'],2=>STDERR],$pipes);
            if(!is_resource($process))throw new RuntimeException('Tag writer could not start.');
            $jobs[]=[$process,...$pipes];
            fwrite($pipes[0],json_encode($input,JSON_THROW_ON_ERROR)."\n");
        }
        foreach($jobs as [,, $out])if(fgets($out)!=="ready\n")throw new RuntimeException('Tag writer unavailable.');
        foreach($jobs as [, $in])fwrite($in,"go\n");
        $results=[];
        foreach($jobs as [,, $out])$results[]=json_decode(trim(fgets($out)),true,16,JSON_THROW_ON_ERROR);
    }finally{
        $failed=false;
        foreach($jobs as [$process,$in,$out]){
            fclose($in);
            fclose($out);
            if(proc_close($process)!==0)$failed=true;
        }
    }
    if($failed)throw new RuntimeException('Tag writer failed.');
    sort($results);
    return $results;
}

function checkPaymentTagCatalogue(PDO $db,callable $connect,callable $check,callable $denied,callable $key):void
{
    $db->exec("INSERT INTO clubs VALUES('tag-race','Tag capacity test');
        INSERT INTO actors(id,club_id,role,is_superuser) VALUES('tag-editor','tag-race','member',1)");
    $editor=$connect();
    $other=$connect();
    $foreign=$connect();
    $editor->bindManagerClub('tag-race');
    $other->bindManagerClub('tag-race');
    $foreign->bindManagerClub('own-report-foreign');
    $tags=new PaymentTags($editor,'tag-editor');
    $a=$tags->saveTag(null,0,'Original A',true,$key())['first']['id'];
    $b=$tags->saveTag(null,0,'Original B',true,$key())['first']['id'];
    $other->beginTransaction();
    try{
        $held=$other->prepare("SELECT id FROM finance_payment_tags WHERE club_id='tag-race' AND id=? FOR UPDATE NOWAIT");
        $held->execute([$a]);
        $other->query("SELECT id FROM clubs WHERE id='tag-race' FOR SHARE NOWAIT")->fetchColumn();
        $tags->saveTag(null,0,'Independent name',true,$key());
        $stats=static fn()=>$editor->query("SHOW SESSION STATUS WHERE Variable_name IN
            ('Com_select','Handler_read_next')")->fetchAll(PDO::FETCH_KEY_PAIR);
        $start=$stats();
        $tags->saveTag($b,1,'Renamed B',false,$key());
        $end=$stats();
        $selects=$end['Com_select']-$start['Com_select'];
        $steps=$end['Handler_read_next']-$start['Handler_read_next'];
        $check($selects<=14 && $steps<100,
            "a rename avoids a full schema scan and the shared club writer ($selects selects, $steps index steps)");
        $denied(fn()=>$tags->saveTag($a,1,'Cannot edit A',true,$key()),503,'only the occupied catalogue entry rejects an edit');
        $check($other->inTransaction()&&!$editor->inTransaction()&&$tags->tag($b)['version']===2,
            'an unrelated club writer and shared club row allow both creation and independent editing');
    }finally{$other->rollBack();}
    $other->beginTagCreationTransaction();
    try{
        $foreignTag=(new PaymentTags($foreign,'own-list-foreign'))->saveTag(null,0,'Independent name',true,$key());
        $tags->saveTag($b,2,'Changed during creation',true,$key());
        $check($foreignTag['first']['name']==='Independent name'&&$tags->tag($b)['version']===3,
            'holding one creation slot leaves another club and an existing local tag free');
        $denied(fn()=>$tags->saveTag(null,0,'Wait for slot',true,$key()),503,'a busy capacity check cannot be bypassed');
    }finally{$other->rollBack();}
    $check(!$editor->inTransaction() && $tags->tag($a)['name']==='Original A','creation conflict leaves no open transaction or edited row');

    $pair=paymentTagRace([null,'One Name',$key()],[null,'ONE NAME',$key()]);
    $check(array_column($pair,0)===[200,409],'case-insensitive competing creations yield one tag and one name conflict');
    $same=[null,'Retry once',$key()];
    $retry=paymentTagRace($same,$same);
    $check(array_column($retry,0)===[200,201] && $retry[0][1]===$retry[1][1],'parallel identical requests preserve one immutable first');
    $c=$tags->saveTag(null,0,'Original C',true,$key())['first']['id'];
    $pair=paymentTagRace([$a,'Shared rename',$key()],[$c,'shared RENAME',$key()]);
    $check(array_column($pair,0)===[200,409] && $tags->tag($a)['version']+$tags->tag($c)['version']===3,
        'two independent renames cannot reserve the same name');
    $denied(fn()=>$tags->saveTag($b,1,'Stale B',true,$key()),409,'an old catalogue version cannot overwrite a rename');
    $d=$tags->saveTag(null,0,'Before mixed race',true,$key())['first']['id'];
    $pair=paymentTagRace([$d,'Same target',$key()],
        [null,'SAME TARGET',$key()]);
    $check(array_column($pair,0)===[200,409],'create and rename with the same target have exactly one winner');

    $insert=$db->prepare("INSERT INTO finance_payment_tags(club_id,id,name,name_key,active,version) VALUES('tag-race',?,?,?,1,1)");
    for($i=count($tags->catalogue());$i<199;$i++){
        $name='filler '.$i;
        $insert->execute([$key(),$name,hash('sha256',$name)]);
    }
    $events=static fn()=>(int)$db->query("SELECT COUNT(*) FROM finance_payment_tag_events WHERE club_id='tag-race'")->fetchColumn();
    $audits=static fn()=>(int)$db->query("SELECT COUNT(*) FROM audit_events WHERE club_id='tag-race' AND action='finance.tags.catalogue.saved'")->fetchColumn();
    $before=[$events(),$audits()];
    $pair=paymentTagRace([null,'Last left',$key()],[null,'Last right',$key()]);
    $check(array_column($pair,0)===[200,422] && count($tags->catalogue())===200
        && [$events(),$audits()]===[$before[0]+1,$before[1]+1],
        'slot 200 is consumed exactly once, with one event and one audit');
    $denied(fn()=>$tags->saveTag(null,0,'Beyond capacity',true,$key()),422,'the catalogue stays bounded after both writers exit');
    $check($tags->saveTag(null,0,$same[1],true,$same[2])['replayed'] && count($tags->catalogue())===200,
        'a full catalogue still returns an earlier accepted creation');
    $other->beginTagCreationTransaction();
    $other->rollBack();
}
