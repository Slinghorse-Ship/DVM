<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use DomainException;
use PDO;
use Kulturhus\Verein\Infrastructure\Database\PreparedQueries;
use Kulturhus\Verein\Infrastructure\Database\Transactions;

/** Optional original per-assignment gross prices; global tariffs and invoices stay unchanged. */
final class AssignmentPrices
{
    public function __construct(private PDO $db,private string $actorId,private ?Finance $schedule=null){}
    private function actor(bool $write=false,bool $forQuote=false):array
    {
        $a=$this->schedule?->scheduledReviewer($this->db,$this->actorId)??Permissions::actor($this->db,$this->actorId);
        if(!in_array($a['finance_access'],$write?['write']:['read','write'],true)||$a['members_access']==='none')throw new DomainException($forQuote
            ?'Finanz- und Mitgliederleserechte für den persönlichen Tarifpreis erforderlich.'
            :'Finanz- und Mitgliederberechtigung für persönliche Tarifpreise erforderlich.');
        return $a;
    }
    private function currentRead(callable $operation,bool $lock=false):mixed
    {
        try {
            return $lock ? Transactions::run($this->db, $operation) : Transactions::read($this->db, $operation);
        } catch (\PDOException $failure) {
            if (in_array((int)($failure->errorInfo[1] ?? 0), [1205,3572], true)) {
                throw new DomainException('Tarifpreis wird gerade bearbeitet. Bitte erneut prüfen.',503,$failure);
            }
            throw $failure;
        }
    }
    public function context(string $id,bool $lock=false,bool $withPrice=false):array
    {
        if(!preg_match('/\A[a-f0-9]{32}\z/D',$id))throw new DomainException('Eigene Tarifzuweisung auswählen.',422);
        return $this->currentRead(function()use($id,$lock,$withPrice):array{
            $a=$this->actor(forQuote:$withPrice);
            $suffix=$lock?' FOR UPDATE NOWAIT':' FOR SHARE NOWAIT';
            // Include an optional personal price only for quotes on upgraded installations.
            // The joined records all use the same lock mode. Keep the original field
            // order because it is part of the approved price snapshot.
            $includePrice=$withPrice&&Database::tableExists($this->db,'native_assignment_prices');
            $priceFields=$includePrice?',p.club_id,p.assignment_id,p.version,p.mode,p.value_units,p.changed_by,p.changed_at':'';
            $priceJoin=$includePrice?' LEFT JOIN native_assignment_prices p ON p.club_id=a.club_id AND p.assignment_id=a.id':'';
            $row=PreparedQueries::read($this->db,'SELECT a.club_id,a.id,a.catalog_id,a.contact_id,a.starts_on,a.ends_on,a.version,
                t.club_id,t.id,t.kind,t.payload,t.version,t.active,
                c.id,c.kind,c.name,c.email,c.birthday,c.version,
                EXISTS(SELECT 1 FROM membership_contribution_rates r
                    WHERE r.club_id=a.club_id AND r.catalog_id=a.catalog_id FOR SHARE NOWAIT)'.$priceFields.'
                FROM catalog_assignments a
                LEFT JOIN settings_catalog t ON t.club_id=a.club_id AND t.id=a.catalog_id
                LEFT JOIN contacts c ON c.club_id=a.club_id AND c.id=a.contact_id AND c.archived_at IS NULL'.$priceJoin.'
                WHERE a.club_id=? AND a.id=?'.$suffix,[$a['club_id'],$id],PDO::FETCH_NUM);
            if(!$row)throw new DomainException('Eigene Tarifzuweisung auswählen.',404);
            $assignment=array_combine(['club_id','id','catalog_id','contact_id','starts_on','ends_on','version'],array_slice($row,0,7));
            $catalog=array_combine(['club_id','id','kind','payload','version','active'],array_slice($row,7,6));
            $contact=array_combine(['id','kind','name','email','birthday','version'],array_slice($row,13,6));
            if($catalog['id']===null)throw new DomainException('Eigenen Tarif auswählen.',404);
            $catalog['data']=json_decode($catalog['payload'],true,512,JSON_THROW_ON_ERROR);
            if($contact['id']===null)throw new DomainException('Aktiven eigenen Kontakt auswählen.',404);
            $linked=(bool)$row[19];
            $context=compact('assignment','catalog','contact','linked');
            if($withPrice){
                $context['price']=$includePrice&&$row[20]!==null
                    ?array_combine(['club_id','assignment_id','version','mode','value_units','changed_by','changed_at'],array_slice($row,20,7))
                    :null;
            }
            return $context;
        },$lock);
    }
    private function priceRow(string $club,string $id,bool $lock):?array
    {
        if(!Database::tableExists($this->db,'native_assignment_prices'))return null;
        $q=$this->db->prepare('SELECT * FROM native_assignment_prices WHERE club_id=? AND assignment_id=?'.($lock?' FOR UPDATE NOWAIT':' FOR SHARE NOWAIT'));
        $q->execute([$club,$id]);
        return $q->fetch(PDO::FETCH_ASSOC)?:null;
    }
    /** Current ordinary reads remain compatible with an older installation and never perform DDL. */
    public function get(string $id,bool $lock=false):?array
    {
        return $this->currentRead(function()use($id,$lock):?array{
            $a=$this->actor();
            $row=$this->priceRow($a['club_id'],$id,$lock);
            if($row){
                $q=$this->db->prepare('SELECT contact_id FROM catalog_assignments WHERE club_id=? AND id=? FOR SHARE NOWAIT');$q->execute([$a['club_id'],$id]);$contact=$q->fetchColumn();
                if(!$contact)throw new DomainException('Eigene Tarifzuweisung auswählen.',404);
                $q=$this->db->prepare('SELECT id FROM contacts WHERE club_id=? AND id=? AND archived_at IS NULL FOR SHARE NOWAIT');$q->execute([$a['club_id'],$contact]);
                if(!$q->fetchColumn())throw new DomainException('Aktiven eigenen Kontakt auswählen.',404);
            }
            return$row;
        },$lock);
    }
    public function history(string $id,int $page=1):array
    {
        if($page<1)throw new DomainException('Verfügbare persönliche Preisverlaufsseite auswählen.',422);
        return$this->currentRead(function()use($id,$page):array{
            $this->context($id);$a=$this->actor();
            if(!Database::tableExists($this->db,'native_assignment_price_changes')){
                if($page!==1)throw new DomainException('Verfügbare persönliche Preisverlaufsseite auswählen.',422);
                return['rows'=>[],'total'=>0,'pages'=>1,'page'=>1];
            }
            $q=$this->db->prepare('SELECT COUNT(*) FROM native_assignment_price_changes WHERE club_id=? AND assignment_id=? FOR SHARE NOWAIT');$q->execute([$a['club_id'],$id]);$total=(int)$q->fetchColumn();$pages=max(1,(int)ceil($total/6));
            if($page>$pages)throw new DomainException('Verfügbare persönliche Preisverlaufsseite auswählen.',422);
            $q=$this->db->prepare('SELECT * FROM native_assignment_price_changes WHERE club_id=? AND assignment_id=? ORDER BY version DESC LIMIT 6 OFFSET '.(($page-1)*6).' FOR SHARE NOWAIT');$q->execute([$a['club_id'],$id]);
            return['rows'=>$q->fetchAll(PDO::FETCH_ASSOC),'total'=>$total,'pages'=>$pages,'page'=>$page];
        });
    }
    public function change(string $id,int $version,string $mode,string $value,string $key):array
    {
        $a=$this->actor(true);if(!Database::tableExists($this->db,'native_assignment_prices'))throw new DomainException('Sonderpreise benötigen das aktuelle installierte Paket.');
        if(strlen($value)>30||!mb_check_encoding($value,'UTF-8')||!preg_match('/\A[a-f0-9]{32}\z/D',$key)||$version<0||!in_array($mode,['none','fixed','percent'],true))throw new DomainException('Preisart und ursprüngliches Formular prüfen.');
        $units=$mode==='none'?0:Finance::cents($value);if($mode==='percent'&&$units>10000)throw new DomainException('Rabatt zwischen 0 und 100 Prozent auswählen.');
        $hash=hash('sha256',json_encode([$id,$version,$mode,$value,$a['id']],JSON_THROW_ON_ERROR));
        return Transactions::run($this->db,function()use($a,$id,$version,$mode,$units,$key,$hash){
            $q=$this->db->prepare('SELECT id FROM clubs WHERE id=? FOR UPDATE');$q->execute([$a['club_id']]);$fresh=$this->actor(true);if($fresh['club_id']!==$a['club_id'])throw new DomainException('Vereinszuordnung inzwischen geändert.');
            $q=$this->db->prepare('SELECT * FROM native_assignment_price_changes WHERE club_id=? AND request_key=? FOR UPDATE');$q->execute([$a['club_id'],$key]);if($old=$q->fetch(PDO::FETCH_ASSOC)){if(!hash_equals($old['request_hash'],$hash))throw new DomainException('Vorgangskennung gehört zu einem anderen Sonderpreis. Neu öffnen.');return json_decode($old['state_json'],true,512,JSON_THROW_ON_ERROR);}
            $context=$this->context($id,true);if($context['linked'])throw new DomainException('Verknüpfte Einzel- und Familienjahresbeiträge behalten ihren vollständigen Tarif.');if(!(int)$context['catalog']['active'])throw new DomainException('Aktiven zusätzlichen Tarif auswählen.');
            $old=$this->get($id,true);if((int)($old['version']??0)!==$version)throw new DomainException('Sonderpreis inzwischen geändert. Aktuellen Stand neu öffnen.');
            $state=['club_id'=>$a['club_id'],'assignment_id'=>$id,'version'=>$version+1,'mode'=>$mode,'value_units'=>$units,'changed_by'=>$a['id']];
            $q=$this->db->prepare('INSERT INTO native_assignment_prices VALUES(?,?,?,?,?,?,UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE version=VALUES(version),mode=VALUES(mode),value_units=VALUES(value_units),changed_by=VALUES(changed_by),changed_at=VALUES(changed_at)');$q->execute(array_values($state));
            $q=$this->db->prepare('INSERT INTO native_assignment_price_changes VALUES(?,?,?,?,?,?,?,UTC_TIMESTAMP(6))');$q->execute([$a['club_id'],$key,$hash,$id,$version+1,$a['id'],json_encode($state,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);return $state;
        });
    }
    public static function value(array $row):string{$v=(int)$row['value_units'];return intdiv($v,100).'.'.str_pad((string)($v%100),2,'0',STR_PAD_LEFT);}
    public static function amount(int $base,?array $row):int
    {
        if(!$row||$row['mode']==='none')return $base;
        if($row['mode']==='fixed')return(int)$row['value_units'];
        return intdiv($base*(10000-(int)$row['value_units'])+5000,10000);
    }
}
