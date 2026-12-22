<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use DomainException;
use PDO;
use Kulturhus\Verein\Finance\Contributions\ContributionMailPolicy;

/** Daily planning and durable private invoice/reminder delivery. No transport fallback. */
final class ContributionReminders
{
    public function __construct(private PDO $db,private string $actorId){}
    private function actor(bool $write=false):array
    {
        $a=Permissions::actor($this->db,$this->actorId);
        if(!in_array($a['finance_access'],$write?['write']:['read','write'],true))throw new DomainException('Finanzberechtigung für Beitragsläufe erforderlich.');return $a;
    }
    private function q(string $sql,array $values=[]):\PDOStatement
    {
        if($this->db->inTransaction()&&str_starts_with($sql,'SELECT ')&&!str_contains($sql,' FOR '))$sql.=' FOR SHARE NOWAIT';
        $q=$this->db->prepare($sql);$q->execute($values);return $q;
    }
    private static function day(string $day):\DateTimeImmutable
    {
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$day,new \DateTimeZone('UTC'));
        if(!$date||$date->format('Y-m-d')!==$day)throw new DomainException('Datum des Beitragslaufs prüfen.');return $date;
    }
    private static function now(string $day,?\DateTimeImmutable $clock=null):string
    {
        $date=self::day($day);$clock=($clock??new \DateTimeImmutable('now',new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
        if($day===$clock->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d'))return $clock->format('Y-m-d\TH:i:s\Z');
        return $date->format('Y-m-d').'T'.$clock->format('H:i:s').'Z';
    }
    private static function money(int $cents):string{return intdiv($cents,100).','.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT).' €';}
    private function tx(callable $fn):mixed
    {
        return Infrastructure\Database\Transactions::run($this->db,$fn);
    }
    /** One locked read per group, including the latest accepted application only. */
    private function payers(string $club,array $ids):array
    {
        if(!$ids)return [];
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $rows=$this->q("SELECT c.*,f.id AS family_key,f.payer_contact_id AS family_payer,
            (SELECT a.answers FROM membership_applications a
             WHERE a.club_id=c.club_id AND a.contact_id=c.id AND a.status='accepted'
             ORDER BY a.reviewed_at DESC,a.submitted_at DESC,a.id DESC LIMIT 1 FOR SHARE NOWAIT) AS application_answers
            FROM contacts c
            LEFT JOIN member_family_people p ON p.club_id=c.club_id AND p.contact_id=c.id
            LEFT JOIN member_families f ON f.club_id=p.club_id AND f.id=p.family_id
            WHERE c.club_id=? AND c.id IN ($marks) ORDER BY c.id FOR SHARE NOWAIT",[$club,...$ids]);
        $result=[];
        foreach($rows as $person){
            $family=$person['family_key']??'';
            $excluded=$family!==''&&$person['family_payer']!==$person['id'];
            if(!$excluded&&$person['application_answers']){
                $answers=json_decode($person['application_answers'],true,512,JSON_THROW_ON_ERROR);
                $excluded=($answers['membership_type']??'single')==='family_member';
            }
            unset($person['family_key'],$person['family_payer'],$person['application_answers']);
            $result[$person['id']]=compact('person','family','excluded');
        }
        return $result;
    }

    private function annualCandidates(string $club,string $today):array
    {
        if(substr($today,5)!=='01-01')return [];
        $year=(int)substr($today,0,4);
        $rows=$this->q("SELECT DISTINCT c.id,c.name,d.entry_id
            FROM memberships m JOIN contacts c ON c.club_id=m.club_id AND c.id=m.contact_id
            LEFT JOIN member_dues_people d ON d.club_id=m.club_id AND d.contact_id=c.id AND d.year=?
            WHERE c.archived_at IS NULL AND m.club_id=? AND m.starts_on<=? AND (m.ends_on IS NULL OR m.ends_on>=?)
            ORDER BY c.name,c.id LIMIT 10001",[$year,$club,$today,$today])->fetchAll();
        if(count($rows)>10000)throw new DomainException('Mehr als 10.000 Mitglieder. Beitragslauf bitte gesondert planen.');
        $out=[];$rates=null;
        foreach(array_chunk($rows,250) as $group){
            $payers=$this->payers($club,array_column($group,'id'));
            $ids=[];
            foreach($group as $row){
                if($row['entry_id']&&!$payers[$row['id']]['excluded'])$ids[$row['entry_id']]=$row['entry_id'];
            }
            $entries=[];
            if($ids){
                $marks=implode(',',array_fill(0,count($ids),'?'));
                $args=[$club,...array_values($ids)];
                foreach(["contribution_deliveries WHERE type='invoice' AND","membership_welcome WHERE"] as $source){
                    foreach($this->q("SELECT entry_id FROM $source club_id=? AND entry_id IN ($marks)",$args) as $sent)unset($ids[$sent['entry_id']]);
                }
                $entries=array_column((new Finance($this->db,$this->actorId))->currentEntries(array_values($ids)),null,'id');
            }
            foreach($group as $row){
                $payer=$payers[$row['id']];
                if($payer['excluded'])continue;
                $person=$payer['person'];$entry=$row['entry_id'];
                if($entry){
                    $existing=$entries[$entry]??null;
                    if(!$existing||(int)$existing['remaining_cents']!==(int)$existing['amount_cents']||in_array($existing['payment_state'],['cancelled','reversed'],true))continue;
                    if((json_decode($existing['notes'],true,32,JSON_THROW_ON_ERROR)['payer']??null)!==$row['id'])continue;
                    $amount=(int)$existing['amount_cents'];
                }else{
                    $rates??=ContributionRates::all($this->db,$club,true);
                    $amount=$rates[$payer['family']!==''?'family':'single']['amount_cents'];
                }
                $out[]=['contact_id'=>$person['id'],'name'=>$person['name'],'email'=>$person['email'],
                    'family_id'=>$payer['family'],'year'=>$year,'amount_cents'=>$amount,'entry_id'=>$entry?:''];
            }
        }
        return $out;
    }

    /** Never retained between preview, enqueue and dispatch. */
    private function deliveryFacts(string $club,array $ids,?string $ownDelivery=null):array
    {
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $args=[$club,...$ids];$facts=[];
        foreach($this->q("SELECT * FROM contribution_invoices WHERE club_id=? AND entry_id IN ($marks)",$args) as $invoice)
            $facts[$invoice['entry_id']]['invoice']=$invoice;
        foreach($this->q("SELECT entry_id,invoice_status,invoice_sent_at FROM membership_welcome WHERE club_id=? AND entry_id IN ($marks)",$args) as $row)
            $facts[$row['entry_id']]['welcome'][]=$row;
        foreach($this->q("SELECT entry_id,id,type,cycle,status,sent_at FROM contribution_deliveries WHERE club_id=? AND entry_id IN ($marks)",$args) as $row){
            $id=$row['entry_id'];
            if($row['type']==='reminder')$facts[$id]['cycles'][$row['cycle']]=true;
            if($row['id']!==$ownDelivery&&in_array($row['status'],['pending','sending','uncertain'],true))$facts[$id]['open']=true;
            if($row['status']==='sent'&&$row['sent_at']>($facts[$id]['last']??''))$facts[$id]['last']=$row['sent_at'];
        }
        return $facts;
    }
    /** Re-evaluate current balance and recipient from source records, not queued text. */
    private function current(string $entryId,string $today,string $type,?string $ownDelivery=null):array
    {
        $a=$this->actor();$entry=(new Finance($this->db,$this->actorId))->currentEntry($entryId);
        $payer=$this->payerId($entry,$today);
        $person=$this->payers($a['club_id'],[$payer])[$payer]??null;
        $facts=$this->deliveryFacts($a['club_id'],[$entryId],$ownDelivery);
        return $this->checkDelivery($entry,$today,$type,$payer,$person,$facts[$entryId]??[]);
    }
    private function payerId(array $entry,string $today):string
    {
        $year=(int)substr($today,0,4);
        if($entry['kind']!=='contribution'||in_array($entry['payment_state'],['cancelled','reversed'],true)||(int)$entry['remaining_cents']<=0)throw new DomainException('Forderung bezahlt, storniert oder nicht mehr offen.');
        $notes=json_decode($entry['notes'],true,32,JSON_THROW_ON_ERROR);if(!is_array($notes)||(int)($notes['year']??0)!==$year||empty($notes['payer']))throw new DomainException('Nur Jahresbeiträge des aktuellen Jahres berücksichtigen.');
        return (string)$notes['payer'];
    }
    private function checkDelivery(array $entry,string $today,string $type,string $payer,?array $recipient,array $facts):array
    {
        $year=(int)substr($today,0,4);
        if(!$recipient)throw new DomainException('Beitragszahler fehlt.');
        if($recipient['excluded'])throw new DomainException('Familienangehörige erhalten keine eigene Beitragsmail.');
        $person=$recipient['person'];
        $email=strtolower(trim($person['email']));if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new DomainException('Gültige E-Mail-Adresse des Beitragszahlers fehlt.');
        $invoice=$facts['invoice']??null;
        if(!$invoice||$invoice['state']!=='issued')throw new DomainException('Beitragsrechnung ist noch nicht vollständig ausgegeben.');
        if($invoice['recipient_contact_id']!==$payer||(int)$invoice['year']!==$year)throw new DomainException('Rechnung und Beitragszahler passen nicht zusammen.');
        $open=$facts['open']??false;
        if($open)throw new DomainException('Für diesen Beitrag läuft bereits ein Versand oder der Versandstatus ist ungeklärt.');
        $welcome=$facts['welcome']??[];
        if($type==='invoice'&&(int)$entry['remaining_cents']!==(int)$entry['amount_cents'])throw new DomainException('Teilzahlung vorhanden. Bitte den Restbetrag prüfen.');
        if($type==='invoice'&&$welcome)throw new DomainException('Erste Beitragsrechnung wird mit der Aufnahme versendet.');
        $last=$facts['last']??null;
        foreach($welcome as $w){if(in_array($w['invoice_status'],['waiting','pending','sending','uncertain'],true))throw new DomainException('Erste Beitragsrechnung ist noch nicht sicher zugestellt.');if($w['invoice_sent_at']&&(!$last||$w['invoice_sent_at']>$last))$last=$w['invoice_sent_at'];}
        $cycle=0;
        if($type==='reminder'){
            $days=(int)self::day($entry['due_date'])->diff(self::day($today))->format('%r%a');if($days<=0)throw new DomainException('Zahlungsziel noch nicht überschritten.');
            if($last&&strtotime(self::now($today))-strtotime($last)<30*86400)throw new DomainException('Seit dem letzten Versand sind noch keine 30 Tage vergangen.');
            $cycle=intdiv($days-1,30);
        }
        return ['entry'=>$entry,'invoice'=>$invoice,'recipient'=>$person,'recipient_email'=>$email,'year'=>$year,'cycle'=>$cycle,'remaining_cents'=>(int)$entry['remaining_cents']];
    }
    /** Current retry source, never queues or contacts a transport. */
    public function deliverySource(string $id,string $day):array
    {
        $own=!$this->db->inTransaction();
        try{
            if($own)$this->db->exec('START TRANSACTION');$actor=$this->actor();self::day($day);
            $delivery=$this->q('SELECT * FROM contribution_deliveries WHERE club_id=? AND id=?',[$actor['club_id'],$id])->fetch();
            if(!$delivery)throw new DomainException('Beitragsmailauftrag nicht verfügbar.',404);
            $current=$this->current($delivery['entry_id'],$day,$delivery['type'],$id);
            $original=(new ContributionInvoices($this->db,$this->actorId))->currentOriginal($delivery['entry_id']);
            $message=ContributionMail::build($this->db,$actor['club_id'],$delivery['entry_id'],$delivery['type']);
            if($own)$this->db->commit();return compact('delivery','current','original','message');
        }catch(\Throwable $failure){if($own&&$this->db->inTransaction())$this->db->rollBack();if($failure instanceof \PDOException&&in_array((int)($failure->errorInfo[1]??0),[1205,3572],true))throw new DomainException('Beitragslauf oder Zahlung wird gerade bearbeitet. Bitte erneut prüfen.',503,$failure);throw $failure;}
    }
    public function deliveries():array
    {
        $a=$this->actor();return $this->q('SELECT id,entry_id,type,cycle,year,scheduled_for,recipient_contact_id,recipient_email,status,created_at,attempted_at,sent_at,sent_remaining_cents,reason FROM contribution_deliveries WHERE club_id=? ORDER BY created_at DESC,id LIMIT 100',[$a['club_id']])->fetchAll();
    }
    public function preview(string $today):array
    {
        $own=!$this->db->inTransaction();
        try{if($own)$this->db->exec('START TRANSACTION');$result=$this->previewCurrent($today);if($own)$this->db->commit();return $result;}
        catch(\Throwable$failure){if($own&&$this->db->inTransaction())$this->db->rollBack();if($failure instanceof \PDOException&&in_array((int)($failure->errorInfo[1]??0),[1205,3572],true))throw new DomainException('Beitragslauf oder Zahlung wird gerade bearbeitet. Bitte erneut prüfen.',503,$failure);throw $failure;}
    }
    private function previewCurrent(string $today):array
    {
        self::day($today);$a=$this->actor();$year=(int)substr($today,0,4);$reminders=[];$blocked=[];
        $ids=$this->q('SELECT DISTINCT d.entry_id FROM member_dues_people d WHERE d.club_id=? AND d.year=? ORDER BY d.entry_id LIMIT 10001',[$a['club_id'],$year])->fetchAll();
        if(count($ids)>10000)throw new DomainException('Mehr als 10.000 Jahresbeiträge. Beitragslauf bitte eingrenzen.');
        if(substr($today,5)!=='01-01')foreach(array_chunk(array_column($ids,'entry_id'),250) as $group){
            $finance=new Finance($this->db,$this->actorId);
            try{$entries=$finance->currentEntries($group);}
            catch(DomainException $e){
                if($e->getCode()===503)throw $e;
                // Keep a single invalid proof visible without hiding the other members.
                $entries=[];
                foreach($group as $id){
                    try{$entries[]=$finance->currentEntry($id);}
                    catch(DomainException $error){if($error->getCode()===503)throw $error;$entries[]=$error;}
                }
            }
            $payers=[];$errors=[];
            foreach($entries as $i=>$entry){
                try{
                    if($entry instanceof DomainException)throw $entry;
                    $payers[$i]=$this->payerId($entry,$today);
                }catch(DomainException $e){$errors[$i]=$e;}
            }
            $people=$this->payers($a['club_id'],array_values(array_unique($payers)));
            $facts=$payers?$this->deliveryFacts($a['club_id'],array_intersect_key($group,$payers)):[];
            foreach($group as $i=>$id){
                try{
                    if(isset($errors[$i]))throw $errors[$i];
                    $payer=$payers[$i];$info=$facts[$id]??[];
                    $c=$this->checkDelivery($entries[$i],$today,'reminder',$payer,$people[$payer]??null,$info);
                    if(isset($info['cycles'][$c['cycle']]))continue;
                    $reminders[]=['entry_id'=>$id,'name'=>$c['recipient']['name'],'recipient_email'=>$c['recipient_email'],
                        'due_date'=>$c['entry']['due_date'],'remaining_cents'=>$c['remaining_cents'],'cycle'=>$c['cycle'],'year'=>$year];
                }catch(DomainException $e){
                    if($e->getCode()===503)throw $e;
                    $blocked[]=['entry_id'=>$id,'reason'=>$e->getMessage()];
                }
            }
        }
        return ['today'=>$today,'annual_due'=>substr($today,5)==='01-01','annual_candidates'=>$this->annualCandidates($a['club_id'],$today),'reminders'=>$reminders,'blocked'=>$blocked,'deliveries'=>$this->deliveries()];
    }
    private function queue(string $entryId,string $type,string $today,?int $grant):?string
    {
        return $this->tx(function()use($entryId,$type,$today,$grant){$a=$this->actor(true);$c=$this->current($entryId,$today,$type);$old=$this->q('SELECT id FROM contribution_deliveries WHERE club_id=? AND entry_id=? AND type=? AND cycle=?',[$a['club_id'],$entryId,$type,$c['cycle']])->fetchColumn();if($old)return null;
            if($grant!==null){
                $policy=new ContributionMailPolicy($this->db,$this->actorId);
                $original=(new ContributionInvoices($this->db,$this->actorId))->currentOriginal($entryId);
                if(!$policy->automaticAllowed($grant)||!$policy->coversInvoice($original['snapshot']))throw new DomainException('FinTS-Verbindung der Beitragsrechnung prüfen.');
            }
            $id=bin2hex(random_bytes(16));$this->q("INSERT INTO contribution_deliveries(club_id,id,entry_id,type,cycle,year,scheduled_for,recipient_contact_id,recipient_email,document_id,actor_id,status,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,'pending',?)",[$a['club_id'],$id,$entryId,$type,$c['cycle'],$c['year'],$today,$c['recipient']['id'],$c['recipient_email'],$c['invoice']['document_id'],$a['id'],self::now($today)]);
            $this->q("INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,'contribution.mail.queued',?,1,?)",[$a['club_id'],$a['id'],$id,self::now($today)]);
            if($grant!==null)$this->q("INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,'contribution.mail.fints',?,?,?)",[$a['club_id'],$a['id'],$id,$grant,gmdate('c')]);
            return $id;});
    }
    public function run(string $today,bool $execute=false,?int $grant=null,?string $invoiceDay=null):array
    {
        $preview=$this->preview($today);$preview+=['executed'=>false,'created'=>0,'queued'=>0,'errors'=>[]];if(!$execute)return $preview;$a=$this->actor(true);$preview['executed']=true;
        if($grant!==null&&!(new ContributionMailPolicy($this->db,$this->actorId))->automaticAllowed($grant))throw new DomainException('FinTS-Freigabe nicht mehr gültig.');
        if($preview['annual_due']&&$preview['annual_candidates']){
            $batch=count($preview['annual_candidates'])>1?new Documents\ContributionPdfBatch():null;
            $invoices=new ContributionInvoices($this->db,$this->actorId,$batch);
            $finance=new Finance($this->db,$this->actorId);
            try{
                foreach($preview['annual_candidates'] as $person){
                    try{
                        $entry=$finance->createAnnualContribution($person['contact_id'],(int)$person['year'],$person['family_id'],$invoiceDay??$today);
                        if($person['entry_id']==='')++$preview['created'];
                        $invoices->issue($entry);
                        if($this->queue($entry,'invoice',$today,$grant)!==null)++$preview['queued'];
                    }catch(DomainException $e){
                        $preview['errors'][]=['contact_id'=>$person['contact_id'],'reason'=>$e->getMessage()];
                    }
                }
            }finally{$batch?->close();}
        }
        foreach($preview['reminders'] as $item){try{if($this->queue($item['entry_id'],'reminder',$today,$grant)!==null)++$preview['queued'];}catch(DomainException $e){$preview['errors'][]=['entry_id'=>$item['entry_id'],'reason'=>$e->getMessage()];}}
        return $preview;
    }
    private function mark(string $id,string $state,string $reason='',string $expected='pending'):void
    {
        $club=$this->actor()['club_id'];$this->q('UPDATE contribution_deliveries SET status=?,reason=? WHERE club_id=? AND id=? AND status=?',[$state,$reason,$club,$id,$expected]);
    }
    /** Approval belongs to one delivery. A manual release supersedes an earlier automatic grant. */
    private const APPROVAL="(SELECT a.action FROM audit_events a WHERE a.club_id=d.club_id
        AND a.object_id=d.id AND a.actor_id=d.actor_id
        AND a.action IN ('contribution.mail.approved','contribution.mail.release','contribution.mail.fints')
        ORDER BY a.sequence DESC LIMIT 1)";
    public static function dispatchApproved(PDO $db,string $club,string $url,callable $send,string $today):int
    {
        $q=$db->prepare("SELECT DISTINCT d.actor_id FROM contribution_deliveries d
            WHERE d.club_id=? AND d.status='pending' AND d.scheduled_for<=? AND ".self::APPROVAL." IS NOT NULL");
        $q->execute([$club,$today]);$sent=0;
        foreach($q->fetchAll(PDO::FETCH_COLUMN) as $actorId){
            try{$actor=Permissions::finance($db,$actorId,true);}catch(DomainException){continue;}
            if($actor['club_id']!==$club)continue;
            $sent+=(new self($db,$actorId))->dispatch($url,$send,$today);
        }
        return $sent;
    }
    public function dispatch(string $publicUrl,callable $send,?string $today=null):int
    {
        if(!MailPolicy::allowed($publicUrl))return 0;if($this->db->inTransaction())throw new DomainException('Beitragsversand erst nach Abschluss des offenen Speichervorgangs starten.',503);$a=$this->actor(true);$today??=date('Y-m-d');self::day($today);$sent=0;
        $rows=$this->q("SELECT d.*,".self::APPROVAL." AS approval FROM contribution_deliveries d WHERE d.club_id=? AND d.actor_id=? AND d.status='pending' AND d.scheduled_for<=? HAVING approval IS NOT NULL ORDER BY (approval='contribution.mail.fints'),d.scheduled_for,d.created_at,d.id LIMIT 20",[$a['club_id'],$a['id'],$today])->fetchAll();
        foreach($rows as $delivery){
            $policy=null;
            if($delivery['approval']==='contribution.mail.fints'){
                $grant=(int)$this->q("SELECT object_version FROM audit_events WHERE club_id=? AND actor_id=? AND object_id=? AND action='contribution.mail.fints' ORDER BY sequence DESC LIMIT 1",[$a['club_id'],$a['id'],$delivery['id']])->fetchColumn();
                $policy=new ContributionMailPolicy($this->db,$a['id']);
                if(!$policy->automaticAllowed($grant)){
                    $state=$policy->state();
                    if(!$state['automatic']||$state['version']!==$grant)$this->mark($delivery['id'],'skipped','Freigabe geändert. Bitte Versand manuell prüfen.');
                    continue;
                }
            }
            try{
                $author=Permissions::actor($this->db,$delivery['actor_id']);if($author['club_id']!==$a['club_id']||$author['finance_access']!=='write')throw new DomainException('Finanzberechtigung des Versandauftrags wurde entzogen.');
                $c=$this->current($delivery['entry_id'],$today,$delivery['type'],$delivery['id']);
                if($c['recipient']['id']!==$delivery['recipient_contact_id']||$c['recipient_email']!==$delivery['recipient_email'])throw new DomainException('Empfängerdaten wurden geändert; Versand neu prüfen.');
                if((int)$delivery['year']!==$c['year'])throw new DomainException('Versand gehört nicht zum aktuellen Beitragsjahr.');
                $original=(new ContributionInvoices($this->db,$this->actorId))->currentOriginal($delivery['entry_id']);
                $file=$original['file'];
                if($file['document_id']!==$delivery['document_id']||($policy&&!$policy->coversInvoice($original['snapshot'])))throw new DomainException('Beitragsrechnung oder Bankverbindung geändert. Bitte erneut prüfen.');
                $claim=$this->q("UPDATE contribution_deliveries SET status='sending',attempted_at=?,sent_remaining_cents=? WHERE club_id=? AND id=? AND status='pending'",[self::now($today),$c['remaining_cents'],$a['club_id'],$delivery['id']]);if($claim->rowCount()!==1)continue;
            }catch(DomainException $e){if($e->getCode()!==503)$this->mark($delivery['id'],'skipped',$e->getMessage());continue;}
            $transportStarted=false;$preparing=false;try{
                $this->db->exec('START TRANSACTION');$preparing=true;$this->actor(true);
                $locked=$this->db->prepare('SELECT status FROM contribution_deliveries WHERE club_id=? AND id=? FOR UPDATE NOWAIT');$locked->execute([$a['club_id'],$delivery['id']]);if($locked->fetchColumn()!=='sending')throw new DomainException('Versandauftrag inzwischen geändert. Erneut prüfen.',409);
                // Claim first; then repeat all changing checks immediately before transport.
                if(!MailPolicy::allowed($publicUrl))throw new DomainException('Mailversand gesperrt.');$author=Permissions::actor($this->db,$delivery['actor_id']);if($author['club_id']!==$a['club_id']||$author['finance_access']!=='write')throw new DomainException('Finanzberechtigung entzogen.');
                $c=$this->current($delivery['entry_id'],$today,$delivery['type'],$delivery['id']);if($c['recipient_email']!==$delivery['recipient_email'])throw new DomainException('Empfänger geändert.');
                $currentFile=(new ContributionInvoices($this->db,$this->actorId))->currentOriginal($delivery['entry_id'])['file'];if($currentFile['document_id']!==$file['document_id']||(int)$currentFile['revision']!==(int)$file['revision']||!hash_equals($file['sha256'],$currentFile['sha256']))throw new DomainException('Ursprüngliches Beitragsrechnungs-PDF wurde geändert. Versand erneut prüfen.',409);$file=$currentFile;
                if($policy&&!$policy->automaticAllowed($grant))throw new DomainException('FinTS-Abruf oder Freigabe prüfen.',503);
                $mail=ContributionMail::build($this->db,$a['club_id'],$delivery['entry_id'],$delivery['type']);$subject=$mail['subject'];$text=$mail['text'];
                $html=ApplicationMail::html($text,$publicUrl,$subject,'','',$delivery['type']==='reminder'?'ZAHLUNGSERINNERUNG':'BEITRAG',$mail['club_name'],$mail['html']);
                if($mail['remaining_cents']!==$c['remaining_cents'])throw new DomainException('Zahlungsstand während der Nachrichtenvorbereitung geändert. Erneut prüfen.',409);
                $this->q("UPDATE contribution_deliveries SET sent_remaining_cents=? WHERE club_id=? AND id=? AND status='sending'",[$mail['remaining_cents'],$a['club_id'],$delivery['id']]);$this->db->commit();$preparing=false;
                if($policy&&!$policy->automaticAllowed($grant)){$this->mark($delivery['id'],'pending','FinTS-Freigabe prüfen.','sending');continue;}
                $transportStarted=true;$result=$send($delivery['recipient_email'],$subject,$text,$html,($mail['attach_pdf']&&$mail['remaining_cents']===(int)$c['entry']['amount_cents'])?[['name'=>$file['name'],'bytes'=>$file['bytes'],'mime'=>'application/pdf']]:[],$delivery['type']==='reminder'?'reminders':'contributions');if($result===false)throw new \RuntimeException('Unklarer Transportstatus.');
                $this->q("UPDATE contribution_deliveries SET status='sent',sent_at=?,sent_remaining_cents=?,reason='' WHERE club_id=? AND id=? AND status='sending'",[self::now($today),$c['remaining_cents'],$a['club_id'],$delivery['id']]);++$sent;
            }catch(\Throwable $failure){
                if($preparing&&$this->db->inTransaction())$this->db->rollBack();
                if($failure instanceof \Kulturhus\Native\Delivery\DeliveryNotStarted)$this->mark($delivery['id'],$failure->retryable?'pending':'skipped',\Kulturhus\Native\Delivery\DeliveryNotStarted::LABELS[$failure->stage],'sending');
                elseif(!$transportStarted&&$failure instanceof DomainException)$this->mark($delivery['id'],$failure->getCode()===503?'pending':'skipped',$failure->getMessage(),'sending');
                elseif(!$transportStarted)$this->mark($delivery['id'],'pending','Nachrichtenvorbereitung nicht abgeschlossen. Vor einem neuen Serverlauf prüfen.','sending');
                else $this->mark($delivery['id'],'uncertain','Versandergebnis ungeklärt; vor einem neuen Versuch manuell prüfen.','sending');
            }
        }return $sent;
    }
}
