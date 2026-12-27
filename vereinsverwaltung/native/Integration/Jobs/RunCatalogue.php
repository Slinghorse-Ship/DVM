<?php declare(strict_types=1);
namespace Kulturhus\Native\Integration\Jobs;
use PDO;
use DomainException;
use Kulturhus\Native\Shared\{Access,Db};
use Kulturhus\Native\Integration\ManagerClub;

/** Read-only, counted pages of the current club's existing operational originals. */
final class RunCatalogue
{
    public const SIZE=6;
    public const STATES=['all'=>'Alle Läufe','review'=>'Prüfen','running'=>'Laufend','completed'=>'Abgeschlossen','failed'=>'Fehlgeschlagen'];
    private const STALE="status='running' AND started_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 15 MINUTE)";
    public const REVIEW="status IN ('needs_review','failed') OR (".self::STALE.")";

    public static function page(PDO $db,Access $access,array $query=[]):array
    {
        $club=$access->require('website','manage')['club_id'];
        $state=$query['worker_state']??'all';$raw=$query['worker_page']??'1';
        if(!is_string($state)||!isset(self::STATES[$state])||(!is_int($raw)&&!is_string($raw))||!preg_match('/\A[1-9][0-9]{0,6}\z/D',(string)$raw)||(int)$raw>1000000)
            throw new DomainException('Status und Seite der Hintergrundläufe prüfen.');
        if(ManagerClub::id($db,$club)===null)
            return ['rows'=>[],'total'=>0,'all_total'=>0,'review_total'=>0,'page'=>1,'pages'=>1,'state'=>$state];

        $condition=match($state){
            'review'=>self::REVIEW,
            'running'=>"status='running' AND started_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 15 MINUTE)",
            'completed'=>"status='completed'",
            'failed'=>"status='failed'",
            default=>'1',
        };
        $count=match($state){'all'=>'COUNT(*)','review'=>'SUM('.self::REVIEW.')',default=>"SUM($condition)"};
        $page=(int)$raw;
        // Count and load the six visible results at the same instant, including
        // the 15-minute boundary. Only repeat for an out-of-range bookmark.
        do{
            $offset=($page-1)*self::SIZE;
            $result=Db::run($db,"SELECT totals.*,visible.* FROM (
                    SELECT COUNT(*) AS all_total,$count AS total,SUM(".self::REVIEW.") AS review_total
                    FROM native_worker_runs WHERE club_id=?
                ) totals LEFT JOIN (
                    SELECT id,status,modes_json,summary_json,started_at,finished_at,(".self::STALE.") AS stale
                    FROM native_worker_runs WHERE club_id=? AND ($condition)
                    ORDER BY started_at DESC,id DESC LIMIT ".self::SIZE." OFFSET $offset
                ) visible ON TRUE ORDER BY visible.started_at DESC,visible.id DESC",[$club,$club])->fetchAll(PDO::FETCH_ASSOC);
            $total=(int)$result[0]['total'];
            $pages=max(1,(int)ceil($total/self::SIZE));
            if($page<=$pages||!$total)break;
            $page=$pages;
        }while(true);
        $all=(int)$result[0]['all_total'];$review=(int)$result[0]['review_total'];
        $rows=[];
        foreach($result as $row){
            if($row['id']===null)continue;
            unset($row['total'],$row['all_total'],$row['review_total']);
            $rows[]=$row;
        }
        return ['rows'=>$rows,'total'=>$total,'all_total'=>$all,'review_total'=>$review,
            'page'=>min($page,$pages),'pages'=>$pages,'state'=>$state];
    }
}
