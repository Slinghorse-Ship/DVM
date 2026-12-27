<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;
use PDO;

/** R 10b.1 Abs. 4 EStR. The tax review binds the office holder and image, never the pixels. */
final class DonationSignature
{
    use BoardSignatureBinding;

    /** Only for the next PDF on this instance. Never part of the stored proof. */
    private ?array $prepared=null;
    public function __construct(private PDO $db,private string $actor){}
    private function query(string $sql,array $args):\PDOStatement{return DocumentCatalog::query($this->db,$sql,$args);}
    private function currentLock():string{return $this->db->inTransaction()?' FOR SHARE NOWAIT':'';}

    public static function enabled(array $tax):bool
    {
        // The earlier informational checkbox alone was never a signing authorization.
        return ($tax['electronic_receipts']??false)===true&&($tax['receipt_notified_on']??'')!=='';
    }

    private function evidence(array $tax,?string &$pixels=null):array
    {
        $date=$tax['receipt_notified_on'];
        SettingsSchema::date($date);
        if($date<'1900-01-01'||$date>Finance::today()||empty($tax['receipt_authority_reviewed'])||
            empty($tax['notice_document_id'])||trim($tax['office'])===''||trim($tax['number'])==='')
            throw new DomainException('Bitte Anzeigedatum, Finanzamt, Steuernummer, Steuerbescheid und Zeichnungsberechtigung prüfen.',422);
        $holder=$this->firstBoard();
        if(!self::matches($tax['receipt_signatory'],$holder['name']))
            throw new DomainException('Unter Zeichnungsberechtigte Person den vollständigen Namen des ersten Vorstands eintragen.',422);
        $image=(new BoardSignature($this->db,$holder['actor_id']))->asset();
        if(!$image)throw new DomainException('Zuerst die Unterschrift des ersten Vorstands unter Mein Account hinterlegen.',422);
        $pixels=$image['bytes'];
        return ['notified_on'=>$date,'office'=>$tax['office'],'number'=>$tax['number'],'signer'=>$holder['actor_id'],
            'name'=>$holder['name'],'signatory'=>$tax['receipt_signatory'],'contact'=>$holder['contact_id'],
            'sha256'=>$image['sha256'],'attested'=>true,'binding'=>$this->signatureProof($image,$holder)];
    }

    private static function matches(string $signatory,string $name):bool
    {
        return preg_match('/(?<![\pL\pN])'.preg_quote($name,'/').'(?![\pL\pN])/iu',$signatory)===1;
    }

    /** Personal, one-document review, independent of stored signature or automatic authority. */
    public function personalSigner(string $signatory):array
    {
        Permissions::finance($this->db,$this->actor,true);
        $holder=$this->firstBoard();
        if($holder['actor_id']!==$this->actor||!self::matches($signatory,$holder['name']))
            throw new DomainException('Nur der eingetragene zeichnungsberechtigte erste Vorstand kann persönlich freigeben.',403);
        return $holder;
    }

    /** Called both in the reviewed plan and during the locked tax change. */
    public function approval(array $old,array $new):?array
    {
        if(!self::enabled($new)&&!self::enabled($old))return null;
        if(self::enabled($new)&&self::enabled($old)&&$old['receipt_notified_on']===$new['receipt_notified_on']){
            $this->procedure($new);
            return null;
        }
        Permissions::finance($this->db,$this->actor,true);
        if(!(new BoardSignature($this->db,$this->actor))->canUse())
            throw new DomainException('Nur der erste Vorstand oder ein Superuser darf die automatische Unterschrift ein- oder ausschalten.',403);
        return self::enabled($new)?$this->evidence($new):['attested'=>false];
    }

    public function procedure(array $tax):array
    {
        $this->prepared=null;
        if(!self::enabled($tax))return [];
        $club=Permissions::finance($this->db,$this->actor,true)['club_id'];
        $row=$this->query("SELECT version,payload,actor_id,happened_at FROM settings_revisions
            WHERE club_id=? AND section='receipt_signature' ORDER BY version DESC LIMIT 1".$this->currentLock(),[$club])->fetch();
        $proof=$this->evidence($tax,$pixels);
        if(!$row||json_decode($row['payload'],true,16,JSON_THROW_ON_ERROR)!==$proof)
            throw new DomainException('Vorstand, Unterschrift oder Steuerdaten haben sich geändert. Faksimile in den Steuereinstellungen ausschalten, speichern und erneut einschalten.',409);
        $proof+=['approved_by'=>$row['actor_id'],'approved_at'=>$row['happened_at'],'version'=>(int)$row['version']];
        $this->prepared=['proof'=>$proof,'pixels'=>$pixels];
        return $proof;
    }

    /** Standalone rendering of an earlier snapshot must obtain a fresh authorization. */
    public function render(array $snapshot):string
    {
        if(($snapshot['signature_mode']??'')==='board_facsimile')
            $this->procedure((new Settings($this->db,$this->actor))->section('tax')['data']);
        return $this->renderPrepared($snapshot);
    }

    /** Consume the verified image once. The transaction rebuilds the proof independently. */
    public function renderPrepared(array $snapshot):string
    {
        $prepared=$this->prepared;
        $this->prepared=null;
        unset($snapshot['signature_image']);
        if(($snapshot['signature_mode']??'')==='board_facsimile'){
            if(!$prepared||$prepared['proof']!==($snapshot['procedure']??null))
                throw new DomainException('Einstellung geändert. Bitte erneut prüfen.');
            $snapshot['signature_image']=base64_encode($prepared['pixels']);
        }
        return DocumentPreview::pdf($snapshot);
    }
}
