<?php declare(strict_types=1);

use Kulturhus\Native\Integration\{ProductionSite, WebsitePageAccess};
use Kulturhus\Native\Shared\Db;
use Kulturhus\Native\TestSupport;
use Kulturhus\Verein\Database;

// Run within native-public-router's disposable manager/native schema.
(static function (PDO $db, string $club, string $nativeClub, string $root, callable $check): void {
    $config = TestSupport::config();
    $connection = Database::connect('mysql:host=127.0.0.1;port=13371;dbname='.$config['database'].';charset=utf8mb4',
        $config['username'], $config['password']);
    $id = ProductionSite::publicActor($club);
    Db::run($db, 'INSERT INTO native_users(id,club_id,name) VALUES(?,?,?)', [$id,$nativeClub,'Anonymous fixture']);
    $grant = static fn() => Db::run($db, "INSERT INTO native_grants(actor_id,module,capability) VALUES(?,'website','read')", [$id]);
    $grant();
    $previous = [];
    $globals = [$_SERVER, $_GET, $_POST];
    try {
        foreach (['VEREIN_PRIVATE_ROOT'=>$root,'VEREIN_DATABASE'=>'disabled','VEREIN_AUTH'=>'native',
            'KH_NATIVE_MANAGER'=>'1','VEREIN_ALLOWED_HOSTS'=>'assets.example.invalid','VEREIN_CLUB'=>$club,
            'VEREIN_PUBLIC_URL'=>'https://assets.example.invalid','KULTURHUS_LOCAL_DEMO'=>'0',
            'VEREIN_MODE'=>'production','KH_NATIVE_MANAGER_MEDIA_ROOT'=>$root.'/media'] as $name=>$value) {
            $previous[$name] = getenv($name);
            putenv($name.'='.$value);
        }
        $_SERVER['HTTPS']='on';
        $_SERVER['HTTP_HOST']='assets.example.invalid';
        $_SERVER['REMOTE_ADDR']='127.0.0.1';
        $_GET = $_POST = [];
        $request = static function (PDO $source, string $uri='/', string $method='GET') use ($check): array {
            $_SERVER['REQUEST_METHOD']=$method;
            $_SERVER['REQUEST_URI']=$uri;
            header_remove();
            http_response_code(200);
            ob_start();
            try {
                ProductionSite::serve($source);
                $check(!$source->inTransaction(), 'public response releases database locks');
                return [http_response_code(), ob_get_contents()];
            } finally { ob_end_clean(); }
        };
        [$status,$body] = $request($connection);
        $check($status===200 && str_contains(html_entity_decode($body),'Öffentliches Kulturhus')
            && !str_contains($body,'Privater Entwurf'), 'public read-only homepage '.$status);
        $check($request($db)===[$status,$body], 'anonymous homepage matches original renderer');
        $check($request($connection,'/','HEAD')===[200,''], 'HEAD has no body');
        $check($request($connection,'/aktuelles/')===$request($db,'/aktuelles/'), 'news responses match');
        Db::run($db, "DELETE FROM native_grants WHERE actor_id=? AND module='website' AND capability='read'", [$id]);
        $check($request($connection)[0]===403, 'grant revocation applies even on cached homepage');
        $grant();
        $check($request($connection)[0]===200, 'restored grant visible on next request');
        Db::run($db, 'UPDATE native_users SET active=0 WHERE id=?', [$id]);
        $check($request($connection)[0]===403, 'disabled public actor rejected on next request');
        Db::run($db, 'UPDATE native_users SET active=1,club_id=? WHERE id=?', [str_repeat('f',64),$id]);
        $check($request($connection)[0]===403, 'public actor of another club rejected');
        Db::run($db, 'UPDATE native_users SET club_id=? WHERE id=?', [$nativeClub,$id]);
        foreach ([$db,$connection] as $source) {
            $scope=WebsitePageAccess::begin($source,$club,$id);
            try {
                $check($scope->club()===$nativeClub,'CMS read grant is bound to the correct club');
                $writeRejected=false;
                try { Db::run($source,'UPDATE native_users SET active=active WHERE id=?',[$id]); }
                catch (PDOException $error) { $writeRejected=(int)($error->errorInfo[1]??0)===1792; }
                $check($writeRejected,'SQL prevents writes during the CMS read');
            } finally { $scope->finish(); }
            $check(!$source->inTransaction() && WebsitePageAccess::snapshot($source)===null,'read scope has ended');
            $other=WebsitePageAccess::begin($source,$club,$id);
            try {
                try { $scope->user(); $check(false,'expired CMS reader'); } catch (DomainException) {}
                $check($other->user()['id']===$id,'fresh read can reuse the connection');
            } finally { $other->finish(); }
            $source->beginTransaction();
            try {
                try { WebsitePageAccess::begin($source,$club,$id); $check(false,'cannot join an existing transaction'); } catch (LogicException) {}
                $check($source->inTransaction(),'the caller retains its transaction');
            } finally { $source->rollBack(); }
        }
        $connection->beginPageRead();
        $reader = new WebsitePageAccess($connection,$club);
        $selects = static fn() => (int)$connection->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
        $before = $selects();
        $reader->require('website','read');
        $check($reader->club()===$nativeClub && $reader->user()['id']===$id && $selects()-$before===1,
            'one club-specific actor and read grant query per page');
        try { $reader->require('website','edit'); $check(false,'read never grants edit'); } catch (DomainException) {}
        $connection->rollBack();
        $connection->beginPageRead();
        try { $reader->user(); $check(false,'reader cannot outlive its transaction'); } catch (DomainException) {}
        $connection->rollBack();
        foreach (['/mitglied-werden','/site/mitglied-werden','/newsletter','/api/v1','/account'] as $uri) {
            $check(!WebsitePageAccess::supports($uri,'GET'), 'excluded route '.$uri);
        }
        $check(!WebsitePageAccess::supports('/','POST'), 'POST excluded');
    } finally {
        if ($connection->inTransaction()) $connection->rollBack();
        foreach ($previous as $name=>$value) putenv($value===false ? $name : $name.'='.$value);
        [$_SERVER,$_GET,$_POST]=$globals;
    }
})($db,$club,$nativeClub,$root,$check);
