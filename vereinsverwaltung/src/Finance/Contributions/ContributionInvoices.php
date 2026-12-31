<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use PDO;
use Kulturhus\Verein\Finance\Contributions\ContributionRunRequests;
use DomainException;
use Kulturhus\Verein\Infrastructure\Database\Transactions;

/** Immutable issued invoices for actual annual dues; incomplete details remain a visible draft. */
final class ContributionInvoices
{
    // Only used by the short-lived manual approval loop with reviewed,
    // locked bank settings. The same account row stays locked until outer commit.
    private ?string $lockedOfflineAccount=null;

    public function __construct(private PDO $db,private string $actorId,private ?Documents\ContributionPdfBatch $batch=null,
        private ?ContributionRunRequests $approval=null){}
    /** An incomplete invoice may have earlier draft revisions before its actual issued original. */
    public function currentOriginal(string $entryId):array
    {
        $own=!$this->db->inTransaction();
        try{
            if($own)$this->db->exec('START TRANSACTION');$actor=Permissions::finance($this->db,$this->actorId);
            $invoice=DocumentCatalog::query($this->db,'SELECT * FROM contribution_invoices WHERE club_id=? AND entry_id=? FOR SHARE NOWAIT',[$actor['club_id'],$entryId])->fetch();if(!$invoice)throw new DomainException('Beitragsrechnung fehlt.',404);
            $file=DocumentCatalog::query($this->db,'SELECT * FROM document_files WHERE club_id=? AND document_id=? ORDER BY revision DESC LIMIT 1 FOR SHARE NOWAIT',[$actor['club_id'],$invoice['document_id']])->fetch();if(!$file)throw new DomainException('Ursprüngliches Beitragsrechnungs-PDF fehlt.',503);
            $original=(new Documents($this->db,$this->actorId))->currentFinancialOriginal($invoice['document_id'],(int)$file['revision']);
            $snapshot=self::verify($invoice,$file,$original);
            $result=compact('invoice','file','snapshot','original');if($own)$this->db->commit();return $result;
        }catch(\Throwable$failure){if($own&&$this->db->inTransaction())$this->db->rollBack();if($failure instanceof \PDOException&&in_array((int)($failure->errorInfo[1]??0),[1205,3572],true))throw new DomainException('Beitragsrechnung oder Zahlung wird gerade bearbeitet. Bitte erneut prüfen.',503,$failure);throw $failure;}
    }
    private static function verify(array $invoice,array $file,array $original,bool $digestOnly=false):array
    {
        if($original['trashed'])throw new DomainException('Beitragsrechnung zuerst aus dem Papierkorb wiederherstellen.',409);
        $snapshot=json_decode($file['snapshot'],true,64,JSON_THROW_ON_ERROR);
        $prefix=$digestOnly?$file['prefix']:substr($file['bytes'],0,5);
        $digest=$digestOnly?$file['digest']:hash('sha256',$file['bytes']);
        if($file['mime']!=='application/pdf'||$prefix!=='%PDF-'||!hash_equals($file['sha256'],$digest)||($snapshot['draft']??null)!==($invoice['state']==='draft')||$original['document']['kind']!=='invoice'||$original['document']['origin']!=='generated')throw new DomainException('Ursprüngliches Beitragsrechnungs-PDF bitte prüfen lassen.',503);
        return $snapshot;
    }

    /** Called with the invoice locked by the contribution worker. Inspect the
     * first revision in MySQL, transfer the PDF only for final preparation. */
    public function deliveryOriginal(string $club,string $entryId,string $documentId,bool $withBytes):array
    {
        $head=(new Documents($this->db,$this->actorId))->lockedFinancialHeads($club,[$documentId])[$documentId];
        $file=$head['file']??throw new DomainException('Ursprüngliches Beitragsrechnungs-PDF fehlt.',503);
        $fields=$withBytes?'f.bytes':"LEFT(f.bytes,5) AS prefix,SHA2(f.bytes,256) AS digest";
        $row=DocumentCatalog::query($this->db,"SELECT i.state,f.snapshot,$fields
            FROM contribution_invoices i JOIN document_files f ON f.club_id=i.club_id AND f.document_id=i.document_id
            WHERE i.club_id=? AND i.entry_id=? AND i.document_id=? AND f.revision=? FOR SHARE NOWAIT",
            [$club,$entryId,$documentId,$file['revision']])->fetch(PDO::FETCH_ASSOC);
        if(!$row)throw new DomainException('Beitragsrechnung inzwischen geändert. Bitte erneut prüfen.',409);
        $snapshot=self::verify($row,$file+$row,$head,!$withBytes);
        $proof=[$file['revision'],$file['sha256'],hash('sha256',$row['snapshot'])];
        if($withBytes)$file['bytes']=$row['bytes'];
        return compact('snapshot','proof','file');
    }

    /** Internal first-invoice worker. The caller holds the admission and
     * invoice locks. Read the file and its snapshot from the same revision. */
    public static function admissionOriginal(PDO $db,string $club,array $invoice):array
    {
        if(!$db->inTransaction())throw new \LogicException('Gesperrte Aufnahme erforderlich.');
        $file=DocumentCatalog::query($db,"SELECT f.name,f.mime,f.bytes,f.sha256,f.snapshot,d.kind,d.origin,
            (SELECT h.action FROM document_history h WHERE h.club_id=d.club_id AND h.document_id=d.id
                AND h.action IN ('trashed','trash-restored') ORDER BY h.sequence DESC LIMIT 1 FOR SHARE NOWAIT) AS last_action
            FROM documents d JOIN document_files f ON f.club_id=d.club_id AND f.document_id=d.id
            WHERE d.club_id=? AND d.id=? ORDER BY f.revision DESC LIMIT 1 FOR SHARE NOWAIT",
            [$club,$invoice['document_id']])->fetch(PDO::FETCH_ASSOC);
        if(!$file)throw new DomainException('Ursprüngliches Beitragsrechnungs-PDF fehlt.');
        $snapshot=self::verify($invoice,$file,['document'=>$file,'trashed'=>$file['last_action']==='trashed']);
        if(($snapshot['recipient_email']??null)!==$invoice['recipient_email']
            ||($snapshot['payment_reference']??null)!==$invoice['display_number'])
            throw new DomainException('Rechnungsempfänger oder Rechnungsnummer prüfen.');
        return [$snapshot,array_intersect_key($file,array_flip(['name','mime','bytes']))];
    }

    /** Verify at most 8 MiB of originals per query, or a single larger file. */
    public function reviewProofs(string $club,array $ids):array
    {
        if(!$ids)return [];
        if(!$this->db->inTransaction()||count($ids)>250)throw new \LogicException('Gesperrte Beitragsprüfung erforderlich.');
        if(Permissions::finance($this->db,$this->actorId)['club_id']!==$club)
            throw new DomainException('Vereinszuordnung inzwischen geändert.',403);
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $rows=DocumentCatalog::query($this->db,"SELECT * FROM contribution_invoices WHERE club_id=? AND entry_id IN ($marks)
            ORDER BY document_id FOR SHARE NOWAIT",[$club,...$ids])->fetchAll();
        $heads=(new Documents($this->db,$this->actorId))->lockedFinancialHeads($club,array_column($rows,'document_id'));
        $proofs=[];$group=[];$size=0;
        foreach($rows as $invoice){
            $id=$invoice['document_id'];$head=$heads[$id];
            if(!isset($head['file']))throw new DomainException('Ursprüngliches Beitragsrechnungs-PDF fehlt.',503);
            $weight=$head['snapshot_bytes']+(int)$head['file']['size'];
            if($group&&$size+$weight>8388608){
                $proofs+=$this->verifyFiles($club,$group,$heads);
                $group=[];$size=0;
            }
            $size+=$weight;
            $group[$id][]=$invoice;
        }
        if($group)$proofs+=$this->verifyFiles($club,$group,$heads);
        return $proofs;
    }

    private function verifyFiles(string $club,array $group,array $heads):array
    {
        $args=[$club];$proofs=[];
        $marks=implode(',',array_fill(0,count($group),'(?,?)'));
        foreach($group as $id=>$invoices)array_push($args,$id,$heads[$id]['file']['revision']);
        // Verify the complete locked revision in MySQL as in deliveryOriginal().
        // The review needs the snapshot and proof, never the attachment.
        $files=DocumentCatalog::query($this->db,"SELECT document_id,LEFT(bytes,5) AS prefix,SHA2(bytes,256) AS digest,snapshot FROM document_files
            WHERE club_id=? AND (document_id,revision) IN ($marks) FOR SHARE NOWAIT",$args);
        foreach($files as $row){
            $id=$row['document_id'];$original=$heads[$id];
            foreach($group[$id] as $invoice){
                $snapshot=self::verify($invoice,$row+$original['file'],$original,digestOnly:true);
                $file=['document_id'=>$id]+$original['file']+
                    ['snapshot_sha256'=>hash('sha256',$row['snapshot']),'draft'=>$snapshot['draft']];
                $proofs[$invoice['entry_id']]=compact('invoice','file');
            }
            unset($group[$id]);
        }
        if($group)throw new DomainException('Ursprüngliches Beitragsrechnungs-PDF fehlt.',503);
        return $proofs;
    }

    public function issue(string $entryId):array
    {
        return $this->issueInvoice($entryId,true);
    }

    /** The queue independently rechecks the current invoice and balance. */
    public function issueForQueue(string $entryId):void
    {
        try{$this->issueInvoice($entryId,false);}
        catch(\Throwable $failure){
            // Do not carry a lookup out of a failed invoice savepoint.
            $this->lockedOfflineAccount=null;
            throw $failure;
        }
    }

    private function issueInvoice(string $entryId,bool $returnRow):array
    {
        $a=Permissions::actor($this->db,$this->actorId);
        if($a['finance_access']!=='write')throw new DomainException('Finanzbearbeitung für Beitragsrechnungen erforderlich.');
        // Admissions and manual confirmations own a larger atomic transaction.
        // The actor above was just checked in that transaction. The nested
        // savepoint keeps the same locks. Never reuse it for another invoice.
        if($this->db->inTransaction()){
            return Transactions::run($this->db,fn():array=>$this->issueLocked($a,$entryId,null,$returnRow));
        }
        $club=$a['club_id'];
        $authorize=function()use($club):array{
            $actor=Permissions::finance($this->db,$this->actorId,true);
            if($actor['club_id']!==$club)throw new DomainException('Vereinszuordnung inzwischen geändert.',403);
            return $actor;
        };
        // Standalone jobs can release every lock before starting Python. The
        // subsequent writer must rebuild the exact same invoice under lock.
        $source=Transactions::read($this->db,fn():array=>$this->source($authorize(),$entryId,false));
        if(isset($source['unchanged']))return $source['unchanged'];
        $rendered=['snapshot'=>$source['snapshot'],'payer'=>$source['recipient']['id'],
            'bytes'=>$this->render($source['document'])];
        return Transactions::run($this->db,fn():array=>$this->issueLocked($authorize(),$entryId,$rendered,$returnRow));
    }

    private function render(array $document):string
    {
        return $this->batch?->render($document)??DocumentPreview::pdf($document);
    }

    public function issueForAdmission(string $applicationId,string $entryId):array
    {
        $a=BoardAccess::require($this->db,$this->actorId);
        $exists=DocumentCatalog::query($this->db,"SELECT 1 FROM membership_applications a JOIN member_dues_people d ON d.club_id=a.club_id AND d.contact_id=a.contact_id WHERE a.club_id=? AND a.id=? AND a.status='accepted' AND a.reviewed_by=? AND d.entry_id=?",[$a['club_id'],$applicationId,$a['id'],$entryId])->fetchColumn();
        if(!$exists)throw new DomainException('Beitragsrechnung muss zum angenommenen Antrag gehören.');
        return $this->issueLocked($a,$entryId);
    }
    private function source(array $a,string $entryId,bool $writing):array
    {
        $club=$a['club_id'];
        // Both children have the same unique (club_id,entry_id) parent key.
        // Keep the invoice shared even when the ledger and reversal need exclusive locks.
        $lock=$writing?' FOR UPDATE OF e,r NOWAIT FOR SHARE OF i NOWAIT':' FOR SHARE NOWAIT';
        $entry=DocumentCatalog::query($this->db,'SELECT e.kind,e.status,e.notes,e.amount_cents,e.display_number,
            e.description,e.document_date,e.due_date,r.entry_id AS reversal,i.*
            FROM finance_entries e
            LEFT JOIN finance_reversals r ON r.club_id=e.club_id AND r.entry_id=e.id
            LEFT JOIN contribution_invoices i ON i.club_id=e.club_id AND i.entry_id=e.id
            WHERE e.club_id=? AND e.id=?'.$lock,[$club,$entryId])->fetch(PDO::FETCH_ASSOC);
        // An unchanged invoice must return exactly the original invoice row.
        $old=isset($entry['entry_id'])?array_diff_key($entry,array_flip([
            'kind','status','notes','amount_cents','display_number','description','document_date','due_date','reversal'
        ])):null;
        if($old&&$old['state']==='issued')return ['unchanged'=>$old];
        if(!$entry||$entry['kind']!=='contribution'||$entry['status']==='cancelled'||$entry['reversal']!==null)
            throw new DomainException('Aktive Jahresbeitragsforderung erforderlich.');
        $dues=json_decode($entry['notes'],true,32,JSON_THROW_ON_ERROR);
        if(!is_array($dues)||empty($dues['payer'])||empty($dues['year']))throw new DomainException('Beitragszahler und Jahr fehlen.');
        // Lock the selected membership in both snapshots, including the
        // revalidation after rendering. The outer lock covers only the contact.
        $recipient=DocumentCatalog::query($this->db,'SELECT c.id,c.name,c.address,c.email,
            (SELECT m.member_number FROM memberships m WHERE m.club_id=c.club_id AND m.contact_id=c.id
                ORDER BY m.starts_on DESC LIMIT 1 FOR SHARE NOWAIT) AS member_number
            FROM contacts c WHERE c.club_id=? AND c.id=? FOR SHARE NOWAIT',[$club,$dues['payer']])->fetch();
        if(!$recipient)throw new DomainException('Beitragszahler fehlt.');
        $lockedSettings=$this->approval?->invoiceSettingsFor($this->db,$club,$this->actorId);
        $sections=$lockedSettings??DocumentCatalog::query($this->db,"SELECT section,payload FROM club_settings
            WHERE club_id=? AND section IN ('club','bank','paper','texts_contributions') ORDER BY section FOR SHARE NOWAIT",[$club])->fetchAll(PDO::FETCH_KEY_PAIR);
        $setting=static fn(string $name):array=>!empty($sections[$name])?json_decode($sections[$name],true,512,JSON_THROW_ON_ERROR):SettingsSchema::defaults($name);
        $company=$setting('club');$bank=$setting('bank');$paper=$setting('paper');
        $paper['sender_name']=$company['name'];$paper['sender_street']=$company['street'];$paper['sender_address2']=$company['address2'];$paper['sender_city']=trim($company['postcode'].' '.$company['city']);
        $missing=[];
        if(trim($company['name'])===''||trim($company['street'])===''||trim($company['postcode'])===''||trim($company['city'])==='')$missing[]='Vereinsanschrift';
        if(trim($recipient['address'])==='')$missing[]='Empfängeranschrift';
        if(trim($bank['iban'])===''||trim($bank['holder'])==='')$missing[]='Bankverbindung';
        if(($bank['account_id']??'')==='')$missing[]='Zugehöriges Finanzkonto';
        $ready=$missing===[];$amount=number_format((int)$entry['amount_cents']/100,2,',','.').' €';
        $values=array_fill_keys(array_keys(SettingsSchema::VARIABLES),'');
        $values=array_replace($values,['VEREINSNAME'=>$company['name'],'BRIEFANREDE'=>'Guten Tag '.$recipient['name'].',','ZAHLUNG_FUER'=>$recipient['name'],'ZAHLBETRAG'=>$amount,'VEREINS_IBAN'=>$bank['iban'],'VEREINS_BIC'=>$bank['bic'],'KONTOINHABER'=>$bank['holder'],'MITGLIEDSNUMMER'=>$recipient['member_number']??'','VERWENDUNGSZWECK'=>$entry['display_number'],'RECHNUNGSNUMMER'=>$entry['display_number'],'RECHNUNGSDATUM'=>date('d.m.Y',strtotime($entry['document_date'])),'DATUM'=>date('d.m.Y',strtotime($entry['document_date'])),'FAELLIGKEIT'=>date('d.m.Y',strtotime($entry['due_date'])),'ABRECHNUNGSZEITRAUM'=>(string)$dues['year'],'BEZEICHNUNG'=>$entry['description'],'ZAHLUNGSART'=>'Überweisung','BEARBEITER'=>$company['name']]);
        $text=$setting('texts_contributions')['invoice'];foreach(['subject','message','intro','closing'] as $field)$text[$field]=SettingsSchema::interpolate($text[$field],$values);
        foreach(['footer_left','footer_middle','footer_right'] as $field)$paper[$field]=SettingsSchema::interpolate($paper[$field],$values);
        $paper['show_delivery']=false;
        $assets=[];if($paper['logo']!==''){$asset=Settings\PaperAssets::load($this->db,$club,$paper['logo']);$assets['logo']=['mime'=>$asset['mime'],'base64'=>base64_encode($asset['bytes'])];}
        $accountId=$bank['account_id']??'';
        // invoiceSettingsFor has just verified this connection, transaction,
        // club and actor. Never remember an absent row or a fallback setting.
        $canReuse=$lockedSettings!==null&&is_string($accountId);
        if($accountId!==''&&(!$canReuse||$this->lockedOfflineAccount!==$accountId)){
            $bankAccount=DocumentCatalog::query($this->db,"SELECT id FROM finance_accounts WHERE club_id=? AND id=? AND kind='offline' FOR SHARE NOWAIT",[$club,$accountId])->fetchColumn();
            if(!$bankAccount)throw new DomainException('Zugeordnetes Rechnungskonto fehlt.');
            if($canReuse&&$accountId===$bankAccount)$this->lockedOfflineAccount=$accountId;
        }
        $document=['payment_reference'=>$entry['display_number'],'payment_account_id'=>$accountId,'kind'=>'invoice','draft'=>!$ready,'paper'=>$paper,'values'=>$values,'text'=>$text,'assets'=>$assets,'title'=>'Beitragsrechnung '.$entry['display_number'],'recipient'=>$recipient['name']."\n".$recipient['address'],'positions'=>[['description'=>$entry['description'],'quantity'=>'1','unit'=>'Jahr','tax'=>'–','gross'=>$amount]],'net'=>$amount,'tax'=>'Nicht ausgewiesen','gross'=>$amount];
        $document['text']['intro']='Jährlicher Mitgliedsbeitrag gemäß Satzung für '.$dues['year'].'.'.($document['text']['intro']!==''?"\n\n".$document['text']['intro']:'');
        if(!$ready)$document['text']['closing']='Entwurf – vor Ausgabe ergänzen: '.implode(', ',$missing).'.';
        $document['recipient_email']=$recipient['email'];$snapshot=json_encode($document,JSON_THROW_ON_ERROR);
        if($old&&DocumentCatalog::query($this->db,'SELECT snapshot FROM document_files WHERE club_id=? AND document_id=? ORDER BY revision DESC LIMIT 1 FOR SHARE NOWAIT',[$club,$old['document_id']])->fetchColumn()===$snapshot)
            return ['unchanged'=>$old];
        return compact('old','entry','recipient','dues','document','snapshot','ready','missing');
    }

    private function issueLocked(array $a,string $entryId,?array $rendered=null,bool $returnRow=true):array
    {
        $data=$this->source($a,$entryId,true);
        if(isset($data['unchanged']))return $data['unchanged'];
        ['old'=>$old,'entry'=>$entry,'recipient'=>$recipient,'dues'=>$dues,'document'=>$document,
            'snapshot'=>$snapshot,'ready'=>$ready,'missing'=>$missing]=$data;
        if($rendered!==null&&($rendered['snapshot']!==$snapshot||$rendered['payer']!==$recipient['id']))
            throw new DomainException('Rechnungsdaten während der Erstellung geändert. Bitte erneut prüfen.',409);
        $club=$a['club_id'];
        $bytes=$rendered['bytes']??$this->render($document);
        $source=DocumentCatalog::register($this->db,$club,'entry',$entryId);$id=$old['document_id']??substr(hash('sha256','contribution-invoice:'.$club.':'.$entryId),0,32);$now=gmdate('c');
        $revision=(int)DocumentCatalog::query($this->db,'SELECT COALESCE(MAX(revision),0)+1 FROM document_files WHERE club_id=? AND document_id=?',[$club,$id])->fetchColumn();
        if(!$old)DocumentCatalog::query($this->db,"INSERT INTO documents(club_id,id,folder_id,title,kind,document_date,scopes,origin,created_at,created_by) VALUES(?,?,?,?,'invoice',?,'[\"finance\"]','generated',?,?)",[$club,$id,$source['folder_id'],$document['title'],$entry['document_date'],$now,$a['id']]);
        else DocumentCatalog::query($this->db,'UPDATE documents SET version=version+1 WHERE club_id=? AND id=?',[$club,$id]);
        $q=$this->db->prepare('INSERT INTO document_files(club_id,document_id,revision,name,mime,bytes,sha256,created_at,created_by,snapshot) VALUES(?,?,?,?,?,?,?,?,?,?)');
        $q->bindValue(1,$club);$q->bindValue(2,$id);$q->bindValue(3,$revision,PDO::PARAM_INT);$q->bindValue(4,'beitragsrechnung-'.preg_replace('/[^a-zA-Z0-9_-]/','-',$entry['display_number']).'.pdf');$q->bindValue(5,'application/pdf');$q->bindValue(6,$bytes,PDO::PARAM_LOB);$q->bindValue(7,hash('sha256',$bytes));$q->bindValue(8,$now);$q->bindValue(9,$a['id']);$q->bindValue(10,$snapshot);$q->execute();
        DocumentCatalog::query($this->db,"INSERT IGNORE INTO document_links VALUES(?,?,'entry',?)",[$club,$id,$entryId]);
        DocumentCatalog::query($this->db,'INSERT INTO document_history(club_id,document_id,actor_id,action,version,happened_at,details) VALUES(?,?,?,?,?,?,?)',[$club,$id,$a['id'],$ready?'contribution.invoice.issued':'contribution.invoice.draft',$revision,$now,json_encode(['entry_id'=>$entryId,'missing_fields'=>$missing],JSON_THROW_ON_ERROR)]);
        DocumentCatalog::query($this->db,'INSERT INTO contribution_invoices VALUES(?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE recipient_email=VALUES(recipient_email),state=VALUES(state),missing_fields=VALUES(missing_fields)',[$club,$entryId,$id,$recipient['id'],$recipient['email'],(int)$dues['year'],$ready?'issued':'draft',json_encode($missing,JSON_THROW_ON_ERROR),$now]);
        if($ready){
            ManagerNotifications::documentAvailable($this->db,$club,$id,$recipient['id'],$revision);
            // source() holds the entry FOR UPDATE. An open entry cannot trigger a paid notice.
            if($entry['status']!=='open')ManagerNotifications::contributionPaid($this->db,$club,$entryId);
        }
        if(!$returnRow)return [];
        return DocumentCatalog::query($this->db,'SELECT * FROM contribution_invoices WHERE club_id=? AND entry_id=?',[$club,$entryId])->fetch();
    }
}
