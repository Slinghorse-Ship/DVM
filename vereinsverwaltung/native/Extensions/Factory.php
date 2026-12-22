<?php declare(strict_types=1);
namespace Kulturhus\Native\Extensions;
final class Factory
{
    public static function manager(\PDO $db,string $actor,bool $session=true): Manager
    {
        $guard=null;
        if($session&&PHP_SAPI!=='cli'){
            if(!is_string($_SESSION['auth_token']??null))throw new \DomainException('Native Anmeldung erforderlich.');
            $guard=\Kulturhus\Native\Integration\ManagerBridge::sessionGuard($db,$actor,$_SESSION['auth_token']);
        }
        return new Manager($db,new Access($db,$actor,$guard),Runtime::catalog());
    }
}
