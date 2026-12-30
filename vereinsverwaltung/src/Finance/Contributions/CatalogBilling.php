<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use DomainException;
use PDO;
use Kulturhus\Verein\Infrastructure\Database\PreparedQueries;
use Kulturhus\Verein\Infrastructure\Database\Transactions;

/** Local, consciously reviewed tariff billing. Never sends mail or submits a payment. */
final class CatalogBilling
{
    public function __construct(private PDO $db,private string $actorId,private ?Finance $schedule=null,private ?string $scheduledSource=null){}
    public function actor(bool $write=false,bool $automation=false):array
    {
        $a=$this->schedule?->scheduledReviewer($this->db,$this->actorId)??Permissions::actor($this->db,$this->actorId);
        if(!in_array($a['finance_access'],($write||$automation)?['write']:['read','write'],true)||$a['members_access']==='none')throw new DomainException('Finanz- und Mitgliederberechtigung für die Tarifabrechnung erforderlich.');
        if($automation){
            // Check both prerequisites after authorization. Keep the distinct errors
            // and reuse the current attempt's schema scope only while it is active.
            Database::withTableCache($this->db,function(){
                Database::tableCount($this->db,['native_catalog_charges','native_catalog_automation']);
                $this->requireCharges();
                if(!Database::tableExists($this->db,'native_catalog_automation'))throw new DomainException('Tarifautomatik benötigt das aktuelle installierte Paket.');
            });
        }else $this->requireCharges();
        return $a;
    }
    private function requireCharges():void
    {
        if(!Database::tableExists($this->db,'native_catalog_charges'))throw new DomainException('Tarifabrechnung benötigt das aktuelle installierte Paket.');
    }
    public static function items(array $items,bool $fingerprints=false):array
    {
        if(!array_is_list($items)||!$items||count($items)>6)throw new DomainException('Eine bis sechs eigene Zuweisungen auswählen.');
        $out=[];$seen=[];
        foreach($items as$item){if($fingerprints&&!is_array($item))throw new DomainException('Geprüfte Zuweisung auswählen.');$id=$fingerprints?($item['assignment_id']??null):$item;$hash=$fingerprints?($item['fingerprint']??null):null;
            if(!is_string($id)||!preg_match('/\A[a-f0-9]{32}\z/D',$id)||isset($seen[$id])||($fingerprints&&(!is_string($hash)||!preg_match('/\A[a-f0-9]{64}\z/D',$hash))))throw new DomainException('Zuweisung und geprüften Originalpreis auswählen.');
            $seen[$id]=true;$out[]=$fingerprints?['assignment_id'=>$id,'fingerprint'=>$hash]:$id;
        }
        return $out;
    }
    /** The worker only needs the two identities. Read all overlapping charges
     * under exclusive locks and the unique due run under a shared lock.
     * No ordering or temporary sort is needed for a single charge. */
    private function scheduledHistory(string $club,string $id,string $day,array $quote):array
    {
        $range=[$club,$id,$quote['period_end'],$quote['period_start']];
        $q=$this->db->prepare('(SELECT entry_id,NULL AS run_id FROM native_catalog_charges
                WHERE club_id=? AND assignment_id=? AND period_start<=? AND period_end>=? FOR UPDATE NOWAIT)
            UNION ALL
            (SELECT NULL,id FROM native_catalog_automation_runs
                WHERE club_id=? AND assignment_id=? AND scheduled_on=? FOR SHARE NOWAIT)');
        $q->execute([...$range,$club,$id,$day]);
        $entry=$run=null;
        $multiple=false;
        while($row=$q->fetch(PDO::FETCH_NUM)){
            if($row[0]===null)$run=$row[1];
            else{
                $multiple=$entry!==null;
                $entry=$row[0];
            }
        }
        if($multiple){
            // Retain the original database ordering for legacy overlaps.
            $q=$this->db->prepare('SELECT entry_id FROM native_catalog_charges
                WHERE club_id=? AND assignment_id=? AND period_start<=? AND period_end>=?
                ORDER BY period_start,id FOR UPDATE NOWAIT');
            $q->execute($range);
            $entry=$q->fetchColumn();
            if($entry===false)throw new \LogicException('Locked tariff charge missing');
        }
        return ['entry_id'=>$entry,'run_id'=>$run];
    }

    public function review(array $assignments,string $day,string $mode='full',?string $priceDay=null,bool $lock=false):array
    {
        $transaction=$lock?Transactions::run(...):Transactions::read(...);
        try{return $transaction($this->db,function()use($assignments,$day,$mode,$priceDay,$lock){
            $a=$this->actor();$ids=self::items($assignments);$out=[];
            $linkedIds=$lock ? PreparedQueries::read($this->db,
                'SELECT catalog_id FROM membership_contribution_rates WHERE club_id=? FOR SHARE NOWAIT',
                [$a['club_id']],PDO::FETCH_COLUMN,all:true) : null;
            foreach($ids as$id){$quote=(new CatalogPricing($this->db,$this->actorId,$this->schedule))->quote($id,$day,$mode,$priceDay,$lock);
                if($linkedIds!==null?in_array($quote['catalog_id'],$linkedIds,true):ContributionRates::linked($this->db,$a['club_id'],$quote['catalog_id']))throw new DomainException('Verknüpfte Einzel- und Familienbeiträge über den Jahresbeitragslauf abrechnen.');
                if($quote['amount_cents']<=0)throw new DomainException('Ein ausgewählter Tarif hat keinen zahlbaren Betrag.');
                if($lock&&$this->schedule!==null&&$this->scheduledSource!==null
                    &&hash_equals($this->scheduledSource,$quote['source_fingerprint'])){
                    $quote['charge']=$this->scheduledHistory($a['club_id'],$id,$day,$quote);
                    $out[]=$quote;
                    continue;
                }
                $q=$this->db->prepare('SELECT entry_id,period_start,period_end,quote_json FROM native_catalog_charges WHERE club_id=? AND assignment_id=? AND period_start<=? AND period_end>=? ORDER BY period_start,id'.($lock?' FOR UPDATE NOWAIT':' FOR SHARE NOWAIT'));$q->execute([$a['club_id'],$id,$quote['period_end'],$quote['period_start']]);$quote['charge']=$q->fetch(PDO::FETCH_ASSOC)?:null;$out[]=$quote;
            }
            return $out;
        });}catch(\PDOException $failure){if(in_array((int)($failure->errorInfo[1]??0),[1205,3572],true))throw new DomainException('Tarifabrechnung wird gerade bearbeitet. Bitte erneut prüfen.',503,$failure);throw$failure;}
    }
}
