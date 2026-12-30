<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use DomainException;
use Kulturhus\Verein\Finance\Contributions\ContributionRunRequests;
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
    private const PAYER_SOURCE="f.id AS family_key,f.payer_contact_id AS family_payer,
            (SELECT a.answers FROM membership_applications a
             WHERE a.club_id=c.club_id AND a.contact_id=c.id AND a.status='accepted'
             ORDER BY a.reviewed_at DESC,a.submitted_at DESC,a.id DESC LIMIT 1 FOR SHARE NOWAIT) AS application_answers
            FROM contacts c
            LEFT JOIN member_family_people p ON p.club_id=c.club_id AND p.contact_id=c.id
            LEFT JOIN member_families f ON f.club_id=p.club_id AND f.id=p.family_id
            WHERE c.club_id=? AND c.id IN";

    private static function payer(array $person):array
    {
        $family=$person['family_key']??'';
        $excluded=$family!==''&&$person['family_payer']!==$person['id'];
        if(!$excluded&&$person['application_answers']){
            $answers=json_decode($person['application_answers'],true,512,JSON_THROW_ON_ERROR);
            $excluded=($answers['membership_type']??'single')==='family_member';
        }
        unset($person['family_key'],$person['family_payer'],$person['application_answers']);
        return compact('person','family','excluded');
    }

    /** One locked read per group, including the latest accepted application only. */
    private function payers(string $club,array $ids,bool $preview=false):array
    {
        if(!$ids)return [];
        $marks=implode(',',array_fill(0,count($ids),'?'));
        // The retry source exposes the full contact. Both previews only use these three fields.
        $columns=$preview?'c.id,c.name,c.email':'c.*';
        $rows=$this->q("SELECT $columns,".self::PAYER_SOURCE." ($marks) ORDER BY c.id FOR SHARE NOWAIT",[$club,...$ids]);
        $result=[];
        foreach($rows as $person)$result[$person['id']]=self::payer($person);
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
            $payers=$this->payers($club,array_column($group,'id'),preview:true);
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
    private function deliveryFacts(string $club,array $ids,?string $ownDelivery=null,?string $queueType=null):array
    {
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $args=[$club,...$ids];$facts=[];
        foreach($this->q("SELECT * FROM contribution_invoices WHERE club_id=? AND entry_id IN ($marks)",$args) as $invoice)
            $facts[$invoice['entry_id']]['invoice']=$invoice;
        foreach($this->q("SELECT entry_id,invoice_status,invoice_sent_at FROM membership_welcome WHERE club_id=? AND entry_id IN ($marks)",$args) as $row)
            $facts[$row['entry_id']]['welcome'][]=$row;
        foreach($this->q("SELECT entry_id,id,type,cycle,status,sent_at,type=? AS same_type
            FROM contribution_deliveries WHERE club_id=? AND entry_id IN ($marks)",[$queueType,...$args]) as $row){
            $id=$row['entry_id'];
            // The queue checks a single entry. Compare types in SQL using the column collation.
            if($row['same_type'])$facts[$ids[0]]['seen'][$row['cycle']]=true;
            if($row['type']==='reminder')$facts[$id]['cycles'][$row['cycle']]=true;
            $facts[$id]??=[];
            self::recordDelivery($facts[$id],$row,$ownDelivery);
        }
        return $facts;
    }
    /** Single-entry queue and dispatch checks need only the invoice identity.
     * Keep every welcome and delivery, including older cycles and other authors. */
    private function lockedDeliveryFacts(string $club,string $entryId,string $type,?string $ownDelivery,string $payer):array
    {
        // Each arm must lock its own source rows, including when another arm is empty.
        // UNION ALL keeps multiple histories independent without multiplying their rows.
        // Lock the payer first for both queue and dispatch. Keep contact values out of history columns.
        $args=[$club,$payer,$club,$entryId,$club,$entryId,$type,$club,$entryId];
        $contact="(SELECT 'payer' AS source,NULL AS entry_id,NULL AS state,NULL AS recipient_contact_id,
                NULL AS year,NULL AS document_id,NULL AS id,NULL AS status,NULL AS sent_at,NULL AS cycle,
                NULL AS same_type,c.id AS payer_id,c.email,".self::PAYER_SOURCE." (?) ORDER BY c.id FOR SHARE NOWAIT)
            UNION ALL ";
        $padding=',NULL,NULL,NULL,NULL,NULL';
        $rows=$this->q($contact."(SELECT 'invoice' AS source,entry_id,state,recipient_contact_id,year,document_id,
                    NULL AS id,NULL AS status,NULL AS sent_at,NULL AS cycle,NULL AS same_type$padding
                FROM contribution_invoices WHERE club_id=? AND entry_id=? FOR SHARE NOWAIT)
            UNION ALL
            (SELECT 'welcome',entry_id,NULL,NULL,NULL,NULL,NULL,invoice_status,invoice_sent_at,NULL,NULL$padding
                FROM membership_welcome WHERE club_id=? AND entry_id=? FOR SHARE NOWAIT)
            UNION ALL
            (SELECT 'delivery',entry_id,NULL,NULL,NULL,NULL,id,status,sent_at,cycle,type=?$padding
                FROM contribution_deliveries WHERE club_id=? AND entry_id=? FOR SHARE NOWAIT)",$args);
        $facts=[];
        foreach($rows as $row){
            if($row['source']==='payer'){
                $facts['payers'][$row['payer_id']]=self::payer([
                    'id'=>$row['payer_id'],'email'=>$row['email'],'family_key'=>$row['family_key'],
                    'family_payer'=>$row['family_payer'],'application_answers'=>$row['application_answers'],
                ]);
                continue;
            }
            // Compare the unique queue key using SQL collation, other identities strictly.
            if($row['same_type'])$facts['seen'][$row['cycle']]=true;
            if($row['entry_id']!==$entryId)continue;
            if($row['source']==='invoice')$facts['invoice']=$row;
            elseif($row['source']==='welcome')$facts['welcome'][]=[
                'invoice_status'=>$row['status'],'invoice_sent_at'=>$row['sent_at']];
            else self::recordDelivery($facts,$row,$ownDelivery);
        }
        return $facts;
    }
    private static function recordDelivery(array &$facts,array $row,?string $ownDelivery):void
    {
        if($row['id']!==$ownDelivery&&in_array($row['status'],['pending','sending','uncertain'],true))$facts['open']=true;
        if($row['status']==='sent'&&$row['sent_at']>($facts['last']??''))$facts['last']=$row['sent_at'];
    }
    /** Re-evaluate current balance and recipient from source records, not queued text. */
    private function current(string $club,string $entryId,string $today,string $type,?string $ownDelivery=null,bool $fullInvoice=false):array
    {
        $entry=(new Finance($this->db,$this->actorId))->currentEntry($entryId);
        $payer=$this->payerId($entry,$today);
        if(!$fullInvoice&&$this->db->inTransaction()){
            $facts=[$entryId=>$this->lockedDeliveryFacts($club,$entryId,$type,$ownDelivery,$payer)];
            $person=$facts[$entryId]['payers'][$payer]??null;
        }else{
            $person=$this->payers($club,[$payer])[$payer]??null;
            $facts=$this->deliveryFacts($club,[$entryId],$ownDelivery,$ownDelivery===null?$type:null);
        }
        $current=$this->checkDelivery($entry,$today,$type,$payer,$person,$facts[$entryId]??[]);
        if($ownDelivery===null)$current['already_queued']=isset($facts[$entryId]['seen'][$current['cycle']]);
        return $current;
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
        foreach($welcome as $w){if(in_array($w['invoice_status'],['waiting','pending','sending','uncertain','blocked'],true))throw new DomainException('Erste Beitragsrechnung ist noch nicht sicher zugestellt.');if($w['invoice_sent_at']&&(!$last||$w['invoice_sent_at']>$last))$last=$w['invoice_sent_at'];}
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
            $current=$this->current($actor['club_id'],$delivery['entry_id'],$day,$delivery['type'],$id,fullInvoice:true);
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
            $people=$this->payers($a['club_id'],array_values(array_unique($payers)),preview:true);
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
    /** Shortlist only. The scheduler needs no recipient history or PDF bytes.
     * Each candidate must still pass current() and the original/grant checks
     * while its own entry is locked. The manual preview remains complete. */
    private function dueEntries(string $club,string $today):array
    {
        $year=(int)substr($today,0,4);
        $size=$this->q('SELECT COUNT(*) FROM (SELECT DISTINCT entry_id FROM member_dues_people
            WHERE club_id=? AND year=? LIMIT 10001) dues',[$club,$year])->fetchColumn();
        if($size>10000)throw new DomainException('Mehr als 10.000 Jahresbeiträge. Beitragslauf bitte eingrenzen.');
        if(!$size)return [];
        $paid=PaymentFunding::paidSql($this->db);
        // Probe (club_id,entry_id,type,cycle) for each entry. A club-only scan here grows quadratically.
        return $this->q("SELECT e.id FROM (
                SELECT DISTINCT entry_id FROM member_dues_people WHERE club_id=? AND year=?
            ) dues
            JOIN finance_entries e ON e.club_id=? AND e.id=dues.entry_id
            JOIN contribution_invoices i ON i.club_id=e.club_id AND i.entry_id=e.id
            WHERE e.kind='contribution' AND e.status<>'cancelled' AND e.due_date<? AND i.state='issued'
              AND NOT EXISTS(SELECT 1 FROM finance_reversals r WHERE r.club_id=e.club_id AND r.entry_id=e.id)
              AND NOT EXISTS(SELECT /*+ JOIN_INDEX(d club_id) */ 1 FROM contribution_deliveries d WHERE d.club_id=e.club_id AND d.entry_id=e.id
                  AND (d.status IN ('sending','pending','uncertain')
                       OR (d.type='reminder' AND d.cycle=FLOOR((DATEDIFF(?,e.due_date)-1)/30))))
              AND $paid<e.amount_cents
            ORDER BY e.id LIMIT 10001",[$club,$year,$club,$today,$today])->fetchAll(PDO::FETCH_COLUMN);
    }

    /** The caller owns the club/day lease. Return counts only, never private invoice data. */
    public function scheduledReminders(string $club,string $today,int $grant):array
    {
        self::day($today);
        if($this->db->inTransaction()||substr($today,5)==='01-01')
            throw new \LogicException('Erinnerungen benötigen einen eigenen Tageslauf.');
        if($this->actor(true)['club_id']!==$club)throw new DomainException('Vereinszuordnung inzwischen geändert.',403);
        $ids=$this->dueEntries($club,$today);
        if(count($ids)>10000)throw new DomainException('Mehr als 10.000 Jahresbeiträge. Beitragslauf bitte eingrenzen.');
        $busy=$errors=$queued=0;
        foreach($ids as $entryId){
            try{
                if($this->queue($entryId,'reminder',$today,$grant,$club)!==null)++$queued;
            }catch(\PDOException $failure){
                if(!self::busy($failure))throw $failure;
                ++$busy;
            }catch(DomainException $failure){
                if($failure->getCode()===503)++$busy;
                else ++$errors;
            }catch(\JsonException){++$errors;}
        }
        return ['status'=>$errors?'failed':($busy?'retry':'completed'),'created'=>0,'queued'=>$queued,
            'blocked'=>$busy+$errors,'annual_candidates'=>0,'reminder_candidates'=>$queued+$busy+$errors];
    }

    private function queue(string $entryId,string $type,string $today,?int $grant,?string $scheduledClub=null):?string
    {
        $save=function()use($entryId,$type,$today,$grant,$scheduledClub){
            $a=$this->actor(true);
            if($scheduledClub!==null){
                if($a['club_id']!==$scheduledClub||$grant===null)throw new DomainException('Vereinszuordnung inzwischen geändert.',403);
                // Manual batch approval takes the exclusive club row when it
                // compares before/after sets. Other row-scoped jobs can coexist.
                $locked=$this->q('SELECT e.id FROM finance_entries e JOIN clubs c ON c.id=e.club_id
                    WHERE e.club_id=? AND e.id=? FOR UPDATE OF e NOWAIT FOR SHARE OF c NOWAIT',[$scheduledClub,$entryId]);
                if($locked->fetchColumn()!==$entryId)return null;
            }
            try{$c=$this->current($a['club_id'],$entryId,$today,$type);}
            catch(DomainException $failure){
                // The normal preview excludes paid, ineligible or recently
                // contacted payers. A busy proof must instead be retried.
                if($scheduledClub===null||$failure->getCode()!==0)throw $failure;
                return null;
            }
            // The current check already locked all cycles for this entry in this transaction.
            if($c['already_queued'])return null;
            if($grant!==null){
                $policy=new ContributionMailPolicy($this->db,$this->actorId);
                $original=(new ContributionInvoices($this->db,$this->actorId))->deliveryOriginal(
                    $a['club_id'],$entryId,$c['invoice']['document_id'],false);
                if($policy->activeVersion($a['club_id'],$original['snapshot'])!==$grant)
                    throw new DomainException('FinTS-Verbindung der Beitragsrechnung prüfen.');
            }
            $id=bin2hex(random_bytes(16));$this->q("INSERT INTO contribution_deliveries(club_id,id,entry_id,type,cycle,year,scheduled_for,recipient_contact_id,recipient_email,document_id,actor_id,status,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,'pending',?)",[$a['club_id'],$id,$entryId,$type,$c['cycle'],$c['year'],$today,$c['recipient']['id'],$c['recipient_email'],$c['invoice']['document_id'],$a['id'],self::now($today)]);
            $this->q("INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,'contribution.mail.queued',?,1,?)",[$a['club_id'],$a['id'],$id,self::now($today)]);
            if($grant!==null)$this->q("INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,'contribution.mail.fints',?,?,?)",[$a['club_id'],$a['id'],$id,$grant,gmdate('c')]);
            return $id;
        };
        if($scheduledClub===null)return $this->tx($save);
        if($this->db instanceof MySqlDatabaseConnection)$this->db->beginRowTransaction();
        else $this->db->beginTransaction();
        try{
            $result=$save();
            $this->db->commit();
            return $result;
        }catch(\Throwable $failure){
            if($this->db->inTransaction())$this->db->rollBack();
            throw $failure;
        }
    }
    public function run(string $today,bool $execute=false,?int $grant=null,?string $invoiceDay=null,?ContributionRunRequests $approval=null):array
    {
        $preview=$this->preview($today);$preview+=['executed'=>false,'created'=>0,'queued'=>0,'errors'=>[]];if(!$execute)return $preview;$a=$this->actor(true);$preview['executed']=true;
        if($grant!==null&&!(new ContributionMailPolicy($this->db,$this->actorId))->automaticAllowed($grant))throw new DomainException('FinTS-Freigabe nicht mehr gültig.');
        if($preview['annual_due']&&$preview['annual_candidates']){
            $batch=count($preview['annual_candidates'])>1?new Documents\ContributionPdfBatch():null;
            $invoices=new ContributionInvoices($this->db,$this->actorId,$batch,$approval);
            $finance=new Finance($this->db,$this->actorId);
            try{
                foreach($preview['annual_candidates'] as $person){
                    try{
                        $entry=$finance->createAnnualContribution($person['contact_id'],(int)$person['year'],$person['family_id'],$invoiceDay??$today,$approval);
                        if($person['entry_id']==='')++$preview['created'];
                        $invoices->issueForQueue($entry);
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
    private const APPROVAL="JOIN LATERAL (SELECT /*+ JOIN_INDEX(a audit_club_object_sequence) */ a.sequence,a.action,a.object_version FROM audit_events a WHERE a.club_id=d.club_id
        AND a.object_id=d.id AND a.actor_id=d.actor_id
        AND a.action IN ('contribution.mail.approved','contribution.mail.release','contribution.mail.fints')
        ORDER BY a.sequence DESC LIMIT 1) g ON TRUE";

    public static function dispatchApproved(PDO $db,string $club,string $url,callable $send,string $today):int
    {
        if(!MailPolicy::allowed($url))return 0;
        $q=$db->prepare("SELECT DISTINCT d.actor_id FROM contribution_deliveries d ".self::APPROVAL."
            WHERE d.club_id=? AND d.status='pending' AND d.scheduled_for<=?");
        $q->execute([$club,$today]);$sent=0;
        foreach($q->fetchAll(PDO::FETCH_COLUMN) as $actorId){
            $sent+=(new self($db,$actorId))->dispatch($url,$send,$today,$club);
        }
        return $sent;
    }

    private static function busy(\Throwable $failure):bool
    {
        return $failure instanceof \PDOException&&in_array((int)($failure->errorInfo[1]??0),[1205,1213,3572],true);
    }

    /** After transport, a manual decision or a concurrent lock must never
     * cause this worker to requeue a potentially delivered message. */
    private function finish(array $job,string $state,string $reason,?string $sentAt=null):bool
    {
        try{
            // LIMIT forces materialization. Lock only the exact attempt and
            // skip it if another operator is already reconciling its outcome.
            $result=$this->q("UPDATE (
                SELECT club_id,id FROM contribution_deliveries
                WHERE club_id=? AND id=? AND actor_id=? AND status='sending' AND attempted_at=?
                LIMIT 1 FOR UPDATE SKIP LOCKED
            ) picked STRAIGHT_JOIN contribution_deliveries d ON d.club_id=picked.club_id AND d.id=picked.id
            SET d.status=?,d.reason=?,d.sent_at=COALESCE(?,d.sent_at)",
                [$job['club_id'],$job['id'],$job['actor_id'],$job['attempted_at'],$state,$reason,$sentAt]);
            return $result->rowCount()===1;
        }catch(\PDOException $failure){
            if(!self::busy($failure))throw $failure;
            return false;
        }
    }

    private function deliveryCheck(array $job,string $today,?ContributionMailPolicy $policy,bool $withBytes):array
    {
        $actor=$this->actor(true);
        if($actor['club_id']!==$job['club_id']||$actor['id']!==$job['actor_id'])
            throw new DomainException('Finanzberechtigung des Versandauftrags wurde entzogen.');
        try{
            $current=$this->current($actor['club_id'],$job['entry_id'],$today,$job['type'],$job['id']);
            if($current['recipient']['id']!==$job['recipient_contact_id']||$current['recipient_email']!==$job['recipient_email'])
                throw new DomainException('Empfängerdaten wurden geändert. Versand neu prüfen.');
            if((int)$job['year']!==$current['year'])throw new DomainException('Versand gehört nicht zum aktuellen Beitragsjahr.');
            if($current['invoice']['document_id']!==$job['document_id'])
                throw new DomainException('Beitragsrechnung geändert. Bitte erneut prüfen.');
            // A partial reminder cannot attach the full invoice. Use the balance
            // locked in this transaction, even if it changed after the claim.
            // deliveryOriginal still checks the PDF prefix, digest and revision.
            if($job['type']==='reminder'&&$current['remaining_cents']!==(int)$current['entry']['amount_cents'])
                $withBytes=false;
            $original=(new ContributionInvoices($this->db,$this->actorId))->deliveryOriginal(
                $actor['club_id'],$job['entry_id'],$job['document_id'],$withBytes);
        }catch(\JsonException $failure){
            throw new DomainException('Gespeicherte Angaben sind unlesbar. Bitte Beitrag, Empfänger und Originalrechnung prüfen.',409,$failure);
        }
        if($policy&&!$policy->coversInvoice($original['snapshot']))
            throw new DomainException('Bankverbindung geändert. Bitte erneut prüfen.');
        return [$current,$original];
    }

    /** Use a primary-key lock only. Never lock the sorted queue or its audit history. */
    private function claim(string $club,array $candidate,string $today):?array
    {
        $this->db->exec('START TRANSACTION');
        try{
            $job=$this->q("SELECT * FROM contribution_deliveries WHERE club_id=? AND id=? AND actor_id=?
                AND status='pending' AND scheduled_for<=? FOR UPDATE SKIP LOCKED",
                [$club,$candidate['id'],$this->actorId,$today])->fetch(PDO::FETCH_ASSOC);
            if(!$job||$job['actor_id']!==$this->actorId||$job['club_id']!==$club)return null;
            // Releases change the job under this same lock. Read the newest
            // approval after acquiring it, even when the author did not change.
            $approval=$this->q("SELECT g.sequence,g.action,g.object_version FROM contribution_deliveries d
                ".self::APPROVAL." WHERE d.club_id=? AND d.id=? FOR SHARE OF d NOWAIT",
                [$club,$job['id']])->fetch(PDO::FETCH_ASSOC);
            if(!$approval||$approval['sequence']!==$candidate['sequence'])return null;
            $grant=(int)$approval['object_version'];$policy=null;
            try{
                if($approval['action']==='contribution.mail.fints'){
                    $policy=new ContributionMailPolicy($this->db,$this->actorId);
                    if(!$policy->automaticAllowed($grant)){
                        $state=$policy->state();
                        if($state['automatic']&&$state['version']===$grant)return null;
                        throw new DomainException('Freigabe geändert. Bitte Versand manuell prüfen.');
                    }
                }
                [$current,$original]=$this->deliveryCheck($job,$today,$policy,false);
            }catch(DomainException $failure){
                if($failure->getCode()!==503){
                    $this->q("UPDATE contribution_deliveries SET status='skipped',reason=? WHERE club_id=? AND id=? AND status='pending'",
                        [$failure->getMessage(),$club,$job['id']]);
                    $this->db->commit();
                }
                return null;
            }
            $job['attempted_at']=self::now($today);
            $job['sent_remaining_cents']=$current['remaining_cents'];
            $claim=$this->q("UPDATE contribution_deliveries SET status='sending',attempted_at=?,sent_remaining_cents=?
                WHERE club_id=? AND id=? AND status='pending'",[$job['attempted_at'],$job['sent_remaining_cents'],$club,$job['id']]);
            if($claim->rowCount()!==1)return null;
            $job['status']='sending';
            $this->db->commit();
            return [$job,$original['proof'],$policy,$grant];
        }finally{
            if($this->db->inTransaction())$this->db->rollBack();
        }
    }

    public function dispatch(string $publicUrl,callable $send,?string $today=null,?string $expectedClub=null):int
    {
        if(!MailPolicy::allowed($publicUrl))return 0;
        if($this->db->inTransaction())throw new DomainException('Beitragsversand erst nach Abschluss des offenen Speichervorgangs starten.',503);
        try{$a=$this->actor(true);}
        catch(DomainException $failure){if($expectedClub!==null)return 0;throw $failure;}
        if($expectedClub!==null&&$a['club_id']!==$expectedClub)return 0;
        $today??=date('Y-m-d');self::day($today);$sent=0;$claims=0;
        // Look past a busy first page, but still start at most 20 attempts per author.
        $rows=$this->q("SELECT d.id,g.sequence FROM contribution_deliveries d ".self::APPROVAL."
            WHERE d.club_id=? AND d.actor_id=? AND d.status='pending' AND d.scheduled_for<=?
            ORDER BY (g.action='contribution.mail.fints'),d.scheduled_for,d.created_at,d.id LIMIT 80",[$a['club_id'],$a['id'],$today])->fetchAll();
        foreach($rows as $candidate){
            if($claims>=20)break;
            try{$claim=$this->claim($a['club_id'],$candidate,$today);}
            catch(\PDOException $failure){if(self::busy($failure))continue;throw $failure;}
            if(!$claim)continue;
            [$job,$proof,$policy,$grant]=$claim;
            ++$claims;
            $transportStarted=false;$preparing=false;
            try{
                $this->db->exec('START TRANSACTION');$preparing=true;
                $locked=$this->q('SELECT * FROM contribution_deliveries WHERE club_id=? AND id=? FOR UPDATE NOWAIT',
                    [$a['club_id'],$job['id']])->fetch(PDO::FETCH_ASSOC);
                if($locked&&$locked['sent_remaining_cents']!==null)$locked['sent_remaining_cents']=(int)$locked['sent_remaining_cents'];
                if($locked!==$job)throw new DomainException('Versandauftrag inzwischen geändert. Erneut prüfen.',409);
                if(!MailPolicy::allowed($publicUrl))throw new DomainException('Mailversand gesperrt.');
                if($policy&&!$policy->automaticAllowed($grant))throw new DomainException('FinTS-Abruf oder Freigabe prüfen.',503);
                [$current,$original]=$this->deliveryCheck($job,$today,$policy,true);
                if($original['proof']!==$proof)throw new DomainException('Ursprüngliches Beitragsrechnungs-PDF wurde geändert. Versand erneut prüfen.',409);
                $mail=ContributionMail::lockedDelivery($this->db,$a['club_id'],$job['type'],$current['entry'],$original['snapshot']);
                if($mail['remaining_cents']!==$current['remaining_cents'])
                    throw new DomainException('Zahlungsstand während der Nachrichtenvorbereitung geändert. Erneut prüfen.',409);
                if($job['sent_remaining_cents']!==$mail['remaining_cents'])
                    $this->q("UPDATE contribution_deliveries SET sent_remaining_cents=? WHERE club_id=? AND id=? AND status='sending'",
                        [$mail['remaining_cents'],$a['club_id'],$job['id']]);
                $this->db->commit();$preparing=false;
                $reminder=$job['type']==='reminder';
                $html=ApplicationMail::html($mail['text'],$publicUrl,$mail['subject'],'','',$reminder?'ZAHLUNGSERINNERUNG':'BEITRAG',$mail['club_name'],$mail['html']);
                $file=$original['file'];
                $attachments=$mail['attach_pdf']&&$mail['remaining_cents']===(int)$current['entry']['amount_cents']
                    ?[['name'=>$file['name'],'bytes'=>$file['bytes'],'mime'=>'application/pdf']]:[];
                if($policy&&!$policy->automaticAllowed($grant))throw new DomainException('FinTS-Freigabe prüfen.',503);
                $transportStarted=true;
                $result=$send($job['recipient_email'],$mail['subject'],$mail['text'],$html,$attachments,$reminder?'reminders':'contributions');
                if($result===false)throw new \RuntimeException('Unklarer Transportstatus.');
                if($this->finish($job,'sent','',self::now($today)))++$sent;
            }catch(\Throwable $failure){
                if($preparing&&$this->db->inTransaction())$this->db->rollBack();
                if($failure instanceof \Kulturhus\Native\Delivery\DeliveryNotStarted)
                    $this->finish($job,$failure->retryable?'pending':'skipped',\Kulturhus\Native\Delivery\DeliveryNotStarted::LABELS[$failure->stage]);
                elseif(!$transportStarted&&$failure instanceof DomainException)
                    $this->finish($job,$failure->getCode()===503?'pending':'skipped',$failure->getMessage());
                elseif(!$transportStarted)
                    $this->finish($job,'pending','Nachrichtenvorbereitung nicht abgeschlossen. Vor einem neuen Serverlauf prüfen.');
                else $this->finish($job,'uncertain','Versandergebnis ungeklärt. Vor einem neuen Versuch manuell prüfen.');
            }finally{
                unset($original,$file,$attachments);
            }
        }
        return $sent;
    }
}
