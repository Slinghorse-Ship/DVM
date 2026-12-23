<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use PDO;
use DomainException;

/** Explicit personal authority; general member/finance/settings roles never imply a board office. */
final class BoardAccess
{
    public static function superuser(PDO $db,string $actor): bool
    {
        try{$a=Permissions::actor($db,$actor);return $a['role']!=='editor'&&(bool)($a['is_superuser']??false);}
        catch(DomainException){return false;}
    }
    /** @return array{array,bool} Current actor and board eligibility for this check only. */
    public static function resolve(PDO $db,string $actor):array
    {
        $current=Permissions::actor($db,$actor);
        return [$current,self::eligible($db,$current)];
    }
    public static function allowed(PDO $db,string $actor): bool
    {
        try{return self::resolve($db,$actor)[1];}
        catch(DomainException){return false;}
    }
    private static function eligible(PDO $db,array $a):bool
    {
        if($a['role']==='editor')return false;
        return (bool)($a['is_superuser']??false) || Permissions::boardMember($db,$a['club_id'],$a['id']);
    }
    public static function require(PDO $db,string $actor): array
    {
        try{$a=Permissions::actor($db,$actor);}catch(DomainException){$a=null;}
        if(!$a||!self::eligible($db,$a))throw new DomainException('Dieser Bereich ist nur für den aktuellen Vorstand und Superuser freigegeben.');
        return $a;
    }
}
