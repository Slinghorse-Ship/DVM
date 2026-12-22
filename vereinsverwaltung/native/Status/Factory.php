<?php declare(strict_types=1);
namespace Kulturhus\Native\Status;
use Kulturhus\Native\Shared\SecretBox;
final class Factory
{
    public static function environment(\PDO $db,string $actor,?string $storage=null,bool $session=true):Environment {
        $key=(string)getenv('KH_NATIVE_PRIVATE_KEY_FILE');
        $storage??=(string)(getenv('KH_NATIVE_MANAGER_MEDIA_ROOT')?:dirname($key).'/media');
        $guard=null;
        if($session&&PHP_SAPI!=='cli'&&is_string($_SESSION['auth_token']??null)){
            $guard=\Kulturhus\Native\Integration\ManagerBridge::sessionGuard($db,$actor,$_SESSION['auth_token']);
        }
        return new Environment($db,$actor,SecretBox::fromFile($key),$storage,null,$guard);
    }
}
