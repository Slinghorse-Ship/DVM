<?php declare(strict_types=1);
use Kulturhus\Native\Shared\Db;
use Kulturhus\Verein\{Finance,Settings,SettingsSchema,OutgoingInvoices,InvoiceApprovals,MemberBankVault,TransferOrders};
use Kulturhus\Verein\Finance\Banking\NativeTransfer\{TransferInput,TransferRequests};

/** Real issued PDFs, original payments and protected recipient bank data in an owned database. */
function ownCreditRefundFixture(PDO $db,string $club,string $root):array
{
    $cfg=\Kulturhus\Native\TestSupport::config();
    if(($cfg['owner']??null)!=='isolated-native-ci'||!in_array($cfg['label']??'',['native-credit-refund-transfers','native-recovery'],true)||!preg_match('/\Akh_native_[a-f0-9]{24}\z/D',(string)$db->query('SELECT DATABASE()')->fetchColumn())||!is_dir($root))throw new RuntimeException('Owned credit refund fixture required.');
    $actor=$club==='own-list-club'?'own-list-admin':$club.'-admin';$reader=$club==='own-list-club'?'own-list-reader':$club.'-reader';$foreign=$club==='own-list-club'?'own-list-foreign':$club.'-foreign';
    Db::run($db,'INSERT INTO clubs VALUES(?,?),(?,?)',[$club,'Own actual credit-refund association',$club.'-foreign','Own foreign credit-refund association']);
    foreach([[$actor,$club,'member',1],[$reader,$club,'member',0],[$foreign,$club.'-foreign','member',1]]as$row)Db::run($db,'INSERT INTO actors(id,club_id,role,is_superuser)VALUES(?,?,?,?)',$row);
    Db::run($db,"INSERT INTO settings_roles(club_id,id,name,description,members_access,finance_access,settings_access,version)VALUES(?,?,'Own credit reader','','none','read',0,1)",[$club,$reader]);Db::run($db,'INSERT INTO settings_role_assignments VALUES(?,?,?,1)',[$reader,$club,$reader]);
    $key=static fn():string=>bin2hex(random_bytes(16));$finance=new Finance($db,$actor);$account=$finance->createAccount('Own real credit refund bank','offline','1000','2025-01-01');$finance->saveAccountSettings($account,0,true,'18000',true,true);$settings=new Settings($db,$actor);
    foreach(['club'=>['name'=>'Own synthetic credit association','street'=>'Own road1','postcode'=>'00000','city'=>'Own town','phone'=>'+49 12345678','email'=>'office@example.invalid','register'=>'VR0001 Own town'],'tax'=>['number'=>'00/000/00000'],'bank'=>['iban'=>'DE89370400440532013000','holder'=>'Own synthetic credit association','account_id'=>$account]]as$section=>$fields)$settings->save($section,array_replace(SettingsSchema::defaults($section),$fields),0);
    $path=$root.'/credit-refund-bank.key';file_put_contents($path,random_bytes(32));chmod($path,0600);$keyHash=hash_file('sha256',$path);putenv('VEREIN_MEMBER_BANK_KEY_PATH='.$path);$vault=new MemberBankVault($db,$actor,$path);$orders=new TransferOrders($db,$actor,$vault);$native=new TransferRequests($db,$actor,$vault);$invoices=new OutgoingInvoices($db,$actor);$bank=['holder'=>'Own saved actual holder '.str_repeat('Ä',100),'iban'=>'DE12500105170648489890','bic'=>'PBNKDEFFXXX'];$today=(new DateTimeImmutable('now',new DateTimeZone('Europe/Berlin')))->format('Y-m-d');$date=(new DateTimeImmutable($today,new DateTimeZone('Europe/Berlin')))->modify('+1 day')->format('Y-m-d');
    $make=static function(string $kind='person',bool $partial=false,bool $linked=true)use($db,$club,$actor,$key,$finance,$account,$path,$bank,$invoices):array{
        // Independent same-value invoices and refunds need distinct booking
        // dates. Keep the real duplicate guard and the long recipient intact.
        static $offset=0;
        $paidOn=(new DateTimeImmutable('2026-01-01'))->modify("+$offset days")->format('Y-m-d');
        $returnedOn=(new DateTimeImmutable('2026-02-03'))->modify("+$offset days")->format('Y-m-d');
        ++$offset;
        $contact=$key();$name='Own original customer '.str_repeat('Ö',65).' 🙂';Db::run($db,'INSERT INTO contacts(id,club_id,kind,name,email,address,notes)VALUES(?,?,?,?,?,?,?)',[$contact,$club,$kind,$name,'customer@example.invalid','Own road2, 00000 Own town','OWN-PRIVATE-NOT-FINANCE-'.$contact]);
        $owner=$key();$membership=null;$save=null;
        if($kind==='person'){
            $membership=$key();Db::run($db,"INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on)VALUES(?,?,?,?,'aktiv','2025-01-01')",[$membership,$club,$contact,'OWN-'.$membership]);Db::run($db,"INSERT INTO actors(id,club_id,role,contact_id,is_superuser)VALUES(?,?,'member',?,0)",[$owner,$club,$contact]);$memberVault=new MemberBankVault($db,$owner,$path);$session=hash('sha256','Own credit recipient step-up '.$owner);
            $save=static function(int $version,array $value)use($db,$club,$owner,$contact,$memberVault,$session):void{$token=bin2hex(random_bytes(32));Db::run($db,'INSERT INTO member_bank_grants VALUES(?,?,?,?,?,?,?,?,?,NULL)',[hash('sha256',$token),$club,$owner,$contact,'save',$version,MemberBankVault::payloadHash('save',$value),$session,time()+120]);$memberVault->save($contact,$version,$value,$token,$session);};$save(0,$bank);
        }else Db::run($db,'INSERT INTO supplier_bank_details(club_id,contact_id,iban,bic,actor_id,created_at)VALUES(?,?,?,?,?,?)',[$club,$contact,$bank['iban'],$bank['bic'],$actor,gmdate('c')]);
        $data=['invoice_format'=>'pdf','domestic_confirmed'=>'1','seller_contact'=>'Own original office','buyer_name'=>$name,'buyer_street'=>'Own road2','buyer_postcode'=>'00000','buyer_city'=>'Own town','buyer_email'=>'customer@example.invalid','buyer_reference'=>'','description'=>'Own real original service','note'=>"Own original note\n0 ä🙂",'vat_reason'=>'Steuerbefreiung nach §19 UStG.','document_date'=>'2026-01-01','delivery_date'=>'2026-01-01','due_date'=>'2026-01-10','category'=>'rooms','contact_id'=>$linked?$contact:'','payment_account'=>$account,'positions'=>[['description'=>'Own original service','quantity'=>'1','unit'=>'C62','unit_gross'=>'100','tax_rate'=>'0','sphere'=>'3','account'=>'42030']]];
        $invoice=$invoices->save('',0,$data,$key());$invoices->review($invoice,1);$entry=$invoices->issue($invoice,2);$finance->recordPayment($entry,(int)$finance->entry($entry)['version'],$account,$paidOn);$transaction=Db::run($db,'SELECT transaction_id FROM finance_allocations WHERE club_id=? AND entry_id=? AND voided_at IS NULL',[$club,$entry])->fetchColumn();
        $credit=$invoices->correct($invoice,3,'credit','30','Own genuinely approved partial credit0 ä🙂','2026-02-01',$key());$creditEntry=$invoices->get($credit)['entry_id'];$second=$invoices->correct($invoice,3,'credit','15','Own separate original credit15','2026-02-02',$key());
        if($partial)$finance->recordPayment($creditEntry,(int)$finance->entry($creditEntry)['version'],$account,$returnedOn,'10');
        $approval=new InvoiceApprovals($db,$actor);$state=$approval->state($creditEntry);$approval->approve($creditEntry,$state['hash'],$state['decision_id'],$key(),true);
        return compact('contact','name','owner','membership','save','invoice','entry','transaction','credit','creditEntry','second','kind','partial');
    };
    $inputFor=static function(string $entry,string $mode='standard')use($account,$date):array{$today=(new DateTimeImmutable('now',new DateTimeZone('Europe/Berlin')))->format('Y-m-d');$input=TransferInput::initial($entry);$input['data']=array_replace($input['data'],['account'=>$account,'execution_date'=>$mode==='instant'?$today:$date,'purpose'=>'Own original credit refund0 ä🙂','transfer_mode'=>$mode,'reason'=>"Own independently checked credit refund\n0 ä🙂",'evidence'=>'Own actual credit and original invoice']);return $input;};
    return compact('club','actor','reader','foreign','account','path','keyHash','vault','orders','native','invoices','finance','bank','today','date','make','inputFor','root');
}
