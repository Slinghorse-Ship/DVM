<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use PDO;
use DomainException;
use Kulturhus\Verein\Infrastructure\Database\{MemberAccessQueue,PreparedQueries};

/** Current board-owned counted summaries; original review and consent remain in MembershipApplications. */
final class MembershipApplicationCatalogue
{
    public function __construct(private PDO $db,private string $actorId){}
    public function page(array $input=[]):array
    {
        $a=BoardAccess::require($this->db,$this->actorId);
        $status=$input['status']??'pending';$term=$input['applications_q']??'';$page=$input['applications_page']??'1';
        if(!is_string($status)||!in_array($status,['pending','accepted','rejected',''],true)||!is_string($term)||!mb_check_encoding($term,'UTF-8')||mb_strlen($term)>150||preg_match('/[\x00-\x1f\x7f]/',$term)||(!is_string($page)&&!is_int($page))||!preg_match('/\A[1-9][0-9]{0,5}\z/D',(string)$page))throw new DomainException('Suchangaben und Antragsseite prüfen.');
        $term=trim($term);$page=(int)$page;
        if(MemberAccessQueue::supported($this->db)){
            try{return $this->summaries($a['club_id'],$status,$term,$page,true);}
            catch(\PDOException $error){
                // During an upgrade, use the original columns until maintenance runs.
                if((int)($error->errorInfo[1]??0)!==1054)throw $error;
            }
        }
        return $this->summaries($a['club_id'],$status,$term,$page,false);
    }

    private function summaries(string $club,string $status,string $term,int $page,bool $indexed):array
    {
        $first="COALESCE(JSON_UNQUOTE(JSON_EXTRACT(answers,'$.first_name')),'')";
        $last="COALESCE(JSON_UNQUOTE(JSON_EXTRACT(answers,'$.last_name')),'')";
        $email="COALESCE(JSON_UNQUOTE(JSON_EXTRACT(answers,'$.email')),'')";
        $where=' WHERE club_id=?';$args=[$club];
        // MySQL CHECK restricts status to pending, accepted and rejected.
        if($status!==''){$where.=$indexed?' AND dvm_application_status=?':' AND status=?';$args[]=$status;}
        $date=$indexed?'dvm_application_date':'submitted_at';
        $total=0;
        if($term!==''){
            // Evaluate the JSON search once. Rank only matching IDs so an
            // out-of-range request can still show the last nonempty page.
            $where.=" AND LOCATE(LOWER(?),LOWER(CONCAT($first,' ',$last,CHAR(10 USING utf8mb4),$email)))>0";
            $args[]=$term;
            $visible="SELECT club_id,id,matched FROM (
                SELECT club_id,id,COUNT(*) OVER () AS matched,
                    ROW_NUMBER() OVER (ORDER BY $date DESC,id DESC) AS position_in_list
                FROM membership_applications $where
            ) ranked WHERE (position_in_list-1) DIV 6=LEAST($page-1,(matched-1) DIV 6) LIMIT 6";
        }else{
            // The smaller index covers the entire plain filter even when
            // almost every application has the same status.
            $hint=$indexed?'/*+ INDEX(membership_applications applications_club_status_date) */ ':'';
            $total=(int)PreparedQueries::run($this->db,'SELECT '.$hint.'COUNT(*) FROM membership_applications'.$where,$args)->fetchColumn();
            $offset=(min($page,max(1,(int)ceil($total/6)))-1)*6;
            $visible="SELECT club_id,id FROM membership_applications $where ORDER BY $date DESC,id DESC LIMIT 6 OFFSET $offset";
            if($indexed&&$status===''&&$offset<600){
                // Merge only the first page-end IDs per state, never the whole
                // history. Deep links use the single ordered query above.
                $end=$offset+6;
                $part="(SELECT club_id,id,$date FROM membership_applications
                    WHERE club_id=? AND dvm_application_status=? ORDER BY $date DESC,id DESC LIMIT $end)";
                $visible="$part UNION ALL $part UNION ALL $part ORDER BY $date DESC,id DESC LIMIT 6 OFFSET $offset";
                $args=[$club,'accepted',$club,'pending',$club,'rejected'];
            }
        }
        $count=$term!==''?'v.matched,':'';
        $sql="SELECT $count a.id,a.status,a.submitted_at,a.version,$first AS first_name,$last AS last_name,$email AS email,
                w.welcome_status,w.invoice_status,i.state AS invoice_state
            FROM ($visible) v JOIN membership_applications a ON a.club_id=v.club_id AND a.id=v.id
            LEFT JOIN membership_welcome w ON a.status='accepted' AND w.club_id=a.club_id AND w.application_id=a.id
            LEFT JOIN contribution_invoices i ON i.club_id=w.club_id AND i.entry_id=w.entry_id
            ORDER BY a.submitted_at DESC,a.id DESC";
        $rows=$delivery=[];
        $query=PreparedQueries::run($this->db,$sql,$args);
        while($row=$query->fetch(PDO::FETCH_ASSOC)){
            if(isset($row['matched']))$total=(int)$row['matched'];
            if($row['welcome_status']!==null)$delivery[$row['id']]=[
                'welcome_status'=>$row['welcome_status'],'invoice_status'=>$row['invoice_status'],'invoice_state'=>$row['invoice_state'],
            ];
            unset($row['matched'],$row['welcome_status'],$row['invoice_status'],$row['invoice_state']);
            $rows[]=$row;
        }
        $pages=max(1,(int)ceil($total/6));$page=min($page,$pages);
        return ['rows'=>$rows,'delivery'=>$delivery,'total'=>$total,'page'=>$page,'pages'=>$pages,'status'=>$status,'q'=>$term];
    }
}
