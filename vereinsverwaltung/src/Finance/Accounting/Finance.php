<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use Kulturhus\Verein\Infrastructure\Database\PreparedQueries;
use DomainException;
use Kulturhus\Verein\Finance\Contributions\ContributionRunRequests;
use PDO;

/** Local bookkeeping only. This service has no bank connection or payment submission. */
final class Finance
{
    use PaymentMatching;
    use PaymentReversals;
    use PaymentGroupReversals;
    use PaymentReturns;
    use PartialPaymentReturns;
    use ReimbursementPaymentReturns;
    use NativeDebitPaymentReturns;
    use NativeDebitReturnCorrections;
    use TransferSettlements;
    use PaymentReturnOrderLinks;
    use InternalMovements;
    use ExcessPaymentReturns;
    use BankCatalogue;
    use AutomaticMatching;
    use DonationContacts;
    use GoodsDonationCorrections;
    use Accounting;
    public const KINDS=['income'=>'Einnahme','expense'=>'Ausgabe','donation'=>'Geldspende','contribution'=>'Beitrag'];
    public const CATEGORIES=['general'=>'Allgemein','membership'=>'Mitgliedsbeiträge','culture'=>'Kulturveranstaltungen','donations'=>'Spenden','rooms'=>'Räume & Betrieb','office'=>'Verwaltung','gema'=>'GEMA / Musikrechte','artist'=>'Künstlerhonorare & Bands','inventory'=>'Inventaranschaffungen','insurance'=>'Versicherungen','postage'=>'Porto & Versand','bank_fees'=>'Kontoführungsgebühr','bank_card'=>'Bankgebühr · Debitkarte'];
    public function __construct(private PDO $db,private string $actorId,private ?\DateTimeImmutable $clock=null){}
    /** German business dates are independent of the hosting server timezone; audit instants remain UTC. */
    public static function today(?\DateTimeImmutable $clock=null):string
    {
        return ($clock??new \DateTimeImmutable('now',new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d');
    }
    public static function businessYear(?\DateTimeImmutable $clock=null):int
    {
        return (int)substr(self::today($clock),0,4);
    }
    private function businessDay():string{return self::today($this->clock);}
    public function hasRecordedExpense():bool{$a=$this->actor();$q=$this->db->prepare("SELECT 1 FROM finance_entries WHERE club_id=? AND kind='expense' AND status!='cancelled' LIMIT 1");$q->execute([$a['club_id']]);return (bool)$q->fetchColumn();}

    // Only the page transaction that holds the actor, role and binding locks may reuse this principal.
    private ?array $matchingWriter=null;
    private function actor(bool $write=false):array
    {
        if($this->matchingWriter!==null&&$this->db->inTransaction())return $this->matchingWriter;
        $a=Permissions::actor($this->db,$this->actorId);
        if(!in_array($a['finance_access'],$write?['write']:['read','write'],true))throw new DomainException('Keine ausreichende Finanzberechtigung.');
        return $a;
    }
    private function bankActor(bool $write=false):array
    {
        $actor=$this->actor($write);
        if(!MenuRights::allows($actor,['view'=>'finance','tab'=>'bank'],$write))throw new DomainException('Bankberechtigung erforderlich.',403);
        return $actor;
    }
    public function canRead():bool{try{$this->actor();return true;}catch(DomainException){return false;}}
    public function canWrite():bool{try{$this->actor(true);return true;}catch(DomainException){return false;}}
    /** Names only, for the authenticated finance writer's transaction entry. No implicit member assignment. */
    public function counterparties():array
    {
        $a=$this->actor(true);$q=$this->db->prepare('SELECT c.name,EXISTS(SELECT 1 FROM memberships m WHERE m.club_id=c.club_id AND m.contact_id=c.id) AS is_member FROM contacts c WHERE c.club_id=? AND c.archived_at IS NULL ORDER BY c.name,c.id');$q->execute([$a['club_id']]);return $q->fetchAll();
    }
    public static function cents(string $value):int
    {
        $value=trim($value);
        // No floating point, exponents, thousands separators or silent rounding.
        if(!preg_match('/^([0-9]{1,10})(?:[,.]([0-9]{1,2}))?$/D',$value,$m))throw new DomainException('Betrag ohne Tausendertrennzeichen mit höchstens zwei Nachkommastellen eingeben.');
        $cents=(int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
        if($cents>100000000000)throw new DomainException('Betrag ist zu groß.');
        return $cents;
    }
    /** Only an actual bank opening may carry debt; ordinary payment amounts stay unsigned. */
    private static function openingCents(string $value,string $kind):int
    {
        $value=trim($value);$negative=str_starts_with($value,'-');$cents=self::cents($negative?substr($value,1):$value);
        if($negative&&$cents>0&&$kind==='cash')throw new DomainException('Eine Handkasse kann keinen negativen Anfangsbestand haben.');
        return $negative?-$cents:$cents;
    }
    private static function date(string $value):void
    {
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        if(!$d||$d->format('Y-m-d')!==$value)throw new DomainException('Ungültiges Datum.');
    }
    private static function field(array $data,string $key,int $max,bool $required=false):string
    {
        $v=isset($data[$key])&&is_scalar($data[$key])?trim((string)$data[$key]):'';
        if(!mb_check_encoding($v,'UTF-8')||mb_strlen($v,'UTF-8')>$max||($required&&$v===''))throw new DomainException('Bitte '.$key.' ausfüllen und die Feldlänge beachten.');
        return $v;
    }
    private function transaction(callable $fn,bool $plainReceipt=false):mixed
    {
        if($plainReceipt&&$this->db instanceof MySqlDatabaseConnection){
            // createEntryLocked checks the current writer inside this transaction.
            $this->db->beginReceiptTransaction();
        }else{
            $this->actor(true);
            $this->db->beginTransaction();
        }
        return $this->finishTransaction($fn);
    }

    private function finishTransaction(callable $fn):mixed
    {
        try{$result=$fn();$this->db->commit();return $result;}catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    private function audit(array $a,string $action,string $id,int $version):void
    {
        if(str_starts_with($action,'donation.goods.'))DocumentCatalog::register($this->db,$a['club_id'],'goods',$id);
        elseif(str_starts_with($action,'finance.entry.')||str_starts_with($action,'finance.payment.'))DocumentCatalog::register($this->db,$a['club_id'],'entry',$id);
        elseif($action==='finance.account.created')DocumentCatalog::register($this->db,$a['club_id'],'account',$id);
        $this->appendAuditEvent($a,$action,$id,$version);
    }
    private function appendAuditEvent(array $a,string $action,string $id,int $version):void
    {
        $this->db->prepare('INSERT INTO audit_events (club_id,actor_id,action,object_id,object_version,happened_at) VALUES (?,?,?,?,?,?)')->execute([$a['club_id'],$a['id'],$action,$id,$version,gmdate('Y-m-d\TH:i:s\Z')]);
    }
    public function createAccount(string $name,string $kind,string $opening,string $date):string
    {
        return $this->transaction(fn()=>$this->createAccountLocked($name,$kind,$opening,$date));
    }
    private function createAccountLocked(string $name,string $kind,string $opening,string $date):string
    {
            $a=$this->bankActor(true);$name=trim($name);self::date($date);$cents=self::openingCents($opening,$kind);
            if($date>$this->businessDay())throw new DomainException('Der Anfangsbestand darf nicht in der Zukunft liegen.');
            if($name===''||!mb_check_encoding($name,'UTF-8')||mb_strlen($name,'UTF-8')>150||preg_match('/[\x00-\x1f\x7f]/',$name)||!in_array($kind,['cash','offline'],true))throw new DomainException('Kontoname oder Kontoart prüfen.');
            $q=$this->db->prepare('SELECT 1 FROM finance_accounts WHERE club_id=? AND name=?');$q->execute([$a['club_id'],$name]);if($q->fetchColumn())throw new DomainException('Kontoname bereits vergeben.');
            $id=bin2hex(random_bytes(16));$this->db->prepare('INSERT INTO finance_accounts VALUES (?,?,?,?,?,?)')->execute([$id,$a['club_id'],$name,$kind,$cents,$date]);$this->audit($a,'finance.account.created',$id,1);return $id;
    }
    public function account(string $id):array
    {
        $a=$this->actor();
        // The sidebar already fetched the original columns, including inactive
        // accounts. Reuse them only in this actor's read-only page transaction.
        if(Permissions::verifiedPage($this->db,$this->actorId)){
            $page=$this->db->pageRead();
            foreach($this->pageAccounts[$page][$a['club_id']]??[] as $row){
                if($row['id']!==$id)continue;
                unset($row['balance_cents'],$row['active'],$row['tax_account'],$row['version'],$row['fints_read'],$row['fints_write']);
                return $row;
            }
        }
        $q=$this->db->prepare('SELECT * FROM finance_accounts WHERE club_id=? AND id=?');$q->execute([$a['club_id'],$id]);$row=$q->fetch();if(!$row)throw new DomainException('Konto nicht verfügbar.');return $row;
    }
    private function hasTable(string $name): bool
    {
        return Database::tableExists($this->db,$name);
    }
    /** Any existing use protects account type, opening balance and deletion. */
    public function accountDeletionInfo(string $id): array
    {
        $a=$this->actor();$this->account($id);$count=static function(PDO $db,string $sql,array $args):int{$q=$db->prepare($sql.($db->inTransaction()?' FOR UPDATE':''));$q->execute($args);return (int)$q->fetchColumn();};
        $transactions=$count($this->db,'SELECT COUNT(*) FROM finance_transactions WHERE club_id=? AND account_id=?',[$a['club_id'],$id]);
        $allocations=$count($this->db,'SELECT COUNT(*) FROM finance_allocations l JOIN finance_transactions t ON t.club_id=l.club_id AND t.id=l.transaction_id WHERE l.club_id=? AND t.account_id=?',[$a['club_id'],$id]);
        $entries=$count($this->db,'SELECT COUNT(*) FROM finance_entries WHERE club_id=? AND account_id=?',[$a['club_id'],$id]);
        $mappings=$this->hasTable('bank_account_mappings')?$count($this->db,'SELECT COUNT(*) FROM bank_account_mappings WHERE club_id=? AND account_id=?',[$a['club_id'],$id]):0;
        $linkedDocuments=$this->hasTable('document_links')?$count($this->db,"SELECT COUNT(*) FROM document_links WHERE club_id=? AND source_type='account' AND source_id=?",[$a['club_id'],$id]):0;
        $sepaOrders=$this->hasTable('sepa_orders')?$count($this->db,'SELECT COUNT(*) FROM sepa_orders WHERE club_id=? AND account_id=?',[$a['club_id'],$id]):0;
        $reversalChain=$count($this->db,'SELECT COUNT(*) FROM finance_transactions t WHERE t.club_id=? AND (t.account_id=? AND (t.reversal_of IS NOT NULL OR EXISTS(SELECT 1 FROM finance_transactions r WHERE r.club_id=t.club_id AND r.reversal_of=t.id)))',[$a['club_id'],$id]);
        $blockers=[];
        if($transactions>0)$blockers[]='Kontoumsätze vorhanden';
        if($mappings>0)$blockers[]='Bankverbindung vorhanden';
        if($allocations>0)$blockers[]='Belegzuordnungen vorhanden';
        if($entries>0)$blockers[]='bezahlte Belege verweisen auf dieses Konto';
        if($linkedDocuments>0)$blockers[]='Dokumente sind mit diesem Konto verknüpft';
        if($sepaOrders>0)$blockers[]='SEPA-Aufträge oder Rücklastschriften verwenden dieses Konto';
        if($reversalChain>0)$blockers[]='Korrektur- oder Gegenbuchungen vorhanden';
        foreach(['cash_closures'=>['account_id','Kassenabschluss vorhanden'],'finance_transfer_orders'=>['account_id','Überweisungsauftrag vorhanden'],'inventory_items'=>['cash_account','Handkasse im Inventar verknüpft']] as $table=>[$column,$label]){
            if($this->hasTable($table)&&$count($this->db,'SELECT COUNT(*) FROM '.$table.' WHERE club_id=? AND '.$column.'=?',[$a['club_id'],$id])>0)$blockers[]=$label;
        }
        // Also protect JSON references, including issued invoice snapshots; no JSON parsing of historical damaged payloads.
        foreach(['club_settings'=>'In den Vereinseinstellungen verwendet','outgoing_invoices'=>'In einer Ausgangsrechnung verwendet'] as $table=>$label){
            if($this->hasTable($table)&&$count($this->db,'SELECT COUNT(*) FROM '.$table.' WHERE club_id=? AND LOCATE(?,payload)>0',[$a['club_id'],json_encode($id,JSON_THROW_ON_ERROR)])>0)$blockers[]=$label;
        }
        return ['account_id'=>$id,'transaction_count'=>$transactions,'mapping_count'=>$mappings,'allocation_count'=>$allocations,'entry_count'=>$entries,'document_count'=>$linkedDocuments,'sepa_count'=>$sepaOrders,'blockers'=>$blockers];
    }
    /** Only an unused account can be removed. Never delete bank transactions or bank history. */
    public function deleteAccount(string $id,string $confirmName,?int $version=null): void
    {
        $this->transaction(function()use($id,$confirmName,$version){
            $a=$this->bankActor(true);$q=$this->db->prepare('SELECT * FROM finance_accounts WHERE club_id=? AND id=? FOR UPDATE');$q->execute([$a['club_id'],$id]);$account=$q->fetch();
            if(!$account)throw new DomainException('Konto nicht verfügbar.');
            if(!hash_equals((string)$account['name'],trim($confirmName)))throw new DomainException('Zur Sicherheit den Kontonamen exakt eingeben.');
            $current=(int)$this->accountSettings($id)['version'];if($version!==null&&$version!==$current)throw new DomainException('Kontoeinstellungen wurden inzwischen geändert. Bitte neu laden.');
            $info=$this->accountDeletionInfo($id);if($info['blockers'])throw new DomainException('Dieses Konto wird bereits verwendet und kann nur deaktiviert werden: '.implode('; ',$info['blockers']).'.');
            $this->audit($a,'finance.account.deleted',$id,$current+1);
            if($this->hasTable('finance_account_settings'))$this->db->prepare('DELETE FROM finance_account_settings WHERE club_id=? AND account_id=?')->execute([$a['club_id'],$id]);
            if($this->hasTable('document_sources'))$this->db->prepare("DELETE FROM document_sources WHERE club_id=? AND source_type='account' AND source_id=?")->execute([$a['club_id'],$id]);
            $this->db->prepare('DELETE FROM finance_accounts WHERE club_id=? AND id=?')->execute([$a['club_id'],$id]);
        });
    }
    /** Handkassen are a permanent bookkeeping option for every club. */
    public function cashEnabled():bool
    {
        $this->actor();return true;
    }
    public function paymentAccounts():array
    {
        $actor=$this->actor();
        if(($actor['menu_limits']['finance:bank']??null)==='none')return [];
        return array_values(array_filter($this->accountRows($actor,false),fn($a)=>$a['active']));
    }
    public function accountSettings(string $id):array
    {
        $a=$this->actor();
        $page=Permissions::verifiedPage($this->db,$this->actorId);
        if($page){
            // A verified GET runs in START TRANSACTION READ ONLY. Read current
            // switches together with the account, never a stale menu option.
            try{
                $q=$this->db->prepare('SELECT COALESCE(s.fints_read,1) fints_read,COALESCE(s.fints_write,0) fints_write,
                    COALESCE(s.active,1) active,COALESCE(s.tax_account,\'\') tax_account,COALESCE(s.version,0) version
                    FROM finance_accounts a LEFT JOIN finance_account_settings s
                      ON s.club_id=a.club_id AND s.account_id=a.id
                    WHERE a.club_id=? AND a.id=? FOR SHARE NOWAIT');
                $q->execute([$a['club_id'],$id]);
                return $q->fetch()?:throw new DomainException('Konto nicht verfügbar.');
            }catch(\PDOException $failure){
                if(!in_array((int)($failure->errorInfo[1]??0),[1054,1146],true))throw $failure;
            }
        }
        $this->account($id);
        // Older isolated callers can inspect historical accounts before the additive migration.
        if(!Database::tableExists($this->db,'finance_account_settings'))return ['active'=>1,'tax_account'=>'','fints_read'=>1,'fints_write'=>0,'version'=>0];
        $columns=Database::columns($this->db,'finance_account_settings');
        $select='active,tax_account,version'.(in_array('fints_read',$columns,true)?',fints_read':'').(in_array('fints_write',$columns,true)?',fints_write':'');
        $lock=$page?' FOR SHARE NOWAIT':($this->db->inTransaction()?' FOR UPDATE':'');
        $q=$this->db->prepare('SELECT '.$select.' FROM finance_account_settings WHERE club_id=? AND account_id=?'.$lock);$q->execute([$a['club_id'],$id]);$row=$q->fetch()?:['active'=>1,'tax_account'=>'','version'=>0];return array_replace(['fints_read'=>1,'fints_write'=>0],$row);
    }
    public function requireActiveAccount(string $id):array
    {
        $account=$this->account($id);if(!(int)$this->accountSettings($id)['active'])throw new DomainException('Dieses Konto ist deaktiviert. Für neue Zahlungen ein aktives Konto wählen.');return $account;
    }
    public function saveAccountSettings(string $id,int $version,bool $active,string $taxAccount,bool $fintsRead=true,bool $fintsWrite=false,?string $name=null,?string $kind=null,?string $opening=null,?string $openedOn=null):void
    {
        $this->transaction(function()use($id,$version,$active,$taxAccount,$fintsRead,$fintsWrite,$name,$kind,$opening,$openedOn){$a=$this->bankActor(true);
            // Serialize settings and name changes, including the first settings row.
            $q=$this->db->prepare('SELECT * FROM finance_accounts WHERE club_id=? AND id=? FOR UPDATE');$q->execute([$a['club_id'],$id]);$account=$q->fetch();if(!$account)throw new DomainException('Konto nicht verfügbar.');$previousName=$account['name'];
            $old=$this->accountSettings($id);if((int)$old['version']!==$version)throw new DomainException('Kontoeinstellungen wurden inzwischen geändert. Bitte neu laden.');if($fintsWrite&&!$fintsRead)throw new DomainException('FinTS-Schreiben benötigt auch FinTS-Lesen.');
            if($name!==null){$name=trim($name);if($name===''||!mb_check_encoding($name,'UTF-8')||mb_strlen($name,'UTF-8')>150||preg_match('/[\x00-\x1f\x7f]/',$name))throw new DomainException('Eine Bezeichnung mit höchstens 150 Zeichen eingeben.');$q=$this->db->prepare('SELECT 1 FROM finance_accounts WHERE club_id=? AND name=? AND id<>?');$q->execute([$a['club_id'],$name,$id]);if($q->fetchColumn())throw new DomainException('Kontoname bereits vergeben.');}
            $kind??=$account['kind'];if(!in_array($kind,['offline','cash'],true))throw new DomainException('Bankkonto oder Handkasse wählen.');
            $cents=$opening===null?(int)$account['opening_cents']:self::openingCents($opening,$kind);$openedOn??=$account['opened_on'];self::date($openedOn);if($openedOn>$this->businessDay())throw new DomainException('Der Anfangsbestand darf nicht in der Zukunft liegen.');
            $structureChanged=$kind!==$account['kind']||$cents!==(int)$account['opening_cents']||$openedOn!==$account['opened_on'];
            if($kind==='cash'&&$cents<0&&$structureChanged)throw new DomainException('Eine Handkasse kann keinen negativen Anfangsbestand haben.');
            if($structureChanged){$info=$this->accountDeletionInfo($id);if($info['blockers'])throw new DomainException('Kontoart und Anfangsbestand sind geschützt: '.implode('; ',$info['blockers']).'.');}
            if($kind==='cash'){$fintsRead=false;$fintsWrite=false;}
            $taxAccount=trim($taxAccount);if($taxAccount!==''){$r=$this->taxAccounts()[$taxAccount]??null;if(!$r||!$r['active']||$r['category']!=='current'||preg_match('/AM|AV/',$r['function']??''))throw new DomainException('Ein aktives fünfstelliges Bank- oder Kassenkonto aus dem Kontenplan wählen.');}
            if($name!==null&&$name!==$previousName){$this->db->prepare('UPDATE finance_accounts SET name=? WHERE club_id=? AND id=?')->execute([$name,$a['club_id'],$id]);$this->audit($a,'finance.account.renamed',$id,$version+1);}
            if($structureChanged){$this->db->prepare('UPDATE finance_accounts SET kind=?,opening_cents=?,opened_on=? WHERE club_id=? AND id=?')->execute([$kind,$cents,$openedOn,$a['club_id'],$id]);$this->audit($a,'finance.account.opening-or-kind.changed',$id,$version+1);}
            if($structureChanged||($name!==null&&$name!==$previousName))DocumentCatalog::register($this->db,$a['club_id'],'account',$id);
            $this->db->prepare('INSERT INTO finance_account_settings(club_id,account_id,active,tax_account,fints_read,fints_write,version) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE active=VALUES(active),tax_account=VALUES(tax_account),fints_read=VALUES(fints_read),fints_write=VALUES(fints_write),version=VALUES(version)')->execute([$a['club_id'],$id,(int)$active,$taxAccount,(int)$fintsRead,(int)$fintsWrite,$version+1]);$this->audit($a,'finance.account.settings',$id,$version+1);
        });
    }
    /** Register takings have their own proof. Never auto-match them to unrelated open invoices. */
    public function recordRegisterMovementLocked(array $data,string $key):string
    {
        $this->actor(true);
        if(!$this->db->inTransaction())throw new DomainException('Kassenabschluss benötigt einen gemeinsamen Vorgang.');
        $account=$this->requireActiveAccount(self::field($data,'account',100,true));
        if($account['kind']!=='cash')throw new DomainException('Aktive Handkasse erforderlich.');
        return $this->insertTransaction($data,$key);
    }

    /** Sales, fees and actual bank credits share the reviewed statement transaction. */
    public function recordClearingLocked(array $data,string $key,?string $credit=null):string
    {
        $this->bankActor(true);
        if(!$this->db->inTransaction())throw new DomainException('Abrechnung gemeinsam speichern.');
        $account=$this->requireActiveAccount(self::field($data,'account',100,true));
        if($account['kind']!=='offline')throw new DomainException('Verrechnungskonto erforderlich.');
        $id=$this->insertTransaction($data,$key,null,false);
        if($credit!==null){
            $this->lockMovements([$credit,$id]);
            $row=$this->transactionDetail($credit,true);
            $sum=self::cents($data['amount']);
            if($row['account_kind']!=='offline'||(int)$row['cents']!==$sum||$row['remaining_cents']!==$sum)
                throw new DomainException('Nur einen vollständigen, freien Bankeingang verknüpfen.');
            $this->insertInternalMovement($id,1,$credit,(int)$row['version'],$data['amount'],'SumUp-Auszahlung',substr(hash('sha256','payout:'.$key),0,32));
        }
        return $id;
    }

    /** Called only inside the bank import's atomic transaction. No network or mail operation. */
    public function createBankTransactionLocked(array $data,string $key):string
    {
        $actor=$this->actor(true);
        if(!$this->db->inTransaction())throw new DomainException('Bankimport benötigt eine bestehende Transaktion.');
        $accountId=self::field($data,'account',100,true);
        $newLocks=null;
        if(Database::tableExists($this->db,'finance_account_settings')){
            // Lock the parent even without settings. The settings FK needs this same
            // account row on insert. Never carry the result to the next movement.
            $q=$this->db->prepare('SELECT a.club_id,a.id,a.kind,a.opened_on,a.opening_cents,COALESCE(s.active,1) AS active
                FROM finance_accounts a
                LEFT JOIN finance_account_settings s ON s.club_id=a.club_id AND s.account_id=a.id
                WHERE a.club_id=? AND a.id=? FOR UPDATE NOWAIT');
            $q->execute([$actor['club_id'],$accountId]);
            $account=$q->fetch();
            if(!$account)throw new DomainException('Konto nicht verfügbar.');
            if(!(int)$account['active'])throw new DomainException('Dieses Konto ist deaktiviert. Für neue Zahlungen ein aktives Konto wählen.');
            self::requestKey($key);
            $id=$this->storeLockedTransaction($actor,$account,$data,$key,null,true,activeBankAccount:true,newLocks:$newLocks);
        }else{
            $this->requireActiveAccount($accountId);
            $id=$this->insertTransaction($data,$key);
        }
        $this->autoMatchLocked($id,$newLocks);
        return $id;
    }
    /** Correct one unused duplicate import; the real movement and all original rows remain. */
    /** Document a reviewed already-withheld fee inside its bank-evidence transaction. */
    public function recordBankFeeLocked(string $entryId,int $entryVersion,string $accountId,string $day,int $cents,string $key):array
    {
        if(!$this->db->inTransaction())throw new DomainException('Den tatsächlichen Gebührenabzug gemeinsam mit seinem Banknachweis speichern.');$a=$this->actor(true);
        $this->db->prepare('SELECT id FROM finance_entries WHERE club_id=? AND id=? FOR UPDATE NOWAIT')->execute([$a['club_id'],$entryId]);$entry=$this->currentEntry($entryId);$account=$this->requireActiveAccount($accountId);
        if($account['kind']!=='offline'||$entry['kind']!=='expense'||$entry['status']!=='open'||(int)$entry['version']!==$entryVersion||(int)$entry['allocated_cents']!==0||$cents<=0||(int)$entry['amount_cents']!==$cents)throw new DomainException('Den noch unbezahlten Gebührenbeleg und das tatsächliche Bankkonto erneut prüfen.',409);
        (new InvoiceApprovals($this->db,$this->actorId))->assertApproved($entryId,true);
        $transaction=$this->insertTransaction(['account'=>$accountId,'booked_on'=>$day,'direction'=>'expense','amount'=>self::decimal($cents),'counterparty'=>$entry['counterparty'],'description'=>$entry['description']],$key);
        $allocation=$this->insertAllocation($transaction,1,$entryId,$entryVersion,self::decimal($cents),substr(hash('sha256','bank-fee-allocation:'.$key),0,32));$this->audit($a,'finance.payment.bank_fee_recorded',$entryId,$entryVersion+1);
        return ['transaction'=>$this->transactionDetail($transaction,true),'allocation'=>$allocation,'entry'=>$this->currentEntry($entryId)];
    }
    public function correctDuplicateBankPaymentLocked(string $duplicate,int $version,string $actual,string $date,string $key):array
    {
        $a=$this->actor(true);if(!$this->db->inTransaction())throw new DomainException('Bankkorrektur benötigt einen gemeinsamen Speichervorgang.');
        $this->lockMovements([$duplicate,$actual]);(new BankPaymentGroups($this->db,$this->actorId))->assertSingle($actual);$before=$this->transactionDetail($duplicate,true);$target=$this->transactionDetail($actual,true);self::date($date);
        if($duplicate===$actual||$before['account_id']!==$target['account_id']||(int)$before['cents']!==(int)$target['cents']||$before['account_kind']!=='offline')throw new DomainException('Andere tatsächliche Zahlung auf demselben Bankkonto mit gleichem Betrag und gleicher Richtung auswählen.',422);
        if(!BankCounterpayments::actualMovement($this->db,$this->actorId,$target['id'],true))throw new DomainException('Ein Kontoumsatz wurde inzwischen geändert oder bereits korrigiert. Aktuellen Stand prüfen.',409);
        return ['duplicate'=>$before,'actual'=>$target,'counter'=>$this->duplicateBankCounterLocked($a,$before,$version,$date,$key)];
    }
    /** The actual same-account components keep their complete receipt and money originals. */
    public function correctDuplicateBankGroupLocked(string $duplicate,int $version,array $actual,string $date,string $key):array
    {
        $a=$this->actor(true);if(!$this->db->inTransaction())throw new DomainException('Bankkorrektur benötigt einen gemeinsamen Speichervorgang.');$actual=BankPaymentGroups::ids($actual);if(count($actual)<2||in_array($duplicate,$actual,true))throw new DomainException('Andere tatsächliche Teilbewegungen für die doppelte Übernahme auswählen.',422);
        $this->lockMovements([$duplicate,...$actual]);$before=$this->transactionDetail($duplicate,true);$targets=[];$total=0;
        foreach($actual as$id){$t=$this->transactionDetail($id,true);if($t['account_id']!==$before['account_id']||!BankCounterpayments::actualMovement($this->db,$this->actorId,$id,true))throw new DomainException('Nur tatsächliche Teilbewegungen auf demselben Bankkonto zusammen korrigieren.',422);$total+=(int)$t['cents'];if(!is_int($total))throw new DomainException('Die Summe der Teilbeträge ist nicht prüfbar.',422);$targets[$id]=$t;}
        if($total!==(int)$before['cents']||$before['account_kind']!=='offline')throw new DomainException('Die tatsächlichen Teilbeträge müssen genau dem Betrag der doppelten Bankübernahme entsprechen.',422);
        return ['duplicate'=>$before,'actual'=>$targets,'counter'=>$this->duplicateBankCounterLocked($a,$before,$version,$date,$key)];
    }
    /** A duplicated bank net can represent a portion of a larger immutable payment. */
    public function correctDuplicateBankSharesLocked(string $duplicate,int $version,array $portions,string $date,string $key):array
    {
        $a=$this->actor(true);if(!$this->db->inTransaction())throw new DomainException('Bankkorrektur benötigt einen gemeinsamen Speichervorgang.');$ids=BankPaymentGroups::ids(array_map('strval',array_keys($portions)));if(!$ids||in_array($duplicate,$ids,true))throw new DomainException('Andere tatsächliche Bankteilbeträge für die doppelte Übernahme auswählen.',422);
        $this->lockMovements([$duplicate,...$ids]);$before=$this->transactionDetail($duplicate,true);$targets=[];$total=0;
        foreach($ids as$id){$part=$portions[$id];$t=$this->transactionDetail($id,true);if(!is_int($part)||!$part||($part>0)!==((int)$t['cents']>0)||abs($part)>abs((int)$t['cents'])||$t['account_id']!==$before['account_id']||!BankCounterpayments::actualMovement($this->db,$this->actorId,$id,true))throw new DomainException('Nur tatsächliche vorzeichenrichtige Bankteilbeträge auf demselben Konto korrigieren.',422);$targets[$id]=$t;$total+=$part;if(!is_int($total))throw new DomainException('Die Summe der Teilbeträge ist nicht prüfbar.',422);}
        if($total!==(int)$before['cents']||$before['account_kind']!=='offline')throw new DomainException('Die Bankteilbeträge müssen genau dem doppelt übernommenen Nettobetrag entsprechen.',422);
        return ['duplicate'=>$before,'actual'=>$targets,'counter'=>$this->duplicateBankCounterLocked($a,$before,$version,$date,$key)];
    }
    private function duplicateBankCounterLocked(array $a,array $before,int $version,string $date,string $key):array
    {
        $duplicate=$before['id'];self::date($date);
        if((int)$before['version']!==$version||$before['reversal_of']||$before['reversed_on'])throw new DomainException('Ein Kontoumsatz wurde inzwischen geändert oder bereits korrigiert. Aktuellen Stand prüfen.',409);
        (new BankPaymentGroups($this->db,$this->actorId))->assertSingle($duplicate);
        if((int)$before['allocated_cents']!==0)throw new DomainException('Zuerst die Beleg- und Geldtransferzuordnungen der doppelten Erfassung mit Nachweis korrigieren.',409);
        if($date<$before['booked_on']||$date>$this->businessDay())throw new DomainException('Korrekturdatum zwischen der doppelten Buchung und heute wählen.',422);
        $q=$this->db->prepare('SELECT record_id,kind FROM bank_transaction_sources WHERE club_id=? AND transaction_id=? FOR SHARE NOWAIT');$q->execute([$a['club_id'],$duplicate]);$sources=$q->fetchAll();
        if(count($sources)!==1||$sources[0]['kind']!=='imported')throw new DomainException('Weitere oder anders verbundene Banknachweise verwenden diese Zahlung. Zuerst deren tatsächlichen Bezug prüfen.',409);
        $q=$this->db->prepare('SELECT id FROM finance_allocations WHERE club_id=? AND transaction_id=? FOR SHARE NOWAIT');$q->execute([$a['club_id'],$duplicate]);
        foreach($q as $allocation)DonationReceipts::assertPaymentMutable($this->db,$a['club_id'],$allocation['id']);
        $counter=$this->insertTransaction(['account'=>$before['account_id'],'booked_on'=>$date,'direction'=>$before['cents']>0?'expense':'income','amount'=>self::decimal(abs((int)$before['cents'])),'counterparty'=>$before['counterparty'],'description'=>'Korrektur einer doppelten Bankübernahme'],$key,$duplicate);
        $this->db->prepare('UPDATE finance_transactions SET version=version+1 WHERE club_id=? AND id=?')->execute([$a['club_id'],$duplicate]);$this->audit($a,'finance.bank-duplicate.corrected',$duplicate,$version+1);
        return $this->transactionDetail($counter,true);
    }
    /** Outgoing issuance owns one transaction with its immutable document and ledger entry. */
    public function createOutgoingEntryLocked(array $data,string $key):string
    {
        $this->actor(true);if(!$this->db->inTransaction())throw new DomainException('Rechnungsausgabe benötigt eine bestehende Transaktion.');return $this->createEntryLocked($data,$key);
    }
    /** Opening a station needs no bank balances, transactions or remote account details. */
    public function registerAccounts():array
    {
        $actor=$this->bankActor(true);
        $q=$this->db->prepare("SELECT a.id,a.name FROM finance_accounts a
            LEFT JOIN finance_account_settings s ON s.club_id=a.club_id AND s.account_id=a.id
            WHERE a.club_id=? AND a.kind='cash' AND COALESCE(s.active,1)=1 ORDER BY a.name,a.id");
        $q->execute([$actor['club_id']]);
        return $q->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    public function accounts():array
    {
        return $this->accountRows($this->bankActor(),false);
    }

    // Aggregate the club's ledger once even when the optimizer would scan
    // all its postings for each account in a correlated balance subquery.
    private const ACCOUNT_BALANCE='a.opening_cents+COALESCE(t.posted,0) AS balance_cents';
    private const ACCOUNT_POSTINGS='FROM finance_accounts a LEFT JOIN (
        SELECT /*+ JOIN_INDEX(ft PRIMARY) */ club_id,account_id,SUM(cents) AS posted FROM finance_transactions ft
        WHERE club_id=? GROUP BY club_id,account_id
    ) t ON t.club_id=a.club_id AND t.account_id=a.id';
    private const PAGE_ACCOUNTS="SELECT a.*,".self::ACCOUNT_BALANCE.",COALESCE(s.active,1) AS active,COALESCE(s.tax_account,'') AS tax_account,
        COALESCE(s.version,0) AS version,COALESCE(s.fints_read,1) AS fints_read,COALESCE(s.fints_write,0) AS fints_write
        ".self::ACCOUNT_POSTINGS." LEFT JOIN finance_account_settings s ON s.club_id=a.club_id AND s.account_id=a.id
        WHERE a.club_id=?";

    private ?\WeakMap $pageAccounts=null;

    private ?\WeakMap $pageAccountOptions=null;

    /** Filters need the active account names, never a sum of all postings. */
    public function paymentAccountOptions():array
    {
        return $this->activeAccountOptions($this->actor(),false);
    }

    private function activeAccountOptions(array $actor,bool $snapshot):array
    {
        if(($actor['menu_limits']['finance:bank']??null)==='none')return [];
        $club=$actor['club_id'];
        if($this->db instanceof MySqlDatabaseConnection && ($page=$this->db->pageRead())!==null){
            $this->pageAccountOptions??=new \WeakMap();
            if(isset($this->pageAccountOptions[$page][$club]))return $this->pageAccountOptions[$page][$club];
            if(!isset($this->pageAccounts[$page][$club])){
                try{
                    $q=$this->db->prepare('SELECT a.id,a.name,a.kind FROM finance_accounts a
                        LEFT JOIN finance_account_settings s ON s.club_id=a.club_id AND s.account_id=a.id
                        WHERE a.club_id=? AND COALESCE(s.active,1)<>0 ORDER BY a.name');
                    $q->execute([$club]);
                    $rows=$q->fetchAll();
                    $this->pageAccountOptions[$page]=[$club=>$rows];
                    return $rows;
                }catch(\PDOException $failure){
                    if(!in_array((int)($failure->errorInfo[1]??0),[1054,1146],true))throw $failure;
                }
            }
        }
        // Keep the existing locking and upgrade fallback outside a verified page.
        $rows=[];
        foreach($this->accountRows($actor,$snapshot) as $a){
            if($a['active'])$rows[]=['id'=>$a['id'],'name'=>$a['name'],'kind'=>$a['kind']];
        }
        return $rows;
    }

    /** Fetch settings once per club. Read-only previews use the transaction snapshot. */
    private function accountRows(array $actor,bool $snapshot,bool $sharedSettings=false):array
    {
        if(($actor['menu_limits']['finance:bank']??null)==='none')return [];
        $club=$actor['club_id'];
        if($this->db instanceof MySqlDatabaseConnection && ($page=$this->db->pageRead())!==null){
            // The account selector and the review share one read-only snapshot.
            // Every caller still resolves the actor and checks its own permission.
            $this->pageAccounts??=new \WeakMap();
            if(isset($this->pageAccounts[$page][$club]))return $this->pageAccounts[$page][$club];
            try{
                $q=$this->db->prepare(self::PAGE_ACCOUNTS." ORDER BY a.name");
                $q->execute([$club,$club]);
                $rows=$q->fetchAll();
                foreach($rows as &$row)$row['balance_cents']=(int)$row['balance_cents'];
                unset($row);
                $this->pageAccounts[$page]=[$club=>$rows];
                return $rows;
            }catch(\PDOException $failure){
                // Optional account columns may not exist during a package upgrade.
                if(!in_array((int)($failure->errorInfo[1]??0),[1054,1146],true))throw $failure;
            }
        }
        $q=$this->db->prepare("SELECT a.*,".self::ACCOUNT_BALANCE." ".self::ACCOUNT_POSTINGS." WHERE a.club_id=? ORDER BY name");
        $q->execute([$club,$club]);$rows=$q->fetchAll();
        if(!$rows)return [];
        $settings=[];$defaults=['active'=>1,'tax_account'=>'','version'=>0,'fints_read'=>1,'fints_write'=>0];
        if($this->hasTable('finance_account_settings')){
            $columns=Database::columns($this->db,'finance_account_settings');
            $fields=implode(',',array_intersect(array_keys($defaults),$columns));
            $lock=!$snapshot&&$this->db->inTransaction()?($sharedSettings?' FOR SHARE':' FOR UPDATE'):'';
            $ids=array_column($rows,'id');sort($ids,SORT_STRING);
            foreach(array_chunk($ids,200) as $chunk){
                $marks=implode(',',array_fill(0,count($chunk),'?'));
                $q=$this->db->prepare("SELECT account_id,$fields FROM finance_account_settings WHERE club_id=? AND account_id IN ($marks) ORDER BY account_id".$lock);
                $q->execute([$club,...$chunk]);
                foreach($q as $row){
                    $id=$row['account_id'];unset($row['account_id']);
                    $settings[$id]=$row;
                }
            }
        }
        foreach($rows as &$row){
            $row['balance_cents']=(int)$row['balance_cents'];
            $row=array_replace($row,$defaults,$settings[$row['id']]??[]);
        }
        unset($row);
        return $rows;
    }
    /** Preserve field order for the JSON stored with an invoice approval. */
    private function entryFields():string
    {
        return 'e.*,'.self::pastSettledSql().' past_settled,r.reversed_on,r.reason,'.$this->allocatedSql().' AS allocated_cents';
    }
    /** One original per authenticated read-only page. Other services on the
     * same connection still check their actor and their own operation. */
    private static ?\WeakMap $pageOriginals=null;

    public function incomingPreview(string $id):?array
    {
        return $this->receiptPreview($id,false);
    }

    /** Display only. Never satisfies currentEntry(). An expense must be
     * checked by originalEntry() before even preparing the payment form. */
    public function receiptPreview(string $id,bool $includeExpenses):?array
    {
        if(!Permissions::verifiedPage($this->db,$this->actorId))return null;
        $row=$this->pageOriginal($id);
        $first=$row===null;
        if($first){
            try{$row=$this->readEntry($id,true);}catch(DomainException){return null;}
            $empty=[];
            foreach(['allocations','revisions','supplier','event','items','inventory','approval'] as $panel){
                $field='_has_'.$panel;
                if($row[$field]!==null)$empty[$panel]=!$row[$field];
                unset($row[$field]);
            }
        }
        if($row['id']!==$id)return null;
        if(!in_array($row['kind'],['income','donation','contribution'],true)
            && !($includeExpenses && $row['kind']==='expense'))return null;
        if($first)$this->rememberOriginal($row,false,$empty);
        return $row;
    }

    private function rememberOriginal(array $row,bool $locked,array $empty=[]):void
    {
        self::$pageOriginals??=new \WeakMap();
        $page=$this->db->pageRead();
        $previous=self::$pageOriginals[$page][$this->actorId]??null;
        if($locked && ($previous['row']??null)===$row)$empty=$previous['empty'];
        self::$pageOriginals[$page]=[$this->actorId=>compact('row','locked','empty')];
    }

    /** Only for ordinary reads on this exact page. Locked reads must always query the ledger. */
    public function emptyReceiptPanel(string $id,string $panel):bool
    {
        return $this->pageOriginal($id)!==null && (self::$pageOriginals[$this->db->pageRead()][$this->actorId]['empty'][$panel]??false);
    }

    public function originalEntry(string $id):array
    {
        $row=$this->currentEntry($id);
        if(!Permissions::verifiedPage($this->db,$this->actorId))return $row;
        // A concurrent change between the first consistent read and the
        // locking read must not mix two versions in one approval form.
        if($row['id']!==$id || $row!==$this->entry($id)){
            throw new DomainException('Beleg wurde zwischenzeitlich geändert. Bitte erneut öffnen.',409);
        }
        $this->rememberOriginal($row,true);
        return $row;
    }

    private function pageOriginal(string $id,bool $requireLock=false):?array
    {
        if(self::$pageOriginals===null || !$this->db instanceof MySqlDatabaseConnection || !($page=$this->db->pageRead()))return null;
        $saved=self::$pageOriginals[$page][$this->actorId]??null;
        if(!$saved || ($requireLock && !$saved['locked']))return null;
        $row=$saved['row'];
        if(!$row || $row['id']!==$id || $row['club_id']!==$this->actor()['club_id'])return null;
        return $row;
    }

    /** Ordinary, repeatable reads of one receipt. Retain just the most
     * recent result of each panel, never a cursor, file body or lock decision. */
    private function receiptRows(string $panel,string $id,callable $read):array
    {
        if(self::$pageOriginals===null || !Permissions::verifiedPage($this->db,$this->actorId))return $read();
        $page=$this->db->pageRead();
        $original=self::$pageOriginals[$page][$this->actorId]['row']??null;
        if(!$original || $original['club_id']!==$this->actor()['club_id'])return $read();
        $last=self::$pageOriginals[$page][$this->actorId]['panels'][$panel]??null;
        if($last && $last[0]===$id)return $last[1];
        $rows=$read();
        if(count($rows)<=100)self::$pageOriginals[$page][$this->actorId]['panels'][$panel]=[$id,$rows];
        return $rows;
    }

    public function entry(string $id):array
    {
        return $this->pageOriginal($id)??$this->readEntry($id,false);
    }

    private function readEntry(string $id,bool $display):array
    {
        $a=$this->actor();
        // Include released and reversed allocations. They still carry history even when net paid is zero.
        $extra=$display?",
            EXISTS(SELECT 1 FROM finance_allocations l WHERE l.club_id=e.club_id AND l.entry_id=e.id) AS _has_allocations,
            EXISTS(SELECT 1 FROM accounting_revisions h WHERE h.club_id=e.club_id AND h.object_type='entry' AND h.object_id=e.id) AS _has_revisions,
            IF(e.kind='expense',EXISTS(SELECT 1 FROM finance_supplier_contacts s WHERE s.club_id=e.club_id AND s.entry_id=e.id),NULL) AS _has_supplier,
            IF(e.kind='expense',EXISTS(SELECT 1 FROM finance_event_assignments v WHERE v.club_id=e.club_id AND v.entry_id=e.id),NULL) AS _has_event,
            IF(e.kind='expense',EXISTS(SELECT 1 FROM invoice_position_items i WHERE i.club_id=e.club_id AND i.entry_id=e.id),NULL) AS _has_items,
            IF(e.kind='expense',EXISTS(SELECT 1 FROM inventory_items t WHERE t.club_id=e.club_id AND t.source_entry=e.id AND t.deleted_at IS NULL),NULL) AS _has_inventory,
            IF(e.kind='expense',EXISTS(SELECT 1 FROM invoice_approvals p WHERE p.club_id=e.club_id AND p.entry_id=e.id),NULL) AS _has_approval":'';
        $q=$this->db->prepare('SELECT '.$this->entryFields().$extra.' FROM finance_entries e
            LEFT JOIN finance_reversals r ON r.club_id=e.club_id AND r.entry_id=e.id WHERE e.club_id=? AND e.id=?');
        $q->execute([$a['club_id'],$id]);
        $row=$q->fetch();
        if(!$row)throw new DomainException('Beleg nicht verfügbar.');
        return $this->paymentState($row);
    }
    /** Current source for a financial decision, including a caller with an older read view. */
    public function currentEntry(string $id):array
    {
        return $this->pageOriginal($id,true)??$this->currentEntries([$id])[0];
    }

    /** Keep the physical row locks of currentEntry, including on an older snapshot.
     * Only entries with original funding need the full individual proof. */
    public function currentEntries(array $ids):array
    {
        if(!$ids)return [];
        if(count($ids)>500)throw new DomainException('Höchstens 500 Belege gleichzeitig prüfen.',422);
        $own=!$this->db->inTransaction();
        try{
            if($own)$this->db->exec('START TRANSACTION');
            $club=$this->actor()['club_id'];
            if(!$own && count($ids)===1 && is_string($ids[0]??null)){
                return [$this->lockedSingleEntry($club,$ids[0])];
            }
            $marks=implode(',',array_fill(0,count($ids),'?'));
            $args=[$club,...$ids];
            $q=$this->db->prepare('SELECT e.*,'.self::pastSettledSql(true).' past_settled,r.reversed_on,r.reason
                FROM finance_entries e LEFT JOIN finance_reversals r ON r.club_id=e.club_id AND r.entry_id=e.id
                WHERE e.club_id=? AND e.id IN ('.$marks.') ORDER BY e.id FOR SHARE NOWAIT');
            $q->execute($args);
            $entries=array_column($q->fetchAll(),null,'id');
            if(count($entries)!==count($ids))throw new DomainException('Beleg nicht verfügbar.');
            $paid=[];
            $q=$this->db->prepare('SELECT l.entry_id,l.id,l.cents,l.voided_at,returned.id AS return_id
                FROM finance_allocations l FORCE INDEX (allocations_entry) LEFT JOIN finance_transactions returned
                    ON returned.club_id=l.club_id AND returned.reversal_of=l.transaction_id
                WHERE l.club_id=? AND l.entry_id IN ('.$marks.') ORDER BY l.entry_id,l.id,returned.id FOR SHARE NOWAIT');
            $q->execute($args);
            foreach($q as $allocation){
                if($allocation['voided_at']!==null||$allocation['return_id']!==null)continue;
                $id=$allocation['entry_id'];
                $paid[$id]=($paid[$id]??0)+(int)$allocation['cents'];
            }
            $basis=PaymentFundingLedger::currentBasisEntries($this->db,$club,$ids);
            $result=[];
            foreach($ids as $key){
                $row=$entries[$key]??throw new DomainException('Beleg nicht verfügbar.');
                $row['allocated_cents']=isset($basis[$key])
                    ?PaymentFundingLedger::entry($this->db,$club,$row['id'],(int)$row['amount_cents'],true)['paid_cents']
                    :($paid[$key]??0);
                $result[]=$this->paymentState($row);
            }
            if($own)$this->db->commit();
            return $result;
        }catch(\Throwable$failure){if($own&&$this->db->inTransaction())$this->db->rollBack();if($failure instanceof \PDOException&&in_array((int)($failure->errorInfo[1]??0),[1205,3572],true))throw new DomainException('Beleg oder Zahlung wird gerade bearbeitet. Bitte erneut prüfen.',503,$failure);throw $failure;}
    }

    /** Lock the actual rows in each query block, including released allocations.
     * A club-wide primary key scan would also lock unrelated receipts. */
    private function lockedSingleEntry(string $club,string $id):array
    {
        $funded=PaymentFunding::available($this->db)?'(SELECT COUNT(*) FROM finance_allocation_funding b FORCE INDEX (funding_entry)
            WHERE b.club_id=e.club_id AND b.entry_id=e.id FOR SHARE NOWAIT)':'0';
        $row=PreparedQueries::read($this->db,'SELECT e.*,'.self::pastSettledSql(true).' past_settled,r.reversed_on,r.reason,
            (SELECT COALESCE(SUM(CASE WHEN l.voided_at IS NULL AND returned.id IS NULL THEN l.cents ELSE 0 END),0)
                FROM finance_allocations l FORCE INDEX (allocations_entry)
                LEFT JOIN finance_transactions returned ON returned.club_id=l.club_id AND returned.reversal_of=l.transaction_id
                WHERE l.club_id=e.club_id AND l.entry_id=e.id FOR SHARE NOWAIT) AS allocated_cents,
            '.$funded.' AS _funded FROM finance_entries e
            LEFT JOIN finance_reversals r ON r.club_id=e.club_id AND r.entry_id=e.id
            WHERE e.club_id=? AND e.id=? FOR SHARE NOWAIT',[$club,$id],PDO::FETCH_DEFAULT);
        if(!$row || $row['id']!==$id)throw new DomainException('Beleg nicht verfügbar.');
        if($row['_funded'])$row['allocated_cents']=PaymentFundingLedger::entry($this->db,$club,$id,(int)$row['amount_cents'],true)['paid_cents'];
        unset($row['_funded']);
        return $this->paymentState($row);
    }

    /** The first two values always describe the full filter. For partial totals
     * without an account also expose the open scope before the net-paid test. */
    private function entryWhere(array $filter,bool $catalogue=false):array
    {
        foreach(['direction','kind','status','from','to','account','q']as$key)if(isset($filter[$key])&&!is_string($filter[$key]))throw new DomainException('Belegfilter prüfen.');
        $a=$this->actor();$where=['e.club_id=?'];$params=[$a['club_id']];$partial=null;
        if(($filter['direction']??'')!==''){if(!in_array($filter['direction'],['income','expense'],true))throw new DomainException('Ungültige Zahlungsrichtung.');$where[]=$filter['direction']==='income'?"e.kind!='expense'":"e.kind='expense'";}
        if(($filter['kind']??'')!==''){if(!isset(self::KINDS[$filter['kind']]))throw new DomainException('Ungültige Belegart.');$where[]='e.kind=?';$params[]=$filter['kind'];}
        $status=$filter['status']??'';
        if($status!==''){
            if(!in_array($status,['open','partial','paid','cancelled','reversed','archive'],true))throw new DomainException('Ungültiger Belegstatus.');
            if($status==='partial'){
                $where[]="e.status='open'";
                if($catalogue&&($filter['account']??'')==='')$partial=$this->allocatedSql();
                else $where[]=$this->allocatedSql().'>0';
            }
            elseif($status==='reversed')$where[]='r.entry_id IS NOT NULL';
            elseif($status==='archive')$where[]="(e.status='cancelled' OR r.entry_id IS NOT NULL)";
            elseif($status==='paid')$where[]="(e.status='paid' OR ".self::pastSettledSql().") AND r.entry_id IS NULL";
            else{$where[]='e.status=?';$params[]=$status;if($status==='open')$where[]='NOT '.self::pastSettledSql();}
        }else $where[]="e.status!='cancelled' AND r.entry_id IS NULL";
        foreach(['from'=>'>=','to'=>'<='] as $key=>$op){if(($filter[$key]??'')!==''){self::date($filter[$key]);$where[]='e.document_date'.$op.'?';$params[]=$filter[$key];}}
        if(!empty($filter['from'])&&!empty($filter['to'])&&$filter['from']>$filter['to'])throw new DomainException('Von-Datum liegt nach Bis-Datum.');
        if(($filter['account']??'')!==''){
            $this->account($filter['account']);
            // Deduplicate matching receipt IDs before evaluating balances. Otherwise
            // MySQL can repeat the entire payment sum for every instalment.
            // Keep date ranges free to start with the selective entry date index.
            $hint=$catalogue&&$status==='partial'&&($filter['from']??'')===''&&($filter['to']??'')===''
                ?'/*+ SEMIJOIN(MATERIALIZATION) */ ':'';
            $where[]="EXISTS(SELECT {$hint}1 FROM finance_allocations l JOIN finance_transactions t ON t.club_id=l.club_id AND t.id=l.transaction_id WHERE l.club_id=e.club_id AND l.entry_id=e.id AND l.voided_at IS NULL AND t.account_id=?)";
            $params[]=$filter['account'];
        }
        if(($filter['q']??'')!==''){$term=self::field($filter,'q',150);$where[]='(instr(lower(e.description),lower(?))>0 OR instr(lower(e.counterparty),lower(?))>0 OR instr(lower(COALESCE(e.notes,\'\')),lower(?))>0 OR instr(lower(COALESCE(e.display_number,\'\')),lower(?))>0)';array_push($params,$term,$term,$term,$term);}
        $condition=implode(' AND ',$where);
        if($partial===null)return [$condition,$params,null];
        return [$condition.' AND '.$partial.'>0',$params,[$condition,$partial]];
    }
    private static function entryAccountName():string
    {
        return "(SELECT /*+ JOIN_INDEX(l allocations_entry) */ GROUP_CONCAT(DISTINCT a.name) FROM finance_allocations l
             JOIN finance_transactions t ON t.club_id=l.club_id AND t.id=l.transaction_id
             JOIN finance_accounts a ON a.club_id=t.club_id AND a.id=t.account_id
             WHERE l.club_id=e.club_id AND l.entry_id=e.id AND l.voided_at IS NULL) AS account_name";
    }
    private function entrySelect(?string $allocated=null,string $pageJoin='',string $pageColumns='',bool $csv=false):string
    {
        $settled=self::pastSettledSql();
        $allocated??=$this->allocatedSql();
        // The unbuffered CSV needs only entryCsv and paymentState inputs.
        // Private notes remain searchable in SQL without transferring their contents.
        $columns=$csv
            ? 'e.number,e.display_number,e.kind,e.description,e.counterparty,e.document_date,e.paid_on,e.amount_cents,e.status'
            : 'e.*';
        return "SELECT $columns,$pageColumns $settled past_settled,$allocated AS allocated_cents,
            ".self::entryAccountName().",
            r.reversed_on,r.reason FROM finance_entries e $pageJoin
            LEFT JOIN finance_reversals r ON r.club_id=e.club_id AND r.entry_id=e.id WHERE ";
    }
    public function entries(array $filter=[]):array
    {
        [$where,$params]=$this->entryWhere($filter);$q=$this->db->prepare($this->entrySelect().$where.' ORDER BY e.document_date DESC,e.number DESC LIMIT 1001');$q->execute($params);$rows=$q->fetchAll();
        if(count($rows)>1000)throw new DomainException('Mehr als 1.000 Belege. Bitte Zeitraum oder Suche eingrenzen.');return array_map($this->paymentState(...),$rows);
    }
    /** An opt-in replay handler replaces creation side effects; existing callers keep their callback contract. */
    public function createEntry(array $data,string $key,?callable $afterCreate=null,?callable $onReplay=null):string
    {
        return $this->transaction(function()use($data,$key,$afterCreate,$onReplay){
            $created=false;$id=$this->createEntryLocked($data,$key,null,$created);
            if(!$created&&$onReplay!==null){$onReplay($id);return$id;}
            if($afterCreate)$afterCreate($id);return$id;
        },plainReceipt:$afterCreate===null&&$onReplay===null);
    }
    /** Read pending private advances for one visible receipt page, without contact details beyond the name. */
    public function receiptAdvances(array $rows):array
    {
        $ids=[];
        foreach($rows as $row){
            if($row['kind']==='expense'&&in_array($row['payment_state'],['open','partial','paid'],true)&&empty($row['past_settled']))$ids[]=$row['id'];
        }
        if(!$ids)return [];
        if(count($ids)>100)throw new DomainException('Belegseite prüfen.');
        $club=$this->actor()['club_id'];
        $q=$this->db->prepare("SELECT r.entry_id,r.state,c.name AS contact_name
            FROM finance_reimbursement_claims r JOIN contacts c ON c.club_id=r.club_id AND c.id=r.contact_id
            WHERE r.club_id=? AND r.state IN ('open','approved') AND r.entry_id IN (".implode(',',array_fill(0,count($ids),'?')).")");
        $q->execute([$club,...$ids]);
        return array_column($q->fetchAll(),null,'entry_id');
    }

    /** Match paymentState and entryTotals without transferring every receipt to PHP.
     * Historical confirmations settle only an otherwise unallocated expense. */
    private function catalogueTotals(string $scope,array $params,string $allocated,?string $clubPaid,bool $checkNames,?array $partial):array
    {
        // Only our own repeatable snapshot can use this proof on the next query.
        // Exclude every possible PHP numeric prefix (including whitespace), NUL
        // padding collisions and names that would truncate the binary sort key.
        $names=$checkNames?", @@character_set_results='utf8mb4' AND @@max_sort_length>=128
            AND MAX(OCTET_LENGTH(e.counterparty)>128 OR ASCII(e.counterparty) IN (9,10,11,12,13,32,43,45,46)
                OR ASCII(e.counterparty) BETWEEN 48 AND 57 OR LOCATE(0x00,CAST(e.counterparty AS BINARY))>0)=0 AS byte_order":'';
        $hint='';
        if($partial!==null&&$partial[1]===$allocated){
            // Materialize only the keys and amounts once in this statement. A
            // positive payment cannot be an unallocated historical confirmation.
            $hint='/*+ NO_MERGE(e) NO_DERIVED_CONDITION_PUSHDOWN(e) */ ';
            $name=$checkNames?',e.counterparty':'';
            $scope="FROM (SELECT e.club_id,e.id,e.kind,e.amount_cents,$allocated AS paid$name
                FROM finance_entries e WHERE $partial[0]) e
                LEFT JOIN finance_reversals r ON r.club_id=e.club_id AND r.entry_id=e.id WHERE e.paid>0";
            $active='r.reversed_on IS NULL';
            $paid="SUM(IF($active,e.paid,0))";
            $historical='0';
        }else{
            $active="e.status<>'cancelled' AND r.reversed_on IS NULL";
            $settled=self::pastSettledSql();
            $paid=$clubPaid??"SUM(IF($active,$allocated,0))";
            $historical="SUM(IF($active AND $settled,IF($allocated=0,e.amount_cents,0),0))";
        }
        $q=$this->db->prepare("SELECT {$hint}COUNT(*) AS matches,
            SUM(IF($active AND e.kind<>'expense',e.amount_cents,0)) AS income,
            SUM(IF($active AND e.kind='expense',e.amount_cents,0)) AS expense,
            $paid AS allocated,
            $historical AS historical$names
            $scope");
        $q->execute($params);
        $row=$q->fetch();
        $income=(int)$row['income'];
        $expense=(int)$row['expense'];
        $allocated=(int)$row['allocated'];
        $remaining=$income+$expense-$allocated-(int)$row['historical'];
        $net=$income-$expense;
        return [(int)$row['matches'],compact('income','expense','allocated','remaining','net'),(bool)($row['byte_order']??false)];
    }

    /** Legacy names use PHP numeric-string comparison for pairs like "02" and "2",
     * and byte comparison otherwise. A MySQL text collation changes that order. */
    private function counterpartyPage(string $scope,array $params,string $order,int $offset,int $size,bool $byteOrder,int $total):array
    {
        if($byteOrder){
            // Rank only the compact keys. A filesort on the joined LONGTEXT
            // rows cannot use the LIMIT priority queue on MySQL 8.4.
            $size=min($size,$total-$offset);
            $tail=$total-$offset-$size;
            $reverse=$tail<$offset;
            if($reverse){$offset=$tail;$order=$order==='asc'?'desc':'asc';}
            $q=$this->db->prepare("SELECT /*+ NO_MERGE(names) */ id FROM (
                SELECT e.id,CAST(e.counterparty AS BINARY(128)) AS name_key,e.number $scope
            ) names ORDER BY name_key $order,number $order LIMIT $size OFFSET $offset");
            $q->execute($params);
            $ids=$q->fetchAll(PDO::FETCH_COLUMN);
            return $reverse?array_reverse($ids):$ids;
        }
        $q=$this->db->prepare("SELECT e.id,e.number,e.counterparty $scope ORDER BY e.document_date DESC,e.number DESC");
        $q->execute($params);
        $keys=$q->fetchAll(PDO::FETCH_NUM);
        $direction=$order==='desc'?-1:1;
        usort($keys,static fn($a,$b)=>(($a[2]<=>$b[2])?:($a[1]<=>$b[1]))*$direction);
        return array_column(array_slice($keys,$offset,$size),0);
    }

    public function entriesPage(array $filter=[],mixed $page=1,mixed $sort='document_date',mixed $order='desc',mixed $size=6):array
    {
        if((!is_int($page)&&!is_string($page))||!preg_match('/^[1-9][0-9]{0,6}$/D',(string)$page)||(int)$page>1000000||!is_string($sort)||!in_array($sort,['number','document_date','counterparty','amount_cents'],true)||!is_string($order)||!in_array($order,['asc','desc'],true)||!is_int($size)||!in_array($size,[6,20,40,100],true))throw new DomainException('Belegseite oder Sortierung prüfen.');
        $owned=!$this->db->inTransaction();
        $snapshot=$owned || ($this->db instanceof MySqlDatabaseConnection && $this->db->pageRead()!==null);
        [$where,$params,$partial]=$this->entryWhere($filter,catalogue:$snapshot);
        if($owned){$this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$this->db->exec('START TRANSACTION');}
        try{
            $scope='FROM finance_entries e LEFT JOIN finance_reversals r ON r.club_id=e.club_id AND r.entry_id=e.id WHERE '.$where;
            // The search term "0" is a real filter. Only the complete active list
            // can use the club-wide payment total.
            if(array_filter($filter,static fn($value)=>$value!=='')){
                $allocated=$this->allocatedSql();
                $clubPaid=null;
                $args=[];
            }else{
                [$allocated,$clubPaid,$args]=PaymentFunding::cataloguePayments($this->db,$params[0]);
            }
            [$total,$totals,$byteOrder]=$this->catalogueTotals($scope,[...$args,...$params],$allocated,$clubPaid,$owned&&$sort==='counterparty',$partial);
            $pages=max(1,(int)ceil($total/$size));
            $page=min((int)$page,$pages);
            $offset=($page-1)*$size;
            $rows=[];
            if($total){
                if($sort==='counterparty'){
                    $ids=$this->counterpartyPage($scope,$params,$order,$offset,$size,$byteOrder,$total);
                    $marks=implode(',',array_fill(0,count($ids),'?'));
                    $q=$this->db->prepare($this->entrySelect($allocated).$where." AND e.id IN ($marks)");
                    $q->execute([...$params,...$ids]);
                    $byId=[];
                    foreach($q as $r)$byId[$r['id']]=$this->paymentState($r);
                    foreach($ids as $id)$rows[]=$byId[$id];
                }else{
                    // Sort keys and direction were checked against fixed lists above.
                    $sortSql=$sort==='number'?"e.number $order":"e.$sort $order,e.number $order";
                    // Limit the identifiers first. Otherwise MySQL may evaluate the paid
                    // amount and account names for every row before applying the sort.
                    // A few old open receipts can be behind years of paid rows.
                    // With fewer hits than LIMIT the ordered scan cannot stop early.
                    // The count is a plan hint only. Keep the full filter, order and limit.
                    $hint=$snapshot&&($filter['status']??'')==='open'&&$total<$size&&$sort==='document_date'
                        ?'/*+ NO_ORDER_INDEX(e) */ ':'';
                    $join="JOIN (SELECT {$hint}e.club_id,e.id $scope ORDER BY $sortSql LIMIT $size OFFSET $offset) page
                        ON page.club_id=e.club_id AND page.id=e.id";
                    $q=$this->db->prepare($this->entrySelect($allocated,$join)."e.club_id=? ORDER BY $sortSql");
                    $q->execute([...$params,$params[0]]);
                    foreach($q as $r)$rows[]=$this->paymentState($r);
                }
            }
            if($owned)$this->db->commit();if($this->actor()['club_id']!==$params[0])throw new DomainException('Vereinszugang geändert.');return compact('rows','total','totals','page','pages','sort','order','size');
        }catch(\Throwable$e){if($owned&&$this->db->inTransaction())$this->db->rollBack();throw$e;}
    }
    /** Explicitly reviewed additional assignments only. The whole batch commits together. */
    public function createCatalogCharges(array $items,string $day,string $due,string $mode,?string $priceDay,string $key):array
    {
        $this->actor(true);
        return Infrastructure\Database\Transactions::run($this->db,function()use($items,$day,$due,$mode,$priceDay,$key){
            $billing=new CatalogBilling($this->db,$this->actorId);$a=$billing->actor(true);
            $items=CatalogBilling::items($items,true);self::date($day);self::date($due);
            if($day>$this->businessDay()||$due<$day||!in_array($mode,['full','days'],true)||!preg_match('/\A[a-f0-9]{32}\z/D',$key))throw new DomainException('Abrechnungsdatum, Zahlungsziel oder Vorgangskennung prüfen.');
            if($priceDay!==null)self::date($priceDay);
            // Serialize batches for this club, including different assignments and invoice numbers.
            $q=$this->db->prepare('SELECT id FROM clubs WHERE id=? FOR UPDATE');$q->execute([$a['club_id']]);
            $hash=hash('sha256',json_encode([$items,$day,$due,$mode,$priceDay],JSON_THROW_ON_ERROR));
            $q=$this->db->prepare('SELECT entry_id,batch_hash FROM native_catalog_charges WHERE club_id=? AND batch_key=? ORDER BY ordinal FOR UPDATE');$q->execute([$a['club_id'],$key]);$old=$q->fetchAll(PDO::FETCH_ASSOC);
            if($old){if(count($old)!==count($items)||array_filter($old,fn($row)=>!hash_equals($row['batch_hash'],$hash)))throw new DomainException('Vorgangskennung gehört zu einer anderen Abrechnung. Neue Prüfung öffnen.');return array_column($old,'entry_id');}
            $quotes=$billing->review(array_column($items,'assignment_id'),$day,$mode,$priceDay,true);
            foreach($quotes as$i=>$quote){
                if(!hash_equals($quote['fingerprint'],$items[$i]['fingerprint']))throw new DomainException('Preisgrundlage inzwischen geändert. Abrechnung erneut prüfen.');
                if($quote['charge'])throw new DomainException('Dieser Tarifzeitraum ist bereits abgerechnet. Vorhandenen Beleg öffnen.');
            }
            return $this->storeCatalogCharges($a,$quotes,$day,$due,$key,$hash);
        });
    }

    private function lockScheduledClub(string $club):void
    {
        $row=PreparedQueries::read($this->db,'SELECT id FROM clubs WHERE id=? FOR UPDATE',[$club],PDO::FETCH_NUM);
        if(empty($row[0]))throw new DomainException('Eigenen Verein auswählen.');
    }

    /** Classify only failures from the work itself, after the outer transaction ended. */
    private function attemptScheduledPeriod(string $club,callable $work,bool $allowReview=false):string
    {
        $workFailure=null;
        $victim=false;
        try{
            return Infrastructure\Database\Transactions::run($this->db,function()use($club,$work,&$workFailure,&$victim):string{
                try{
                    // Serialize the shared receipt counter. NOWAIT here would skip unrelated plans
                    // just because another worker is finishing a different period in the same club.
                    $this->lockScheduledClub($club);
                    return Database::withTableCache($this->db,function()use($club,$work):string{
                        // Resolve schema availability once per attempt. The personal price
                        // table remains optional and each service checks its own requirements.
                        Database::tableCount($this->db,['native_catalog_charges','native_catalog_automation','native_assignment_prices']);
                        return Permissions::withActorStatement($this->db,function()use($club,$work):string{
                            $actor=(new CatalogBillingAutomation($this->db,$this->actorId))->actor();
                            if($actor['club_id']!==$club)throw new DomainException('Vereinszuordnung inzwischen geändert.');
                            return $work($actor);
                        });
                    });
                }catch(DomainException|\PDOException $failure){
                    $workFailure=$failure;
                    // Require a direct InnoDB victim error inside the owned transaction.
                    // PDO still reports it active until Transactions::run rolls it back.
                    $victim=$failure instanceof \PDOException && ($failure->errorInfo[0]??null)==='40001'
                        && (int)($failure->errorInfo[1]??0)===1213 && $this->db->inTransaction();
                    throw $failure;
                }
            });
        }catch(DomainException|\PDOException $failure){
            // Never interpret BEGIN, COMMIT or rollback failures as a safe retry or a review.
            if($failure!==$workFailure||$this->db->inTransaction())throw $failure;
            if($victim&&$allowReview)return 'deadlock';
            // AssignmentPrices and CatalogBilling wrap NOWAIT/timeout errors for the UI.
            for($cause=$failure;$cause!==null;$cause=$cause->getPrevious()){
                if($cause instanceof \PDOException){
                    if(in_array((int)($cause->errorInfo[1]??0),[1205,1213,3572],true))return 'skipped';
                    throw $failure;
                }
            }
            if(!$allowReview)throw $failure;
            return 'review';
        }
    }

    /** One independently committed attempt per due plan. */
    public function runScheduledPeriods(?string $today=null,int $limit=20):array
    {
        [$club,$candidates]=(new CatalogBillingAutomation($this->db,$this->actorId))->duePeriods($today,$limit);
        return Permissions::withWorkerActorStatement($this->db,fn()=>
            PreparedQueries::withBatchReads($this->db,fn()=>$this->billCandidates($club,$candidates)));
    }

    private function billCandidates(string $club,array $candidates):array
    {
        $out=['billed'=>0,'existing'=>0,'paused'=>0,'skipped'=>0];
        foreach($candidates as$candidate){
            $bill=function(array $a)use($candidate):string{
                return $this->billAuthorizedPeriod(
                    $a,$candidate['assignment_id'],(int)$candidate['version'],$candidate['next_on'],scheduled:true
                );
            };
            // First receipts in distinct clubs can share an empty index gap.
            // Retry the whole period once, reacquiring all locks and permissions.
            $status=$this->attemptScheduledPeriod($club,$bill,allowReview:true);
            if($status==='deadlock'){
                // Hold no transaction during backoff. The winner may still need
                // a gap in a later index, including the charge or run journal.
                usleep(random_int(50_000,75_000));
                $status=$this->attemptScheduledPeriod($club,$bill,allowReview:true);
                if($status==='deadlock')$status='skipped';
            }
            if($status==='review'){
                $status=$this->attemptScheduledPeriod($club,function(array $a)use($candidate):string{
                    $q=$this->db->prepare("UPDATE native_catalog_automation SET status='paused',reason='review',version=version+1,changed_at=UTC_TIMESTAMP(6) WHERE club_id=? AND assignment_id=? AND version=? AND next_on=? AND status='active'");
                    $q->execute([$a['club_id'],$candidate['assignment_id'],$candidate['version'],$candidate['next_on']]);
                    return $q->rowCount()?'paused':'skipped';
                });
            }
            ++$out[$status];
        }
        return$out;
    }

    /** Only the locked, current plan authorizes this path. Never accept caller-supplied prices. */
    public function billScheduledPeriod(string $club,string $assignment,int $version,string $day):string
    {
        return Infrastructure\Database\Transactions::run($this->db,
            fn()=>$this->billScheduledPeriodLocked($club,$assignment,$version,$day));
    }

    private function billScheduledPeriodLocked(string $club,string $assignment,int $version,string $day):string
    {
        self::date($day);
        if($day>CatalogBillingAutomation::today()||$day>$this->businessDay())throw new DomainException('Abrechnungsdatum prüfen.');
        $billing=new CatalogBilling($this->db,$this->actorId);
        $a=$billing->actor(true);
        if($a['club_id']!==$club)throw new DomainException('Vereinszuordnung inzwischen geändert.');
        $this->lockScheduledClub($club);
        return $this->billAuthorizedPeriod($a,$assignment,$version,$day);
    }

    private ?array $scheduledReviewer=null;

    /** Only the private instance passed down one locked worker quote can answer. */
    public function scheduledReviewer(PDO $db,string $actorId):array
    {
        if($this->scheduledReviewer===null||$this->db!==$db||$actorId!==$this->actorId||!$db->inTransaction()){
            throw new \LogicException('No active scheduled tariff review');
        }
        return $this->scheduledReviewer;
    }

    /** Private to the transaction owning the club lock and the freshly checked actor. */
    private function billAuthorizedPeriod(array $a,string $assignment,int $version,string $day,bool $scheduled=false):string
    {
        self::date($day);
        if($day>CatalogBillingAutomation::today()||$day>$this->businessDay())throw new DomainException('Abrechnungsdatum prüfen.');
        $club=$a['club_id'];
        $plan=PreparedQueries::read($this->db,'SELECT status,version,next_on,approved_by,source_hash,mode,due_days,interval_months,schedule_day
            FROM native_catalog_automation WHERE club_id=? AND assignment_id=? FOR UPDATE NOWAIT',[$club,$assignment],PDO::FETCH_ASSOC);
        if(!$plan||$plan['status']!=='active'||$plan['next_on']!==$day||(int)$plan['version']!==$version)return 'skipped';
        if(!in_array($plan['mode'],['full','days'],true)||(int)$plan['due_days']<0||(int)$plan['due_days']>90)
            throw new DomainException('Tarif und Zahlungsfrist prüfen.');
        $author=$plan['approved_by']===$a['id']?$a:Permissions::actor($this->db,$plan['approved_by']);
        if($author['club_id']!==$club||$author['finance_access']!=='write'||$author['members_access']==='none')
            throw new DomainException('Freigabeberechtigung geändert.');
        // Only runScheduledPeriods has already checked this worker under the club
        // lock. Keep the final price and posting checks fresh, including for
        // newly added role/binding rows under READ COMMITTED.
        $scope=null;
        $next=null;
        $scheduleError=null;
        if($scheduled){
            $scope=new self($this->db,$this->actorId);
            $scope->scheduledReviewer=$a;
            // An invalid interval still checks for a busy charge before pausing.
            // It must not acquire a journal lock ahead of validation.
            try{$next=CatalogBillingAutomation::nextDate($day,(int)$plan['interval_months'],(int)$plan['schedule_day']);}
            catch(DomainException $error){$scheduleError=$error;}
        }
        try{
            $quote=(new CatalogBilling($this->db,$this->actorId,$scope,$next!==null?$plan['source_hash']:null))->review([$assignment],$day,$plan['mode'],null,true)[0];
        }finally{
            if($scope!==null)$scope->scheduledReviewer=null;
        }
        if(!hash_equals($plan['source_hash'],$quote['source_fingerprint']))throw new DomainException('Preisgrundlage geändert.');
        if($scheduleError!==null)throw $scheduleError;
        if($scheduled&&array_key_exists('run_id',$quote['charge']??[])){
            $run=$quote['charge']['run_id'];
        }else{
            $next=CatalogBillingAutomation::nextDate($day,(int)$plan['interval_months'],(int)$plan['schedule_day']);
            $q=$this->db->prepare('SELECT id FROM native_catalog_automation_runs WHERE club_id=? AND assignment_id=? AND scheduled_on=? FOR SHARE NOWAIT');
            $q->execute([$club,$assignment,$day]);
            $run=$q->fetchColumn();
        }
        $status='existing';
        if(!$run){
            $key=bin2hex(random_bytes(16));
            $entry=$quote['charge']['entry_id']??null;
            if($entry===null){
                $due=(new \DateTimeImmutable($day,new \DateTimeZone('Europe/Berlin')))->modify('+'.$plan['due_days'].' days')->format('Y-m-d');
                self::date($due);
                if($due<$day)throw new DomainException('Zahlungsziel prüfen.');
                $items=[['assignment_id'=>$assignment,'fingerprint'=>$quote['fingerprint']]];
                $hash=hash('sha256',json_encode([$items,$day,$due,$plan['mode'],null],JSON_THROW_ON_ERROR));
                $entry=$this->storeCatalogCharges($a,[$quote],$day,$due,$key,$hash)[0];
                $status='billed';
            }
            unset($quote['charge']);
            $q=$this->db->prepare('INSERT INTO native_catalog_automation_runs VALUES(?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6))');
            $q->execute([$club,$key,$assignment,$day,$version,$status,$entry,json_encode($quote,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$a['id']]);
        }
        $this->db->prepare('UPDATE native_catalog_automation SET next_on=?,changed_at=UTC_TIMESTAMP(6) WHERE club_id=? AND assignment_id=?')
            ->execute([$next,$club,$assignment]);
        return $status;
    }

    /** Both manual and scheduled charges use the quote obtained under the same source locks. */
    private function storeCatalogCharges(array $a,array $quotes,string $day,string $due,string $key,string $hash):array
    {
        $ids=[];
        foreach($quotes as$i=>$quote){
            unset($quote['charge']);$chargeId=bin2hex(random_bytes(16));$data=$quote['data'];$description=$quote['name'].' · '.$quote['period_start'].' – '.$quote['period_end'];
            $amount=self::decimal($quote['amount_cents']);$kind=$quote['kind']==='service'?'income':$quote['kind'];
            $position=['description'=>$description,'amount'=>$amount,'tax_rate'=>$data['tax_rate'],'sphere'=>$data['sphere'],'account'=>$data['tax_account']];
            $entry=$this->createEntryLocked(['kind'=>$kind,'description'=>$description,'counterparty'=>$quote['contact_name'],'category'=>$kind==='contribution'?'membership':($kind==='donation'?'donations':'general'),'document_date'=>$day,'due_date'=>$due,'positions'=>[$position],'notes'=>json_encode(['catalog_assignment'=>$quote['assignment_id'],'catalog_period'=>[$quote['period_start'],$quote['period_end']],'catalog_fingerprint'=>$quote['fingerprint']],JSON_THROW_ON_ERROR)],$chargeId,freshCharge:true);
            $this->db->prepare('INSERT INTO native_catalog_charges VALUES(?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())')->execute([$a['club_id'],$chargeId,$quote['assignment_id'],$quote['period_start'],$quote['period_end'],$entry,$key,$hash,$i+1,json_encode($quote,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$a['id']]);$ids[]=$entry;
            $this->audit($a,'finance.catalog.charged',$entry,1);
        }
        return $ids;
    }
    private function createEntryLocked(array $data,string $key,?array $admissionActor=null,?bool &$wasCreated=null,bool $freshCharge=false,bool $annualKeyChecked=false):string
    {
            $wasCreated=false;
            $a=$admissionActor??$this->actor(true);if(!preg_match('/^[a-f0-9]{32}$/D',$key))throw new DomainException('Formular neu öffnen.');
            // Annual dues already checked this exact key with FOR SHARE NOWAIT.
            // Keep the early lookup for other callers and the locked winner check
            // in reserveEntry for every new entry, including fresh tariff charges.
            if(!$freshCharge&&!$annualKeyChecked){
                $q=$this->db->prepare('SELECT id FROM finance_entries WHERE club_id=? AND request_key=?');
                $q->execute([$a['club_id'],$key]);
                if($id=$q->fetchColumn())return $id;
            }
            $kind=self::field($data,'kind',20,true);$description=self::field($data,'description',300,true);$counterparty=self::field($data,'counterparty',200);
            $category=self::field($data,'category',30,true);$notes=self::field($data,'notes',10000);
            if(!isset(self::KINDS[$kind])||!isset(self::CATEGORIES[$category]))throw new DomainException('Belegart und Kategorie prüfen.');
            $date=self::field($data,'document_date',10,true);$due=self::field($data,'due_date',10,true);self::date($date);self::date($due);
            if($due<$date)throw new DomainException('Fälligkeit liegt vor dem Belegdatum.');
            $positions=$admissionActor!==null
                ? [['ordinal'=>1,'description'=>$description,'gross_cents'=>self::cents(self::field($data,'amount',30,true)),'tax_rate'=>0,'tax_cents'=>0,'sphere'=>'','account_code'=>'','account_name'=>'','account_category'=>'','catalog_year'=>null,'booking_key'=>'','booking_key_snapshot'=>'']]
                : $this->normalizePositions($data['positions']??[['description'=>$description,'amount'=>self::field($data,'amount',30,true),'tax_rate'=>'0']],$kind,$date,[],$data['tax_rounding']??null,lockedClub:$a['club_id']);
            $amount=(int)array_sum(array_column($positions,'gross_cents'));
            [$number,$existing]=Numbering::reserveEntry($this->db,$a['club_id'],$key);
            if($existing!==null){
                // A collision under the counter lock is never a replay of this fresh charge.
                if($freshCharge)throw new \RuntimeException('Interne Belegkennung bereits vergeben.');
                return $existing;
            }
            $id=bin2hex(random_bytes(16));
            $display=Numbering::allocate($this->db,$a['club_id'],$kind==='expense'?'expense':'invoice',$date,$id,$number);
            $this->db->prepare("INSERT INTO finance_entries (id,club_id,number,kind,description,counterparty,amount_cents,document_date,due_date,status,category,notes,request_key,display_number) VALUES (?,?,?,?,?,?,?,?,?,'open',?,?,?,?)")
                ->execute([$id,$a['club_id'],$number,$kind,$description,$counterparty,$amount,$date,$due,$category,$notes,$key,$display]);
            $this->insertPositions($a,'entry',$id,$positions,true);
            DocumentCatalog::registerCreatedEntry($this->db,$a['club_id'],$id,$kind,$description,$date,$number,$display);
            $this->appendAuditEvent($a,'finance.entry.created',$id,1);
            $wasCreated=true;return $id;
    }
    public function createAnnualContribution(string $contactId,int $year,string $expectedFamily,?string $invoiceDate=null,?ContributionRunRequests $approval=null):string
    {
        return $this->annualContribution($contactId,$year,$expectedFamily,$invoiceDate,false,$approval);
    }

    private function annualContribution(string $contactId,int $year,string $expectedFamily,?string $invoiceDate,bool $matching,?ContributionRunRequests $approval=null):string
    {
        return Infrastructure\Database\Transactions::run($this->db,function()use($contactId,$year,$expectedFamily,$invoiceDate,$matching,$approval){
            $a=$this->actor(true);if($year<2020||$year>(int)substr($this->businessDay(),0,4)+1)throw new DomainException('Beitragsjahr prüfen.');
            $invoiceDate??=$this->businessDay();self::date($invoiceDate);if($invoiceDate>$this->businessDay())throw new DomainException('Rechnungsdatum darf nicht in der Zukunft liegen.');
            // One family at most per (club, contact). Lock the contact, link and
            // family together, preserving the original empty archived flag semantics.
            $c=DocumentCatalog::query($this->db,"SELECT c.id,c.name,f.id AS family_id,f.name AS family_name,f.payer_contact_id
                FROM contacts c
                LEFT JOIN member_family_people p ON p.club_id=c.club_id AND p.contact_id=c.id
                LEFT JOIN member_families f ON f.club_id=p.club_id AND f.id=p.family_id
                WHERE c.club_id=? AND c.id=? AND (c.archived_at IS NULL OR CAST(c.archived_at AS BINARY) IN ('','0'))
                FOR SHARE NOWAIT",[$a['club_id'],$contactId])->fetch();
            if(!$c)throw new DomainException('Beitragszahler nicht verfügbar oder archiviert.');
            $f=$c['family_id']===null?null:['id'=>$c['family_id'],'name'=>$c['family_name'],'payer_contact_id'=>$c['payer_contact_id']];
            if($f)$f['people']=DocumentCatalog::query($this->db,'SELECT contact_id id FROM member_family_people WHERE club_id=? AND family_id=? FOR SHARE NOWAIT',[$a['club_id'],$f['id']])->fetchAll();
            return $this->annualContributionLocked($a,$c,$f,$year,$expectedFamily,self::contributionDueDate($invoiceDate),$invoiceDate,$matching,$approval);
        });
    }
    /** Fixed dues only, inside the accepted-application transaction; no general finance authority. */
    public function createAdmissionContribution(string $applicationId,string $membershipId):?string
    {
        $a=BoardAccess::require($this->db,$this->actorId);
        $r=DocumentCatalog::query($this->db,"SELECT * FROM membership_applications WHERE club_id=? AND id=? AND status='accepted' AND reviewed_by=?",[$a['club_id'],$applicationId,$a['id']])->fetch();
        if(!$r)throw new DomainException('Angenommener Antrag dieser Prüfung erforderlich.');
        $membership=DocumentCatalog::query($this->db,'SELECT * FROM memberships WHERE club_id=? AND id=? AND contact_id=?',[$a['club_id'],$membershipId,$r['contact_id']])->fetch();
        if(!$membership)throw new DomainException('Aufgenommene Mitgliedschaft fehlt.');
        $answers=json_decode($r['answers'],true,512,JSON_THROW_ON_ERROR);
        $f=DocumentCatalog::query($this->db,'SELECT f.* FROM member_families f JOIN member_family_people p ON p.club_id=f.club_id AND p.family_id=f.id WHERE p.club_id=? AND p.contact_id=?',[$a['club_id'],$r['contact_id']])->fetch()?:null;
        if(($answers['membership_type']??'single')==='family_member'||($f&&$f['payer_contact_id']!==$r['contact_id'])){
            if($f){
                $year=(int)substr($membership['starts_on'],0,4);$key=substr(hash('sha256','annual-dues:'.$a['club_id'].':family:'.$f['id'].':'.$year),0,32);
                $entry=DocumentCatalog::query($this->db,'SELECT id FROM finance_entries WHERE club_id=? AND request_key=?',[$a['club_id'],$key])->fetchColumn();
                if($entry){$previous=DocumentCatalog::query($this->db,'SELECT entry_id FROM member_dues_people WHERE club_id=? AND contact_id=? AND year=?',[$a['club_id'],$r['contact_id'],$year])->fetchColumn();if($previous&&$previous!==$entry)throw new DomainException('Eine frühere Beitragsforderung muss vor der Familienzuordnung geprüft werden.');DocumentCatalog::query($this->db,'INSERT IGNORE INTO member_dues_people VALUES(?,?,?,?)',[$a['club_id'],$r['contact_id'],$year,$entry]);}
            }
            return null;
        }
        $c=DocumentCatalog::raw($this->db,$a['club_id'],'contact',$r['contact_id']);
        if($f)$f['people']=DocumentCatalog::query($this->db,'SELECT contact_id id FROM member_family_people WHERE club_id=? AND family_id=?',[$a['club_id'],$f['id']])->fetchAll();
        return $this->annualContributionLocked($a,$c,$f,(int)substr($membership['starts_on'],0,4),$f['id']??'',self::contributionDueDate($this->businessDay()));
    }
    public static function contributionDueDate(string $invoiceDate):string
    {
        self::date($invoiceDate);$date=new \DateTimeImmutable($invoiceDate);$month=$date->modify('first day of next month');
        return $month->setDate((int)$month->format('Y'),(int)$month->format('m'),min((int)$date->format('d'),(int)$month->format('t')))->format('Y-m-d');
    }
    private function annualContributionLocked(array $a,array $c,?array $f,int $year,string $expectedFamily,?string $dueDate=null,?string $invoiceDate=null,bool $matching=false,?ContributionRunRequests $approval=null):string
    {
            $contactId=$c['id'];
            if(($f['id']??'')!==$expectedFamily)throw new DomainException('Familienzuordnung geändert. Bitte neu laden.');
            $people=$f?array_column($f['people'],'id'):[$contactId];$covered=[];
            $eligible=[];
            foreach(array_chunk($people,500) as $batch){
                $marks=implode(',',array_fill(0,count($batch),'?'));
                $q=PreparedQueries::run($this->db,"SELECT contact_id FROM memberships WHERE club_id=? AND contact_id IN ($marks)
                    AND starts_on<=? AND (ends_on IS NULL OR ends_on>=?) ORDER BY contact_id FOR SHARE NOWAIT",
                    [$a['club_id'],...$batch,$year.'-12-31',$year.'-01-01']);
                foreach($q->fetchAll(PDO::FETCH_COLUMN) as $person)$eligible[$person]=true;
            }
            // Preserve the family's original order in the immutable invoice snapshot.
            foreach($people as $person)if(isset($eligible[$person]))$covered[]=$person;
            if(!$covered)throw new DomainException('Keine Mitgliedschaft im gewählten Beitragsjahr.');
            $key=substr(hash('sha256','annual-dues:'.$a['club_id'].':'.($f?'family:'.$f['id']:'person:'.$contactId).':'.$year),0,32);
            $byKey='SELECT id FROM finance_entries WHERE club_id=? AND request_key=? FOR SHARE NOWAIT';
            // A single annual payer has at most one entry per request key and one
            // assignment per contact/year. Keep a current locking read in each
            // scalar subquery, including on replay after another writer committed.
            $paired=!$matching&&$invoiceDate!==null&&count($covered)===1;
            if(!$paired)$existing=PreparedQueries::run($this->db,$byKey,[$a['club_id'],$key])->fetchColumn();
            foreach(array_chunk($covered,500) as $batch){
                $marks=implode(',',array_fill(0,count($batch),'?'));
                $byPerson="SELECT entry_id FROM member_dues_people WHERE club_id=? AND contact_id IN ($marks)
                    AND year=? ORDER BY contact_id FOR SHARE NOWAIT";
                $params=[$a['club_id'],...$batch,$year];
                if($paired){
                    [$existing,$assigned]=PreparedQueries::run($this->db,"SELECT ($byKey) AS booking,($byPerson) AS assignment",
                        [$a['club_id'],$key,...$params])->fetch(PDO::FETCH_NUM);
                    $entries=[$assigned];
                }else{
                    $entries=PreparedQueries::run($this->db,$byPerson,$params)->fetchAll(PDO::FETCH_COLUMN);
                }
                foreach($entries as $previous){
                    if($previous&&$previous!==$existing)throw new DomainException('Für eine zugeordnete Person besteht bereits eine Beitragsforderung in diesem Jahr. Vor einer Änderung bitte die vorhandene Forderung prüfen.');
                }
            }
            if(!$existing&&!$matching&&array_intersect_key($this->declaredPayments($a['club_id'],$year,annual:true),array_flip($covered)))
                throw new DomainException('Dieser Beitrag gilt laut Verein als bezahlt. Einen vorhandenen Zahlungseingang direkt in der Bank zuordnen.');
            if(!$existing){
                $rates=$approval?->ratesFor($this->db,$a['club_id'],$this->actorId)
                    ??ContributionRates::all($this->db,$a['club_id'],true);
                $rate=$rates[$f?'family':'single'];
                $payer=$f?DocumentCatalog::query($this->db,'SELECT * FROM contacts WHERE club_id=? AND id=? FOR SHARE NOWAIT',[$a['club_id'],$f['payer_contact_id']])->fetch():$c;$today=$invoiceDate??$this->businessDay();$entry=$this->createEntryLocked(['kind'=>'contribution','description'=>($f?'Familienbeitrag · '.$f['name']:'Einzelbeitrag · '.$c['name']).' · '.$year,'counterparty'=>$payer['name'],'category'=>'membership','amount'=>self::decimal($rate['amount_cents']),'document_date'=>$today,'due_date'=>$dueDate??self::contributionDueDate($today),'notes'=>json_encode(['year'=>$year,'family'=>$f['id']??null,'payer'=>$payer['id'],'covered_contacts'=>$covered,'contribution_rate'=>$rate],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)],$key,$a,annualKeyChecked:true);}else{$entry=$existing;}
            PreparedQueries::insertRows($this->db,'INSERT IGNORE INTO member_dues_people',
                array_map(static fn($person)=>[$a['club_id'],$person,$year,$entry],$covered));
            return $entry;
    }
    public static function entryTotals(array $rows):array
    {
        $totals=['income'=>0,'expense'=>0,'allocated'=>0,'remaining'=>0,'net'=>0];
        foreach($rows as $r){if(in_array($r['payment_state'],['cancelled','reversed'],true))continue;$totals[$r['kind']==='expense'?'expense':'income']+=(int)$r['amount_cents'];$totals['allocated']+=(int)$r['allocated_cents'];$totals['remaining']+=(int)$r['remaining_cents'];}
        $totals['net']=$totals['income']-$totals['expense'];return $totals;
    }
    public function recordPayment(string $id,int $version,string $accountId,string $date,?string $amount=null):void
    {
        $this->transaction(function()use($id,$version,$accountId,$date,$amount){
            $a=$this->actor();$e=$this->entry($id);
            if($e['status']!=='open'||(int)$e['version']!==$version||$e['remaining_cents']<=0)throw new DomainException('Beleg inzwischen geändert oder bereits bezahlt.');
            $cents=$amount===null?$e['remaining_cents']:self::cents($amount);
            if($cents<=0||$cents>$e['remaining_cents'])throw new DomainException('Der Zahlungsbetrag muss größer als null sein und darf den offenen Rechnungsbetrag nicht überschreiten.');
            $amount=self::decimal($cents);
            $this->checkManualCopy($e,$accountId,$date,$cents);
            $tx=$this->insertTransaction(['account'=>$accountId,'booked_on'=>$date,'direction'=>$e['kind']==='expense'?'expense':'income','amount'=>$amount,'counterparty'=>$e['counterparty'],'description'=>$e['description']],bin2hex(random_bytes(16)));
            $this->insertAllocation($tx,1,$id,$version,$amount,bin2hex(random_bytes(16)));
            $this->audit($a,'finance.payment.recorded',$id,$version+1);
        });
        DonationPreparation::afterSource($this->db,$this->actorId,'entry',$id);
    }
    private function assertNotIssuedOutgoing(string $id):void
    {
        $a=$this->actor();if(!Database::tableExists($this->db,'outgoing_invoices'))return;
        $q=$this->db->prepare("SELECT 1 FROM outgoing_invoices WHERE club_id=? AND entry_id=? AND state IN ('issued','cancelled')".($this->db->inTransaction()?' FOR SHARE NOWAIT':''));$q->execute([$a['club_id'],$id]);if($q->fetchColumn())throw new DomainException('Diese Rechnung wurde ausgegeben. Die nachvollziehbare Korrektur unter Ausgangsrechnungen verwenden. Tatsächliche Zahlungen bleiben erhalten.');
    }
    public function cancel(string $id,int $version):void
    {
        try{\Kulturhus\Verein\Infrastructure\Database\Transactions::run($this->db,function()use($id,$version):void{
            $a=$this->actor(true);$q=$this->db->prepare('SELECT id FROM finance_entries WHERE club_id=? AND id=? FOR UPDATE NOWAIT');$q->execute([$a['club_id'],$id]);$this->assertNotIssuedOutgoing($id);$e=$this->currentEntry($id);
            if($e['kind']==='expense'){
                $q=$this->db->prepare("SELECT id FROM finance_reimbursement_claims WHERE club_id=? AND entry_id=? AND state<>'cancelled' FOR SHARE NOWAIT");$q->execute([$a['club_id'],$id]);
                if($q->fetchColumn()!==false)throw new DomainException('Den privaten Erstattungsfall zuerst berichtigen oder ausdrücklich als irrtümlich verwerfen. Der Anspruch bleibt sonst bestehen.',409);
                UnpaidExpenseChanges::assertIdle($this->db,$this->actorId,$id);
            }
            if($e['allocated_cents']>0||$e['past_settled'])throw new DomainException('Zuerst bestehende Zuordnungen oder Altbelegbestätigung aufheben.');$q=$this->db->prepare("UPDATE finance_entries SET status='cancelled',version=version+1 WHERE club_id=? AND id=? AND status='open' AND version=?");$q->execute([$a['club_id'],$id,$version]);if($q->rowCount()!==1)throw new DomainException('Nur unveränderte offene Belege können verworfen werden.');$this->audit($a,'finance.entry.cancelled',$id,$version+1);
        });}catch(\PDOException$failure){if(in_array((int)($failure->errorInfo[1]??0),[1205,1213,3572],true))throw new DomainException('Beleg oder Erstattungsfall wird gerade bearbeitet. Aktuellen Stand erneut lesen.',503,$failure);throw$failure;}
        DonationPreparation::afterSource($this->db,$this->actorId,'entry',$id);
    }
    public function overview(string $from,string $to):array
    {
        return $this->overviewData($from,$to,false)['overview'];
    }

    public function dashboardOverview(string $from,string $to):array
    {
        return $this->overviewData($from,$to,true);
    }

    private function overviewData(string $from,string $to,bool $dashboard):array
    {
        $a=$this->actor();self::date($from);self::date($to);if($from>$to)throw new DomainException('Auswertungszeitraum prüfen.');
        // Aggregate before transfer. Separate donation movements from cashflow:
        // a single payment can cover multiple documents, including reversals.
        // The equality to the original already excludes NULL. Make that range explicit
        // so MySQL can start with actual reversals instead of rescanning all allocations.
        $remaining='e.amount_cents-'.$this->allocatedSql();
        $settled=self::pastSettledSql();
        $sql=<<<SQL
            WITH movements AS (
                SELECT club_id,transaction_id,SUM(cents) AS cents FROM (
                    SELECT club_id,outgoing_id AS transaction_id,cents FROM finance_internal_movements
                    WHERE club_id=? AND voided_at IS NULL
                    UNION ALL
                    SELECT club_id,incoming_id,cents FROM finance_internal_movements
                    WHERE club_id=? AND voided_at IS NULL AND outgoing_id<>incoming_id
                ) sides GROUP BY club_id,transaction_id
            ), cash AS (
                SELECT SUBSTR(t.booked_on,1,7) AS month,t.cents-SIGN(t.cents)*COALESCE(x.cents,0) AS cents,
                    COALESCE(o.cents,t.cents)>0 AS is_income
                FROM finance_transactions t
                LEFT JOIN finance_transactions o ON o.club_id=t.club_id AND o.id=t.reversal_of
                LEFT JOIN movements x ON x.club_id=t.club_id AND x.transaction_id=t.id
                WHERE t.club_id=? AND t.booked_on BETWEEN ? AND ?
            ), donations AS (
                SELECT SUBSTR(t.booked_on,1,7) AS month,l.cents
                FROM finance_transactions t
                JOIN finance_allocations l ON l.club_id=t.club_id AND l.transaction_id=t.id
                JOIN finance_entries e ON e.club_id=l.club_id AND e.id=l.entry_id
                WHERE t.club_id=? AND t.booked_on BETWEEN ? AND ? AND l.voided_at IS NULL AND e.kind='donation'
                UNION ALL
                SELECT SUBSTR(r.booked_on,1,7),-l.cents
                FROM finance_transactions r
                JOIN finance_allocations l ON l.club_id=r.club_id AND l.transaction_id=r.reversal_of
                JOIN finance_entries e ON e.club_id=l.club_id AND e.id=l.entry_id
                WHERE r.reversal_of IS NOT NULL AND r.club_id=? AND r.booked_on BETWEEN ? AND ? AND l.voided_at IS NULL AND e.kind='donation'
            ), monthly AS (
                SELECT month,SUM(IF(is_income,cents,0)) AS income,SUM(IF(is_income,0,-cents)) AS expense
                FROM cash GROUP BY month
            ), outstanding AS (
                SELECT SUM(IF(e.kind='expense',0,$remaining)) AS receivables,
                    SUM(IF(e.kind='expense',$remaining,0)) AS payables
                FROM finance_entries e WHERE e.club_id=? AND e.status='open' AND NOT $settled
            )
            SQL;
        $range=[$a['club_id'],$from,$to];
        $params=[$a['club_id'],$a['club_id'],...$range,...$range,...$range,$a['club_id']];
        $combined=$dashboard && $this->db instanceof MySqlDatabaseConnection && $this->db->pageRead()!==null;
        $results="SELECT m.month,m.income,m.expense,d.donations,o.receivables,o.payables";
        $donations="LEFT JOIN (SELECT month,SUM(cents) AS donations FROM donations GROUP BY month) d ON d.month=m.month";
        if($combined){
            // Two disjoint row types keep each monthly total and each account
            // exactly once. Window totals include accounts beyond the preview.
            $accountsSql=self::PAGE_ACCOUNTS;
            $pageSql=<<<SQL
                $sql, balances AS (
                    $accountsSql
                ), preview AS (
                    SELECT b.*,COUNT(*) OVER() AS accounts_total,
                        SUM(IF(active,balance_cents,0)) OVER() AS funds
                    FROM balances b ORDER BY b.name LIMIT 6
                )
                $results,p.* FROM outstanding o
                CROSS JOIN (SELECT 0 AS line UNION ALL SELECT 1) k
                LEFT JOIN monthly m ON k.line=0
                $donations
                LEFT JOIN preview p ON k.line=1
                ORDER BY k.line,m.month,p.name
                SQL;
            try{
                $q=$this->db->prepare($pageSql);
                $q->execute([...$params,$a['club_id'],$a['club_id']]);
            }catch(\PDOException $failure){
                // During upgrades the optional account settings may be incomplete.
                if(!in_array((int)($failure->errorInfo[1]??0),[1054,1146],true))throw $failure;
                $combined=false;
            }
        }
        if(!$combined){
            $q=$this->db->prepare("$sql $results FROM outstanding o LEFT JOIN monthly m ON TRUE $donations ORDER BY m.month");
            $q->execute($params);
        }
        $months=[];$accounts=[];$total=0;$funds=0;
        foreach($q as $row){
            $open=['receivables'=>(int)$row['receivables'],'payables'=>(int)$row['payables']];
            if($row['month']!==null)$months[]=['month'=>$row['month'],'income'=>(int)$row['income'],
                'expense'=>(int)$row['expense'],'donations'=>(int)$row['donations']];
            if(isset($row['id'])){
                $total=(int)$row['accounts_total'];$funds=(int)$row['funds'];
                $row['balance_cents']=(int)$row['balance_cents'];
                unset($row['month'],$row['income'],$row['expense'],$row['donations'],$row['receivables'],$row['payables'],$row['accounts_total'],$row['funds']);
                $accounts[]=$row;
            }
        }
        if(!$combined){
            $accounts=$this->accountRows($a,$dashboard);
            $total=count($accounts);
            $funds=(int)array_sum(array_column(array_filter($accounts,static fn($r)=>$r['active']),'balance_cents'));
        }
        $overview=['funds'=>$funds,'projected'=>$funds+(int)$open['receivables']-(int)$open['payables'],'months'=>$months,'income'=>array_sum(array_column($months,'income')),'expense'=>array_sum(array_column($months,'expense')),'donations'=>array_sum(array_column($months,'donations'))]+$open;
        return ['overview'=>$overview,'accounts'=>array_slice($accounts,0,6),'accounts_total'=>$total];
    }
    public function createGoods(array $data,string $key):string
    {
        return $this->transaction(function()use($data,$key){$a=$this->actor();if(!preg_match('/^[a-f0-9]{32}$/D',$key))throw new DomainException('Formular neu öffnen.');$q=$this->db->prepare('SELECT id FROM goods_donations WHERE club_id=? AND request_key=?');$q->execute([$a['club_id'],$key]);if($id=$q->fetchColumn())return $id;
            $donor=self::field($data,'donor',200,true);$description=self::field($data,'description',2000,true);$valuation=self::field($data,'valuation',2000,true);$date=self::field($data,'received_on',10,true);self::date($date);$positions=$this->normalizePositions($data['positions']??[['description'=>self::field($data,'designation',200)?:substr($description,0,300),'amount'=>self::field($data,'amount',30,true),'tax_rate'=>'0']],'goods',$date);$amount=(int)array_sum(array_column($positions,'gross_cents'));if(!$amount||$date>$this->businessDay())throw new DomainException('Wert oder Eingangsdatum prüfen.');$designation=self::field($data,'designation',200);$origin=$data['origin']??'unknown';if(!in_array($origin,['private','business','unknown'],true))throw new DomainException('Ursprung der Zuwendung prüfen.');$id=bin2hex(random_bytes(16));$this->db->prepare('INSERT INTO goods_donations (id,club_id,donor,description,received_on,value_cents,valuation,request_key,designation,origin,evidence_present) VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute([$id,$a['club_id'],$donor,$description,$date,$amount,$valuation,$key,$designation,$origin,!empty($data['evidence_present'])?1:0]);$this->insertPositions($a,'goods',$id,$positions);$this->audit($a,'donation.goods.created',$id,1);return $id;
        });
    }
    public function goodsEntry(string $id):array{$a=$this->actor();$q=$this->db->prepare('SELECT * FROM goods_donations WHERE club_id=? AND id=?');$q->execute([$a['club_id'],$id]);$row=$q->fetch();if(!$row)throw new DomainException('Sachspende nicht verfügbar.');return $row;}
    private function assertUnclosed(string $accountId,string $date):void
    {
        $a=$this->actor();$q=$this->db->prepare('SELECT closed_through FROM cash_closures WHERE club_id=? AND account_id=? ORDER BY closed_through DESC LIMIT 1'.($this->db->inTransaction()?' FOR SHARE NOWAIT':''));$q->execute([$a['club_id'],$accountId]);$closed=$q->fetchColumn();if($closed&&$date<=$closed)throw new DomainException('Dieser Kassenzeitraum ist abgeschlossen. Nur spätere Buchungen sind möglich.');
    }
    /** Group receipts once for the selected accounts. Keep movement locks on
     * the physical rows when a caller owns a closing transaction. */
    private function accountMovements(array $actor,array $accounts,?array $period=null,?int &$prior=null):array
    {
        $byAccount=[];
        foreach(array_chunk($accounts,200) as $ids){
            $marks=implode(',',array_fill(0,count($ids),'?'));
            $params=[$actor['club_id'],...$ids];
            $links=PaymentFunding::movementRows($this->db);
            $allocated=$this->transactionAllocatedSql();
            $internal=self::INTERNAL_ALLOCATED;
            $excess=self::excessReturnAllocatedSql($this->db);
            $range=$period===null?'':' AND booked_on BETWEEN ? AND ?';
            $sql="WITH selected_payments AS (
                    SELECT club_id,id,reversal_of FROM finance_transactions WHERE club_id=? AND account_id IN ($marks)$range
                  ), links AS ($links), receipts AS (
                    SELECT l.club_id,l.movement_id,GROUP_CONCAT(DISTINCT e.display_number) AS receipt_numbers
                    FROM links l JOIN finance_entries e ON e.club_id=l.club_id AND e.id=l.entry_id
                    GROUP BY l.club_id,l.movement_id
                  )
                  SELECT t.account_id,t.id,t.id AS transaction_id,t.booked_on AS day,t.counterparty,t.description,
                         t.cents,t.reversal_of IS NOT NULL AS reversal,r.booked_on AS reversed_on,
                         $allocated AS allocated_cents,$internal AS internal_cents,$excess AS excess_return_cents,
                         n.receipt_numbers,0 AS number
                  FROM finance_transactions t
                  LEFT JOIN finance_transactions r ON r.club_id=t.club_id AND r.reversal_of=t.id
                  LEFT JOIN receipts n ON n.club_id=t.club_id AND n.movement_id=t.id
                  WHERE t.club_id=? AND t.account_id IN ($marks)";
            $args=[...$params,...$params];
            if($period!==null){
                // One statement keeps the original carry and the visible movements in
                // the same snapshot. An empty period still returns its opening amount.
                $sql="SELECT carry.prior,visible.* FROM (
                        SELECT COALESCE(SUM(cents),0) AS prior FROM finance_transactions
                        WHERE club_id=? AND account_id=? AND booked_on<?
                    ) carry LEFT JOIN ($sql AND t.booked_on BETWEEN ? AND ?) visible ON TRUE";
                $args=[...$params,$period[0],...$params,...$period,...$params,...$period];
            }
            $q=$this->db->prepare($sql.($this->db->inTransaction()?' FOR SHARE NOWAIT':''));
            $q->execute($args);
            foreach($q as $r){
                if($period!==null){
                    $prior=(int)$r['prior'];
                    unset($r['prior']);
                    if($r['id']===null)continue;
                }
                $account=$r['account_id'];
                unset($r['account_id']);
                $r['remaining_cents']=abs((int)$r['cents'])-(int)$r['allocated_cents'];
                if((int)$r['internal_cents']>0)$r['receipt_numbers']=implode(', ',array_filter([$r['receipt_numbers'],'Eigener Geldtransfer']));
                if((int)$r['excess_return_cents']>0)$r['receipt_numbers']=implode(', ',array_filter([$r['receipt_numbers'],'Rückzahlung eines Überschusses']));
                $byAccount[$account][]=$r;
            }
        }
        foreach($byAccount as &$rows)usort($rows,fn($x,$y)=>[$x['day'],$x['cents']<0?1:0,$x['id']]<=>[$y['day'],$y['cents']<0?1:0,$y['id']]);
        unset($rows);
        return $byAccount;
    }

    private function assertCashBalance(array $account,string $date,int $change):void
    {
        // insertTransaction already owns the account row. Check every daily
        // close, including later days affected by a backdated entry.
        $q=$this->db->prepare('SELECT booked_on,SUM(cents) AS net FROM finance_transactions
            WHERE club_id=? AND account_id=? GROUP BY booked_on ORDER BY booked_on FOR SHARE NOWAIT');
        $q->execute([$account['club_id'],$account['id']]);
        $balance=(int)$account['opening_cents'];
        $pending=true;
        foreach($q as $day){
            if($pending && $date<=$day['booked_on']){
                $balance+=$change;
                $pending=false;
                if($balance<0 && $date<$day['booked_on'])throw new DomainException('Der Kassenbestand würde negativ. Buchung nicht gespeichert.');
            }
            $balance+=(int)$day['net'];
            if($balance<0)throw new DomainException('Der Kassenbestand würde negativ. Buchung nicht gespeichert.');
        }
        if($pending && $balance+$change<0)throw new DomainException('Der Kassenbestand würde negativ. Buchung nicht gespeichert.');
    }
    public function cashbook(string $id,string $from,string $to):array
    {
        $this->bankActor();$account=$this->account($id);if($account['kind']!=='cash')throw new DomainException('Dieses Konto ist keine Barkasse.');self::validateCashbookPeriod($from,$to,$account['opened_on']);
        // Retain the full locking read for caller-owned transactions.
        $period=$this->db->inTransaction()?null:[$from,$to];
        $prior=0;
        $movements=$this->accountMovements($this->actor(),[$account['id']],$period,$prior);
        $opening=(int)$account['opening_cents']+$prior;$balance=$opening;$rows=[];$income=0;$expense=0;
        foreach($movements[$account['id']]??[] as $r){if($r['day']<$from){$opening+=(int)$r['cents'];$balance=$opening;continue;}if($r['day']>$to)break;$balance+=(int)$r['cents'];$r['balance']=$balance;$rows[]=$r;if($r['cents']>=0)$income+=(int)$r['cents'];else $expense-=(int)$r['cents'];}
        $a=$this->actor();$q=$this->db->prepare('SELECT * FROM cash_closures WHERE club_id=? AND account_id=? ORDER BY closed_through DESC');$q->execute([$a['club_id'],$id]);return ['account'=>$account,'from'=>$from,'to'=>$to,'opening'=>$opening,'closing'=>$balance,'income'=>$income,'expense'=>$expense,'rows'=>$rows,'closures'=>$q->fetchAll()];
    }
    public function bankJournal(?string $id=null):array
    {
        $actor=$this->actor();
        if($id!==null)$accounts=[$this->account($id)];
        else{
            $q=$this->db->prepare('SELECT id,name FROM finance_accounts WHERE club_id=? ORDER BY name');
            $q->execute([$actor['club_id']]);
            $accounts=$q->fetchAll();
        }
        $grouped=$this->accountMovements($actor,array_column($accounts,'id'));
        $rows=[];
        foreach($accounts as $account)foreach($grouped[$account['id']]??[] as $row)$rows[]=$row+['account_name'=>$account['name']];
        usort($rows,fn($x,$y)=>[$y['day'],$y['number'],$y['reversal']]<=>[$x['day'],$x['number'],$x['reversal']]);return $rows;
    }
    /** The caller holds the cash account. Read the actual assignment rows under
     * shared locks, including the original proof of every partial return.
     * A report aggregate or an earlier preview is not a closing decision. */
    private function cashAssignments(string $club,array $ids):array
    {
        $totals=array_fill_keys($ids,0);
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $params=[$club,...$ids];
        $q=$this->db->prepare("SELECT transaction_id,cents,voided_at FROM finance_allocations
            WHERE club_id=? AND transaction_id IN ($marks) FOR SHARE NOWAIT");
        $q->execute($params);
        foreach($q as $row){
            if($row['voided_at']===null)$totals[$row['transaction_id']]+=(int)$row['cents'];
        }
        // Separate index lookups on the two legs avoid locking the rest of the club.
        $pairs=['finance_internal_movements'=>['outgoing_id','incoming_id']];
        if(self::excessReturnsAvailable($this->db))$pairs['finance_excess_returns']=['source_id','returned_id'];
        foreach($pairs as $table=>[$debit,$credit]){
            foreach([$debit,$credit] as $leg){
                $q=$this->db->prepare("SELECT $debit,$credit,cents FROM $table
                    WHERE club_id=? AND $leg IN ($marks) AND voided_at IS NULL FOR SHARE NOWAIT");
                $q->execute($params);
                foreach($q as $row){
                    if($leg===$credit && $row[$credit]===$row[$debit])continue;
                    $totals[$row[$leg]]+=(int)$row['cents'];
                }
            }
        }
        if(PaymentFunding::available($this->db)){
            $q=$this->db->prepare("SELECT counter_id,id FROM finance_partial_returns
                WHERE club_id=? AND counter_id IN ($marks) AND voided_at IS NULL ORDER BY counter_id,id FOR SHARE NOWAIT");
            $q->execute($params);
            foreach($q->fetchAll() as $item){
                $original=PartialReturnOriginals::read($this->db,$club,$item['id'],true);
                $totals[$item['counter_id']]+=(int)$original['cents'];
            }
        }
        return $totals;
    }

    private function closingBalance(array $account,string $through):int
    {
        $club=$account['club_id'];
        BankEvidence::primeCatalogue($this->db);
        $balance=(int)$account['opening_cents'];
        $columns=$this->transactionSourceColumns(true);
        $cursor='';
        $params=[$club,$account['id'],$through];
        $args=$params;
        do{
            $q=$this->db->prepare("SELECT t.id,t.account_id,t.cents,t.booked_on,t.reversal_of,r.booked_on AS reversed_on$columns
                FROM finance_transactions t
                LEFT JOIN finance_transactions r ON r.club_id=t.club_id AND r.reversal_of=t.id
                WHERE t.club_id=? AND t.account_id=? AND t.booked_on<=? $cursor
                ORDER BY t.booked_on,t.id LIMIT 200 FOR SHARE NOWAIT");
            $q->execute($args);
            $rows=$q->fetchAll();
            if(!$rows)break;
            $this->bankProofRows($rows,$club,true);
            $assigned=$this->cashAssignments($club,array_column($rows,'id'));
            foreach($rows as $row){
                $balance+=(int)$row['cents'];
                // Earlier legacy movements contribute only to the opening carry.
                if($row['booked_on']<$account['opened_on'])continue;
                if(!$row['reversal_of']&&!$row['reversed_on']&&abs((int)$row['cents'])>$assigned[$row['id']]){
                    throw new DomainException('Vor dem Kassenabschluss bitte alle Kontotransaktionen dieses Zeitraums vollständig zuordnen.');
                }
            }
            $cursor='AND (t.booked_on>? OR (t.booked_on=? AND t.id>?))';
            $args=[...$params,$row['booked_on'],$row['booked_on'],$row['id']];
        }while(count($rows)===200);
        return $balance;
    }

    public function closeCashbook(string $id,string $through,string $counted):void
    {
        $this->transaction(function()use($id,$through,$counted){
            $a=$this->actor(true);
            $this->lockMovementAccount($id);
            $account=$this->account($id);
            self::date($through);
            if($through>$this->businessDay())throw new DomainException('Abschlussdatum darf nicht in der Zukunft liegen.');
            $this->assertUnclosed($id,$through);
            if($account['kind']!=='cash')throw new DomainException('Dieses Konto ist keine Barkasse.');
            if($account['opened_on']>$through)throw new DomainException('Kassenzeitraum prüfen: Beginn frühestens bei Kontoeröffnung.');
            $balance=Database::withTableCache($this->db,fn()=>$this->closingBalance($account,$through));
            if(self::cents($counted)!==$balance)throw new DomainException('Gezählter Bestand stimmt nicht mit dem Kassenbuch überein.');
            $cid=bin2hex(random_bytes(16));
            $this->db->prepare('INSERT INTO cash_closures VALUES (?,?,?,?,?)')->execute([$cid,$a['club_id'],$id,$through,$balance]);
            $this->audit($a,'cashbook.closed',$cid,1);
        });
    }
    public function exportCashbook(string $id,string $from,string $to):string
    {
        $a=$this->actor();$book=$this->cashbook($id,$from,$to);$out=fopen('php://temp','r+');fwrite($out,"\xEF\xBB\xBF");fputcsv($out,['Datum','Beleg','Name','Zweck','Einnahme EUR','Ausgabe EUR','Bestand EUR'],';','"','');$money=fn(int $c)=>intdiv($c,100).','.str_pad((string)($c%100),2,'0',STR_PAD_LEFT);fputcsv($out,[$from,'','','Übertrag','','',$money($book['opening'])],';','"','');
        foreach($book['rows'] as $r){$cells=[$r['day'],$r['receipt_numbers']??'',$r['counterparty'],$r['description'],$r['cents']>=0?$money((int)$r['cents']):'',$r['cents']<0?$money(-(int)$r['cents']):'',$money((int)$r['balance'])];$cells=array_map(fn($v)=>preg_match('/^[\s]*[=+@-]/u',(string)$v)?"'".$v:$v,$cells);fputcsv($out,$cells,';','"','');}rewind($out);$csv=stream_get_contents($out);fclose($out);$this->audit($a,'cashbook.exported',$id,1);return $csv;
    }
    public function goods():array{$a=$this->actor();$q=$this->db->prepare('SELECT * FROM goods_donations WHERE club_id=? ORDER BY received_on DESC,id LIMIT 1001');$q->execute([$a['club_id']]);$rows=$q->fetchAll();if(count($rows)>1000)throw new DomainException('Anzeige auf 1.000 Sachspenden begrenzt. Erweiterte Suche noch offen.');return $rows;}
    public function goodsPage(mixed $page=1,mixed $search='',mixed $origin='',mixed $evidence='',mixed $sort='recent',mixed $columns='summary'):array
    {
        $order=['recent'=>'received_on DESC,id','oldest'=>'received_on ASC,id','donor'=>'donor ASC,id','item'=>"CASE WHEN designation='' THEN description ELSE designation END ASC,id",'value_desc'=>'value_cents DESC,id','value_asc'=>'value_cents ASC,id'];
        return $this->positionRead(function()use($page,$search,$origin,$evidence,$sort,$columns,$order):array{
            $a=$this->actor();if(!is_string($sort)||!isset($order[$sort])||!is_string($columns)||!in_array($columns,['summary','accounting'],true))throw new DomainException('Sachspendensortierung und Spalten prüfen.',422);
            if((!is_int($page)&&!is_string($page))||!preg_match('/^[1-9][0-9]{0,6}$/D',(string)$page)||(int)$page>1000000||!is_string($search)||!mb_check_encoding($search,'UTF-8')||mb_strlen($search)>200||!is_string($origin)||!in_array($origin,['','private','business','unknown'],true)||!is_string($evidence)||!in_array($evidence,['','0','1'],true))throw new DomainException('Sachspendensuche prüfen.');
            $search=trim($search);$where=['club_id=?'];$args=[$a['club_id']];
            if($origin!==''){$where[]='origin=?';$args[]=$origin;}if($evidence!==''){$where[]='evidence_present=?';$args[]=(int)$evidence;}
            if($search!==''){$where[]="(donor LIKE ? ESCAPE '!' OR designation LIKE ? ESCAPE '!' OR description LIKE ? ESCAPE '!' OR valuation LIKE ? ESCAPE '!')";$pattern='%'.strtr($search,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';array_push($args,$pattern,$pattern,$pattern,$pattern);}
            $sql=implode(' AND ',$where);$q=$this->db->prepare('SELECT COUNT(*) FROM goods_donations WHERE '.$sql);$q->execute($args);$total=(int)$q->fetchColumn();$pages=max(1,(int)ceil($total/6));$page=min((int)$page,$pages);$offset=($page-1)*6;
            $q=$this->db->prepare('SELECT * FROM goods_donations WHERE '.$sql.' ORDER BY '.$order[$sort].' LIMIT 6 OFFSET '.$offset);$q->execute($args);$rows=$q->fetchAll();$positions=[];
            if($columns==='accounting')foreach($rows as$row)$positions[$row['id']]=$this->positions('goods',$row['id']);
            return compact('rows','positions','total','page','pages','search','origin','evidence','sort','columns');
        });
    }
    public function export(array $filter):string
    {
        return $this->entryCsv($this->actor(),$this->exportEntries($filter));
    }

    /** The CSV and the manifest must describe exactly the same limited selection. */
    public function bundleSelection(array $filter):array
    {
        if(!$this->db->inTransaction())throw new DomainException('Belegpaket benötigt einen gemeinsamen Lesestand.');
        $actor=$this->actor();
        [$where,$params]=$this->entryWhere($filter);
        $q=$this->db->prepare('SELECT '.$this->entryFields().','.self::entryAccountName().'
            FROM finance_entries e LEFT JOIN finance_reversals r ON r.club_id=e.club_id AND r.entry_id=e.id
            WHERE '.$where.' ORDER BY e.document_date DESC,e.number DESC LIMIT 251');
        $q->execute($params);
        $entries=$q->fetchAll();
        if(count($entries)>250)throw new DomainException('Belegpaket auf höchstens 250 Belege eingrenzen.');
        $entries=array_map($this->paymentState(...),$entries);
        $csv=$this->entryCsv($actor,$entries);
        foreach($entries as &$entry)unset($entry['account_name']);
        unset($entry);
        return [$entries,$csv];
    }

    private function entryCsv(array $a,iterable $rows):string
    {
        $f=fopen('php://temp','r+');fwrite($f,"\xEF\xBB\xBF");fputcsv($f,['Nummer','Art','Beschreibung','Name','Belegdatum','Zahlungsdatum','Betrag EUR','Status','Konto','Korrekturdatum','Korrekturgrund','Zugeordnet EUR','Offen EUR'],';','"','');
        foreach($rows as $r){$cells=[($r['display_number']??sprintf('KH-%05d',$r['number'])),self::KINDS[$r['kind']],$r['description'],$r['counterparty'],$r['document_date'],$r['paid_on']??'',intdiv($r['amount_cents'],100).','.str_pad((string)($r['amount_cents']%100),2,'0',STR_PAD_LEFT),$r['payment_state'],$r['account_name']??'',$r['reversed_on']??'',$r['reason']??'',self::decimal($r['allocated_cents']),self::decimal($r['remaining_cents'])];$cells=array_map(fn($v)=>preg_match('/^[\s]*[=+@-]/u',(string)$v)?"'".$v:$v,$cells);fputcsv($f,$cells,';','"','');}
        rewind($f);$csv=stream_get_contents($f);fclose($f);if($this->actor()['club_id']!==$a['club_id'])throw new DomainException('Vereinszugang geändert.');$this->audit($a,'finance.csv.exported','selection',1);return $csv;
    }
    private function exportEntries(array $filter):\Generator
    {
        [$where,$params]=$this->entryWhere($filter);$buffered=$this->db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);$q=null;
        try{$this->db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);$q=$this->db->prepare($this->entrySelect(csv:true).$where.' ORDER BY e.document_date DESC,e.number DESC');$q->execute($params);while($row=$q->fetch())yield$this->paymentState($row);}
        finally{if($q)$q->closeCursor();$this->db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,$buffered);}
    }
}
