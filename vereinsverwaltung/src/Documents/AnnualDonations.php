<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;
use PDO;

/** Annual activity, never a second tax certificate. Resolve the donor from financial links only. */
final class AnnualDonations
{
    public function __construct(private PDO $db,private string $actor){}

    private function groups(bool $personal,?string $contact=null,?string $year=null,bool $indexOnly=false):array
    {
        $a=$personal?(new PortalDocuments($this->db,$this->actor))->actor():Permissions::finance($this->db,$this->actor);
        if($personal)$contact=$a['contact_id'];
        if($year!==null&&!preg_match('/^20\d\d$/D',$year))throw new DomainException('Zahlungsjahr prüfen.');
        $today=Finance::today();$end=$year===null?$today:min($today,$year.'-12-31');
        $start=$year===null?'2000-01-01':$year.'-01-01';
        $net=PaymentFunding::remainingSql($this->db,'l');
        $sources=[
            'money'=>"SELECT d.contact_id,t.booked_on day_paid,$net cents,h.receipt_id,e.id source,l.id allocation
                FROM finance_allocations l
                JOIN finance_transactions t ON t.club_id=l.club_id AND t.id=l.transaction_id
                JOIN finance_entries e ON e.club_id=l.club_id AND e.id=l.entry_id
                JOIN donation_contacts d ON d.club_id=e.club_id AND d.source_type='entry' AND d.source_id=e.id
                LEFT JOIN donation_receipt_claims h ON h.club_id=l.club_id AND h.source_type='payment' AND h.source_id=l.id
                WHERE l.club_id=? AND e.kind='donation' AND e.status<>'cancelled' AND l.voided_at IS NULL
                AND t.cents>0 AND t.reversal_of IS NULL AND t.booked_on BETWEEN ? AND ?
                AND NOT EXISTS(SELECT 1 FROM finance_transactions x WHERE x.club_id=t.club_id AND x.reversal_of=t.id)
                AND NOT EXISTS(SELECT 1 FROM finance_reversals x WHERE x.club_id=e.club_id AND x.entry_id=e.id)",
            'goods'=>"SELECT d.contact_id,g.received_on day_paid,g.value_cents cents,h.receipt_id,g.id source,NULL allocation
                FROM goods_donations g
                JOIN donation_contacts d ON d.club_id=g.club_id AND d.source_type='goods' AND d.source_id=g.id
                LEFT JOIN donation_receipt_claims h ON h.club_id=g.club_id AND h.source_type='goods' AND h.source_id=g.id
                WHERE g.club_id=? AND g.received_on BETWEEN ? AND ?",
            'waiver'=>"SELECT w.contact_id,w.waived_on day_paid,w.amount_cents cents,h.receipt_id,w.id source,NULL allocation
                FROM donation_waivers w
                LEFT JOIN donation_waiver_receipt_claims h ON h.club_id=w.club_id AND h.waiver_id=w.id
                WHERE w.club_id=? AND w.cancelled_at IS NULL AND w.waived_on BETWEEN ? AND ?"
        ];
        $tax=DocumentCatalog::query($this->db,"SELECT payload FROM club_settings WHERE club_id=? AND section='tax'",[$a['club_id']])->fetchColumn();
        $deductible=json_decode((string)$tax,true)['membership_deductible']??'';
        if(in_array($deductible,['yes','yes_pending_notice'],true)){
            // One row per effective payment. A family link only validates the historical payer.
            $notes="IF(JSON_VALID(e.notes),e.notes,'{}')";
            $payer="NULLIF(JSON_UNQUOTE(JSON_EXTRACT($notes,'$.payer')),'')";
            $recipient="COALESCE(NULLIF(i.recipient_contact_id,''),$payer)";
            $sources['dues']="SELECT $recipient contact_id,t.booked_on day_paid,$net cents,h.receipt_id,e.id source,l.id allocation,
                COALESCE(i.year,JSON_UNQUOTE(JSON_EXTRACT($notes,'$.year'))) period_year,
                IF(COALESCE(JSON_UNQUOTE(JSON_EXTRACT($notes,'$.family')),'') IN ('','null'),0,1) family
                FROM finance_allocations l
                JOIN finance_transactions t ON t.club_id=l.club_id AND t.id=l.transaction_id
                JOIN finance_entries e ON e.club_id=l.club_id AND e.id=l.entry_id
                LEFT JOIN contribution_invoices i ON i.club_id=e.club_id AND i.entry_id=e.id
                LEFT JOIN donation_receipt_claims h ON h.club_id=l.club_id AND h.source_type='payment' AND h.source_id=l.id
                WHERE l.club_id=? AND e.kind='contribution' AND e.category='membership' AND e.status<>'cancelled'
                AND l.voided_at IS NULL AND t.cents>0 AND t.reversal_of IS NULL AND t.booked_on BETWEEN ? AND ?
                AND ($payer IS NULL OR $payer=$recipient)
                AND (NULLIF(i.recipient_contact_id,'') IS NOT NULL OR EXISTS(
                    SELECT 1 FROM member_dues_people d WHERE d.club_id=e.club_id AND d.entry_id=e.id AND d.contact_id=$recipient))
                AND NOT EXISTS(SELECT 1 FROM finance_transactions x WHERE x.club_id=t.club_id AND x.reversal_of=t.id)
                AND NOT EXISTS(SELECT 1 FROM finance_reversals x WHERE x.club_id=e.club_id AND x.entry_id=e.id)";
        }
        $rows=[];$args=[];
        foreach($sources as $kind=>$sql){
            $extra=$kind==='dues'?'':',NULL period_year,0 family';
            $rows[]="SELECT '$kind' kind,s.*$extra FROM ($sql) s WHERE s.cents>0".($contact!==null?' AND s.contact_id=?':'');
            array_push($args,$a['club_id'],$start,$end);
            if($contact!==null)$args[]=$contact;
        }
        array_push($args,$a['club_id']);
        $fields='b.source,b.allocation,b.period_year,b.family,proof.display_number voucher';
        $proof="LEFT JOIN finance_entries proof ON proof.club_id=c.club_id AND proof.id=b.source AND b.kind IN ('dues','money')";
        // The finance index needs source links only for unclaimed gifts. Keep the
        // full read set in caller transactions, including serializable reads.
        if($indexOnly&&!$this->db->inTransaction()){
            $unclaimed="r.id IS NULL OR CAST(r.id AS BINARY) IN ('','0')";
            $fields="IF($unclaimed,b.source,NULL) source,IF($unclaimed,b.allocation,NULL) allocation";
            $proof='';
        }
        $q=DocumentCatalog::query($this->db,"SELECT c.id,c.name,b.day_paid,b.kind,b.cents,$fields,r.id receipt,r.document_id FROM (".implode(' UNION ALL ',$rows).") b
            JOIN contacts c ON c.id=b.contact_id AND c.club_id=? AND c.archived_at IS NULL
            $proof
            LEFT JOIN donation_receipts r ON r.club_id=c.club_id AND r.id=b.receipt_id AND r.cancelled_at IS NULL
            ORDER BY YEAR(b.day_paid) DESC,c.name,c.id,b.day_paid,b.kind,b.cents,r.id",$args);
        $out=[];
        foreach($q as $r){
            $yr=substr($r['day_paid'],0,4);$k=$r['id'].'/'.$yr;$value=(int)$r['cents'];
            $out[$k]??=['contact'=>$r['id'],'name'=>$r['name'],'year'=>$yr,'as_of'=>min($today,$yr.'-12-31'),
                'total'=>0,'pending'=>0,'dues'=>0,'money'=>0,'goods'=>0,'waiver'=>0,'rows'=>[]];
            $out[$k]['total']+=$value;$out[$k][$r['kind']]+=$value;
            if(!$r['receipt']&&in_array($r['kind'],['money','waiver'],true))$out[$k]['pending']+=$value;
            if(!$personal){
                if($r['receipt'])$out[$k]['documents'][$r['receipt']]=$r['document_id'];
                elseif(in_array($r['kind'],['money','goods'],true))$out[$k]['unclaimed'][]=['source_id'=>$r['source'],'payment_id'=>$r['allocation']??'','kind'=>$r['kind'],'amount'=>$value,'day'=>$r['day_paid']];
            }
            if($indexOnly)continue;
            $out[$k]['rows'][]=['day'=>$r['day_paid'],'kind'=>$r['kind'],'amount'=>$value,'voucher'=>$r['voucher'],'receipt'=>$r['receipt'],
                'period'=>preg_match('/^20\d\d$/D',(string)$r['period_year'])?$r['period_year']:null,'family'=>(bool)$r['family']];
        }
        return $out;
    }

    public function own():array{return $this->groups(true);}
    public function finance():array{return $this->groups(false);}

    /** Same totals and links as finance(), with no PDF detail rows. */
    public function financeIndex():array{return $this->groups(false,indexOnly:true);}

    private function pdf(array $groups):string
    {
        if(count($groups)!==1)throw new DomainException('Für dieses Jahr liegt keine Spendenübersicht vor.');
        $g=reset($groups);
        $a=Permissions::actor($this->db,$this->actor);
        $data=DocumentCatalog::query($this->db,"SELECT payload FROM club_settings WHERE club_id=? AND section='club'",[$a['club_id']])->fetchColumn();
        $club=trim((string)(json_decode((string)$data,true)['name']??''));
        if($club==='')throw new DomainException('Vereinsname prüfen.');
        return DocumentPreview::pdf(['kind'=>'annual_donation_overview','collection'=>[
            'club'=>$club,'donor'=>$g['name'],'year'=>$g['year'],'as_of'=>$g['as_of'],'rows'=>$g['rows'],'total'=>$g['total']]]);
    }

    public function personalPdf(string $year):string{return $this->pdf($this->groups(true,null,$year));}
    public function financePdf(string $contact,string $year):string
    {
        if($contact==='')throw new DomainException('Zuwender auswählen.');
        return $this->pdf($this->groups(false,$contact,$year));
    }
}
