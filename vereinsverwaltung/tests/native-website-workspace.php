<?php declare(strict_types=1);
require dirname(__DIR__).'/native/bootstrap.php';
use Kulturhus\Native\TestSupport;
use Kulturhus\Native\Shared\{Access,Db};
use Kulturhus\Native\Cms\{Schema,Pages,DataModel};
use Kulturhus\Native\Web\{WebsiteWorkspace,Manager};
use Kulturhus\Native\Integration\{EmbeddedManager,Routes};
if(!in_array(TestSupport::config()['label']??'',['website-workspace','native-website-workspace'],true))throw new RuntimeException('Eigene Website-Workspace-Fixture erforderlich.');
$db=TestSupport::db();if(getenv('DVM_WEBSITE_WORKSPACE_BROWSER')==='1'){require_once dirname(__DIR__).'/src/bootstrap.php';\Kulturhus\Native\Installer\SchemaRegistry::install($db);}TestSupport::seed($db);Schema::install($db);
$suffix=bin2hex(random_bytes(6));$club='workspace-'.$suffix;
foreach(['admin','reader'] as $role){$id=$role.'-'.$suffix;Db::run($db,'INSERT INTO native_users(id,club_id,name) VALUES(?,?,?)',[$id,$club,$role]);foreach($role==='admin'?['read','edit','publish','manage']:['read'] as $cap)Db::run($db,"INSERT INTO native_grants(actor_id,module,capability) VALUES(?,'website',?)",[$id,$cap]);}
$access=new Access($db,'admin-'.$suffix);$reader=new Access($db,'reader-'.$suffix);$pages=new Pages($db,$access);$model=new DataModel($db,$access);$passed=0;
$check=static function(bool $ok,string $label)use(&$passed):void{if(!$ok)throw new RuntimeException($label);$passed++;};
$reject=static function(callable $fn,string $label)use($check):void{try{$fn();$check(false,$label);}catch(InvalidArgumentException){$check(true,$label);}};
$dom=static function(string $html):DOMXPath{$d=new DOMDocument();@$d->loadHTML('<?xml encoding="utf-8">'.$html,LIBXML_NONET);return new DOMXPath($d);};
$rows=[];for($i=0;$i<28;$i++)$rows[]=$pages->save(['title'=>sprintf('Seite %02d',$i),'slug'=>'seite-'.$i,'body'=>$i===3?'Kultur ÄÖÜ 🎶 <img src=x onerror=alert(1)>':'Fester Inhalt','template'=>'standard','nav_visible'=>false]);
$rows[0]=$pages->publish($rows[0]['id'],1);$rows[1]=$pages->publish($rows[1]['id'],1);$rows[1]=$pages->save(array_replace($rows[1],['title'=>'Geänderter Entwurf']),$rows[1]['version']);
$model->saveTemplate(['key'=>'own_standard','label'=>'Eigene Seite','renderer'=>'standard','fields'=>[]]);$custom=$pages->save(['title'=>'Eigene Inhaltsvorlage','slug'=>'own-standard','template'=>'own_standard']);
$model->saveTemplate(['key'=>'own_event','label'=>'Eigener Termin','renderer'=>'event','fields'=>[]]);
$future=$pages->save(['title'=>'Spätes Konzert','slug'=>'late-event','template'=>'event','event_start'=>'2099-10-08T20:00','event_location'=>'Saal']);
$past=$pages->save(['title'=>'Früheres Fest','slug'=>'past-event','template'=>'event','event_start'=>'2001-04-03T18:00']);
$open=$pages->save(['title'=>'Termin in Planung','slug'=>'open-event','template'=>'event']);
$early=$pages->save(['title'=>'Frühes Konzert','slug'=>'early-event','template'=>'own_event','event_start'=>'2099-03-03T18:00']);
$pages->save(['title'=>'Nachricht','slug'=>'aktuelles/nachricht','template'=>'news','news_date'=>'2026-10-08']);$pages->save(['title'=>'Fotoalbum','slug'=>'galerie/album','template'=>'gallery']);
$workspace=new WebsiteWorkspace($db,$access,'test-csrf');$html=$workspace->pages();$x=$dom($html);
$check($x->query('//tbody/tr')->length===25,'Seitenliste begrenzt erste Ergebnisseite');
$check($x->query('//input[@name="operation"]')->length===0&&$x->query('//*[@data-richtext-surface]')->length===0,'Liste öffnet keinen leeren Editor und enthält keine Mutation');
$check($x->query('//form[@method="get"]')->length===1,'Filter sind GET');
$check(str_contains($html,'item=new'),'Neue Seite erfordert ausdrücklichen Link');
$check(str_contains($html,'29 Seiten gefunden'),'Nur Standardrenderer einschließlich eigener Vorlage');
$check($dom($workspace->pages(['page'=>'2']))->query('//tbody/tr')->length===4,'Zweite Ergebnisseite ohne doppelte Reihen');
$check($dom($workspace->pages(['q'=>'äöü']))->query('//tbody/tr')->length===1,'Suche ist Unicode-case-insensitiv');
$check($dom($workspace->pages(['q'=>'<img src=x onerror=alert(1)>']))->query('//img|//script')->length===0,'Suchtext wird nicht als HTML ausgeführt');
$check($dom($workspace->pages(['status'=>'published']))->query('//tbody/tr')->length===2,'Veröffentlichungsfilter umfasst öffentliche Inhalte mit Entwurf');
$check($dom($workspace->pages(['status'=>'changed']))->query('//tbody/tr')->length===1,'Entwurfsänderungen getrennt gefiltert');
$check($dom($workspace->pages(['status'=>'draft']))->query('//tbody/tr')->length===25,'Unveröffentlichte Seiten werden separat paginiert');
$check(str_contains($workspace->pages(['q'=>'unauffindbar']),'Keine passenden Seiten'),'Leere Suche besitzt verständlichen Zustand');
$check($dom($workspace->events())->query('//tbody/tr')->length===3,'Aktuelle Termine schließen offene Daten und eigenen Eventrenderer ein');
$check($dom($workspace->events(['period'=>'archive']))->query('//tbody/tr')->length===1,'Archiv trennt vergangene Termine');
$check($dom($workspace->events(['period'=>'all']))->query('//tbody/tr')->length===4,'Alle Termine unabhängig vom Alter');
$years=$dom($workspace->events(['period'=>'all','year'=>'2099']));$check($years->query('//tbody/tr')->length===2&&$years->query('//option[@value="2099" and @selected]')->length===1,'Jahresfilter bleibt gewählt und berücksichtigt eigene Vorlagen');
$check($years->query('//tbody/tr')->item(0)->getAttribute('data-website-row')===$early['id'],'Termin aufsteigend sortiert');
$check($dom($workspace->events(['period'=>'all','sort'=>'date_desc']))->query('//tbody/tr')->item(0)->getAttribute('data-website-row')===$future['id'],'Absteigende Sortierung hält Termine ohne Datum am Ende');
$check(str_contains($workspace->events(['q'=>'Saal']),'1 Veranstaltungen gefunden'),'Veranstaltungsort durchsuchbar');
$check($dom($workspace->events())->query('//form[.//input[@name="operation" and @value="eventbrite-sync"] and .//input[@name="csrf"]]')->length===1,'Eventbrite-Abgleich benötigt geschütztes Operatorformular');$check($dom((new WebsiteWorkspace($db,$reader,'csrf'))->events())->query('//input[@name="operation" and @value="eventbrite-sync"]')->length===0,'Eventbrite-Abgleich für Lesekonto nicht angeboten');
foreach([['q'=>[]],['q'=>str_repeat('a',121)],['status'=>'any'],['sort'=>'sql'],['page'=>'0'],['page'=>'9999999'],['q'=>"x\0y"]] as $bad)$reject(fn()=>$workspace->pages($bad),'Ungültiger Seitenfilter wird abgelehnt');
foreach([['year'=>'12'],['year'=>[]],['period'=>'any']] as $bad)$reject(fn()=>$workspace->events($bad),'Ungültiger Veranstaltungsfilter wird abgelehnt');
$readHtml=(new WebsiteWorkspace($db,$reader))->pages();$check(!str_contains($readHtml,'item=new')&&!str_contains($readHtml,'>Bearbeiten<'),'Leserechte zeigen keine Neuanlage oder Bearbeitungsaktion');
$overview=$workspace->overview();$check(str_contains($overview,'<strong>35</strong> Inhalte')&&$dom($overview)->query('//a[contains(@class,"website-overview-card")]')->length===5,'Übersicht fasst vorhandene Inhalte in fünf Bereichen zusammen');
$check(!str_contains((new WebsiteWorkspace($db,new Access($db,'outsider')))->overview(),'Spätes Konzert'),'Vereinsgrenze bleibt erhalten');
$galleryRoot=$pages->save(['title'=>'Gallery landing page','template'=>'gallery','slug'=>'galerie']);
$recent=$dom($workspace->overview())->query('//ul[@class="website-recent"]//a[.="Gallery landing page"]');
$check($recent->length===1&&$recent->item(0)->getAttribute('href')==='/?view=media','gallery root opens list without album ID');
foreach([''=>'overview','overview'=>'overview','pages'=>'website','navigation'=>'navigation','events'=>'events','news'=>'news','gallery'=>'media','technical'=>'model'] as $tab=>$view)$check(Routes::view(['view'=>'website','tab'=>$tab])===$view,'Eigenständiges Routing '.$tab);
$query=[];parse_str(parse_url(Routes::translate('/?view=events&period=archive&year=2001&q=Kultur&sort=date_desc&page=2'),PHP_URL_QUERY),$query);$check($query===['view'=>'website','tab'=>'events','q'=>'Kultur','period'=>'archive','year'=>'2001','sort'=>'date_desc','page'=>'2'],'Filter bleiben beim Integrationslink erhalten');
$testManager = new Manager($db, $access, sys_get_temp_dir(), 'test-csrf', false, true);
$standalone = $dom($testManager->main('overview'));
$contentOnly = $dom($testManager->main('overview', embedded: true));
$check($standalone->query('//nav[@class="sidebar"]')->length === 1
    && $contentOnly->query('//nav[@class="sidebar"]')->length === 0, 'Nur die eigenständige Redaktion baut die Seitenleiste auf');
$check($standalone->query('//*[@id="content"]//a')->length === $contentOnly->query('//*[@id="content"]//a')->length
    && $contentOnly->query('//*[@id="content"]//a')->length > 0, 'Eingebettete Übersicht erhält sämtliche Inhaltslinks');

$choiceModel = new \Kulturhus\Native\Web\ContentModel($db, $access, 'test-csrf');
$queries = static fn(): int => (int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(PDO::FETCH_NUM)[1];
$before = $queries();
$standards = $choiceModel->templateChoices('standard');
$filteredReads = $queries() - $before;
$before = $queries();
$allChoices = $choiceModel->templateChoices();
$check($filteredReads === $queries() - $before && isset($standards['own_standard'], $standards['standard'])
    && !isset($standards['own_event']) && isset($allChoices['own_event']), 'Vorlagenauswahl filtert eigene und eingebaute Vorlagen ohne Einzelabfragen');

$menuAccess = new class($db, 'admin-'.$suffix) extends Access {
    public int $calls = 0;
    public function require(string $module, string $capability): array
    {
        ++$this->calls;
        return parent::require($module, $capability);
    }
};
$groups = [['id'=>'settings','items'=>[]], ['id'=>'website','items'=>[['id'=>'website:contents'],['id'=>'website:technical']]]];
foreach ([$menuAccess, $reader] as $menuActor) {
    $menu = \Kulturhus\Native\Integration\Navigation::menu($groups, [], $menuActor);
    if ($menuActor === $menuAccess) $check($menuAccess->calls === 2, 'Menü und Suche verwenden dieselben zwei aktuellen Entscheidungen');
    $check($menu === [\Kulturhus\Native\Integration\Navigation::groups($groups, $menuActor),
        \Kulturhus\Native\Integration\Navigation::search([], $menuActor)], 'Menü und Suche entsprechen den einzelnen Rollenansichten');
}
$_GET=['q'=>'Seite 03'];$embedded=new EmbeddedManager(new Manager($db,$access,sys_get_temp_dir(),'test-csrf',false,true),$access);$view=$dom($embedded->main('website'));
$check($view->query('//form[@method="get"]//input[@name="action"]')->length===0,'GET-Filter bekommen keine native POST-Aktion');
$check($view->query('//form[@method="get" and @action="/vereinsverwaltung/"]//input[@name="view" and @value="website"]')->length===1&&$view->query('//form[@method="get"]//input[@name="tab" and @value="pages"]')->length===1,'GET-Filter behalten ursprünglichen Managerraum');
$check($view->query('//nav[@aria-label="Website verwalten"]/a')->length===9,'Vollständige Website-Tabs administrativ sichtbar');
$check($view->query('//details[contains(@class,"website-area-menu") and not(@open)]/summary[contains(.,"Seiten")]')->length===1&&$view->query('//header[@data-website-detail]')->length===1,'Inhaltsliste beginnt mit kompaktem Kopf und geschlossenem benanntem Bereichsmenü');
$readView=$dom((new EmbeddedManager(new Manager($db,$reader,sys_get_temp_dir(),'x',false,true),$reader))->main('website'));$check($readView->query('//nav[@aria-label="Website verwalten"]/a')->length===7,'Technische Verwaltung ohne Recht unsichtbar');
$check($readView->query('//details[contains(@class,"website-area-menu") and not(@open)]//nav/a')->length===7,'Kompaktes Lesemenü enthält weiterhin ausschließlich die sieben tatsächlich erlaubten Ziele');
$check($dom($embedded->main('website','new'))->query('//form[.//input[@name="operation" and @value="page-save"]]//input[@name="body_html" and @data-richtext-value]')->length===1,'Explizite Neuanlage öffnet bestehenden Seiteneditor');
$check($dom($embedded->main('events','new'))->query('//option[@value="event" and @selected]')->length===1,'Neue Veranstaltung öffnet bestehenden Editor mit Eventvorlage');
$newStandard=$dom($embedded->main('website','new'));$check($newStandard->query('//input[@name="news_date" or @name="event_start"]')->length===0,'Inhaltsseiteneditor enthält keine Nachrichten- oder Veranstaltungsfelder');
$check($newStandard->query('//*[@data-page-live]//iframe[@sandbox="allow-same-origin"]')->length===1,'Neue normale Seite zeigt ihre passive Website-Liveansicht im ursprünglichen Manager');
$check($newStandard->query('//form[.//input[@name="operation" and @value="page-save"]]//input[@name="title"]')->length===1,'Website-Liveansicht dupliziert keine originalen Formularwerte');
$check($newStandard->query('//form[.//input[@name="operation" and @value="page-save"]]//*[@data-content-section]')->length===1&&$newStandard->query('//input[@name="sections_present" and @value="1"]')->length===1,'Neue Seiten besitzen einen gemeinsamen Speicherweg für Text und Abschnitte');
$check($newStandard->query('//input[@name="slug" and not(@required)]')->length===1&&$newStandard->query('//input[@name="auto_address" and @value="1"]')->length===1,'Neue Seite benötigt keine manuell eingegebene technische Adresse');
$tickets=$dom($workspace->events(['tickets'=>'1']));$check($tickets->query('//form//input[@name="tickets" and @value="1"]')->length===1&&$tickets->query('//a[contains(@href,"tickets=1") and contains(@href,"item=")]')->length>=1,'Ticketverwaltung beginnt bei einer gefilterten Veranstaltungsauswahl');
$check(Routes::translate('/?view=events&tickets=1')==='/vereinsverwaltung/?view=website&tab=events&tickets=1'&&Routes::result(['view'=>'events','item'=>$future['id'],'tickets'=>'1'])['tickets']==='1','Direkte Ticketroute bleibt in Suchlinks und Aktionsergebnissen erhalten');
$_GET=['tickets'=>'1'];$ticketEditor=$dom($embedded->main('events',$future['id']));$check($ticketEditor->query('//input[@name="operation" and @value="page-save"]')->length===0&&str_contains($ticketEditor->document->saveHTML(),'Tickets verwalten'),'Ticketaufgabe öffnet ohne konkurrierenden Seiteneditor');$_GET=[];
$before=count($pages->list());try{(new Manager($db,$access,sys_get_temp_dir(),'test-csrf',false,true))->action('events',['csrf'=>'test-csrf','operation'=>'page-save','template'=>'standard','title'=>'Unzulässige Veranstaltung','slug'=>'denied-event','version'=>'0'],[]);$check(false,'Standardvorlage im Veranstaltungs-POST abgelehnt');}catch(DomainException){$check(count($pages->list())===$before,'Standardvorlage im Veranstaltungs-POST vor Schreibzugriff abgelehnt');}
$check($view->query('//h1')->length===1&&$view->query('//h1')->item(0)->textContent==='Website','Integrierter Websitekopf besitzt genau eine Hauptüberschrift');
$groups=[['id'=>'website','items'=>array_map(static fn(string $id):array=>['id'=>'website:'.$id,'label'=>$id],['contents','design','automation','module-settings','technical'])],['id'=>'finance','items'=>[['id'=>'finance:bank','label'=>'Bank']]]];
$groups[]=['id'=>'settings','items'=>[['id'=>'settings:club','label'=>'Verein']]];
$nativeGroups=\Kulturhus\Native\Integration\Navigation::groups($groups,$access);
$connection=$nativeGroups[2]['items'][1]??[];
$check(($connection['route']??[])===['view'=>'website','tab'=>'integrations']&&$connection['anchor']==='connections','Settings links to the provider panel');
$check(\Kulturhus\Native\Integration\Navigation::groups($groups,$reader)[2]===$groups[2],'No provider shortcut for readers');
$check(in_array($connection,\Kulturhus\Native\Integration\Navigation::search([],$access),true),'Search includes the same provider destination');$check(count($nativeGroups[0]['items'])===2&&$nativeGroups[0]['items'][1]['label']==='Felder & Vorlagen','Native Website-Sidebar enthält nur implementierte Ziele mit korrektem Techniknamen');
$check(\Kulturhus\Native\Integration\Navigation::groups($groups,$reader)[0]['items']===[['id'=>'website:contents','label'=>'contents']],'Technischer Sidebarpunkt folgt aktuellem nativen Recht');
$check($nativeGroups[1]===$groups[1],'Andere Manager-Sidebarmodule bleiben erhalten');
$search=\Kulturhus\Native\Integration\Navigation::search([['label'=>'Altgestaltung','route'=>['view'=>'website','tab'=>'design']]],$reader);$check(count($search)===6&&!in_array('technical',array_column(array_column($search,'route'),'tab'),true),'Funktionssuche listet nur implementierte erlaubte Websiteziele');
$auto=$pages->save(['title'=>'Ähre & Überall','slug'=>'','auto_address'=>'1']);$duplicate=$pages->save(['title'=>'Ähre & Überall','slug'=>'','auto_address'=>'1']);
$check($auto['slug']==='aehre-ueberall'&&$duplicate['slug']==='aehre-ueberall-2','Neue Seiten erhalten lesbare eindeutige Adressen ohne technische Pflichteingabe');
$renamed=$pages->save(array_replace($auto,['title'=>'Ein anderer Titel','auto_address'=>'1']),$auto['version']);$check($renamed['slug']===$auto['slug'],'Titeländerung erhält die bereits gespeicherte Website-Adresse');
$album=$pages->save(['title'=>'Sommer & Musik','template'=>'gallery','slug'=>'galerie/','auto_address'=>'1']);$check($album['slug']==='galerie/sommer-musik','Neue Alben erhalten ihre Galerieadresse aus dem Titel');
if(getenv('DVM_WEBSITE_WORKSPACE_BROWSER')==='1'){require __DIR__.'/support/website-workspace-browser-fixture.php';$browserResult=ownWebsiteWorkspaceBrowser($db);echo json_encode(['suite'=>'native-website-workspace-browser','result'=>$browserResult],JSON_THROW_ON_ERROR).PHP_EOL;}
echo json_encode(['passed'=>$passed,'fixture'=>'website-workspace','external_requests'=>0],JSON_THROW_ON_ERROR).PHP_EOL;
