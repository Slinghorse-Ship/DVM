<?php declare(strict_types=1);
namespace Kulturhus\Verein\Documents;

use DomainException;
use PDO;
use Kulturhus\Verein\{BoardAccess,MenuRights,Permissions};
use Kulturhus\Verein\DocumentWorkflow\{RiskProfiles,WorkflowList};

/** Read-only portal projection. Never delegate document-library or export access. */
final class MemberAssessments
{
    private const SOURCE=" FROM dwf_documents d WHERE d.club_id=? AND d.status='approved'
        AND (JSON_CONTAINS(d.fields_json,JSON_OBJECT('type','risk_register'))
          OR JSON_CONTAINS(d.fields_json,JSON_ARRAY(JSON_OBJECT('key','hazard'),JSON_OBJECT('key','control'),JSON_OBJECT('key','risk'))))";
    private const TEXT=[
        'activity'=>'Tätigkeit','location'=>'Ort','work_phase'=>'Arbeitsphase','equipment'=>'Arbeitsmittel',
        'task_step'=>'Arbeitsschritt','hazard'=>'Gefährdungen','risk'=>'Risikoeinschätzung',
        'control'=>'Schutzmaßnahmen','action'=>'Zusätzliche Maßnahmen','limitations'=>'Einschränkungen',
        'review_date'=>'Nächster Prüftermin',
    ];

    public function __construct(private PDO $db,private string $actor){}

    private function club():?string
    {
        $a=Permissions::actor($this->db,$this->actor);
        if($a['role']==='editor'||!MenuRights::allows($a,['view'=>'portal','tab'=>'safety']))return null;
        if(BoardAccess::allowed($this->db,$this->actor))return $a['club_id'];
        if(empty($a['contact_id']))return null;
        $today=(new \DateTimeImmutable('today',new \DateTimeZone('Europe/Berlin')))->format('Y-m-d');
        $q=$this->db->prepare("SELECT 1 FROM contacts c JOIN memberships m ON m.club_id=c.club_id AND m.contact_id=c.id
            WHERE c.club_id=? AND c.id=? AND c.kind='person' AND c.archived_at IS NULL
            AND m.status IN ('aktiv','passiv') AND m.starts_on<=? AND (m.ends_on IS NULL OR m.ends_on>=?) LIMIT 1");
        $q->execute([$a['club_id'],$a['contact_id'],$today,$today]);
        return $q->fetchColumn()?$a['club_id']:null;
    }

    public function page(mixed $page=1):?array
    {
        $club=$this->club();
        if($club===null)return null;
        return WorkflowList::query($this->db,'SELECT d.id,d.title,d.version,d.updated_at'.self::SOURCE.' ORDER BY d.updated_at DESC,d.id',
            'SELECT COUNT(*)'.self::SOURCE,[$club],$page);
    }

    public function read(mixed $id,mixed $version):array
    {
        $club=$this->club();
        if($club!==null&&is_string($id)&&preg_match('/\A[a-f0-9]{32}\z/D',$id)
            &&(is_string($version)||is_int($version))&&preg_match('/\A[1-9][0-9]{0,9}\z/D',(string)$version)){
            $q=$this->db->prepare('SELECT d.title,d.version,d.updated_at,d.fields_json,d.values_json'.self::SOURCE.' AND d.id=? AND d.version=?');
            $q->execute([$club,$id,$version]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
        }
        if(empty($row))throw new DomainException('Diese Fassung ist nicht verfügbar.',404);
        $values=json_decode($row['values_json'],true,32,JSON_THROW_ON_ERROR);
        $text=$risks=[];
        foreach(self::TEXT as $field=>$label)if(is_string($values[$field]??null)&&trim($values[$field])!=='')$text[$label]=$values[$field];
        foreach(json_decode($row['fields_json'],true,32,JSON_THROW_ON_ERROR) as $field){
            if($field['type']!=='risk_register')continue;
            foreach($values[$field['key']]??[] as $risk){
                $item=[];
                foreach(['category','hazard','impact','controls'] as $name)$item[$name]=(string)$risk[$name];
                foreach(['initial','residual'] as $phase){
                    $score=RiskProfiles::calculate($risk[$phase],$field['matrix_profile']??'');
                    $item[$phase]=$score['score'].' / 25'.(isset($score['band_label'])?' · '.$score['band_label']:'');
                }
                $risks[]=$item;
            }
        }
        return ['title'=>$row['title'],'version'=>$row['version'],'updated_at'=>$row['updated_at'],'text'=>$text,'risks'=>$risks];
    }
}
