<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use PDO;
use DomainException;
final class ContributionMail
{
    public static function build(PDO $db,string $club,string $entryId,string $type):array
    {
        if(!in_array($type,['invoice','reminder'],true))throw new DomainException('Beitragsmail prüfen.');
        $own=!$db->inTransaction();
        try{
        if($own)$db->exec('START TRANSACTION');
        $q=$db->prepare('SELECT i.document_id,e.display_number,e.amount_cents FROM contribution_invoices i JOIN finance_entries e ON e.club_id=i.club_id AND e.id=i.entry_id WHERE i.club_id=? AND i.entry_id=? FOR SHARE NOWAIT');$q->execute([$club,$entryId]);$r=$q->fetch();
        if(!$r)throw new DomainException('Beitragsrechnung fehlt.');
        $r['paid']=PaymentFunding::paid($db,$club,$entryId,(int)$r['amount_cents'],true);
        $q=$db->prepare('SELECT snapshot FROM document_files WHERE club_id=? AND document_id=? ORDER BY revision DESC LIMIT 1 FOR SHARE NOWAIT');$q->execute([$club,$r['document_id']]);$snapshot=json_decode((string)$q->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
        $result=self::compose($db,$club,$type,$r,$snapshot);
        if($own)$db->commit();return $result;
        }catch(\Throwable$failure){if($own&&$db->inTransaction())$db->rollBack();if($failure instanceof \PDOException&&in_array((int)($failure->errorInfo[1]??0),[1205,3572],true))throw new DomainException('Beitragsrechnung oder Zahlung wird gerade bearbeitet. Bitte erneut prüfen.',503,$failure);throw $failure;}
    }

    /** Never send an invoice from a queue snapshot. Lock the current balance,
     * payer and issued document together before claiming the delivery. */
    public static function admission(PDO $db,string $club,string $entryId):array
    {
        if(!$db->inTransaction())throw new \LogicException('Gesperrte Aufnahme erforderlich.');
        $r=DocumentCatalog::query($db,"SELECT i.document_id,i.state,i.recipient_email,c.email,
            e.status,e.kind,e.amount_cents,e.display_number,r.entry_id AS reversed
            FROM contribution_invoices i
            JOIN finance_entries e ON e.club_id=i.club_id AND e.id=i.entry_id
            LEFT JOIN contacts c ON c.club_id=i.club_id AND c.id=i.recipient_contact_id
            LEFT JOIN finance_reversals r ON r.club_id=e.club_id AND r.entry_id=e.id
            WHERE i.club_id=? AND i.entry_id=? FOR SHARE NOWAIT",[$club,$entryId])->fetch(PDO::FETCH_ASSOC);
        if(!$r||$r['state']!=='issued')return ['status'=>'waiting'];
        if($r['status']==='cancelled'||$r['reversed']!==null)return ['status'=>'skipped'];
        $r['paid']=PaymentFunding::paid($db,$club,$entryId,(int)$r['amount_cents'],true);
        if($r['paid']>=(int)$r['amount_cents'])return ['status'=>'skipped'];
        if($r['kind']!=='contribution'||!filter_var($r['recipient_email'],FILTER_VALIDATE_EMAIL)||$r['recipient_email']!==$r['email'])
            return ['status'=>'blocked'];
        [$snapshot,$file]=ContributionInvoices::admissionOriginal($db,$club,$r);
        return ['status'=>'sending','to'=>$r['recipient_email'],'file'=>$file]
            +self::compose($db,$club,'invoice',$r,$snapshot);
    }

    /** Called only while the worker holds the current payment, original PDF
     * and recipient locks. Keep the independent amount check in dispatch. */
    public static function lockedDelivery(PDO $db,string $club,string $type,array $entry,array $snapshot):array
    {
        if(!$db->inTransaction())throw new \LogicException('Gesperrter Beitragsversand erforderlich.');
        if($entry['club_id']!==$club||$entry['kind']!=='contribution'||!in_array($type,['invoice','reminder'],true))
            throw new DomainException('Beitragsmail prüfen.');
        return self::compose($db,$club,$type,[
            'display_number'=>$entry['display_number'],'amount_cents'=>$entry['amount_cents'],'paid'=>$entry['allocated_cents'],
        ],$snapshot);
    }

    private static function compose(PDO $db,string $club,string $type,array $r,array $snapshot):array
    {
        $values=$snapshot['values']??[];
        if(!is_array($values))throw new DomainException('Angaben der Beitragsrechnung prüfen.');
        // Use the invoice's bank details and current balance; never redirect payment of an issued invoice.
        $remaining=(int)$r['amount_cents']-(int)$r['paid'];$values['ZAHLBETRAG']=ContributionRates::label($remaining);$values['RECHNUNGSNUMMER']=$r['display_number'];$values['VERWENDUNGSZWECK']=$r['display_number'];
        $q=$db->prepare("SELECT payload FROM club_settings WHERE club_id=? AND section='texts_contributions' FOR SHARE NOWAIT");$q->execute([$club]);$raw=$q->fetchColumn();$templates=$raw?json_decode($raw,true,64,JSON_THROW_ON_ERROR):SettingsSchema::templates('texts_contributions');
        $template=$templates[$type]??null;
        if(!is_string($template['subject']??null)||!is_string($template['message']??null))
            throw new DomainException('Mailvorlage für Beiträge prüfen.');
        $subject=SettingsSchema::interpolate($template['subject'],$values);$text=SettingsSchema::interpolate($template['message'],$values);
        // Always keep the reference visible for bank reconciliation even in a customized message.
        $text.="\n\nVerwendungszweck bei Überweisung (Rechnungsnummer): ".$r['display_number']."\nOffener Betrag: ".$values['ZAHLBETRAG'];
        return ['remaining_cents'=>$remaining,'subject'=>$subject,'text'=>$text,'attach_pdf'=>$type==='invoice'||!empty($template['attach_pdf']),'html'=>SettingsSchema::html($text),'club_name'=>(string)($values['VEREINSNAME']??'Mein Verein')];
    }
}
