<?php declare(strict_types=1);
namespace Kulturhus\Native\Chat;

use DomainException;
use PDO;
use Kulturhus\Native\Shared\{Access,Db};

/** Count and select only the current participant's own small conversation page. */
final class Catalogue
{
    private const THREADS=' FROM native_chat_threads t JOIN native_chat_people p ON p.club_id=t.club_id AND p.thread_id=t.id';
    private const SCOPE='t.club_id=? AND p.actor_id=?';
    private const UNREAD='m.club_id=t.club_id AND m.thread_id=t.id AND m.seq>p.last_read AND m.actor_id<>p.actor_id';

    public static function state(array $query):array
    {
        $text=$query['chat_query']??'';$filter=$query['chat_filter']??'all';$page=$query['chat_page']??1;$open=$query['chat_rooms']??'0';
        if(!is_string($text)||!preg_match('//u',$text)||mb_strlen($text)>200||preg_match('/[\x00-\x1f\x7f]/',$text))throw new DomainException('Unterhaltungssuche prüfen.');
        if(!in_array($filter,['all','unread'],true)||!in_array($open,['0','1'],true))throw new DomainException('Unterhaltungsfilter prüfen.');
        if((!is_int($page)&&!is_string($page))||!preg_match('/\A[1-9][0-9]{0,6}\z/D',(string)$page)||(int)$page>1000000)throw new DomainException('Unterhaltungsseite prüfen.');
        return ['chat_query'=>trim($text),'chat_filter'=>$filter,'chat_page'=>(int)$page,'chat_rooms'=>$open];
    }

    /** Only the current participant's total, without loading conversations or devices. */
    public static function badge(PDO $db,Access $access):array
    {
        $actor=$access->require('chat','read');
        return ['actor_id'=>$actor['id'],'unread_total'=>self::unreadCount($db,$actor)];
    }

    private static function unreadCount(PDO $db,array $actor):int
    {
        return (int)Db::run($db,'SELECT COUNT(*)'.self::THREADS.' JOIN native_chat_messages m ON '.self::UNREAD.' WHERE '.self::SCOPE,
            [$actor['club_id'],$actor['id']])->fetchColumn();
    }

    public static function page(PDO $db,Access $access,array $query=[]):array
    {
        $actor=$access->require('chat','read');$state=self::state($query);
        $from=self::THREADS;$scope=self::SCOPE;$unread=self::UNREAD;
        $args=[$actor['club_id'],$actor['id']];
        $where=$scope;
        if($state['chat_query']!==''){$where.=" AND t.title COLLATE utf8mb4_unicode_ci LIKE ? ESCAPE '!'";$args[]='%'.str_replace(['!','%','_'],['!!','!%','!_'],$state['chat_query']).'%';}
        if($state['chat_filter']==='unread')$where.=' AND EXISTS(SELECT 1 FROM native_chat_messages m WHERE '.$unread.')';
        // The badge always covers all rooms even when the page is filtered.
        $counts=Db::run($db,'SELECT COUNT(*) AS total,(SELECT COUNT(*)'.$from.' JOIN native_chat_messages m ON '
            .$unread.' WHERE '.$scope.') AS badge'.$from.' WHERE '.$where,[$actor['club_id'],$actor['id'],...$args])->fetch();
        $unreadTotal=(int)$counts['badge'];
        $total=(int)$counts['total'];
        $pages=max(1,(int)ceil($total/6));
        $page=min($state['chat_page'],$pages);
        $rows=$total?Db::run($db,'SELECT t.id,t.title,t.owner_id,t.version,t.updated_at,p.last_read,(SELECT COUNT(*) FROM native_chat_messages m WHERE '.$unread.') unread'.$from.' WHERE '.$where.' ORDER BY t.updated_at DESC,t.id LIMIT 6 OFFSET '.(($page-1)*6),$args)->fetchAll(PDO::FETCH_ASSOC):[];
        return array_replace($state,['chat_page'=>$page,'total'=>$total,'pages'=>$pages,'rows'=>$rows,'unread_total'=>$unreadTotal]);
    }
}
