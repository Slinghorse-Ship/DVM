<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;
use PDO;

require_once __DIR__.'/../../Documents/AnnualDuesPortal.php';
require_once __DIR__.'/../../Settings/BoardSignature.php';

final class AnnualDuesRelease
{
    public function __construct(private PDO $db,private string $actor){}

    private function query(string $sql,array $args):\PDOStatement
    {
        return DocumentCatalog::query($this->db,$sql,$args);
    }

    /** Only the authorized signer can attest to the notification and release a facsimile. */
    public function procedure(array $input,array $rows):array
    {
        if(($input['digital']??'')!=='1')return [];
        if(array_unique(array_column($rows,'type'))!==['Mitgliedsbeitrag']||($input['attest']??'')!=='1')
            throw new DomainException('Nur reine Mitgliedsbeiträge auswählen und die Voraussetzungen der maschinellen Erstellung bestätigen.');
        $date=$input['notified_on']??'';
        $parsed=is_string($date)?\DateTimeImmutable::createFromFormat('!Y-m-d',$date):false;
        if(!$parsed||$parsed->format('Y-m-d')!==$date||$date>Finance::today())throw new DomainException('Tatsächliches Anzeigedatum eingeben.');
        $club=Permissions::finance($this->db,$this->actor,true)['club_id'];
        $tax=(new Settings($this->db,$this->actor))->section('tax')['data'];
        $name=$this->query("SELECT c.name FROM actors a JOIN contacts c ON c.club_id=a.club_id AND c.id=a.contact_id
            JOIN admission_board b ON b.club_id=a.club_id AND b.actor_id=a.id
            WHERE a.club_id=? AND a.id=? AND a.active=1 AND c.archived_at IS NULL AND b.enabled=1 AND b.office='1. Vorstand'",[$club,$this->actor])->fetchColumn();
        if(!$name||!preg_match('/(?<![\pL\pN])'.preg_quote($name,'/').'(?![\pL\pN])/iu',$tax['receipt_signatory']??'')||
            ($tax['membership_deductible']??'')!=='yes'||empty($tax['receipt_authority_reviewed']))
            throw new DomainException('Der hinterlegte zeichnungsberechtigte erste Vorstand muss selbst freigeben.');
        $asset=(new BoardSignature($this->db,$this->actor))->asset();
        if(!$asset)throw new DomainException('Hinterlegte Vorstandsunterschrift fehlt.');
        return ['notified_on'=>$date,'signer'=>$this->actor,'sha256'=>$asset['sha256'],'attested'=>true];
    }

    public function render(array $snapshot):string
    {
        if(($snapshot['signature_mode']??'')==='board_facsimile'){
            $asset=(new BoardSignature($this->db,$this->actor))->asset();
            if(!$asset||!hash_equals($snapshot['procedure']['sha256'],$asset['sha256']))throw new DomainException('Unterschrift geändert. Vorschau erneut prüfen.');
            // Never put raw pixels into the stored snapshot or form data.
            $snapshot['signature_image']=base64_encode($asset['bytes']);
        }
        return DocumentPreview::pdf($snapshot);
    }

    public function scanInfo(string $receipt,bool $lock=false):?array
    {
        $club=Permissions::finance($this->db,$this->actor,true)['club_id'];
        $r=$this->query("SELECT f.snapshot,f.sha256 FROM donation_receipts r JOIN documents d ON d.club_id=r.club_id AND d.id=r.document_id
          JOIN document_files f ON f.club_id=d.club_id AND f.document_id=d.id AND f.revision=1
          WHERE r.club_id=? AND r.id=? AND r.cancelled_at IS NULL AND d.state='active' AND d.origin='generated' AND d.kind='certificate'".
          ($lock?' FOR UPDATE NOWAIT':''),[$club,$receipt])->fetch();
        if(!$r)return null;
        $snap=json_decode($r['snapshot'],true);
        if(($snap['receipt_number']??null)!==$receipt||empty($snap['collection']['contact_id'])||
            array_unique(array_column($snap['collection']['rows'],'type'))!==['Mitgliedsbeitrag'])return null;
        $scan=$this->query('SELECT document_id FROM document_requests WHERE club_id=? AND request_key=?',[$club,AnnualDuesPortal::scanKey($receipt)])->fetchColumn();
        return ['ready'=>$snap['signature_mode']==='board_facsimile'||(bool)$scan,'name'=>strtok($snap['collection']['donor'],"\n"),
            'contact'=>$snap['collection']['contact_id'],'total'=>$snap['collection']['amount_cents'],'hash'=>$r['sha256'],'club'=>$club];
    }

    public function upload(string $receipt,array $file,string $confirm):void
    {
        if($confirm!=='1'||($file['error']??1)!==UPLOAD_ERR_OK||!is_string($file['tmp_name']??null)||
            !LiveUploads::file($file['tmp_name'])||filesize($file['tmp_name'])>10485760)
            throw new DomainException('Geprüftes, vollständig unterschriebenes PDF bis 10 MB auswählen.');
        $bytes=file_get_contents($file['tmp_name']);
        if(!is_string($bytes)||!str_starts_with($bytes,'%PDF-')||!str_contains(substr($bytes,-2048),'%%EOF'))
            throw new DomainException('Vollständiges PDF erforderlich.');
        $info=$this->scanInfo($receipt);
        if(!$info||$info['ready'])throw new DomainException('Keine offene Beitragsbestätigung.');
        $hash=hash('sha256',$bytes);
        $before=function()use($info,$receipt,$hash){
            if($this->scanInfo($receipt,true)!==$info)throw new DomainException('Bestätigung geändert.');
            if($this->query('SELECT 1 FROM document_files WHERE club_id=? AND sha256=? LIMIT 1',[$info['club'],$hash])->fetchColumn())
                throw new DomainException('Das PDF ist bereits hinterlegt. Bitte die unterschriebene Fassung prüfen.');
        };
        (new Documents($this->db,$this->actor))->generated('unterschrieben-'.$receipt.'.pdf',$bytes,
            ['kind'=>'certificate','scope'=>'finance','title'=>'Unterschriebene Ausfertigung '.$receipt,'document_date'=>Finance::today(),
             'notes'=>'Geprüfter Scan zum bestehenden Original. Kein weiterer Zuwendungsbetrag.'],
            AnnualDuesPortal::scanKey($receipt),
            ['kind'=>'signed_dues_scan','receipt'=>$receipt,'contact_id'=>$info['contact'],'sha256'=>$hash,'checked_by'=>$this->actor],
            $before);
    }
}
