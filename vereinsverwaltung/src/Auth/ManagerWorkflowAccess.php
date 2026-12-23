<?php declare(strict_types=1);
namespace Kulturhus\Verein;
require_once dirname(__DIR__, 1).'/DocumentWorkflow/WorkflowSignatureAccess.php';
require_once __DIR__.'/Permissions.php';
require_once dirname(__DIR__, 1).'/Documents/DocumentCatalog.php';
require_once __DIR__.'/BoardAccess.php';
require_once dirname(__DIR__).'/Shared/ActorNames.php';
/** Optional manager boundary. The reusable workflow core does not load the CMS. */
final class ManagerWorkflowAccess implements \Kulturhus\Verein\DocumentWorkflow\PersonalSignatureAccess
{
    private ?\Closure $guard;
    public function __construct(private \PDO $db,private string $actorId,?callable $guard=null) {$this->guard=$guard===null?null:\Closure::fromCallable($guard);}
    public function actor(): array
    {
        if($this->guard!==null)($this->guard)();
        $a=Permissions::actor($this->db,$this->actorId);
        $base=$a['role']==='editor'?'none':(BoardAccess::allowed($this->db,$a['id'])?'write':$a['documents_access']);
        return ['id'=>$a['id'],'club_id'=>$a['club_id'],'access'=>MenuRights::cap($base,$a['menu_limits']['organisation:workflows']??'write')];
    }
    public function participants(): array
    {
        $a=$this->actor();
        if(!in_array($a['access'],['read','write'],true)) throw new \DomainException('Dokumentenrecht erforderlich.');
        if (ProductionRuntime::nativeManager() && Permissions::verifiedPage($this->db,$this->actorId)) {
            // Lock current eligibility for the whole club at once. The result
            // is only a picker. Saving still checks the participant and role.
            $q=$this->db->prepare("SELECT a.id,COALESCE(NULLIF(c.name,''),a.id) name,
                    a.role,a.is_superuser,r.documents_access,b.enabled AS office
                FROM actors a
                LEFT JOIN contacts c ON c.club_id=a.club_id AND c.id=a.contact_id
                LEFT JOIN settings_role_assignments x ON x.club_id=a.club_id AND x.actor_id=a.id
                LEFT JOIN settings_roles r ON r.club_id=x.club_id AND r.id=x.role_id
                LEFT JOIN admission_board b ON b.club_id=a.club_id AND b.actor_id=a.id
                WHERE a.club_id=? AND a.active=1 AND a.role<>'editor'
                ORDER BY name,a.id FOR SHARE OF a,x,r,b");
            $q->execute([$a['club_id']]);
            $result=[];
            while ($person=$q->fetch(\PDO::FETCH_ASSOC)) {
                $level=(int)$person['office']===1 ? 'write' : Permissions::documentLevel($person);
                if (in_array($level,['read','write'],true)) {
                    $result[]=['id'=>$person['id'],'name'=>$person['name'],'access'=>$level];
                }
            }
            return ActorNames::rows($this->db,$a['club_id'],$result);
        }
        $q=$this->db->prepare('SELECT a.id,COALESCE(NULLIF(c.name,\'\'),a.id) name FROM actors a LEFT JOIN contacts c ON c.club_id=a.club_id AND c.id=a.contact_id WHERE a.club_id=? AND a.active=1 ORDER BY name,a.id');
        $q->execute([$a['club_id']]);$result=[];
        foreach(ActorNames::rows($this->db,$a['club_id'],$q->fetchAll(\PDO::FETCH_ASSOC)) as $person){
            try{$p=Permissions::actor($this->db,(string)$person['id']);}catch(\DomainException){continue;}
            $level=$p['role']==='editor'?'none':(BoardAccess::allowed($this->db,$p['id'])?'write':$p['documents_access']);
            if(!in_array($level,['read','write'],true))continue;
            $result[]=['id'=>$p['id'],'name'=>$person['name'],'access'=>$level];
        }
        return $result;
    }
    public function ownSignatureMember(): ?array
    {
        return $this->signatureDirectory(true)[0] ?? null;
    }

    public function signatureMembers(): array
    {
        return $this->signatureDirectory(false);
    }

    /** Signers need an active club identity, not document management rights. */
    private function signatureDirectory(bool $personal): array
    {
        $actor = $this->actor();
        $native = ProductionRuntime::nativeManager();
        if($personal && $native && Permissions::verifiedPage($this->db,$this->actorId)){
            $viewer=Permissions::boundPageActor($this->db,$this->actorId);
            if($viewer)return $viewer['role']==='editor'?[]:[['id'=>$viewer['id'],'name'=>$viewer['_name']]];
        }
        $sql = "SELECT a.id,COALESCE(NULLIF(c.name,''),a.id) name
                FROM actors a
                LEFT JOIN contacts c ON c.club_id=a.club_id AND c.id=a.contact_id "
            . ($native ? '' : 'LEFT JOIN processwire_identities pw ON pw.actor_id=a.id ')
            . "WHERE a.club_id=? AND a.active=1 AND a.role<>'editor'"
            . ($native ? '' : ' AND (pw.actor_id IS NULL OR pw.enabled=1)')
            . ($personal ? ' AND a.id=?' : ' ORDER BY name,a.id')
            . ($this->db->inTransaction() ? ' FOR SHARE' : '');
        $q = $this->db->prepare($sql);
        $q->execute($personal ? [$actor['club_id'],$actor['id']] : [$actor['club_id']]);
        return ActorNames::rows($this->db,$actor['club_id'],$q->fetchAll(\PDO::FETCH_ASSOC));
    }
}
