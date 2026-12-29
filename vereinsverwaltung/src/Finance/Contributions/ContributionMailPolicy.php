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
    /** Read both inputs for this decision in one statement, even when one section is missing. */
    private function settings(string $club):array
    {
        $rows=DocumentCatalog::query($this->db,"SELECT section='bank' AS is_bank,payload,version
            FROM club_settings WHERE club_id=? AND section IN (?, 'bank')",[$club,self::SECTION]);
        $setting=['version'=>0,'data'=>[],'bank'=>null];
        foreach($rows as $row){
            if($row['is_bank'])$setting['bank']=$row['payload'];
            else{
                $setting['version']=(int)$row['version'];
                $setting['data']=json_decode($row['payload'],true,16,JSON_THROW_ON_ERROR);
            }
        }
        return $setting;
    }
    /** The invoice IBAN, local account and last scheduled read must all agree. */
    private function connection(string $club,?string $raw):?array
    {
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
    private function inspect(?string $expectedClub=null):array
    {
        $a=Permissions::finance($this->db,$this->actor);
        if($expectedClub!==null&&$a['club_id']!==$expectedClub)
            throw new DomainException('Vereinszuordnung inzwischen geändert.',403);
        $setting=$this->settings($a['club_id']);$data=$setting['data'];
        $link=$this->connection($a['club_id'],$setting['bank']);
        $automatic=($data['mode']??'')==='fints';
        $active=$automatic&&$link!==null&&($data['link']??null)===$link&&is_string($data['approved_by']??null);
        if($active&&($data['approved_by']??null)===$a['id'])$active=$a['finance_access']==='write';
        elseif($active){
            try{$active=Permissions::finance($this->db,$data['approved_by'],true)['club_id']===$a['club_id'];}
            catch(DomainException){$active=false;}
        }
        return [['version'=>$setting['version'],'automatic'=>$automatic,'active'=>$active,'available'=>$link!==null,
            'approved_by'=>$data['approved_by']??null,'can_write'=>$a['finance_access']==='write'],$link];
    }
    public function state():array
    {
        return $this->inspect()[0];
    }
    /** One fresh decision binds the principal, grant and original invoice to the same bank lookup. */
    public function activeVersion(string $club,?array $invoice=null):?int
    {
        [$state,$link]=$this->inspect($club);
        if(!$state['can_write']||!$state['active']||$state['approved_by']!==$this->actor)return null;
        if($invoice!==null&&!self::matches($link,$invoice))return null;
        return $state['version'];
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
        if(($data['mode']??'')!=='fints'||!is_string($data['approved_by']??null)||$data['approved_by']==='')return null;
        try{
            if((new self($db,$data['approved_by']))->activeVersion($club)!==null)return $data['approved_by'];
        }catch(DomainException){}
        return null;
    }
    public function coversInvoice(array $snapshot):bool
    {
        $a=Permissions::finance($this->db,$this->actor,true);
        $raw=DocumentCatalog::query($this->db,"SELECT payload FROM club_settings WHERE club_id=? AND section='bank'",[$a['club_id']])->fetchColumn();
        return self::matches($this->connection($a['club_id'],$raw===false?null:$raw),$snapshot);
    }
    private static function matches(?array $link,array $snapshot):bool
    {
        if(!$link||($snapshot['payment_account_id']??null)!==$link['account'])return false;
        return $link['identity']===hash('sha256','iban:'.\Kulturhus\Verein\Iban::normalize($snapshot['values']['VEREINS_IBAN']??''));
    }
    public function save(bool $automatic,int $version):void
    {
        Db::atomic($this->db,function()use($automatic,$version):void{
            $a=Permissions::finance($this->db,$this->actor,true);
            if(!Db::run($this->db,'SELECT id FROM clubs WHERE id=? FOR UPDATE NOWAIT',[$a['club_id']])->fetchColumn())throw new DomainException('Verein nicht verfügbar.',403);
            $setting=$this->settings($a['club_id']);
            if($setting['version']!==$version)throw new DomainException('Versandeinstellung wurde geändert. Bitte neu laden.',409);
            $link=$automatic?$this->connection($a['club_id'],$setting['bank']):null;
            if($automatic&&!$link)throw new DomainException('Für den automatischen Versand ist ein aktueller FinTS-Abruf des Rechnungskontos erforderlich.',422);
            $data=['mode'=>$automatic?'fints':'manual','link'=>$link,'approved_by'=>$a['id'],'approved_at'=>gmdate(DATE_ATOM)];
        DocumentCatalog::query($this->db,'INSERT INTO club_settings VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload),version=VALUES(version),updated_at=VALUES(updated_at)',[$a['club_id'],self::SECTION,json_encode($data,JSON_THROW_ON_ERROR),$version+1,gmdate('Y-m-d\TH:i:s\Z')]);
        DocumentCatalog::query($this->db,'INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,?,?,?,?)',[$a['club_id'],$a['id'],'contribution.mail.policy',self::SECTION,$version+1,gmdate(DATE_ATOM)]);});
    }
}
