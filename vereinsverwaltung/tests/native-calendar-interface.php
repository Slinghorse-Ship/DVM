<?php declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');require dirname(__DIR__).'/native/bootstrap.php';require dirname(__DIR__).'/src/bootstrap.php';require __DIR__.'/support/original-database-hash.php';
use Kulturhus\Native\{TestSupport,Installer\SchemaRegistry,Integration\ManagerBridge,Language\Catalog,Language\ManagerMessages,Language\CalendarMessages,Shared\Db};
$db=TestSupport::db();SchemaRegistry::install($db);$n=0;$check=static function(bool $ok,string $label)use(&$n):void{if(!$ok)throw new RuntimeException($label);++$n;echo 'PASS '.$label."\n";};
$db->exec("INSERT INTO clubs VALUES('own-list-club','Own bilingual calendar'),('foreign-list-club','Foreign calendar');INSERT INTO actors(id,club_id,role,is_superuser) VALUES('own-list-admin','own-list-club','members',1),('own-list-reader','own-list-club','member',0),('own-list-foreign','foreign-list-club','members',1);INSERT INTO settings_roles(club_id,id,name,description,members_access,finance_access,settings_access,version) VALUES('own-list-club','own-list-reader','Own reader','','read','read',0,1);INSERT INTO settings_role_assignments VALUES('own-list-reader','own-list-club','own-list-reader',1)");
$registry=new \Kulturhus\Verein\Registry($db,'own-list-admin');$contacts=[];for($i=0;$i<14;$i++){$contacts[]=$id=$registry->saveContact(null,0,'person',sprintf('Termin speichern %02d ä🙂 <&>',$i),'calendar'.$i.'@example.invalid','Original address '.$i);$registry->addMembership($id,'CAL-'.$i,'aktiv','2020-01-01',false);}
Db::run($db,'UPDATE actors SET contact_id=? WHERE id=?',[$contacts[0],'own-list-reader']);
$selects=static fn():int=>(int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
// Non-native CLI runs also validate the legacy identity binding for each actor.
$start=$selects();
\Kulturhus\Verein\Permissions::actor($db,'own-list-admin');
$actorQueries=$selects()-$start;
$start=$selects();
$available=$registry->calendarContacts();
$check(count($available)===14&&$selects()-$start===$actorQueries+1,'one current superuser check and one calendar contact query');
$reader=new \Kulturhus\Verein\Registry($db,'own-list-reader');
$db->beginTransaction();
try{
    $db->exec("INSERT INTO admission_board VALUES('own-list-club','own-list-reader','chair',1,1)");
    $start=$selects();
    $available=$reader->calendarContacts();
    $check(count($available)===14&&$selects()-$start===$actorQueries+2,'one actor and one office check before reading contacts');
    $db->exec("UPDATE admission_board SET enabled=0 WHERE club_id='own-list-club' AND actor_id='own-list-reader'");
    $denied=false;
    try{$reader->calendarContacts();}catch(DomainException){$denied=true;}
    $check($denied&&$reader->canReadCalendar(),'revocation immediately removes board writing while retaining member reading');
}finally{$db->rollBack();}
$data=['title'=>'Termin speichern ä🙂 <&>','start'=>'2028-06-01T18:00','end'=>'2028-06-01T20:00','location'=>'Wöchentlich <&>🙂','description'=>'Termin speichern\nOriginal Tagesordnung <&>🙂','activity_kind'=>'assembly','category'=>'verein'];
$event=$registry->saveAppointment(null,0,$data,$contacts);$series=$registry->createAppointmentSeries(array_replace($data,['title'=>'Original Serie Termin speichern']),$contacts,['frequency'=>'weekly','every'=>1,'until'=>'2028-07-13'],bin2hex(random_bytes(16)));$registry->protectAppointmentSeriesOccurrence($series,1,0,true,bin2hex(random_bytes(16)));
$access=(new ManagerBridge($db,'own-list-admin','native',static fn()=>null))->access();$catalog=new Catalog($db,$access);$catalog->select('en');$messages=$catalog->messages();$text=static fn(string $s):string=>ManagerMessages::text($s,$messages);
$start=$selects();
$access->user();
$userQueries=$selects()-$start;
$start=$selects();
$check($catalog->locale()==='en'&&$selects()-$start===$userQueries+1,'personal language and club configuration share one query');
$check($text('Wiederholung und Ausnahmedaten')==='Recurrence and exception dates'&&$text('Diese Uhrzeit ist bei der Zeitumstellung doppeldeutig. Bitte eine eindeutige Uhrzeit wählen.')==='This time is ambiguous at the daylight saving change. Choose an unambiguous time.','personal language includes series controls and original civil-time rejection');
$check(CalendarMessages::format('Fassung {version}',['version'=>'Original {count} <&>🙂'],$text)==='Version Original {count} <&>🙂','declared formatting does not recursively interpret original parameters');
$invite=new \Kulturhus\Verein\CalendarInvitations($db,'own-list-admin',$registry);$preview=$invite->preview($event,['members'],[],'Einladung: '.$data['title'],'Original Nachricht <&>🙂');$catalog->select('de');$check($invite->preview($event,['members'],[],'Einladung: '.$data['title'],'Original Nachricht <&>🙂')===$preview,'personal interface language never changes invitation body recipient names original subject or confirmation fingerprint');
$pack=(new \Kulturhus\Native\Language\Settings($db,$access))->state();$config=$pack['config'];$config['languages'][1]=['code'=>'en','label'=>'English','enabled'=>false,'fallback'=>'de','messages'=>[ManagerMessages::key('Ausnahmedaten')=>'Exceptions <em data-own-pack>reviewed</em>']];(new \Kulturhus\Native\Language\Settings($db,$access))->save($config,$pack['version']);
if(getenv('DVM_CALENDAR_INTERFACE_BROWSER')==='1'){
 require __DIR__.'/support/free-list-interface-browser-fixture.php';$fixture=ownFreeListInterfaceBrowser($db,['event'=>$event,'series'=>$series,'contacts'=>$contacts,'original'=>$data,'preview'=>$preview]);
 $technical=['native_auth_sessions','native_auth_limits','native_language_preferences'];$mutable=['appointments','appointment_attendees','appointment_series','appointment_series_occurrences','appointment_series_intents','audit_events'];$tables=array_values(array_diff($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN),$technical,$mutable));$before=ownOriginalDatabaseHash($db,$tables);$priorFolders=$db->query('SELECT id FROM document_folders')->fetchAll(PDO::FETCH_COLUMN);$seedHashes=[];foreach($mutable as$table)$seedHashes[$table]=ownOriginalDatabaseHash($db,[$table],null,true);$seedIds=[];foreach($mutable as$table){$key=match($table){'appointments','appointment_series'=>'id','appointment_attendees'=>'appointment_id','appointment_series_occurrences','appointment_series_intents'=>'series_id',default=>'sequence'};$seedIds[$table]=[$key,$db->query('SELECT DISTINCT `'.$key.'` FROM `'.$table.'`')->fetchAll(PDO::FETCH_COLUMN)];}$original=$registry->appointment($event);$seriesOriginal=$registry->appointmentSeries($series);$keys=[];foreach(['auth','private']as$key)$keys[$key]=hash_file('sha256',$fixture['input']['root'].'/'.$key.'.key');
 try{$p=proc_open(['node',__DIR__.'/calendar-interface-browser.mjs'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$pipes);fwrite($pipes[0],json_encode($fixture['input'],JSON_THROW_ON_ERROR));fclose($pipes[0]);if(proc_close($p)!==0)throw new RuntimeException('Actual calendar interface browser failed.');}
 finally{foreach($fixture['servers']as[$p,$log]){proc_terminate($p);proc_close($p);fclose($log);}}
 $created=Db::run($db,"SELECT * FROM appointments WHERE title LIKE 'Own browser calendar %' ORDER BY title")->fetchAll();$createdIds=array_column($created,'id');$newBindings=[];$newFolderIds=[];
 foreach($created as$row){$binding=Db::run($db,"SELECT * FROM document_sources WHERE club_id=? AND source_type='appointment' AND source_id=?",[$row['club_id'],$row['id']])->fetch();if(!$binding)throw new RuntimeException('Created appointment document binding missing.');$newBindings[]=$binding;$newFolderIds[]=$binding['folder_id'];}
 $check(count($newBindings)===8&&count(array_unique($newFolderIds))===8&&!array_intersect($newFolderIds,$priorFolders),'eight conscious new appointment saves create exactly eight new document source folders');
 foreach($created as$i=>$row)$check($newBindings[$i]['label']===$row['title']&&$newBindings[$i]['document_date']==='2028-06-01'&&$newBindings[$i]['scope']==='orga'&&(int)$newBindings[$i]['available']===1,'new appointment document metadata retains its exact original title date and scope');
 $filter=static function(string $table)use($createdIds,$newFolderIds):array{if($table==='document_sources')return [" WHERE NOT (club_id='own-list-club' AND source_type='appointment' AND source_id IN (".implode(',',array_fill(0,count($createdIds),'?')).'))',$createdIds];if($table==='document_folders')return [' WHERE id NOT IN ('.implode(',',array_fill(0,count($newFolderIds),'?')).')',$newFolderIds];return ['',[]];};
 $check(ownOriginalDatabaseHash($db,$tables,$filter)===$before,'all earlier contact membership finance inventory document communication rights and schema originals stay exact alongside the eight consciously created appointment bindings');$check($registry->appointment($event)===$original&&$registry->appointmentSeries($series)===$seriesOriginal,'every original appointment response protected occurrence series template and history stays exact');
 foreach($seedIds as$table=>[$key,$ids]){$filter=static fn(string $name):array=>$ids?[' WHERE `'.$key.'` IN ('.implode(',',array_fill(0,count($ids),'?')).')',$ids]:[' WHERE 0=1',[]];$check(ownOriginalDatabaseHash($db,[$table],$filter,true)===$seedHashes[$table],'all complete seeded calendar and audit originals remain exact '.$table);}

 $check(count($created)===8&&count(array_filter($created,static fn(array $r):bool=>$r['starts_at']==='2028-06-01T16:00:00Z'&&$r['ends_at']==='2028-06-01T18:00:00Z'&&$r['description']==='Original Nachricht <&>🙂'))===8,'eight real forms in both languages and dispatchers retain identical Berlin-to-UTC times and original text');
 foreach($keys as$key=>$hash)$check(hash_file('sha256',$fixture['input']['root'].'/'.$key.'.key')===$hash,'original private '.$key.' key remains exact');
 $check((int)$db->query('SELECT COUNT(*) FROM calendar_invitation_deliveries')->fetchColumn()===0&&(int)$db->query('SELECT COUNT(*) FROM native_delivery_jobs')->fetchColumn()===0&&(int)$db->query('SELECT COUNT(*) FROM calendar_prints')->fetchColumn()===0,'reviewing and correcting actual forms creates no delivery or print order');
}
echo json_encode(['suite'=>'native-calendar-interface','checks'=>$n,'external_actions'=>0],JSON_THROW_ON_ERROR)."\n";
