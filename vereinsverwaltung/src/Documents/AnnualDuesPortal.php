<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;
use PDO;

/** Historical debtor from the invoice or annual posting. Never infer ownership from a family or email. */
final class AnnualDuesPortal
{
    public function __construct(private PDO $db,private string $actor){}

    private function query(string $sql,array $args):\PDOStatement
    {
        return DocumentCatalog::query($this->db,$sql,$args);
    }

    private function groups(string $club,?string $contact):array
    {
        if(!Database::tableExists($this->db,'member_dues_people')||!Database::tableExists($this->db,'donation_receipt_claims'))return [];
        $net=PaymentFunding::remainingSql($this->db,'l');
        $payer="COALESCE(NULLIF(i.recipient_contact_id,''),JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(e.notes),e.notes,'{}'),'$.payer')))";
        $args=[$club,Finance::today()];
        $filter='';
        if($contact!==null){$filter=' AND c.id=?';$args[]=$contact;}
        $result=$this->query("SELECT l.id allocation_id,t.booked_on,$net cents,c.id payer,c.name,c.address,
            e.notes,e.display_number,i.year billed_year,k.receipt_id FROM finance_entries e
            JOIN finance_allocations l ON l.club_id=e.club_id AND l.entry_id=e.id
            JOIN finance_transactions t ON t.club_id=l.club_id AND t.id=l.transaction_id
            LEFT JOIN contribution_invoices i ON i.club_id=e.club_id AND i.entry_id=e.id
            JOIN contacts c ON c.club_id=e.club_id AND c.id=$payer AND c.archived_at IS NULL
            LEFT JOIN donation_receipt_claims k ON k.club_id=l.club_id AND k.source_type='payment' AND k.source_id=l.id
            WHERE e.club_id=? AND e.kind='contribution' AND e.status<>'cancelled' AND l.voided_at IS NULL
            AND t.cents>0 AND t.reversal_of IS NULL AND t.booked_on<=? AND $net>0
            AND NOT EXISTS(SELECT 1 FROM finance_transactions r WHERE r.club_id=t.club_id AND r.reversal_of=t.id)
            AND NOT EXISTS(SELECT 1 FROM finance_reversals r WHERE r.club_id=e.club_id AND r.entry_id=e.id)
            AND (i.entry_id IS NOT NULL OR EXISTS(SELECT 1 FROM member_dues_people d WHERE d.club_id=e.club_id AND d.entry_id=e.id AND d.contact_id=c.id))
            $filter ORDER BY t.booked_on DESC,l.id",$args);
        $groups=[];
        foreach($result as $r){
            $details=json_decode($r['notes'],true);
            if(!empty($details['payer'])&&$r['payer']!==$details['payer'])continue;
            $year=substr($r['booked_on'],0,4);
            $key=$r['payer'].'/'.$year;
            $groups[$key]??=['year'=>$year,'contact'=>$r['payer'],'person'=>$r['name']."\n".$r['address'],
                'amount'=>0,'pending'=>0,'payments'=>[],'claims'=>[]];
            $row=['date'=>$r['booked_on'],'type'=>'Mitgliedsbeitrag','waiver'=>false,'amount_cents'=>(int)$r['cents'],
                'period'=>(int)($r['billed_year']??$details['year']??$year),'family'=>!empty($details['family'])];
            $groups[$key]['amount']+=$row['amount_cents'];
            if($r['receipt_id'])$groups[$key]['claims'][$r['receipt_id']][$r['allocation_id']]=$row;
            else{
                $groups[$key]['payments'][]=$row+['voucher'=>$r['display_number']];
                $groups[$key]['pending']+=$row['amount_cents'];
            }
        }
        return $groups;
    }

    private function issuer(string $club):string
    {
        $data=json_decode($this->query("SELECT payload FROM club_settings WHERE club_id=? AND section='club'",[$club])->fetchColumn()?:'{}',true);
        $issuer=trim(($data['name']??'')."\n".($data['street']??'')."\n".($data['postcode']??'').' '.($data['city']??''));
        if($issuer==='')throw new DomainException('Vereinsanschrift prüfen.');
        return $issuer;
    }

    private function draft(string $club,array $group,?string $issuer=null):array
    {
        if(!$group['pending']||count($group['payments'])>100)throw new DomainException('Jahresauswahl prüfen.');
        $issuer??=$this->issuer($club);
        return ['kind'=>'annual_dues_draft','collection'=>['donor'=>$group['person'],'amount_cents'=>$group['pending'],
            'from'=>$group['year'].'-01-01','to'=>min(Finance::today(),$group['year'].'-12-31'),
            'rows'=>array_reverse($group['payments']),'form'=>['issuer'=>$issuer]]];
    }

    /** Used by finance to check the individual drafts without issuing or claiming a payment. */
    public function financeDrafts():\Generator
    {
        $club=Permissions::finance($this->db,$this->actor,true)['club_id'];
        $issuer=null;
        foreach($this->groups($club,null) as $key=>$g)if($g['pending'])yield $key=>$this->draft($club,$g,$issuer??=$this->issuer($club));
    }

    public function boardDraft(string $contact,string $year):string
    {
        $club=Permissions::finance($this->db,$this->actor,true)['club_id'];
        if(!preg_match('/^[a-f0-9]{32}$/D',$contact)||!preg_match('/^20\d\d$/D',$year))throw new DomainException('Bitte Person und Zahlungsjahr prüfen.');
        $g=$this->groups($club,$contact)[$contact.'/'.$year]??null;
        if(!$g||!$g['pending'])throw new DomainException('Keine offenen Beitragszahlungen in diesem Jahr.');
        return DocumentPreview::pdf($this->draft($club,$g));
    }

    private function released(string $club,array $group,string $receipt,bool $download):?array
    {
        $q=$this->query("SELECT f.snapshot,d.id FROM donation_receipts r JOIN documents d ON d.club_id=r.club_id AND d.id=r.document_id
            JOIN document_files f ON f.club_id=d.club_id AND f.document_id=d.id AND f.revision=1
            WHERE r.club_id=? AND r.id=? AND r.cancelled_at IS NULL AND d.state='active' AND d.kind='certificate' AND d.origin='generated'",[$club,$receipt]);
        if(!$original=$q->fetch())return null;
        $snap=json_decode($original['snapshot'],true);
        $collection=$snap['collection']??[];
        if(($snap['receipt_number']??null)!==$receipt||($collection['contact_id']??null)!==$group['contact']||
            count($collection['rows']??[])!==count($group['claims'][$receipt]))return null;
        foreach($collection['rows'] as $line){
            $part=$group['claims'][$receipt][$line['claim_id']]??null;
            if(!$part||$line['type']!=='Mitgliedsbeitrag'||$part['date']!==$line['date']||$part['amount_cents']!==$line['amount_cents'])return null;
        }
        $id=$original['id'];
        if(($snap['signature_mode']??null)==='handwritten'){
            $row=$this->query("SELECT f.snapshot,f.document_id FROM document_requests r
                JOIN document_files f ON f.club_id=r.club_id AND f.document_id=r.document_id AND f.revision=1
                WHERE r.club_id=? AND r.request_key=?",[$club,self::scanKey($receipt)])->fetch();
            if(!$row)return null;
            $proof=json_decode($row['snapshot'],true);
            if(($proof['kind']??'')!=='signed_dues_scan'||$proof['receipt']!==$receipt||$proof['contact_id']!==$group['contact'])return null;
            $id=$row['document_id'];
        }elseif(($snap['signature_mode']??null)!=='board_facsimile'||empty($snap['procedure']['notified_on']))return null;
        $bytes=$download?',f.bytes':'';
        $file=$this->query("SELECT f.sha256 $bytes FROM documents d JOIN document_files f ON f.club_id=d.club_id AND f.document_id=d.id
            WHERE d.club_id=? AND d.id=? AND d.state='active' AND d.kind='certificate' AND d.origin='generated'
            AND f.revision=1 AND f.mime='application/pdf'",[$club,$id])->fetch();
        if(isset($proof)&&(!$file||!hash_equals($proof['sha256']??'',$file['sha256'])))return null;
        if(!$file||($download&&!hash_equals($file['sha256'],hash('sha256',$file['bytes']))))return null;
        return $file;
    }

    public static function scanKey(string $receipt):string{return substr(hash('sha256','signed-contribution:'.$receipt),0,32);}

    public function listing():array
    {
        $a=(new PortalDocuments($this->db,$this->actor))->actor();$out=[];
        foreach($this->groups($a['club_id'],$a['contact_id']) as $g){
            $files=[];
            foreach($g['claims'] as $receipt=>$parts)if($this->released($a['club_id'],$g,$receipt,false))$files[]=$receipt;
            $out[]=['year'=>$g['year'],'amount'=>$g['amount'],'pending'=>$g['pending'],'draft'=>count($g['payments'])<=100&&$g['pending']>0,
                'files'=>$files,'waiting'=>count($files)<count($g['claims'])];
        }
        return $out;
    }

    public function file(string $year,string $receipt):array
    {
        if(!preg_match('/^20\d\d$/D',$year))throw new DomainException('Jahr prüfen.');
        $a=(new PortalDocuments($this->db,$this->actor))->actor();
        $g=$this->groups($a['club_id'],$a['contact_id'])[$a['contact_id'].'/'.$year]??null;
        if(!$g)throw new DomainException('Kein eigener Beleg.');
        if($receipt==='draft'){
            return ['name'=>'Entwurf-Mitgliedsbeitrag-'.$year.'.pdf','bytes'=>DocumentPreview::pdf($this->draft($a['club_id'],$g))];
        }
        if(!isset($g['claims'][$receipt])||!($file=$this->released($a['club_id'],$g,$receipt,true)))throw new DomainException('Keine persönliche Freigabe.');
        return ['name'=>'Zuwendungsbestaetigung-'.$year.'-'.$receipt.'.pdf','bytes'=>DocumentPreview::protectedDonation($file['bytes'])];
    }
}
