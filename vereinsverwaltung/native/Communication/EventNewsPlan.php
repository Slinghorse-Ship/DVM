<?php
declare(strict_types=1);
namespace Kulturhus\Native\Communication;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Kulturhus\Native\Shared\{Access,Db,Identity};

/** A read-only view over the same publications as the event worker. */
final class EventNewsPlan
{
    public static function rows(PDO $db,Access $access,?array $month=null,?DateTimeImmutable $now=null,?string $only=null):array
    {
        $club=$access->require('social','read')['club_id'];
        try{$access->require('website','read');}catch(\DomainException){return [];}
        $zone=new DateTimeZone('Europe/Berlin');
        $utc=new DateTimeZone('UTC');
        $now=($now??new DateTimeImmutable())->setTimezone($zone);
        $args=[$club,$now->setTimezone($utc)->format('Y-m-d H:i:s')];
        $sql="SELECT e.page_id,e.starts_at,e.changed_at,s.slot,n.event_start,n.status,n.created_at,n.remote_id,
                     r.payload_json, cfg.enabled
              FROM khcms_events e
              JOIN (SELECT 'd0' slot UNION ALL SELECT 'd7') s ON 1=1
              LEFT JOIN native_stadtland_event_news n ON n.club_id=e.club_id AND n.page_id=e.page_id AND n.slot=s.slot
              LEFT JOIN native_social_event_preparation_settings cfg ON cfg.club_id=e.club_id
              JOIN khcms_revisions r ON r.club_id=e.club_id AND r.page_id=e.page_id AND r.revision=COALESCE(n.revision,e.revision)
              WHERE e.club_id=? AND (n.page_id IS NOT NULL OR (e.starts_at>? AND e.is_notice=0 AND e.status='scheduled'
                AND EXISTS (SELECT 1 FROM native_event_sources src WHERE src.club_id=e.club_id AND src.page_id=e.page_id
                  AND src.state='active' AND src.source IN ('facebook','eventbrite'))))";
        if($only!==null){
            $sql.=" AND e.page_id=? AND s.slot=?";
            array_push($args,substr($only,0,32),substr($only,32));
        }
        if($month){
            $sql.=" AND COALESCE(n.event_start,e.starts_at)>=? AND COALESCE(n.event_start,e.starts_at)<?";
            array_push($args,$month['start']->setTimezone($utc)->format('Y-m-d H:i:s'),$month['end']->modify('+7 days')->setTimezone($utc)->format('Y-m-d H:i:s'));
        }
        $origin=Identity::forClub($db,$club)['origin'];
        $rows=[];
        foreach(Db::run($db,$sql,$args)->fetchAll() as $r){
            $slot=$r['slot'];
            $start=(new DateTimeImmutable($r['event_start']??$r['starts_at'],$utc))->setTimezone($zone);
            $at=$slot==='d7'?$start->modify('-7 days')->setTime(18,0):EventNews::todayAt($start);
            if(!$r['status']&&($at>=$start||$at->format('Y-m-d')<$now->format('Y-m-d')))continue;
            if($month&&($at<$month['start']||$at>=$month['end']))continue;
            $page=json_decode($r['payload_json'],true,64,JSON_THROW_ON_ERROR);
            $status=match($r['status']){'sent','existing'=>'sent','checking','editing1','editing2','editing3','switch1','switch2','switch3'=>'processing','review','retire_review'=>'uncertain','retiring1','retiring2','retiring3'=>'processing','replaced','expired'=>'cancelled',default=>$r['enabled']?'pending':'paused'};
            try{$copy=EventNews::message($page,$origin,$slot);}
            catch(\DomainException){$copy=null;}
            if((!$copy||empty($page['media_ids'][0]))&&$status==='pending')$status='failed';
            $id=$r['page_id'].$slot;
            $title=($slot==='d7'?'In 7 Tagen':'Heute').' · '.$page['title'];
            $rows[$id]=['module'=>'social','kind'=>'news','transport'=>'event_news','channel'=>'stadtlandfunk','channels'=>['stadtlandfunk'],
                'step'=>'publication','phase'=>'publication','needs_approval'=>false,'id'=>$id,'item_id'=>null,'target_item_id'=>null,'image_id'=>null,
                'news_state'=>match($r['status']){
                    'expired'=>'Nach Veranstaltungsende entfernt','replaced'=>'Erinnerung entfernt','retiring1','retiring2','retiring3'=>'Entfernung wird geprüft',
                    'retire_review'=>'Entfernung der News prüfen',default=>null},
                'status'=>$status,'day'=>$at->format('Y-m-d'),'datetime'=>$at->format(DATE_ATOM),'time'=>$at->format('H:i T'),
                'due_at'=>$at->setTimezone($utc)->format('Y-m-d H:i:s'),'updated_at'=>$r['created_at']??$r['changed_at'],
                'title'=>$title,'title_missing'=>false,'copy'=>$copy,'remote_id'=>$r['remote_id'],
                'preview'=>'/social-image/'.$r['page_id'].'/news-'.$slot,'snapshot'=>$only?$page:null];
        }
        return $rows;
    }

    public static function preview(PDO $db,Access $access,string $root,string $page,string $variant):string
    {
        if(!preg_match('/\A[a-f0-9]{32}\z/D',$page)||!preg_match('/\Anews-(d0|d7)(-thumb)?\z/D',$variant,$m))throw new \DomainException('News-Bild prüfen.');
        $key=$page.$m[1];
        $row=self::rows($db,$access,null,null,$key)[$key]??null;
        if(!$row)throw new \DomainException('News nicht verfügbar.',404);
        $im=StadtLandImage::canvas($db,$access,$root,$row['snapshot'],$m[1]);
        if(isset($m[2]))$im=imagescale($im,360,240);
        ob_start();
        try{imagejpeg($im,null,isset($m[2])?85:94);return ob_get_contents();}finally{ob_end_clean();}
    }
}
