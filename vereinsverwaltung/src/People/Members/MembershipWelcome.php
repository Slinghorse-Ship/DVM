<?php declare(strict_types=1);
namespace Kulturhus\Verein;
use PDO;
use DomainException;
use Kulturhus\Verein\Infrastructure\Database\{Transactions,WelcomeQueue};

/** Admission effects are durable; provisioning and transport occur only after the admission commits. */
final class MembershipWelcome
{
    /** Only returned by provisioning after a confirmed pre-transport rollback. */
    public const RETRY_ACCESS=['retry_access'=>true];
    public const INVOICE_NOTICE='Die Rechnung über deinen jährlichen Mitgliedsbeitrag erhältst du in einer separaten E-Mail.';
    /** Board status view contains no credentials, mail body or unrelated financial documents. */
    public static function status(PDO $db,string $actorId,string $applicationId):?array
    {
        $actor=BoardAccess::require($db,$actorId);
        $row=DocumentCatalog::query($db,'SELECT w.application_id,w.entry_id,w.welcome_status,w.invoice_status,w.welcome_sent_at,w.invoice_sent_at,i.state AS invoice_state,i.missing_fields,e.display_number,e.due_date FROM membership_welcome w LEFT JOIN contribution_invoices i ON i.club_id=w.club_id AND i.entry_id=w.entry_id LEFT JOIN finance_entries e ON e.club_id=w.club_id AND e.id=w.entry_id WHERE w.club_id=? AND w.application_id=?',[$actor['club_id'],$applicationId])->fetch();
        if(!$row)return null;
        $row['missing_fields']=json_decode($row['missing_fields']??'[]',true,32,JSON_THROW_ON_ERROR);
        return $row;
    }
    public static function enqueue(PDO $db,array $actor,string $applicationId,string $membershipId):void
    {
        $club=$actor['club_id'];
        if(DocumentCatalog::query($db,'SELECT 1 FROM membership_welcome WHERE club_id=? AND application_id=?',[$club,$applicationId])->fetchColumn())return;
        $application=DocumentCatalog::query($db,"SELECT * FROM membership_applications WHERE club_id=? AND id=? AND status='accepted' AND reviewed_by=?",[$club,$applicationId,$actor['id']])->fetch();
        if(!$application)throw new DomainException('Bestätigte Vorstandsaufnahme erforderlich.');
        BoardAccess::require($db,$actor['id']);
        $contact=DocumentCatalog::raw($db,$club,'contact',$application['contact_id']);
        $membership=DocumentCatalog::query($db,'SELECT * FROM memberships WHERE club_id=? AND id=? AND contact_id=?',[$club,$membershipId,$application['contact_id']])->fetch();
        if(!$contact||!$membership)throw new DomainException('Aufnahmeprofil fehlt.');
        $entry=(new Finance($db,$actor['id']))->createAdmissionContribution($applicationId,$membershipId);
        if($entry!==null)(new ContributionInvoices($db,$actor['id']))->issueForAdmission($applicationId,$entry);
        $manual=$application['access_mail']!==null;
        if($manual||ProductionRuntime::nativeManager())ManualMemberAccounts::enqueue($db,$actor,$contact['id'],$manual&&(bool)$application['access_mail'],$applicationId);
        $payload=['name'=>$contact['name'],'member_number'=>$membership['member_number'],'starts_on'=>$membership['starts_on'],'invoice_follows'=>$entry!==null,'club_name'=>DocumentCatalog::query($db,'SELECT name FROM clubs WHERE id=?',[$club])->fetchColumn()?:'Mein Verein'];
        DocumentCatalog::query($db,'INSERT INTO membership_welcome(club_id,application_id,contact_id,membership_id,email,entry_id,payload,welcome_status,invoice_status,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)',[$club,$applicationId,$contact['id'],$membershipId,$contact['email'],$entry,json_encode($payload,JSON_THROW_ON_ERROR),$manual?'manual_access':(filter_var($contact['email'],FILTER_VALIDATE_EMAIL)?'pending':'needs_address'),$entry!==null?'waiting':'skipped',gmdate('c')]);
    }
    public static function message(array $payload,array $account,string $publicUrl):array
    {
        $club=$payload['club_name']??'Mein Verein';
        $text='Hallo '.$payload['name'].",\n\nherzlich willkommen bei ".$club."! Der Vorstand hat deinem Mitgliedsantrag zugestimmt. Deine Mitgliedschaft beginnt am ".date('d.m.Y',strtotime($payload['starts_on'])).'. Deine Mitgliedsnummer lautet '.$payload['member_number'].'.';
        if(!empty($payload['invoice_follows']))$text.="\n\n".self::INVOICE_NOTICE;
        $text.="\n\nDein Zugang zum Mitgliederbereich:\n".rtrim($publicUrl,'/')."/login/\nBenutzername: ".$account['username'];
        if(!empty($account['setup_url']))$text.="\nLege über diesen einmaligen Link dein eigenes Passwort fest. Der Link ist zwei Tage gültig:\n".$account['setup_url'];
        elseif(!empty($account['initial_password']))$text.="\nStartpasswort: ".$account['initial_password']."\nBitte ändere dieses Startpasswort bei deiner ersten Anmeldung.";
        else $text.="\nDu kannst dein vorhandenes Passwort weiterverwenden.";
        $text.="\n\nWir freuen uns auf dich!\nDein ".$club;
        return ['subject'=>'Willkommen bei '.$club,'text'=>$text];
    }
    public static function dispatch(PDO $db,string $club,string $publicUrl,callable $send,callable $provision,callable $acknowledge,?callable $invoiceSend=null):int
    {
        return self::dispatchWithCleanup($db,$club,$publicUrl,$send,$provision,static function()use($db,$club,$acknowledge):void{
            foreach(WelcomeQueue::cleanups($db,$club) as $row){
                try{
                    $acknowledge($row['application_id']);
                    DocumentCatalog::query($db,"UPDATE membership_welcome SET account_ack_at=?
                        WHERE club_id=? AND application_id=? AND welcome_status='sent' AND account_ack_at IS NULL",
                        [gmdate('c'),$club,$row['application_id']]);
                }catch(\Throwable){}
            }
        },$invoiceSend);
    }

    /** The native adapter clears the encrypted invitations of one bounded batch.
     * Other account providers retain their per-application acknowledgement. */
    public static function dispatchWithCleanup(PDO $db,string $club,string $publicUrl,callable $send,
        callable $provision,callable $cleanup,?callable $invoiceSend=null):int
    {
        if(!MailPolicy::allowed($publicUrl))return 0;
        if($db->inTransaction())throw new \LogicException('Aufnahme vor dem Versand abschließen.');
        $clubName=null;
        $sent=0;
        foreach(WelcomeQueue::pending($db,$club) as $row){
            $clubName??=self::clubName($db,$club);
            if(DocumentCatalog::query($db,"UPDATE membership_welcome SET welcome_status='preparing' WHERE club_id=? AND application_id=? AND welcome_status='pending'",[$club,$row['application_id']])->rowCount()!==1)continue;
            try{
                $account=$provision($row['application_id'],$row['contact_id']);
                if($account===self::RETRY_ACCESS){
                    DocumentCatalog::query($db,"UPDATE membership_welcome SET welcome_status='pending'
                        WHERE club_id=? AND application_id=? AND welcome_status='preparing'",[$club,$row['application_id']]);
                    continue;
                }
                if(!is_array($account)||!is_string($account['username']??null)||$account['username']==='')throw new DomainException('Mitgliedszugang muss zugeordnet werden.');
                $mail=self::message(json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR),$account,$publicUrl);
            }catch(\Throwable){DocumentCatalog::query($db,"UPDATE membership_welcome SET welcome_status='needs_account' WHERE club_id=? AND application_id=? AND welcome_status='preparing'",[$club,$row['application_id']]);continue;}
            if(DocumentCatalog::query($db,"UPDATE membership_welcome SET welcome_status='sending'
                WHERE club_id=? AND application_id=? AND welcome_status='preparing'",[$club,$row['application_id']])->rowCount()!==1)continue;
            try{$send($row['email'],$mail['subject'],$mail['text'],ApplicationMail::html($mail['text'],$publicUrl,$mail['subject'],rtrim($publicUrl,'/').'/login/','Zum Mitgliederbereich','',$clubName),[]);}
            catch(\Kulturhus\Native\Delivery\DeliveryNotStarted $e){DocumentCatalog::query($db,"UPDATE membership_welcome SET welcome_status=? WHERE club_id=? AND application_id=? AND welcome_status='sending'",[$e->retryable?'pending':'blocked',$club,$row['application_id']]);continue;}
            catch(\Throwable){DocumentCatalog::query($db,"UPDATE membership_welcome SET welcome_status='uncertain' WHERE club_id=? AND application_id=?",[$club,$row['application_id']]);continue;}
            DocumentCatalog::query($db,"UPDATE membership_welcome SET welcome_status='sent',welcome_sent_at=? WHERE club_id=? AND application_id=?",[gmdate('c'),$club,$row['application_id']]);$sent++;
            unset($account,$mail);
        }
        // Cleanup is independent of transport. Confirmed deliveries are never
        // repeated when the cleanup must be deferred.
        $cleanup();
        foreach(WelcomeQueue::invoices($db,$club) as $row){
            $id=$row['application_id'];
            $mail=self::claimInvoice($db,$club,$row,$publicUrl,$clubName);
            if(!$mail)continue;
            try{
                ($invoiceSend??$send)($mail['to'],$mail['subject'],$mail['text'],$mail['body'],[$mail['file']]);
                $updated=DocumentCatalog::query($db,"UPDATE membership_welcome SET invoice_status='sent',invoice_sent_at=?
                    WHERE club_id=? AND application_id=? AND invoice_status='sending'",[gmdate('c'),$club,$id]);
                if($updated->rowCount()===1)$sent++;
            }catch(\Kulturhus\Native\Delivery\DeliveryNotStarted $e){
                DocumentCatalog::query($db,"UPDATE membership_welcome SET invoice_status=?
                    WHERE club_id=? AND application_id=? AND invoice_status='sending'",[$e->retryable?'waiting':'blocked',$club,$id]);
            }catch(\Throwable){
                if(DocumentCatalog::query($db,"SELECT 1 FROM membership_welcome WHERE club_id=? AND application_id=?
                    AND invoice_status='sent' AND invoice_sent_at IS NOT NULL",[$club,$id])->fetchColumn()){$sent++;continue;}
                DocumentCatalog::query($db,"UPDATE membership_welcome SET invoice_status='uncertain'
                    WHERE club_id=? AND application_id=? AND invoice_status='sending'",[$club,$id]);
            }finally{unset($mail);}
        }
        return $sent;
    }

    /** Short, pre-transport transaction. A busy invoice stays waiting. A bad
     * original is held for inspection so it cannot starve the next batch. */
    private static function claimInvoice(PDO $db,string $club,array $row,string $url,?string &$clubName):?array
    {
        $args=[$club,$row['application_id'],$row['entry_id']];
        try{
            return Transactions::rowLocked($db,static function()use($db,$club,$row,$args,$url,&$clubName):?array{
                $active=DocumentCatalog::query($db,"SELECT 1 FROM membership_welcome
                    WHERE club_id=? AND application_id=? AND entry_id=? AND welcome_status='sent'
                    AND invoice_status='waiting' FOR UPDATE NOWAIT",$args)->fetchColumn();
                if(!$active)return null;
                try{
                    $mail=ContributionMail::admission($db,$club,$row['entry_id']);
                    if($mail['status']==='waiting')return null;
                    if($mail['status']==='sending'){
                        $clubName??=self::clubName($db,$club);
                        $mail['body']=ApplicationMail::html($mail['text'],$url,$mail['subject'],'','Mitgliedsantrag bestätigen','',$clubName);
                    }
                }catch(DomainException|\JsonException){
                    $mail=['status'=>'blocked'];
                }
                $updated=DocumentCatalog::query($db,"UPDATE membership_welcome SET invoice_status=?
                    WHERE club_id=? AND application_id=? AND entry_id=? AND invoice_status='waiting'",[$mail['status'],...$args]);
                return $mail['status']==='sending'&&$updated->rowCount()===1?$mail:null;
            });
        }catch(\PDOException $error){
            if($db->inTransaction()||!in_array((int)($error->errorInfo[1]??0),[1205,1213,3572],true))throw $error;
            return null;
        }
    }

    private static function clubName(PDO $db,string $club):string
    {
        return DocumentCatalog::query($db,'SELECT name FROM clubs WHERE id=?',[$club])->fetchColumn()?:'Mein Verein';
    }
}
