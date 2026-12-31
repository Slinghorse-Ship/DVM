<?php declare(strict_types=1);
namespace Kulturhus\Native\Treasury;

use Kulturhus\Native\Shared\Db;
use Kulturhus\Verein\{BankEvidence,Database,PaymentFunding,Permissions};
use PDO;
use DomainException;

/** Access through Books::evidence inside its authorised read transaction. */
final class Evidence
{
    private array $args;
    private ?string $selection=null;

    public function __construct(private PDO $db,private string $club,int $year)
    {
        $this->args=[$club,"$year-01-01",($year+1).'-01-01'];
    }

    // The same entry dates apply to lists and individual files. For one file,
    // probe only the linked entry's movements instead of materialising the year.
    private function buildSelection(bool $single):string
    {
        $period="WITH period_filter AS (SELECT ? club,? first_day,? next_day),
            selected_payments AS (SELECT t.* FROM finance_transactions t JOIN period_filter p
                ON t.club_id=p.club AND t.booked_on>=p.first_day AND t.booked_on<p.next_day),";
        if($single){
            $join='';
            $linked=$this->linkedPayment();
        }else{
            $links=PaymentFunding::movementRows($this->db,annualJournal:true);
            $period.=" links AS ($links), linked_entries AS (SELECT DISTINCT club_id,entry_id FROM links),";
            $join='LEFT JOIN linked_entries l ON l.club_id=e.club_id AND l.entry_id=e.id';
            $linked='l.entry_id IS NOT NULL';
        }
        return "$period
            entries AS (SELECT e.*,r.reversed_on,r.reason FROM finance_entries e JOIN period_filter p ON e.club_id=p.club
                LEFT JOIN finance_reversals r ON r.club_id=e.club_id AND r.entry_id=e.id
                $join
                WHERE (e.document_date>=p.first_day AND e.document_date<p.next_day)
                    OR (r.reversed_on>=p.first_day AND r.reversed_on<p.next_day)
                    OR $linked) ";
    }

    private function linkedPayment():string
    {
        // Match movementRows' COALESCE(t.reversal_of,t.id) with two keyed
        // probes. Both the original and its reversal can qualify independently.
        $movement=static fn(string $id):string=>"(EXISTS(SELECT 1 FROM selected_payments t
                WHERE t.club_id=e.club_id AND t.id=$id AND t.reversal_of IS NULL)
            OR EXISTS(SELECT 1 FROM selected_payments t WHERE t.club_id=e.club_id AND t.reversal_of=$id))";
        $direct="EXISTS(SELECT /*+ JOIN_INDEX(a allocations_entry) */ 1 FROM finance_allocations a
            WHERE a.club_id=e.club_id AND a.entry_id=e.id AND a.voided_at IS NULL AND ".$movement('a.transaction_id').')';
        if(!PaymentFunding::available($this->db))return $direct;
        return $direct." OR EXISTS(SELECT /*+ JOIN_INDEX(i partial_return_entry) */ 1 FROM finance_partial_return_items i
            JOIN finance_partial_returns r ON r.club_id=i.club_id AND r.id=i.return_id
            WHERE i.club_id=e.club_id AND i.entry_id=e.id AND r.voided_at IS NULL AND ".$movement('r.counter_id').')';
    }

    private function rows(string $sql,array $args=[],bool $single=false):array
    {
        $selection=$single?$this->buildSelection(true):$this->selection;
        return Db::run($this->db,$selection.$sql,[...$this->args,...$args])->fetchAll(PDO::FETCH_ASSOC);
    }

    private function proofs(?string $key=null):array
    {
        // For the complete list, probe links by document and build only the
        // eligible entry keys once. Merging entries here can rescan every
        // linked payment for every proof. Keep single downloads selective.
        $entries=$key===null?'(SELECT DISTINCT club_id,id FROM entries)':'entries';
        $select=$key===null?'SELECT /*+ JOIN_INDEX(l PRIMARY) */':'SELECT';
        $columns=$key===null?'d.id,d.title,d.kind,d.document_date,f.revision,f.name,f.sha256,e.id entry_id':'f.name,f.bytes,f.sha256';
        // Keep the original collation and comparison for every key. For
        // generated links, also probe the indexed ID and integer revision.
        // Older IDs can contain colons, so split only at the final one.
        $filter=$key===null?'':' AND CONCAT(d.id,CHAR(58),f.revision)=?';
        $args=$key===null?[]:[$key];
        if($key!==null&&preg_match('/\A(.*):(-?[0-9]{1,10})\z/su',$key,$parts)){
            $filter.=' AND d.id=? AND f.revision=?';
            $args[]=$parts[1];$args[]=$parts[2];
        }
        return $this->rows("$select DISTINCT $columns FROM documents d JOIN period_filter p ON d.club_id=p.club
            JOIN document_files f ON f.club_id=d.club_id AND f.document_id=d.id
            JOIN document_folders folder ON folder.club_id=d.club_id AND folder.id=d.folder_id
            LEFT JOIN document_links l ON l.club_id=d.club_id AND l.document_id=d.id AND l.source_type='entry'
            LEFT JOIN $entries e ON e.club_id=l.club_id AND e.id=l.source_id
            WHERE d.state IN ('active','archived') AND d.admission_only=0 AND folder.admission_only=0
            AND folder.scope='finance' AND JSON_LENGTH(d.scopes)=1 AND JSON_CONTAINS(d.scopes,JSON_QUOTE('finance'))
            AND COALESCE((SELECT h.action FROM document_history h WHERE h.club_id=d.club_id AND h.document_id=d.id
                AND h.action IN ('trashed','trash-restored') ORDER BY h.sequence DESC LIMIT 1),'')<>'trashed'
            AND (e.id IS NOT NULL OR (d.document_date>=p.first_day AND d.document_date<p.next_day
                AND (d.kind IN ('receipt','invoice','record') OR EXISTS(SELECT 1 FROM document_links a
                    WHERE a.club_id=d.club_id AND a.document_id=d.id AND a.source_type='account')))) $filter".($key===null?' ORDER BY d.id,f.revision':''),
            $args,single:$key!==null);
    }

    public function download(string $key):array
    {
        $file=$this->proofs($key)[0]??null;
        if(!$file||!hash_equals($file['sha256'],hash('sha256',$file['bytes'])))
            throw new DomainException('Originalbeleg nicht verfügbar.',403);
        return $file;
    }

    public function movements(bool $full=false):array
    {
        $this->selection??=$this->buildSelection(false);
        [$allocated,$args]=PaymentFunding::catalogueConsumption($this->db,$this->club);
        return Database::withTableCache($this->db,fn()=>$this->readMovements($full,$allocated,$args));
    }

    private function readMovements(bool $full,string $allocated,array $args):array
    {
        BankEvidence::primeCatalogue($this->db);
        $enabled=Permissions::pageModules($this->db)['bank_sources']??Database::tableCount($this->db,['bank_transaction_sources']);
        $candidate=$enabled?'NOT ('.BankEvidence::unprovedSql($this->db).')':'0';
        // With fresh imports MySQL can scan the club twice per payment.
        // Probe each leg by (club, transaction) even when the other leg falls
        // outside this year. Neither index is unique. Preserve every match,
        // including voided pairs, in movement ID order within each payment.
        $payments=$this->rows("SELECT t.id,t.account_id,t.source AS recorded_source,$candidate has_proof,t.booked_on,t.description,t.counterparty,t.cents,t.reversal_of,a.name,a.kind,
            m.outgoing_id,m.incoming_id,m.reason,m.voided_at,
            r.booked_on reversed_on,$allocated allocated_cents
            FROM selected_payments t
            LEFT JOIN finance_transactions r ON r.club_id=t.club_id AND r.reversal_of=t.id
            JOIN finance_accounts a ON a.club_id=t.club_id AND a.id=t.account_id
            LEFT JOIN LATERAL (
                SELECT /*+ JOIN_INDEX(leg internal_outgoing) */ id,outgoing_id,incoming_id,reason,voided_at FROM finance_internal_movements leg
                WHERE club_id=t.club_id AND outgoing_id=t.id
                UNION ALL
                SELECT /*+ JOIN_INDEX(leg internal_incoming) */ id,outgoing_id,incoming_id,reason,voided_at FROM finance_internal_movements leg
                WHERE club_id=t.club_id AND incoming_id=t.id AND outgoing_id<>t.id
            ) m ON TRUE
            ORDER BY t.booked_on,t.id,m.id",$args);
        // The presence flag alone never establishes an amount. Verify the physical originals.
        $pending=array_filter($payments,static fn($row)=>$row['has_proof']);
        if($pending){
            $verified=BankEvidence::annotate($this->db,$this->club,array_values($pending));
            foreach(array_keys($pending) as $i=>$key)$payments[$key]=$verified[$i];
        }
        $links=[];
        foreach($this->rows('SELECT movement_id,entry_id,cents,reversal_of FROM links ORDER BY movement_id,id')as$l)$links[$l['movement_id']][]=$l;
        $columns=$full?'*':'id,display_number,document_date,amount_cents';
        $entries=array_column($this->rows("SELECT $columns FROM entries ORDER BY document_date,number"),null,'id');
        $files=[];
        foreach($this->proofs()as$r)$files[$r['entry_id']??''][]=$r;
        return compact('payments','links','entries','files');
    }

    public function listing(?string $receiptPage=null):array
    {
        $facts=$this->movements(true);
        $positions=[];
        foreach($this->rows('SELECT a.* FROM accounting_positions a JOIN entries e ON e.club_id=a.club_id AND e.id=a.entry_id ORDER BY a.ordinal')as$r)
            $positions[$r['entry_id']][]=$r;
        return $facts+compact('positions')+$this->registerEvidence($facts['payments'],$receiptPage);
    }

    /** Register writes UTC DATE_ATOM. Older receipts can have a plain UTC DATETIME. */
    private static function paidAt(?string $value,\DateTimeZone $utc):?string
    {
        if(!preg_match('/^\d{4}-\d\d-\d\d(?: \d\d:\d\d:\d\d|T\d\d:\d\d:\d\d(?:Z|[+-](?:0\d|1[0-3]):[0-5]\d|[+-]14:00))$/D',$value??''))return null;
        $date=\DateTimeImmutable::createFromFormat($value[10]==='T'?DATE_ATOM:'Y-m-d H:i:s',$value,$utc);
        if(!$date||\DateTimeImmutable::getLastErrors())return null;
        return $date->setTimezone($utc)->format('Y-m-d H:i:s');
    }

    private function registerEvidence(array $payments,?string $receiptPage):array
    {
        $utc=new \DateTimeZone('UTC');
        $local=new \DateTimeZone('Europe/Berlin');
        $boundary=static fn($day)=>(new \DateTimeImmutable($day,$local))->setTimezone($utc)->format('Y-m-d H:i:s');
        $start=$boundary($this->args[1]);
        $end=$boundary($this->args[2]);
        $display=static fn($time)=>(new \DateTimeImmutable($time,$utc))->setTimezone($local)->format('Y-m-d H:i:s T');

        // Only the full view needs every tax line. Page selection and financial
        // detail lookup share the same authorised read transaction.
        $paged=$receiptPage!==null&&$receiptPage!=='all';
        $tax=$paged?'':"JSON_EXTRACT(s.receipt_json,'$.tax') tax_lines,";
        // Filter before transferring receipt data. One adjacent date on each side covers
        // all supported UTC offsets. Only the exact UTC comparison decides the year.
        // Keep undated receipts for year closings and independently dated refunds.
        $sales=$linkedSales=$saleShifts=[];
        $rows=Db::run($this->db,"SELECT s.id,s.shift_id,s.state,s.total_cents,s.cash_cents,s.voucher_cents,
            JSON_UNQUOTE(JSON_EXTRACT(s.receipt_json,'$.created_at')) paid_at,
            {$tax}c.shift_id year_closing,f.refund_times
            FROM pos_sales s LEFT JOIN pos_closings c ON c.club_id=s.club_id AND c.shift_id=s.shift_id
                AND c.closed_at>=? AND c.closed_at<?
            LEFT JOIN (
                SELECT r.club_id,r.sale_id,JSON_OBJECTAGG(a.sequence,a.happened_at) refund_times
                FROM audit_events a JOIN pos_refunds r ON r.club_id=a.club_id AND r.sale_id=a.object_id AND r.state='confirmed'
                WHERE a.club_id=? AND a.action='pos.refund.confirmed'
                    AND CAST(a.object_id AS BINARY)=CAST(r.sale_id AS BINARY)
                    AND LEFT(a.happened_at,10) BETWEEN ? AND ?
                GROUP BY r.club_id,r.sale_id
            ) f ON f.club_id=s.club_id AND f.sale_id=s.id
            WHERE s.club_id=? AND s.state IN ('paid','refunded')
                AND (c.shift_id IS NOT NULL OR (s.state='refunded' AND f.sale_id IS NOT NULL)
                    OR LEFT(JSON_UNQUOTE(JSON_EXTRACT(s.receipt_json,'$.created_at')),10) BETWEEN ? AND ?)",
            [$start,$end,$this->club,substr($start,0,10),$this->args[2],
                $this->club,substr($start,0,10),$this->args[2]]);
        while($sale=$rows->fetch(PDO::FETCH_ASSOC)){
            $time=self::paidAt($sale['paid_at'],$utc);
            $primary=$time!==null&&$time>=$start&&$time<$end;
            // One row per receipt. Keep the last valid confirmation in audit order.
            $sale['refunded_at']=null;
            if($sale['refund_times']!==null){
                $events=json_decode($sale['refund_times'],true,4,JSON_THROW_ON_ERROR);
                krsort($events,SORT_NUMERIC);
                foreach($events as$value){
                    $confirmed=self::paidAt($value,$utc);
                    if($confirmed!==null&&$confirmed>=$start&&$confirmed<$end){
                        $sale['refunded_at']=$display($confirmed);
                        break;
                    }
                }
            }
            unset($sale['refund_times']);
            if(!$primary&&$sale['year_closing']===null&&$sale['refunded_at']===null)continue;
            $sale['paid_at']=$time;
            if(!$paged)$sale['lines']=self::taxLines($sale['tax_lines']);
            unset($sale['tax_lines'],$sale['year_closing']);
            if($primary){
                $saleShifts[$sale['shift_id']]=true;
                $sales[]=$sale;
            }else $linkedSales[]=$sale;
        }
        $chronological=static function(array &$list)use($display){
            usort($list,static fn($a,$b)=>[$a['paid_at']??'Z',$a['id']]<=>[$b['paid_at']??'Z',$b['id']]);
            foreach($list as &$sale)if($sale['paid_at']!==null)$sale['paid_at']=$display($sale['paid_at']);
        };
        $chronological($sales);
        $chronological($linkedSales);

        $closings=$linkedClosings=$paymentShifts=[];
        $selected=array_fill_keys(array_column($payments,'id'),true);
        // Filter before sorting the large reports. Keep links across year boundaries
        // using the exact shifts and payments already selected in this transaction.
        $ids="SELECT id FROM JSON_TABLE(?, '$[*]' COLUMNS(id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin PATH '$')) AS ids";
        $paymentIds=json_encode(array_column($payments,'id'),JSON_THROW_ON_ERROR);
        $rows=Db::run($this->db,"SELECT shift_id,closed_at,expected_cents,counted_cents,variance_cents,reason,adjustment_id,report_json
            FROM pos_closings WHERE club_id=? AND (
                (closed_at>=? AND closed_at<?) OR shift_id IN ($ids) OR adjustment_id IN ($ids)
                OR JSON_UNQUOTE(JSON_EXTRACT(report_json,'$.transfer')) IN ($ids))
            ORDER BY closed_at,shift_id",
            [$this->club,$start,$end,json_encode(array_keys($saleShifts),JSON_THROW_ON_ERROR),$paymentIds,$paymentIds]);
        while($closing=$rows->fetch(PDO::FETCH_ASSOC)){
            $shift=$closing['shift_id'];
            $report=json_decode($closing['report_json'],true,32,JSON_THROW_ON_ERROR);
            $closing['payments']=[];
            foreach([$closing['adjustment_id'],$report['transfer']??null]as$id){
                if(is_string($id)&&isset($selected[$id])){
                    $closing['payments'][]=$id;
                    $paymentShifts[$id][]=$shift;
                }
            }
            $primary=$closing['closed_at']>=$start&&$closing['closed_at']<$end;
            if(!$primary&&!isset($saleShifts[$shift])&&!$closing['payments'])continue;
            $closing['closed_at']=$display($closing['closed_at']);
            $closing['report_json']=json_encode(array_intersect_key($report,array_flip(['groups','entries','unassigned','transfer'])),JSON_THROW_ON_ERROR);
            unset($closing['adjustment_id']);
            if($primary)$closings[$shift]=$closing;
            else $linkedClosings[$shift]=$closing;
        }
        $audit=compact('sales','linkedSales','closings','linkedClosings','paymentShifts');
        if(!$paged)return $audit;
        $receipts=new ReceiptPage($audit,$receiptPage);
        $this->loadPageLines($receipts);
        return compact('receipts','closings','linkedClosings','paymentShifts');
    }

    private static function taxLines(?string $json):array
    {
        static $fields=['quantity'=>true,'label'=>true,'gross'=>true,'mode'=>true,'tax'=>true,'sphere'=>true,'account'=>true];
        $lines=[];
        foreach(json_decode($json??'[]',true,32,JSON_THROW_ON_ERROR)??[]as$line){
            $lines[]=array_intersect_key($line,$fields);
        }
        return $lines;
    }

    private function loadPageLines(ReceiptPage $page):void
    {
        $ids=[];
        foreach($page->visible as$rows)foreach($rows as$row)$ids[]=$row['id'];
        if(!$ids)return;
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $tax=Db::run($this->db,"SELECT id,JSON_EXTRACT(receipt_json,'$.tax') FROM pos_sales
            WHERE club_id=? AND id IN ($marks) AND state IN ('paid','refunded')",
            [$this->club,...$ids])->fetchAll(PDO::FETCH_KEY_PAIR);
        if(count($tax)!==count($ids))throw new DomainException('Bonliste geändert. Bitte erneut öffnen.');
        foreach($page->visible as$group=>$rows){
            foreach($rows as$i=>$row)$page->visible[$group][$i]['lines']=self::taxLines($tax[$row['id']]);
        }
    }
}
