<?php declare(strict_types=1);
namespace Kulturhus\Verein\Finance\Contributions;
use PDO;
use DomainException;
use Kulturhus\Verein\{Permissions,DocumentCatalog};
use Kulturhus\Native\Shared\Db;

/** Annual mail automation requires an explicit, current financial grant. */
final class ContributionMailPolicy
{
    private const SECTION='contribution_delivery';
    public function __construct(private PDO $db,private string $actor){}
    private function setting(string $club):array
    {
        $row=DocumentCatalog::query($this->db,'SELECT payload,version FROM club_settings WHERE club_id=? AND section=?',[$club,self::SECTION])->fetch();
        return ['version'=>(int)($row['version']??0),'data'=>$row?json_decode($row['payload'],true,16,JSON_THROW_ON_ERROR):[]];
    }
    /** The invoice IBAN, local account and last scheduled read must all agree. */
    private function connection(string $club):?array
    {
        $raw=DocumentCatalog::query($this->db,"SELECT payload FROM club_settings WHERE club_id=? AND section='bank'",[$club])->fetchColumn();
        if(!$raw)return null;
        $bank=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if(empty($bank['account_id'])||empty($bank['iban'])||trim($bank['holder']??'')==='')return null;
        try{$identity=hash('sha256','iban:'.\Kulturhus\Verein\Iban::normalize($bank['iban']));}catch(DomainException){return null;}
        $row=DocumentCatalog::query($this->db,"SELECT m.id,m.account_id,r.state,r.finished_at
            FROM bank_account_mappings m
            JOIN finance_accounts a ON a.club_id=m.club_id AND a.id=m.account_id AND a.kind='offline'
            LEFT JOIN finance_account_settings f ON f.club_id=m.club_id AND f.account_id=m.account_id
            LEFT JOIN fints_sync_settings s ON s.club_id=m.club_id AND s.mapping_id=m.id
            JOIN fints_sync_runs r ON r.club_id=m.club_id AND r.mapping_id=m.id
            WHERE m.club_id=? AND m.provider='fints' AND m.environment='PRODUCTION' AND m.account_id=? AND m.identity_hash=?
            AND COALESCE(f.active,1)=1 AND COALESCE(f.fints_read,1)=1 AND COALESCE(s.enabled,1)=1
            ORDER BY r.started_at DESC,r.id DESC LIMIT 1",[$club,$bank['account_id'],$identity])->fetch();
        if(!$row||$row['state']!=='complete'||empty($row['finished_at']))return null;
        $finished=strtotime($row['finished_at']);
        if(!$finished||$finished>time()||$finished<time()-900)return null;
        if(DocumentCatalog::query($this->db,"SELECT 1 FROM bank_import_records WHERE club_id=? AND mapping_id=? AND cents>0 AND state IN ('review','conflict') LIMIT 1",[$club,$row['id']])->fetchColumn())return null;
        return ['mapping'=>$row['id'],'account'=>$row['account_id'],'identity'=>$identity];
    }
    public function state():array
    {
        $a=Permissions::finance($this->db,$this->actor);
        $setting=$this->setting($a['club_id']);$data=$setting['data'];
        $link=$this->connection($a['club_id']);
        $automatic=($data['mode']??'')==='fints';
        $active=$automatic&&$link!==null&&($data['link']??null)===$link;
        if($active){
            try{$active=Permissions::finance($this->db,$data['approved_by'],true)['club_id']===$a['club_id'];}
            catch(DomainException){$active=false;}
        }
        return ['version'=>$setting['version'],'automatic'=>$automatic,'active'=>$active,'available'=>$link!==null,
            'approved_by'=>$data['approved_by']??null,'can_write'=>$a['finance_access']==='write'];
    }
    public function automaticAllowed(?int $version=null):bool
    {
        $state=$this->state();
        return $state['can_write']&&$state['active']&&$state['approved_by']===$this->actor&&($version===null||$version===$state['version']);
    }
    public static function approvedActor(PDO $db,string $club):?string
    {
        $raw=DocumentCatalog::query($db,'SELECT payload FROM club_settings WHERE club_id=? AND section=?',[$club,self::SECTION])->fetchColumn();
        if(!$raw)return null;
        $data=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if(($data['mode']??'')!=='fints'||empty($data['approved_by']))return null;
        try{
            $actor=Permissions::finance($db,$data['approved_by'],true);
            if($actor['club_id']===$club&&(new self($db,$actor['id']))->automaticAllowed())return $actor['id'];
        }catch(DomainException){}
        return null;
    }
    public function coversInvoice(array $snapshot):bool
    {
        $a=Permissions::finance($this->db,$this->actor,true);
        $link=$this->connection($a['club_id']);
        if(!$link||($snapshot['payment_account_id']??null)!==$link['account'])return false;
        return $link['identity']===hash('sha256','iban:'.\Kulturhus\Verein\Iban::normalize($snapshot['values']['VEREINS_IBAN']??''));
    }
    public function save(bool $automatic,int $version):void
    {
        Db::atomic($this->db,function()use($automatic,$version):void{
            $a=Permissions::finance($this->db,$this->actor,true);
            if(!Db::run($this->db,'SELECT id FROM clubs WHERE id=? FOR UPDATE NOWAIT',[$a['club_id']])->fetchColumn())throw new DomainException('Verein nicht verfügbar.',403);
            if($this->setting($a['club_id'])['version']!==$version)throw new DomainException('Versandeinstellung wurde geändert. Bitte neu laden.',409);
            $link=$automatic?$this->connection($a['club_id']):null;
            if($automatic&&!$link)throw new DomainException('Für den automatischen Versand ist ein aktueller FinTS-Abruf des Rechnungskontos erforderlich.',422);
            $data=['mode'=>$automatic?'fints':'manual','link'=>$link,'approved_by'=>$a['id'],'approved_at'=>gmdate(DATE_ATOM)];
        DocumentCatalog::query($this->db,'INSERT INTO club_settings VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload),version=VALUES(version),updated_at=VALUES(updated_at)',[$a['club_id'],self::SECTION,json_encode($data,JSON_THROW_ON_ERROR),$version+1,gmdate('Y-m-d\TH:i:s\Z')]);
        DocumentCatalog::query($this->db,'INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,?,?,?,?)',[$a['club_id'],$a['id'],'contribution.mail.policy',self::SECTION,$version+1,gmdate(DATE_ATOM)]);});
    }
}
