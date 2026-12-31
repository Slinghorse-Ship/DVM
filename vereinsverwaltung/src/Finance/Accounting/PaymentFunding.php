<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;
use PDO;

/** Explicit read projections. Financial decisions must separately lock their physical source rows. */
final class PaymentFunding
{
    public const TABLES=['finance_allocation_funding','finance_partial_returns','finance_partial_return_items'];
    public static function available(PDO $db):bool
    {
        $found=(int)(Permissions::pageModules($db)['funding_tables']??Database::tableCount($db,self::TABLES));
        if($found!==0&&$found!==3)throw new DomainException('Die Zuordnung von Teilrückzahlungen benötigt die vollständig abgeschlossene Paketwartung. Ursprünglichen Stand zuerst prüfen.',503);
        return $found===3;
    }

    private static function alias(string $alias):string
    {
        if(!preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,31}\z/D',$alias))throw new \LogicException('Fixed financial SQL alias required.');return $alias;
    }

    /** Only for incoming payments filtered by allocated_cents < t.cents.
     * Original allocations remain consumed. Transfers, excess returns and
     * refund counters can only add to them. When already full, the payment
     * cannot appear in the list and needs no additional ledger lookups.
     */
    public static function duesConsumption(PDO $db,string $club):array
    {
        [$neutral,$returned,$args]=self::movementAdjustments($db,$club);
        return ["(SELECT /*+ JOIN_INDEX(l allocations_transaction) */
            CASE WHEN SUM(l.cents)>=t.cents THEN SUM(l.cents)
                 ELSE COALESCE(SUM(l.cents),0)+$neutral+$returned END
            FROM finance_allocations l
            WHERE l.club_id=t.club_id AND l.transaction_id=t.id AND l.voided_at IS NULL)",$args];
    }

    /** Only for a whole club journal. A filtered lookup should probe its own
     * movement keys rather than group the club's entire adjustment history.
     * @return array{string,string,list<string>} Amount, join and club arguments.
     */
    public static function journalConsumption(PDO $db,string $club):array
    {
        // Keep each leg and each partial amount. Group before joining so
        // multiple transfers and returns cannot multiply the original rows.
        $legs=[
            'SELECT club_id,outgoing_id AS movement,cents FROM finance_internal_movements WHERE club_id=? AND voided_at IS NULL',
            'SELECT club_id,incoming_id,cents FROM finance_internal_movements WHERE club_id=? AND voided_at IS NULL AND outgoing_id<>incoming_id',
        ];
        if(Finance::excessReturnsAvailable($db)){
            $legs[]='SELECT club_id,source_id,cents FROM finance_excess_returns WHERE club_id=? AND voided_at IS NULL';
            $legs[]='SELECT club_id,returned_id,cents FROM finance_excess_returns WHERE club_id=? AND voided_at IS NULL AND source_id<>returned_id';
        }
        if(self::available($db))$legs[]='SELECT club_id,counter_id,cents FROM finance_partial_returns WHERE club_id=? AND voided_at IS NULL';
        $sources=implode(' UNION ALL ',$legs);
        $join=" LEFT JOIN (SELECT club_id,movement,SUM(cents) AS cents FROM ($sources) legs GROUP BY club_id,movement) adjustments
               ON adjustments.club_id=t.club_id AND adjustments.movement=t.id";
        return ['('.self::ORIGINAL_CONSUMPTION.'+COALESCE(adjustments.cents,0))',$join,array_fill(0,count($legs),$club)];
    }

    /** Raw original funding stays consumed; these are only its still-refundable cents. */
    public static function remainingSql(PDO $db,string $alias='l'):string
    {
        $a=self::alias($alias);if(!self::available($db))return $a.'.cents';
        return "($a.cents-COALESCE((SELECT /*+ JOIN_INDEX(part partial_return_original) */ SUM(part.cents) FROM finance_partial_return_items part JOIN finance_partial_returns refund ON refund.club_id=part.club_id AND refund.id=part.return_id WHERE part.club_id=$a.club_id AND part.allocation_id=$a.id AND refund.voided_at IS NULL),0))";
    }

    /** Current receipt paid amount subtracts actual active returned funding. */
    public static function entryReturnedSql(PDO $db,string $alias='e'):string
    {
        $a=self::alias($alias);if(!self::available($db))return '0';
        return "COALESCE((SELECT /*+ JOIN_INDEX(part partial_return_entry) */ SUM(part.cents) FROM finance_partial_return_items part JOIN finance_partial_returns refund ON refund.club_id=part.club_id AND refund.id=part.return_id WHERE part.club_id=$a.club_id AND part.entry_id=$a.id AND refund.voided_at IS NULL),0)";
    }

    public static function paidSql(PDO $db,string $alias='e'):string
    {
        return self::netPaid(self::alias($alias),self::entryReturnedSql($db,$alias));
    }

    // Dependent sums need the exact owner key. A club-only index scan for
    // every candidate grows quadratically with a club's allocation history.
    // The full-ledger aggregates below keep their own access plan.
    private static function netPaid(string $a,string $returned):string
    {
        // Avoid rematerializing all reversals for each matching receipt.
        // Keep the anti-join on the transaction's full club and reversal key.
        $r=strcasecmp($a,'returned')===0?'reversal_row':'returned';
        return "(COALESCE((SELECT /*+ JOIN_INDEX(l allocations_entry) */ SUM(l.cents)
            FROM finance_allocations l
            LEFT JOIN finance_transactions $r ON $r.club_id=l.club_id AND $r.reversal_of=l.transaction_id
            WHERE l.club_id=$a.club_id AND l.entry_id=$a.id AND l.voided_at IS NULL AND $r.id IS NULL),0)-$returned)";
    }

    /** Unfiltered active receipts only. Sum each ledger once without multiplying
     * allocations by refund items. Keep the per-entry expression for page rows
     * and confirmed historical expenses, all within the catalogue snapshot.
     * @return array{string,string,list<string>} Row amount, club total and leading arguments.
     */
    public static function cataloguePayments(PDO $db,string $club):array
    {
        $returned=self::entryReturnedSql($db);
        $active="e.status<>'cancelled' AND NOT EXISTS(
            SELECT 1 FROM finance_reversals r WHERE r.club_id=e.club_id AND r.entry_id=e.id)";
        $paid="(SELECT COALESCE(SUM(l.cents),0) FROM finance_allocations l
            JOIN finance_entries e ON e.club_id=l.club_id AND e.id=l.entry_id
            WHERE l.club_id=? AND l.voided_at IS NULL AND $active
            AND (NOT EXISTS(SELECT 1 FROM finance_transactions WHERE club_id=? AND reversal_of IS NOT NULL)
                OR NOT EXISTS(SELECT 1 FROM finance_transactions t WHERE t.club_id=l.club_id AND t.reversal_of=l.transaction_id)))";
        $args=[$club,$club];
        if($returned!=='0'){
            $paid.="-(SELECT COALESCE(SUM(part.cents),0) FROM finance_partial_return_items part
                JOIN finance_partial_returns refund ON refund.club_id=part.club_id AND refund.id=part.return_id
                JOIN finance_entries e ON e.club_id=part.club_id AND e.id=part.entry_id
                WHERE part.club_id=? AND refund.voided_at IS NULL AND $active)";
            $args[]=$club;
        }
        return [self::netPaid('e',$returned),$paid,$args];
    }

    /** Use physical current rows when a mail, certificate or other decision needs the live balance. */
    public static function paid(PDO $db,string $club,string $entry,int $face,bool $current=false):int
    {
        if($current&&!$db->inTransaction())throw new DomainException('Aktuellen Belegzahlungsstand gemeinsam prüfen.',409);
        if(PaymentFundingLedger::hasBasis($db,$club,$entry,$current))return PaymentFundingLedger::entry($db,$club,$entry,$face,$current)['paid_cents'];
        $q=$db->prepare('SELECT l.cents,l.voided_at,returned.id AS returned_id FROM finance_allocations l LEFT JOIN finance_transactions returned ON returned.club_id=l.club_id AND returned.reversal_of=l.transaction_id WHERE l.club_id=? AND l.entry_id=?'.($current?' FOR SHARE NOWAIT':''));$q->execute([$club,$entry]);$paid=0;foreach($q as$row)if($row['voided_at']===null&&$row['returned_id']===null)$paid+=(int)$row['cents'];return $paid;
    }

    /** Counter consumption is positive, even though its receipt posting is negative. */
    public static function returnedSql(PDO $db,string $alias='t'):string
    {
        $a=self::alias($alias);if(!self::available($db))return '0';
        return "COALESCE((SELECT /*+ JOIN_INDEX(refund partial_return_counter) */ SUM(refund.cents) FROM finance_partial_returns refund WHERE refund.club_id=$a.club_id AND refund.counter_id=$a.id AND refund.voided_at IS NULL),0)";
    }

    private const ORIGINAL_CONSUMPTION='COALESCE((SELECT /*+ JOIN_INDEX(l allocations_transaction) */ SUM(l.cents) FROM finance_allocations l WHERE l.club_id=t.club_id AND l.transaction_id=t.id AND l.voided_at IS NULL),0)';

    private static function adjustmentsSql(PDO $db):string
    {
        return Finance::neutralAllocatedSql($db).'+'.self::returnedSql($db,'t');
    }

    /** Whole original allocations stay consumed, plus neutral movements and actual refund parts. */
    public static function consumedSql(PDO $db):string
    {
        return '('.self::ORIGINAL_CONSUMPTION.'+'.self::adjustmentsSql($db).')';
    }

    /** @return array{string,string} Exact consumption for display and free-funds predicate for expense suggestions. */
    public static function reimbursementConsumption(PDO $db):array
    {
        $extra=self::adjustmentsSql($db);
        // Transfers, excess returns and refund counters only add to consumption.
        // A fully allocated payment may still qualify via its existing link.
        // Always project the exact total, even in that case.
        $available="(SELECT /*+ JOIN_INDEX(l allocations_transaction) */
            CASE WHEN SUM(l.cents)>=ABS(t.cents) THEN 0
                 ELSE ABS(t.cents)>COALESCE(SUM(l.cents),0)+$extra END
            FROM finance_allocations l
            WHERE l.club_id=t.club_id AND l.transaction_id=t.id AND l.voided_at IS NULL)";
        return ['('.self::ORIGINAL_CONSUMPTION.'+'.$extra.')',$available];
    }

    /** The caller must filter t.club_id to this exact actor's club.
     * Each uncorrelated existence check runs in the same statement as its sums.
     * Avoid per-movement lookups in ledgers with no rows for this club.
     * @return array{string,string,list<string>} Neutral cents, returned cents and their leading arguments, in that order.
     */
    public static function movementAdjustments(PDO $db,string $club):array
    {
        $args=[];
        $whenPresent=static function(string $table,string $amount)use(&$args,$club):string{
            if($amount==='0')return '0'; // Optional tables on older installations.
            $args[]=$club;
            return "IF(EXISTS(SELECT 1 FROM $table WHERE club_id=?),$amount,0)";
        };
        $internal=$whenPresent('finance_internal_movements',Finance::INTERNAL_ALLOCATED);
        $excess=$whenPresent('finance_excess_returns',Finance::excessReturnAllocatedSql($db));
        $returned=$whenPresent('finance_partial_returns',self::returnedSql($db));
        return ["($internal+$excess)",$returned,$args];
    }

    /** @return array{string,list<string>} SQL expression and its leading arguments */
    public static function catalogueConsumption(PDO $db,string $club):array
    {
        [$neutral,$returned,$args]=self::movementAdjustments($db,$club);
        return ['('.self::ORIGINAL_CONSUMPTION."+$neutral+$returned)",$args];
    }

    /**
     * Read-only net-paid/posting rows, including a distinct negative classification
     * for the existing actual counter. This never inserts a negative legacy allocation.
     * An outer locking clause on this UNION does not replace physical current reads.
     */
    public static function rows(PDO $db):string
    {
        $normal='SELECT original.id,original.club_id,original.transaction_id,original.entry_id,original.cents,original.request_key,original.voided_at,original.void_reason,original.id AS funding_allocation_id,NULL AS refund_id,NULL AS refund_item_id FROM finance_allocations original';
        if(!self::available($db))return '('.$normal.')';
        return '('.$normal." UNION ALL SELECT CONCAT('refund:',part.id),part.club_id,refund.counter_id,part.entry_id,-part.cents,CONCAT('refund:',refund.request_key,':',part.ordinal),refund.voided_at,IF(refund.voided_at IS NULL,NULL,refund.void_reason),part.allocation_id,refund.id,part.id FROM finance_partial_return_items part JOIN finance_partial_returns refund ON refund.club_id=part.club_id AND refund.id=part.return_id)";
    }

    /**
     * Read-only allocations for a selected_payments CTE (club_id, id, reversal_of).
     * Both branches first match the selected movement and its original against
     * physical indexes. Joining a global UNION on COALESCE afterwards can make
     * MySQL rescan every allocation of the club for every movement.
     * Financial decisions must still lock their physical sources separately.
     */
    public static function movementRows(PDO $db,bool $annualJournal=false,bool $resolvedSources=false,bool $indexReturnItems=false):string
    {
        // Drive the annual journal from the selected dates. Starting with allocations
        // makes MySQL scan every club movement for each COALESCE match.
        // The booking journal already projects DISTINCT original payment IDs
        // with NULL reversal_of. Both allocations and returns use that ID directly.
        $source=$resolvedSources?'t.id':'COALESCE(t.reversal_of,t.id)';
        $indexed=$annualJournal||$resolvedSources;
        $join=$indexed?'STRAIGHT_JOIN':'JOIN';
        $index=$indexed?'/*+ JOIN_INDEX(a allocations_transaction) */ ':'';
        $normal=<<<SQL
            SELECT {$index}t.id AS movement_id,t.reversal_of,a.club_id,a.id,a.transaction_id,a.entry_id,a.cents,
                   a.id AS funding_allocation_id,NULL AS refund_id,NULL AS refund_item_id
            FROM selected_payments t $join finance_allocations a
              ON a.club_id=t.club_id AND a.transaction_id=$source AND a.voided_at IS NULL
            SQL;
        if(!self::available($db))return $normal;
        // An annual selection can span the entire club history. If MySQL
        // starts with a refund, COALESCE on the movement side can rescan
        // the whole history for every item. The two disjoint cases below
        // can use the movement and reversal keys in either join order.
        // With stale statistics a club-only primary key scan can visit every
        // refund item for each return. The ordinal key starts with club and return.
        $items=$indexReturnItems?'/*+ JOIN_INDEX(p partial_return_ordinal) */ ':'';
        $returned=static fn(string $match):string=><<<SQL
            SELECT {$items}t.id,t.reversal_of,r.club_id,CONCAT('refund:',p.id),r.counter_id,p.entry_id,
                   -p.cents,p.allocation_id,r.id,p.id
            FROM selected_payments t JOIN finance_partial_returns r
              ON r.club_id=t.club_id AND $match AND r.voided_at IS NULL
            JOIN finance_partial_return_items p ON p.club_id=r.club_id AND p.return_id=r.id
            SQL;
        if(!$annualJournal||$resolvedSources)return $normal.' UNION ALL '.$returned('r.counter_id='.$source);
        return $normal.' UNION ALL '.$returned('t.reversal_of IS NULL AND r.counter_id=t.id')
            .' UNION ALL '.$returned('r.counter_id=t.reversal_of');
    }

    /** Explicit posting facts for the balance journal, with physical current proof reads. */
    public static function postings(PDO $db,string $club,string $transaction,bool $current=false):array
    {
        if($current&&!$db->inTransaction())throw new DomainException('Aktuelle Geldzuordnungen gemeinsam prüfen.',409);
        $q=$db->prepare('SELECT id,entry_id,cents FROM finance_allocations WHERE club_id=? AND transaction_id=? AND voided_at IS NULL ORDER BY id'.($current?' FOR SHARE NOWAIT':''));$q->execute([$club,$transaction]);$rows=$q->fetchAll();$returns=[];
        foreach(PaymentFundingLedger::counter($db,$club,$transaction,$current)['returns']as$first){
            $returns[]=['id'=>$first['id'],'request_sha256'=>$first['request_sha256'],'review_sha256'=>$first['review_sha256'],'result_sha256'=>$first['result_sha256']];
            foreach($first['items']as$item)$rows[]=['id'=>'refund:'.$item['id'],'entry_id'=>$item['entry_id'],'cents'=>-(int)$item['cents']];
        }
        return compact('rows','returns');
    }

    public static function assertAllocationMutable(PDO $db,string $club,string $allocation):void
    {
        if(!$db->inTransaction())throw new DomainException('Ursprüngliche Zuordnung und Rückzahlungen gemeinsam prüfen.',409);
        $q=$db->prepare("SELECT c.id FROM finance_reimbursement_claims c JOIN finance_allocations l ON l.club_id=c.club_id AND l.entry_id=c.entry_id WHERE l.club_id=? AND l.id=? AND c.state='paid' FOR SHARE NOWAIT");$q->execute([$club,$allocation]);
        if($q->fetchColumn())throw new DomainException('Diese Zuordnung belegt eine bezahlte private Erstattung. Erstattungsfall und ursprüngliche Zahlungsnachweise zuerst gesondert klären.',409);
        if(!self::available($db))return;
        $q=$db->prepare('SELECT part.id FROM finance_partial_return_items part JOIN finance_partial_returns refund ON refund.club_id=part.club_id AND refund.id=part.return_id WHERE part.club_id=? AND part.allocation_id=? AND refund.voided_at IS NULL FOR SHARE NOWAIT');$q->execute([$club,$allocation]);
        if($q->fetchColumn())throw new DomainException('Diese ursprüngliche Zahlungszuordnung belegt eine Teilrückzahlung. Deren gespeicherten Zusammenhang zuerst prüfen und gegebenenfalls ausdrücklich zurücknehmen.',409);
        if(Database::tableExists($db,'finance_transfer_settlement_items')&&Database::tableExists($db,'finance_transfer_settlements')){
            $q=$db->prepare('SELECT item.id FROM finance_transfer_settlement_items item JOIN finance_transfer_settlements proof ON proof.club_id=item.club_id AND proof.id=item.settlement_id WHERE item.club_id=? AND item.allocation_id=? AND item.released_at IS NULL AND proof.voided_at IS NULL FOR SHARE NOWAIT');$q->execute([$club,$allocation]);
            if($q->fetchColumn())throw new DomainException('Diese Zahlungszuordnung belegt die bestätigte Ausführung eines Bankauftrags. Dessen ursprünglichen Nachweis zuerst prüfen und ausdrücklich zurücknehmen.',409);
        }
    }

    public static function movementHasExecution(PDO $db,string $club,string $transaction,bool $current=false):bool
    {
        if($current&&!$db->inTransaction())throw new DomainException('Ursprüngliche Bankausführung gemeinsam prüfen.',409);if(!TransferSettlementOriginals::available($db))return false;
        $q=$db->prepare('SELECT item.id FROM finance_transfer_settlement_items item JOIN finance_transfer_settlements proof ON proof.club_id=item.club_id AND proof.id=item.settlement_id WHERE item.club_id=? AND item.source_id=? AND item.released_at IS NULL AND proof.voided_at IS NULL LIMIT 1'.($current?' FOR SHARE NOWAIT':''));$q->execute([$club,$transaction]);return $q->fetchColumn()!==false;
    }
}
