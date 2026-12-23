<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;
use PDO;

require_once __DIR__.'/AnnualDuesRelease.php';

/** The review, paper archive reference and signed scan are distinct records for one original. */
final class DonationSigning
{
    public function __construct(private PDO $db,private string $actor){}
    private function query(string $sql,array $args):\PDOStatement{return DocumentCatalog::query($this->db,$sql,$args);}
    private static function key(string $receipt,string $stage):string
    {
        return substr(hash('sha256','donation-'.$stage.':'.$receipt),0,32);
    }

    /** Two batch reads at most. Never fetch PDF bytes or complete source snapshots for a list. */
    public function summaries(array $receipts):array
    {
        $ids=array_column(array_filter($receipts,static fn($r)=>empty($r['cancelled_at'])),'id');
        if(!$ids)return [];
        $club=Permissions::finance($this->db,$this->actor)['club_id'];
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $rows=$this->query("SELECT r.id,f.sha256, JSON_UNQUOTE(JSON_EXTRACT(f.snapshot,'$.signature_mode')) AS mode,
            JSON_EXTRACT(f.snapshot,'$.collection.rows[*].type') AS types,
            JSON_UNQUOTE(JSON_EXTRACT(f.snapshot,'$.collection.donor')) AS donor,
            JSON_EXTRACT(f.snapshot,'$.collection.amount_cents') AS cents
            FROM donation_receipts r JOIN documents d ON d.club_id=r.club_id AND d.id=r.document_id
            JOIN document_files f ON f.club_id=d.club_id AND f.document_id=d.id AND f.revision=1
            WHERE r.club_id=? AND r.id IN ($marks) AND r.cancelled_at IS NULL AND d.state='active'
            AND JSON_UNQUOTE(JSON_EXTRACT(f.snapshot,'$.receipt_number'))=r.id",[$club,...$ids]);
        $out=[];$pending=[];
        foreach($rows as $r){
            $id=$r['id'];$automatic=$r['mode']==='board_facsimile';
            if(!$automatic&&$r['mode']!=='handwritten')continue;
            $types=json_decode($r['types']??'[]',true);
            $dues=$types&&array_unique($types)===['Mitgliedsbeitrag'];
            $out[$id]=['automatic'=>$automatic,'ready'=>$automatic,'dues'=>$dues,
                'name'=>explode("\n",$r['donor']??'')[0],'total'=>(int)$r['cents']];
            if(!$automatic){
                $pending[$dues?AnnualDuesPortal::scanKey($id):self::key($id,'scan')]=[$id,$r['sha256'],'scan'];
                if(!$dues)$pending[self::key($id,'paper')]=[$id,$r['sha256'],'paper'];
            }
        }
        if(!$pending)return $out;
        $marks=implode(',',array_fill(0,count($pending),'?'));
        $scans=$this->query("SELECT q.request_key,f.snapshot FROM document_requests q
            JOIN documents d ON d.club_id=q.club_id AND d.id=q.document_id
            JOIN document_files f ON f.club_id=d.club_id AND f.document_id=d.id AND f.revision=1
            WHERE q.club_id=? AND q.request_key IN ($marks) AND d.state='active' AND d.origin='generated'
              AND d.kind='certificate'",[$club,...array_keys($pending)]);
        foreach($scans as $row){
            [$id,$hash,$stage]=$pending[$row['request_key']];
            $proof=json_decode($row['snapshot'],true,16,JSON_THROW_ON_ERROR);
            $dues=$out[$id]['dues'];
            if($stage==='paper'){
                $out[$id]['paper']=($proof['receipt']??null)===$id&&($proof['original_hash']??null)===$hash&&($proof['kind']??null)==='donation_paper';
                continue;
            }
            $out[$id]['ready']=($proof['receipt']??null)===$id&&($proof['kind']??null)===($dues?'signed_dues_scan':'donation_scan')
                &&($dues||($proof['original_hash']??null)===$hash);
        }
        return $out;
    }

    public static function label(?array $info,bool $write):string
    {
        if(!$info)return 'Dokument und Unterschriftsstatus öffnen';
        if($info['ready'])return $info['dues']?'Im Beitragszahlerkonto hinterlegt':
            ($info['automatic']?'Mit Vorstandsunterschrift ausgestellt':'Unterschriebene Fassung hinterlegt');
        if(!empty($info['paper']))return 'Doppel auf Papier abgelegt';
        return $write?'Unterschrift noch offen · Ablage dokumentieren':'Unterschrift noch offen';
    }

    public function state(string $id,bool $lock=false):?array
    {
        $club=Permissions::finance($this->db,$this->actor)['club_id'];
        $r=$this->query("SELECT r.id,f.snapshot,f.sha256 FROM donation_receipts r
            JOIN documents d ON d.club_id=r.club_id AND d.id=r.document_id
            JOIN document_files f ON f.club_id=r.club_id AND f.document_id=r.document_id AND f.revision=1
            WHERE r.club_id=? AND r.document_id=? AND d.state='active' AND d.origin='generated'
              AND d.kind='certificate' AND r.cancelled_at IS NULL".($lock?' FOR UPDATE NOWAIT':''),[$club,$id])->fetch();
        if(!$r)return null;
        $meta=json_decode($r['snapshot'],true,64,JSON_THROW_ON_ERROR);
        if(($meta['receipt_number']??null)!==$r['id'])return null;
        $rows=$meta['collection']['rows']??[];
        $dues=$rows&&array_unique(array_column($rows,'type'))===['Mitgliedsbeitrag'];
        $personal=($meta['donation_form']['kind']??'')==='goods'||in_array(true,array_column($rows,'waiver'),true);
        $state=['id'=>$id,'club'=>$club,'receipt'=>$r['id'],'hash'=>$r['sha256'],'dues'=>$dues,'personal'=>$personal,
            'signatory'=>$meta['authority']['signatory']??$meta['children'][0]['authority']['signatory']??'',
            'automatic'=>($meta['signature_mode']??null)==='board_facsimile','date'=>$meta['procedure']['notified_on']??'',
            'review'=>null,'scan'=>null,'paper'=>null,'location'=>null];
        if($state['automatic'])return $state;
        if(($meta['signature_mode']??null)!=='handwritten')return null;
        $scan=$dues?AnnualDuesPortal::scanKey($r['id']):self::key($r['id'],'scan');
        $review=self::key($r['id'],'review');
        $paper=self::key($r['id'],'paper');
        $q=$this->query("SELECT q.request_key,d.id,f.snapshot FROM document_requests q
            JOIN documents d ON d.club_id=q.club_id AND d.id=q.document_id
            JOIN document_files f ON f.club_id=d.club_id AND f.document_id=d.id AND f.revision=1
            WHERE q.club_id=? AND q.request_key IN (?,?,?) AND d.state='active' AND d.origin='generated' AND d.kind='certificate'".
            ($lock?' FOR SHARE NOWAIT':''),[$club,$scan,$review,$paper]);
        foreach($q as $row){
            $proof=json_decode($row['snapshot'],true,16,JSON_THROW_ON_ERROR);
            $stage=match($row['request_key']){$scan=>'scan',$paper=>'paper',default=>'review'};
            $expected=$dues&&$stage==='scan'?'signed_dues_scan':'donation_'.$stage;
            if(($proof['kind']??null)===$expected&&($proof['receipt']??null)===$r['id']
                &&($expected==='signed_dues_scan'||($proof['original_hash']??null)===$r['sha256'])){
                $state[$stage]=$row['id'];
                if($stage==='paper')$state['location']=$proof['location'];
            }
        }
        return $state;
    }

    private function pending(string $id,string $receipt,string $checked):array
    {
        Permissions::finance($this->db,$this->actor,true);
        $state=$this->state($id);
        if(!$state||$receipt!==$state['receipt']||$state['automatic']||$state['scan'])
            throw new DomainException('Bitte die aktuelle offene Bescheinigung aufrufen.');
        if($checked!=='1')throw new DomainException('Bitte zuerst die Angaben am Original prüfen und bestätigen.');
        return $state;
    }

    public function approve(string $id,string $receipt,string $checked):string
    {
        $state=$this->pending($id,$receipt,$checked);
        if(!$state['personal']||$state['review']||$state['paper'])throw new DomainException('Persönliche Prüfung nicht verfügbar.');
        $signature=new DonationSignature($this->db,$this->actor);
        $holder=$signature->personalSigner($state['signatory']);
        return $this->record($state,'review',['signer'=>$holder,'method'=>'account_confirmation']);
    }

    /** The club keeps the signed paper duplicate. This never supplies a signed PDF. */
    public function paper(string $id,string $receipt,string $checked,string $location):string
    {
        $state=$this->pending($id,$receipt,$checked);
        if(!$state['personal']||$state['paper'])throw new DomainException('Papierablage nicht verfügbar.');
        $location=trim($location);
        if(!preg_match('/\A[^\p{C}]{1,120}\z/u',$location)||!preg_match('/[\p{L}\p{N}]/u',$location))
            throw new DomainException('Bitte den Ablageort mit höchstens 120 Zeichen angeben.');
        return $this->record($state,'paper',['location'=>$location]);
    }

    private function record(array $state,string $stage,array $details):string
    {
        $receipt=$state['receipt'];
        $proof=['kind'=>'donation_'.$stage,'receipt'=>$receipt,'original_hash'=>$state['hash'],
            'checked_by'=>$this->actor,'reviewed_at'=>gmdate('c')]+$details;
        $pdf=DocumentPreview::pdf($proof+['donation_form'=>[]]);
        $title=$stage==='paper'?'Papierablage':'Interne Prüfung';
        return (new Documents($this->db,$this->actor))->generated($stage.'-'.$receipt.'.pdf',$pdf,
            ['title'=>$title.' '.$receipt,'kind'=>'certificate','scope'=>'finance','document_date'=>Finance::today(),
             'notes'=>'Interner Vermerk zur Bescheinigung. Kein Spendennachweis.'],
            self::key($receipt,$stage),$proof,function()use($state,$stage,$details){
                Permissions::finance($this->db,$this->actor,true);
                if($this->state($state['id'],true)!==$state)throw new DomainException('Bescheinigung inzwischen geändert.');
                if($stage==='review'&&(new DonationSignature($this->db,$this->actor))->personalSigner($state['signatory'])!==$details['signer'])
                    throw new DomainException('Zuständigkeit inzwischen geändert.');
            });
    }

    public function upload(string $id,string $receipt,string $checked,array $file):string
    {
        $state=$this->pending($id,$receipt,$checked);
        if($state['dues']){
            (new AnnualDuesRelease($this->db,$this->actor))->upload($receipt,$file,$checked);
            return $this->state($id)['scan']??throw new DomainException('Bitte den Scan prüfen.');
        }
        if(($file['error']??1)!==UPLOAD_ERR_OK||!is_string($file['tmp_name']??null)||!LiveUploads::file($file['tmp_name']))
            throw new DomainException('Bitte das unterschriebene PDF bis 10 MB auswählen.');
        $bytes=LiveUploads::bytes($file['tmp_name'],10485760);
        $docs=new Documents($this->db,$this->actor);
        $hash=hash('sha256',$bytes);
        DocumentPreview::checkDonationScan($bytes,$docs->file($id,1)['bytes']);
        return $docs->generated('unterschrieben-'.$receipt.'.pdf',$bytes,
            ['title'=>'Unterschriebene Fassung '.$receipt,'kind'=>'certificate','scope'=>'finance','document_date'=>Finance::today(),
             'notes'=>'Geprüfter Scan zur Bescheinigung '.$receipt.'. Kein zusätzlicher Zuwendungsbetrag.'],
            self::key($receipt,'scan'),['kind'=>'donation_scan','receipt'=>$receipt,'original_hash'=>$state['hash'],
                'sha256'=>$hash,'checked_by'=>$this->actor,'checked_at'=>gmdate('c')],
            function()use($id,$state,$hash){
                Permissions::finance($this->db,$this->actor,true);
                if($this->state($id,true)!==$state)throw new DomainException('Bescheinigung inzwischen geändert.');
                if($this->query('SELECT 1 FROM document_files WHERE club_id=? AND sha256=? LIMIT 1',[$state['club'],$hash])->fetchColumn())
                    throw new DomainException('Dieses PDF ist bereits hinterlegt. Bitte die unterschriebene Fassung prüfen.');
            });
    }
}
