<?php declare(strict_types=1);
require __DIR__.'/free-list-interface-browser-fixture.php';
$cases=[];foreach(['front','direct']as$app)foreach([true,false]as$js)foreach(['de','en']as$locale)$cases[]=['app'=>$app,'js'=>$js,'locale'=>$locale,'tag'=>$app.'-'.($js?'js':'nojs').'-'.$locale];
$fixture=ownFreeListInterfaceBrowser($db,compact('cases'));$fixture['input']['php_command']=\Kulturhus\Native\TestSupport::phpCommand();$root=$fixture['input']['root'];$inputFile=$root.'/manual-application-input.json';file_put_contents($inputFile,json_encode($fixture['input'],JSON_THROW_ON_ERROR));
$protected=array_values(array_diff($tables,['native_auth_sessions','native_auth_limits','native_language_preferences']));$quote=static fn(string $value):string=>'`'.str_replace('`','``',$value).'`';$keys=[];
foreach($protected as$table){$columns=\Kulturhus\Native\Shared\Db::run($db,"SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND CONSTRAINT_NAME='PRIMARY' ORDER BY ORDINAL_POSITION",[$table])->fetchAll(PDO::FETCH_COLUMN);$values=$db->query('SELECT '.implode(',',array_map($quote,$columns)).' FROM '.$quote($table))->fetchAll(PDO::FETCH_NUM);if($table==='application_settings'){$pos=array_search('club_id',$columns,true);$values=array_values(array_filter($values,static fn(array $row):bool=>$row[$pos]!=='own-catalog-a'));}$keys[$table]=compact('columns','values');}
// Each accepted application issues one contribution. Compare the entire
// counter table with its exact expected state, including all other clubs.
$readCounters=static fn()=>$db->query('SELECT * FROM number_counters ORDER BY club_id,kind')->fetchAll(PDO::FETCH_ASSOC);
$expectedCounters=$readCounters();
$firstNumber=null;
foreach($expectedCounters as$index=>$counter){
    if($counter['club_id']==='own-catalog-a'&&$counter['kind']==='entry'){
        $firstNumber=(int)$counter['next_number'];
        $expectedCounters[$index]['next_number']=$firstNumber+count($cases);
    }
}
$check($firstNumber!==null,'the club receipt counter exists before manual decisions');
$filter=static function(string $table)use($keys,$quote):array{
    if($table==='number_counters')return [" WHERE NOT (club_id='own-catalog-a' AND kind='entry')",[]];
    $k=$keys[$table];if(!$k['values'])return[' WHERE 0=1',[]];$args=[];foreach($k['values']as$row)array_push($args,...$row);return[' WHERE ('.implode(',',array_map($quote,$k['columns'])).') IN ('.implode(',',array_fill(0,count($k['values']),'('.implode(',',array_fill(0,count($k['columns']),'?')).')')).')',$args];};
$originals=ownOriginalDatabaseHash($db,$protected,$filter);$private=[];foreach(['auth','private']as$name)$private[$name]=hash_file('sha256',$root.'/'.$name.'.key');$documents=new \Kulturhus\Verein\Documents($db,'own-list-admin');$files=[];foreach($db->query('SELECT document_id,revision FROM document_files')->fetchAll()as$row)$files[$row['document_id'].':'.$row['revision']]=hash('sha256',$documents->file($row['document_id'],(int)$row['revision'])['bytes']);$counts=[];foreach(['membership_applications','contacts','memberships','finance_entries','accounting_positions','finance_transactions']as$table)$counts[$table]=(int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();$settingsBefore=(int)$db->query("SELECT version FROM application_settings WHERE club_id='own-catalog-a'")->fetchColumn();
$db->exec("CREATE TRIGGER own_manual_browser_failure BEFORE UPDATE ON membership_applications FOR EACH ROW BEGIN IF NEW.review_note LIKE '%Own forced manual SQL%' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Owned synthetic manual browser failure'; END IF; END");
try{$p=proc_open(['node',dirname(__DIR__).'/manual-application-browser.mjs',$inputFile],[0=>STDIN,1=>STDOUT,2=>STDERR],$pipes);if(!is_resource($p)||proc_close($p)!==0)throw new RuntimeException('Actual manual application browser failed.');
 foreach(['membership_applications'=>16,'contacts'=>8,'memberships'=>8,'finance_entries'=>8,'accounting_positions'=>8,'finance_transactions'=>0]as$table=>$growth)$check((int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()===$counts[$table]+$growth,'actual manual browser creates exactly the intended '.$table.' growth '.$growth);
 $check((int)$db->query("SELECT version FROM application_settings WHERE club_id='own-catalog-a'")->fetchColumn()===$settingsBefore+8,'exactly eight real intervening condition corrections are retained');
 $receipts=$db->prepare("SELECT e.number FROM membership_welcome w
    JOIN finance_entries e ON e.club_id=w.club_id AND e.id=w.entry_id AND e.kind='contribution'
    JOIN member_dues_people p ON p.club_id=w.club_id AND p.entry_id=w.entry_id AND p.contact_id=w.contact_id
    WHERE w.club_id='own-catalog-a' AND w.application_id=? AND w.contact_id=?");
 $nextNumber=$firstNumber;
 foreach($cases as$case)foreach(['pending','accepted']as$status){$email='manual-'.$status.'-'.$case['tag'].'@example.invalid';$q=$db->prepare("SELECT * FROM membership_applications WHERE club_id='own-catalog-a' AND JSON_UNQUOTE(JSON_EXTRACT(answers,'$.email'))=?");$q->execute([$email]);$rows=$q->fetchAll();$check(count($rows)===1&&$rows[0]['status']===$status,'actual '.$case['tag'].' '.$status.' paper original is saved exactly once');$check((int)$rows[0]['access_mail']===($case['js']?1:0),'actual original account-mail choice is retained without sending mail '.$case['tag']);$a=json_decode($rows[0]['answers'],true);$c=json_decode($rows[0]['consent_snapshot'],true);$configuration=json_decode($rows[0]['configuration'],true);$check($a['source']==='manual'&&$a['first_name']==='Own original paper '.$status&&$a['last_name']===$case['tag']&&$a['annual_fee_cents']===4800&&$c['text']===$configuration['notice_text']&&str_contains($c['text'],'Own current paper conditions '.$case['tag']),'stored original person consent tariff and deliberately rechecked conditions stay exact '.$case['tag'].' '.$status);
    if($status==='accepted'){
        $receipts->execute([$rows[0]['id'],$rows[0]['contact_id']]);
        $check(array_map('intval',$receipts->fetchAll(PDO::FETCH_COLUMN))===[$nextNumber++],
            'accepted manual application consumes precisely its own next receipt number '.$case['tag']);
    }
 }
 $check($readCounters()===$expectedCounters,'only the eight issued contributions advance counters, without gaps from refusals or retries');
 $check(!(new \Kulturhus\Verein\Finance($db,'own-admission-board'))->canRead()&&!(new \Kulturhus\Verein\Finance($db,'own-admission-board'))->canWrite(),'actual personal board paper intake grants no general finance authority');
}finally{
 $db->exec('DROP TRIGGER own_manual_browser_failure');$same=ownOriginalDatabaseHash($db,$protected,$filter)===$originals;$sameFiles=true;foreach($files as$key=>$hash){[$id,$revision]=explode(':',$key);if(hash('sha256',$documents->file($id,(int)$revision)['bytes'])!==$hash)$sameFiles=false;}$sameKeys=true;foreach($private as$name=>$hash)if(hash_file('sha256',$root.'/'.$name.'.key')!==$hash)$sameKeys=false;
 $evidence=\Kulturhus\Native\TestSupport::evidenceDirectory();foreach(glob($root.'/manual-application-*')as$file)if(is_file($file))copy($file,$evidence.'/'.basename($file));file_put_contents($evidence.'/originals.json',json_encode(['protected_tables'=>count($protected),'all_whole_earlier_originals_exact'=>$same,'earlier_private_file_versions'=>count($files),'all_earlier_private_files_exact'=>$sameFiles,'both_private_keys_exact'=>$sameKeys,'owned_application_settings_checked_separately'=>true,'all_counters_match_expected'=>$readCounters()===$expectedCounters],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));foreach($fixture['servers']as$index=>[$p,$log]){proc_terminate($p);proc_close($p);$meta=stream_get_meta_data($log);fflush($log);if(is_file($meta['uri']))copy($meta['uri'],$evidence.'/server-'.$index.'.log');fclose($log);}$check($same&&$sameFiles&&$sameKeys,'all complete earlier original rows consent private file versions and keys survive actual manual failures and decisions exactly');
}
