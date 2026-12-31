<?php declare(strict_types=1);
use Kulturhus\Native\Treasury\{Books,Report};
use Kulturhus\Verein\Finance;

final class TreasuryReviewRace extends PDOStatement
{
    protected function __construct(private object $change){}
    public function execute(?array $params=null):bool
    {
        if(!$this->change->fired && str_contains($this->queryString,'FROM treasury_years') && str_contains($this->queryString,'FOR UPDATE'))
            $this->change->leave();
        return parent::execute($params);
    }
}

(static function()use($db,$check,$key){
    $db->exec("INSERT INTO clubs VALUES('cash-club','Testverein');
        INSERT INTO contacts(id,club_id,kind,name) VALUES ('audit','cash-club','person','Prüfperson'),('viewer','cash-club','person','Vereinsmitglied');
        INSERT INTO actors(id,club_id,role,is_superuser,contact_id) VALUES('cash-admin','cash-club','member',1,NULL),
        ('auditor','cash-club','member',0,'audit'),('cash-member','cash-club','member',0,'viewer');
        INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on) VALUES
        ('check','cash-club','audit','101','aktiv','2020-01-01'),('view','cash-club','viewer','102','passiv','2020-01-01')");
    $no=static function(callable $fn,string $label)use($check){
        try{$fn();}catch(DomainException){$check(true,$label);return;}
        throw new RuntimeException($label);
    };
    $office=new Books($db,'cash-admin');
    $auditor=new Books($db,'auditor',true);
    $member=new Books($db,'cash-member',true);
    $no(fn()=>new Books($db,'auditor'),'examiner has no general finance access');
    $f=new Finance($db,'cash-admin');
    $bank=$f->createAccount('Privatbezeichnung','offline','75','2024-01-01');
    $cash=$f->createAccount('Testkasse','cash','10','2025-01-01');
    foreach([['income','culture','20','2024'],['income','culture','50','2025'],['expense','artist','15','2025']]as[$kind,$category,$amount,$y]){
        $entry=$f->createEntry(['kind'=>$kind,'description'=>'Intern','counterparty'=>'Zahlende Person','amount'=>$amount,'category'=>$category,
            'document_date'=>$y.'-01-10','due_date'=>$y.'-01-10'],$key());
        $f->recordPayment($entry,1,$bank,$y.'-01-10');
    }
    $late=$f->createEntry(['kind'=>'expense','description'=>'Offen zum Jahresende','counterparty'=>'Intern','amount'=>'8',
        'category'=>'office','document_date'=>'2025-12-30','due_date'=>'2026-01-03'],$key());
    $f->recordPayment($late,1,$bank,'2026-01-03');
    $out=$f->createTransaction(['account'=>$bank,'booked_on'=>'2025-05-01','direction'=>'expense','amount'=>'10','description'=>'Umgebucht'],$key());
    $in=$f->createTransaction(['account'=>$cash,'booked_on'=>'2025-05-01','direction'=>'income','amount'=>'10','description'=>'Kasseneinlage'],$key());
    $check($office->workspace(2025)['page']['pendingBank']===['view'=>'finance','tab'=>'bank','bank_from'=>'2025-01-01',
        'bank_to'=>'2025-12-31','assignment'=>'pending','bank_page'=>1],'draft links to unassigned and partially assigned payments in its own year');
    $f->linkInternalMovement($out,1,$in,1,'10','Eigene Umbuchung',$key());
    $check(!isset($office->workspace(2025)['page']['pendingBank']),'no pending shortcut after resolving both movements');
    $action=static fn($op,$v)=>['decision'=>$op,'version'=>(string)$v,'confirm'=>'1'];
    $check($member->workspace(null)===null,'empty portal has neither year navigation nor report');
    $db->exec("INSERT INTO contacts(id,club_id,kind,name)
        WITH RECURSIVE seq(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM seq WHERE i<500)
        SELECT CONCAT('extra-',i),'cash-club','person',CONCAT('Zusatzperson ',i) FROM seq;
        INSERT INTO actors(id,club_id,role,is_superuser,contact_id)
        SELECT id,club_id,'member',0,id FROM contacts WHERE club_id='cash-club' AND id LIKE 'extra-%';
        INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on)
        SELECT id,club_id,id,id,'aktiv','2020-01-01' FROM contacts WHERE club_id='cash-club' AND id LIKE 'extra-%'");
    $stats=static fn()=>$db->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_select','Bytes_sent','Handler_read_next','Handler_read_rnd_next')")->fetchAll(PDO::FETCH_KEY_PAIR);
    $prior=['source_hash'=>$office->page(2024)['source_hash'],'first'=>'auditor','second'=>'cash-member',
        'actual_'.$bank=>'95','actual_'.$cash=>'10','place'=>'Musterort','plan_next_income'=>'55'];
    $no(fn()=>$office->change(2024,['second'=>'auditor']+$action('submit',0)+$prior),'same examiner cannot sign twice');
    $db->exec("INSERT INTO admission_board VALUES ('cash-club','cash-member','Schriftwart',1,1)");
    $no(fn()=>$office->change(2024,$action('submit',0)+$prior),'board change after opening the draft prevents submission');
    $db->exec("DELETE FROM admission_board WHERE club_id='cash-club' AND actor_id='cash-member'");
    $before=$stats();
    $office->change(2024,$action('submit',0)+$prior);
    $cost=$stats();
    foreach($before as$keyName=>$value)$cost[$keyName]-=$value;
    echo json_encode(['treasury_submit'=>$cost]).PHP_EOL;
    $check($cost['Handler_read_next']+$cost['Handler_read_rnd_next']<300 && $cost['Bytes_sent']<30000,
        'two examiner checks never reload the full membership list when submitting');
    $before=$stats();
    $assignment=$auditor->workspace(null);
    $check($assignment['year']===2024&&isset($assignment['years'][2024])&&$assignment['page']['state']==='review'
        &&$stats()['Com_select']-$before['Com_select']<=4,'portal year and review use one consistent permission and membership read');
    $db->exec("UPDATE memberships SET status='ehemalig',ends_on='2024-12-31' WHERE club_id='cash-club' AND id='check'");
    $no(fn()=>$auditor->workspace(null),'a former examiner no longer sees the assigned report');
    $no(fn()=>$auditor->change(2024,$action('check',1)),'a former examiner cannot confirm an open report');
    $db->exec("UPDATE memberships SET status='aktiv',ends_on=NULL WHERE club_id='cash-club' AND id='check'");
    // The second connection ends the membership after the first permission
    // read and immediately before the annual row is locked.
    $race=\Kulturhus\Native\TestSupport::db();
    $change=new class($db) {
        public bool $fired=false;
        public function __construct(private PDO $other){}
        public function leave():void
        {
            $this->other->exec("UPDATE memberships SET status='ehemalig',ends_on='2024-12-31' WHERE club_id='cash-club' AND id='check'");
            $this->fired=true;
        }
    };
    $race->exec("SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ");
    $race->setAttribute(PDO::ATTR_STATEMENT_CLASS,[TreasuryReviewRace::class,[$change]]);
    $competing=new Books($race,'cash-admin');
    $record=static fn($v,$who='auditor')=>$action('record',$v)+['examiner'=>$who,'note'=>'Schriftlicher Bericht'];
    $no(fn()=>$competing->change(2024,$record(1)),'concurrent membership end prevents confirmation');
    $check($change->fired&&!$race->inTransaction()&&(int)$db->query("SELECT version FROM treasury_years WHERE club_id='cash-club' AND period=2024")->fetchColumn()===1,
        'interrupted review leaves the version untouched and releases the annual lock');
    $db->exec("UPDATE memberships SET status='aktiv',ends_on=NULL WHERE club_id='cash-club' AND id='check'");
    foreach(['check','return','submit','record','save','approve','publish','hide','reopen']as$op)
        $no(fn()=>$auditor->change(2024,$action($op,1)+$record(1)),'read only '.$op);
    $db->exec("INSERT INTO actors(id,club_id,role,is_superuser,contact_id) VALUES('twin','cash-club','treasurer',0,'audit')");
    $no(fn()=>$auditor->page(2024),'second login with financial write');
    $check(!isset($office->page(2025)['people']['auditor']),'excluded from selection');
    $db->exec("UPDATE actors SET role='member' WHERE id='twin'; INSERT INTO admission_board VALUES ('cash-club','twin','Schriftwart',1,1)");
    $no(fn()=>$auditor->evidence(2024),'second board login revokes evidence immediately');
    $db->exec("DELETE FROM admission_board WHERE actor_id='twin'; DELETE FROM actors WHERE id='twin'");
    $office->change(2024,$record(1));
    $no(fn()=>$auditor->preview(2024,2),'completed access ends');
    $check($office->page(2024)['data']['checks']['auditor']['recorded_by']==='cash-admin','recorder retained');
    $no(fn()=>$office->change(2024,$action('approve',2)),'one confirmation cannot release a two-person review');
    $no(fn()=>$member->change(2024,$action('check',1)),'concurrent second review requires current version');
    $office->change(2024,$record(2,'cash-member'));
    $db->exec("INSERT INTO admission_board VALUES ('cash-club','cash-member','Schriftwart',1,1)");
    $no(fn()=>$office->change(2024,$action('approve',3)),'second examiner joining the board prevents release');
    $db->exec("DELETE FROM admission_board WHERE club_id='cash-club' AND actor_id='cash-member'");
    $office->change(2024,$action('approve',3));
    $p=$office->page(2025);$s=$p['data']['source'];
    $check(count($p['people'])===502,'all eligible examiners remain selectable on an editable draft');
    $check($s['prior_version']===4&&!$s['carry_issue']&&$p['data']['input']['plan']['income']===5500,
        'two approvals preserve prior closing balance and prefill next budget');
    $check($s['accounts'][$bank]['start']===9500&&$s['accounts'][$bank]['end']===12000&&$s['totals'][0]['result_cents']===3500
        &&$s['lines']['income']['Kulturveranstaltungen']===[5000,2000]&&$s['lines']['expense']['Künstlerhonorare & Bands']===[1500,0],
        'year, prior categories, separate balances and net income agree');
    $check($s['open']['expense']===800&&$s['totals'][0]['expense_cents']===1500&&$s['accounts'][$cash]['end']===2000,
        'internal transfer moves cash only and January payment does not close December payable early');
    $fields=['source_hash'=>$p['source_hash'],'first'=>'auditor','place'=>'Musterort','explain'=>'Vertraulicher Text',
        'actual_'.$bank=>'120','actual_'.$cash=>'20','plan_next_expense'=>'123','confirm'=>'1'];
    $submit=['decision'=>'submit','version'=>'0']+$fields;
    $no(fn()=>$office->change(2025,['actual_'.$cash=>'9']+$submit),'count discrepancy blocks submission');
    $no(fn()=>$office->change(2025,['first'=>'own-list-foreign']+$submit),'outside examiner rejected');
    $office->change(2025,$submit);
    $no(fn()=>$office->change(2025,$submit),'outdated form cannot overwrite review');
    $no(fn()=>$member->presentation(2025),'unassigned member cannot open review slides');
    $no(fn()=>$member->page(2025),'unpublished report hidden from other members');
    $check(isset($auditor->years()[2025])&&$auditor->page(2025)['state']==='review','assigned examiner opens just this report');
    $check(str_starts_with($auditor->preview(2025,1),'%PDF-'),'examiner can download a marked draft');
    $no(fn()=>$member->preview(2025,1),'unassigned member cannot retrieve draft');
    $no(fn()=>$office->change(2025,$action('approve',1)),'no release without examiner');
    $window=$auditor->page(2025)['data'];
    $check($window['until']-$window['from']===604800,'seven days by default');
    $db->exec("INSERT INTO document_folders (club_id,id,name,scope) VALUES
        ('cash-club','papers','Finanzbelege','finance'),('own-report-foreign','papers','Finanzbelege','finance')");
    foreach(['previous'=>'2024','following'=>'2026','loose'=>'2025','outside'=>'2024','foreign'=>'2025']as$id=>$year){
        $club=$id==='foreign'?'own-report-foreign':'cash-club';
        $db->prepare("INSERT INTO documents(club_id,id,folder_id,title,kind,document_date,scopes,origin,created_at)
            VALUES (?,?,'papers',?,'receipt',?,JSON_ARRAY('finance'),'upload',NOW())")->execute([$club,$id,$id,$year.'-02-01']);
        $db->prepare("INSERT INTO document_files VALUES(?,?,1,'Bon.pdf','application/pdf','Test',SHA2('Test',256),NOW(),NULL,'{}')")->execute([$club,$id]);
    }
    $db->prepare("INSERT INTO document_links VALUES ('cash-club','previous','entry',?),('cash-club','following','entry',?)")->execute([$entry,$entry]);
    $db->exec("INSERT INTO document_files VALUES ('cash-club','loose',2,'Test.pdf','application/pdf','defekt',SHA2('Test',256),NOW(),NULL,'{}');
        INSERT INTO pos_sales VALUES('cash-club','bon','shift','paid','{}',500,500,0,'request','hash','cash-admin',1,'2025-02-01',JSON_OBJECT('created_at','2025-02-01T10:00:00+00:00','issued_vouchers','SYNTHETIC-CODE','tax',JSON_ARRAY()));
        INSERT INTO pos_closings VALUES('cash-club','shift','cash-admin',500,500,0,'',NULL,'{}','2025-02-01')");
    foreach(['previous','following','loose']as$id)
        $check($auditor->evidence(2025,$id.':1')['bytes']==='Test','verified proof '.$id);
    foreach(['loose:2','foreign:1','outside:1']as$file)
        $no(fn()=>$auditor->evidence(2025,$file),'deny proof '.$file);
    $db->beginTransaction();
    try{
        $db->exec("INSERT INTO documents(club_id,id,folder_id,title,kind,document_date,scopes,origin,created_at,state)
            VALUES ('cash-club','legacy:part:7','papers','Original','receipt','2025-12-31',JSON_ARRAY('finance'),'upload',NOW(),'archived');
            INSERT INTO document_files VALUES ('cash-club','legacy:part:7',12,'Alt.pdf','application/pdf','Alt',SHA2('Alt',256),NOW(),NULL,'{}')");
        $check($auditor->evidence(2025,'legacy:part:7:12')['bytes']==='Alt','archived proof preserves colons and exact revision');
        $check($auditor->evidence(2025,'legacy:part:7:12 ')['bytes']==='Alt','legacy trailing space keeps original SQL comparison');
        foreach(['legacy:part:7:012','legacy:part:7:12x','legacy:part:7:13','legacy:part:7','loose']as$bad)
            $no(fn()=>$auditor->evidence(2025,$bad),'reject inexact proof key '.$bad);
        $db->exec("INSERT INTO document_history(club_id,document_id,action,version,happened_at,details)
            VALUES('cash-club','legacy:part:7','trashed',2,NOW(),'{}')");
        $no(fn()=>$auditor->evidence(2025,'legacy:part:7:12'),'trashed archive proof is unavailable');
        $db->exec("INSERT INTO document_history(club_id,document_id,action,version,happened_at,details)
            VALUES('cash-club','legacy:part:7','trash-restored',3,NOW(),'{}')");
        $check($auditor->evidence(2025,'legacy:part:7:12')['bytes']==='Alt','restored proof returns its original revision');
    }finally{$db->rollBack();}
    $db->beginTransaction();
    try{
        $stored=$db->query("SELECT draft FROM treasury_years WHERE club_id='cash-club' AND period=2025")->fetchColumn();
        $review=json_decode($stored,true,32,JSON_THROW_ON_ERROR);
        $review['journal']=str_repeat('ABCD',65536);
        $save=$db->prepare("UPDATE treasury_years SET draft=? WHERE club_id='cash-club' AND period=2025");
        $save->execute([Report::json($review)]);
        $sent=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Bytes_sent'")->fetchColumn(1);
        $before=$sent();
        $check($auditor->evidence(2025,'previous:1')['bytes']==='Test'&&$sent()-$before<100000,
            'single proof avoids transferring the packed journal');
        $check($auditor->page(2025)['data']===$review,'single proof preserves the complete submitted data');
        $no(fn()=>$member->evidence(2025,'previous:1'),'large review still requires assignment');
        $review['checks']['auditor']=['note'=>'Fertig'];
        $save->execute([Report::json($review)]);
        $no(fn()=>$auditor->evidence(2025,'previous:1'),'checked reviewer loses original access');
    }finally{$db->rollBack();}
    $proofs=$auditor->evidence(2025);
    $db->beginTransaction();
    try{
        $db->prepare("INSERT INTO document_links VALUES ('cash-club','previous','entry',?)")->execute([$late]);
        $db->exec("INSERT INTO document_files VALUES ('cash-club','previous',2,'Neu.pdf','application/pdf','Neu',SHA2('Neu',256),NOW(),NULL,'{}')");
        $files=$auditor->evidence(2025)['files'];
        $versions=static fn($id)=>array_map(static fn($file)=>$file['id'].':'.$file['revision'],$files[$id]);
        $check($versions($entry)===['following:1','previous:1','previous:2']
            &&$versions($late)===['previous:1','previous:2']&&$versions('')===['loose:1','loose:2']
            &&$auditor->evidence(2025,'previous:2')['bytes']==='Neu',
            'shared prior proof keeps each revision per entry and separate unlinked originals');
    }finally{$db->rollBack();}
    // The movement indexes are non-unique. Even a voided or cross-year pair
    // must remain a separate line on the selected side of the evidence.
    $db->beginTransaction();
    try{
        $priorId=$db->query("SELECT id FROM finance_transactions WHERE club_id='cash-club' AND booked_on='2024-01-10'")->fetchColumn();
        $addPair=$db->prepare("INSERT INTO finance_internal_movements
            (club_id,id,outgoing_id,incoming_id,cents,reason,request_key,created_by,created_at,voided_at,void_reason)
            VALUES('cash-club',?,?,?,1000,?,?,'cash-admin',NOW(),NOW(),'Korrektur')");
        foreach([['1',$out,$priorId],['2',$priorId,$out],['3',$out,$in]]as[$num,$from,$to])
            $addPair->execute([str_repeat($num,32),$from,$to,'Korrektur '.$num,$key()]);
        $items=$auditor->evidence(2025)['payments'];
        $reasons=static fn($id)=>array_column(array_filter($items,static fn($t)=>$t['id']===$id&&$t['voided_at']!==null),'reason');
        $check($reasons($out)===['Korrektur 1','Korrektur 2','Korrektur 3']&&$reasons($in)===['Korrektur 3']
            &&!in_array($priorId,array_column($items,'id'),true)&&count($items)===count($proofs['payments'])+4,
            'retain each internal movement leg once in evidence across years and voids');
    }finally{$db->rollBack();}
    $check(!str_contains(Report::json($proofs['sales']),'SYNTHETIC-CODE'),'gift codes stay private');
    $check(count($proofs['sales'])===1&&count($proofs['closings'])===1,'POS receipts and shift report');
    // The cash desk stores receipt timestamps as gmdate(DATE_ATOM), closing times as UTC DATETIME.
    $db->beginTransaction();
    try{
        $addSale=$db->prepare("INSERT INTO pos_sales VALUES(?,?,?,'paid','{}',500,500,0,?,'hash','cash-admin',1,?,
            JSON_OBJECT('created_at',?,'tax',JSON_ARRAY()))");
        foreach([
            ['midnight-start','first','2024-12-31 22:45:00','2024-12-31T23:00:00+00:00'],
            ['prior-sale','first','2024-12-31 22:45:00','2024-12-31T22:59:59+00:00'],
            ['last-second','next','2025-12-31 22:30:00','2025-12-31T22:59:59+00:00'],
            ['midnight-end','next','2025-12-31 22:30:00','2025-12-31T23:00:00+00:00'],
            ['summer','open','2025-06-30 20:30:00','2025-06-30T22:30:00+00:00'],
            ['legacy','first','2025-03-01','2024-12-31 22:00:00'],
            ['missing','first','2025-03-01',null],
            ['invalid','open','2025-03-01','2025-02-30T12:00:00Z'],
            ['offset','next','2025-03-01','2026-01-01T01:00:00+02:00'],
        ]as[$id,$station,$cart,$paid])$addSale->execute(['cash-club',$id,$station,$id,$cart,$paid]);
        $addSale->execute(['own-report-foreign','outside-club','first','outside-club','2025-02-01','2025-02-01T12:00:00+00:00']);
        $db->exec("INSERT INTO pos_closings VALUES
            ('cash-club','first','cash-admin',1000,1000,0,'',NULL,'{}','2024-12-31 23:30:00'),
            ('cash-club','next','cash-admin',1000,1000,0,'',NULL,'{}','2025-12-31 23:30:00'),
            ('own-report-foreign','first','cash-admin',500,500,0,'',NULL,'{}','2025-02-01')");
        $yearAudit=$auditor->evidence(2025);
        $paid=array_column($yearAudit['sales'],'paid_at','id');
        $check(array_keys($paid)===['midnight-start','bon','summer','last-second'],'Berlin payment year is half open and club scoped');
        $check($paid['midnight-start']==='2025-01-01 00:00:00 CET'&&$paid['summer']==='2025-07-01 00:30:00 CEST','Berlin winter and summer time');
        $check(array_keys($yearAudit['closings'])===['first','shift']&&$yearAudit['closings']['first']['closed_at']==='2025-01-01 00:30:00 CET','closing after local midnight belongs to January');
        $check(array_column($yearAudit['linkedSales'],'id')===['legacy','prior-sale','missing']&&array_keys($yearAudit['linkedClosings'])===['next'],'linked evidence crosses years once without exposing the next sale');
        $check($yearAudit['linkedSales'][2]['paid_at']===null,'missing payment time never falls back to cart date');
        foreach(['adjustment','transfer']as$type){
            $movement=$proofs['payments'][0]['id'];
            $db->prepare("INSERT INTO pos_closings VALUES ('cash-club',?,'cash-admin',500,500,0,'',?,JSON_OBJECT('transfer',?),'2026-02-01')")
                ->execute([$type,$type==='adjustment'?$movement:null,$type==='transfer'?$movement:null]);
        }
        $linked=$auditor->evidence(2025)['linkedClosings'];
        $check(array_keys($linked)===['next','adjustment','transfer'],'closing linked through either movement');
        // Historical reports unrelated to the year must stay in the database.
        $db->exec("INSERT INTO pos_closings WITH RECURSIVE seq(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM seq WHERE i<100)
            SELECT 'cash-club',CONCAT('old-',i),'cash-admin',0,0,0,'',NULL,
                JSON_OBJECT('groups',JSON_ARRAY(REPEAT('x',8192)),'transfer',CONCAT('old-payment-',i)),'2022-01-01' FROM seq");
        $start=$stats();
        $filtered=$auditor->evidence(2025);
        $end=$stats();
        $check($filtered['closings']===$yearAudit['closings']&&$filtered['linkedClosings']===$linked
            &&$end['Bytes_sent']-$start['Bytes_sent']<200000,'exclude unrelated historical closing reports before transfer');
        // An identical receipt ID in another club must never supply page details.
        $db->exec("INSERT INTO pos_sales WITH RECURSIVE seq(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM seq WHERE i<300)
            SELECT 'cash-club',CONCAT('bulk-',i),'first','paid','{}',500,500,0,CONCAT('bulk-',i),'hash','cash-admin',1,'2025-01-01',
            JSON_OBJECT('created_at','2025-01-01T12:00:00Z','tax',JSON_ARRAY(JSON_OBJECT('label',CONCAT('Artikel ',i),
                'gross',500,'tax',80,'ticket_code',REPEAT('private',150)))) FROM seq;
            INSERT INTO pos_sales VALUES ('own-report-foreign','bulk-1','first','paid','{}',900,900,0,'bulk-1','hash','cash-admin',1,
                '2025-01-01',JSON_OBJECT('created_at','2025-01-01T12:00:00Z','tax',JSON_ARRAY(JSON_OBJECT('label','Fremd'))))");
        $before=$stats();
        $complete=$auditor->evidence(2025);
        $after=$stats();
        $expected=array_merge($complete['sales'],$complete['linkedSales']);
        $seen=[];
        foreach(['1','2','3','4']as$number){
            $start=$stats();
            $slice=$auditor->evidence(2025,null,$number)['receipts'];
            $end=$stats();
            $check($end['Com_select']-$start['Com_select']<=$after['Com_select']-$before['Com_select']+1
                &&$end['Bytes_sent']-$start['Bytes_sent']<($after['Bytes_sent']-$before['Bytes_sent'])*0.7,
                'bounded receipt detail query and transfer on page '.$number);
            array_push($seen,...$slice->visible['sales'],...$slice->visible['linkedSales']);
        }
        $check(count($seen)===307&&$seen===$expected,'paged audit preserves every original and linked receipt in order');
        $check($seen[1]['lines']==[['tax'=>80,'gross'=>500,'label'=>'Artikel 1']],'same-club financial fields only');
    }finally{$db->rollBack();}
    // Exercise the real open-shift refund. Pin only synthetic fixture times.
    $event=$key();
    $db->prepare("INSERT INTO event_voucher_events(club_id,id,source_id,title,starts_at,location)
        VALUES('cash-club',?,'cash-year','Test','2024-12-31T20:00:00Z','Saal')")->execute([$event]);
    $register=new \Kulturhus\Native\Pos\Register($db,'cash-admin');
    $product=$register->saveProduct(['label'=>'Test','price'=>'3.00','color'=>'#225544','sphere'=>'wirtschaftlich']);
    $open=$register->open($event,$cash,0);
    $cart=$register->cart($open,[['id'=>$product,'quantity'=>1]],0,$key());
    $register->tender($cart['id'],$cart['version'],300,'',0,300);
    $saleId=$cart['id'];
    $db->prepare("UPDATE pos_sales SET created_at='2024-12-31 22:40:00',
        receipt_json=JSON_SET(receipt_json,'$.created_at','2024-12-31T22:50:00+00:00')
        WHERE club_id='cash-club' AND id=?")->execute([$saleId]);
    $receipt=$register->receipt($saleId);
    $check($register->refund($saleId,'Jahreswechsel')['state']==='confirmed','January refund confirmed in open shift');
    $no(fn()=>$register->refund($saleId,'Wiederholung'),'refund cannot be repeated');
    $db->prepare("UPDATE audit_events SET happened_at='2024-12-31T23:10:00+00:00'
        WHERE club_id='cash-club' AND action='pos.refund.confirmed' AND object_id=?")->execute([$saleId]);
    $january=$auditor->evidence(2025);
    $check($register->receipt($saleId)===$receipt&&$january['payments']===$proofs['payments']
        &&$january['sales']===$proofs['sales'],'original receipt unchanged and no second payment or sale in January');
    $check(array_column($january['linkedSales'],'id')===[$saleId]
        &&$january['linkedSales'][0]['paid_at']==='2024-12-31 23:50:00 CET'
        &&$january['linkedSales'][0]['refunded_at']==='2025-01-01 00:10:00 CET','January audit links December receipt once by confirmation date');
    $check(count($proofs['files'][$entry])===2,'linked documents for the payment');
    $db->beginTransaction();
    try{
        $addEvent=$db->prepare("INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at)
            VALUES(?,'cash-admin','pos.refund.confirmed',?,1,?)");
        $db->prepare("INSERT INTO pos_refunds VALUES('own-report-foreign',?,'confirmed','Test','foreign',NULL,'2025-01-01')")->execute([$saleId]);
        $addEvent->execute(['own-report-foreign',$saleId,'2025-07-01T12:00:00Z']);
        $addEvent->execute(['cash-club',$saleId,'2025-02-30T12:00:00Z']);
        $addEvent->execute(['cash-club',$saleId,'2026-01-01T00:00:00+01:00']);
        $check($auditor->evidence(2025)['linkedSales']===$january['linkedSales'],'ignore foreign, malformed and next-year confirmations');
        $addEvent->execute(['cash-club',$saleId,'2026-01-01T00:05:00+02:00']);
        $addEvent->execute(['cash-club',$saleId,'2025-01-01T25:00:00Z']);
        $linked=$auditor->evidence(2025)['linkedSales'];
        $check(array_column($linked,'id')===[$saleId]&&$linked[0]['refunded_at']==='2025-12-31 23:05:00 CET'
            &&!isset($linked[0]['refund_times']),'last valid confirmation in audit order links once across UTC offsets');
        $db->exec("INSERT INTO pos_sales WITH RECURSIVE seq(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM seq WHERE i<1000)
            SELECT 'cash-club',CONCAT('old-refund-',i),'prior','refunded','{}',300,300,0,CONCAT('old-refund-',i),'hash','cash-admin',1,
                '2021-02-01',JSON_OBJECT('created_at','2021-02-01T00:00:00Z') FROM seq;
            INSERT INTO pos_refunds SELECT club_id,id,'confirmed','Test','cash-admin',NULL,'2021-02-01' FROM pos_sales
                WHERE club_id='cash-club' AND id LIKE 'old-refund-%';
            INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at)
                SELECT club_id,'cash-admin','pos.refund.confirmed',id,1,'2021-02-01T10:00:00Z' FROM pos_sales
                WHERE club_id='cash-club' AND id LIKE 'old-refund-%'");
        $start=$stats();
        $filtered=$auditor->evidence(2025);
        $end=$stats();
        $check($filtered['linkedSales']===$linked&&$filtered['sales']===$january['sales']
            &&$end['Bytes_sent']-$start['Bytes_sent']<80000,'historical refunds stay out of the year transfer');
        foreach(['from'=>time()+60,'until'=>time()]as$field=>$instant){
            $db->prepare("UPDATE treasury_years SET draft=JSON_SET(draft,'$.$field',CAST(? AS SIGNED)) WHERE club_id='cash-club' AND period=2025")->execute([$instant]);
            $no(fn()=>$auditor->evidence(2025,'previous:1'),'direct link blocked at '.$field);
            $no(fn()=>$auditor->preview(2025,1),'draft blocked at '.$field);
            $db->prepare("UPDATE treasury_years SET draft=? WHERE club_id='cash-club' AND period=2025")->execute([Report::json($window)]);
        }
    }finally{$db->rollBack();}
    $audit=$auditor->evidence(2025);
    $check(count($audit['payments'])>=4&&count($audit['entries'])>=3,'audit payments and open entries');
    $office->change(2025,$action('reopen',1));
    $office->change(2025,$action('submit',2)+$fields);
    $office->change(2025,$record(3));
    $office->change(2025,$action('approve',4));
    $pdf=$office->pdf(2025,5,false);
    $check(str_starts_with($pdf,'%PDF-')&&strlen($pdf)>10000,'signed edition retains real PDF');
    $no(fn()=>$member->preview(2025,5),'published or approved year cannot be opened as an internal draft');
    $no(fn()=>$member->pdf(2025,5,true),'release is separate from publication');
    $office->change(2025,$action('publish',5));
    $copy=$member->page(2025)['data'];
    $check($member->presentation(2025)===$copy && $office->presentation(2025)===$copy,
        'presentation from office and portal contains exactly the public fields');
    $check(!preg_match('/Vertraulicher|Privatbezeichnung|Prüfperson|Zahlende Person|cash-admin/',Report::json($copy))
        &&$member->pdf(2025,5,false)!==$pdf&&$member->pdf(2025,5,false)===$office->pdf(2025,5,true),
        'member receives only redacted projection and member PDF');
    $no(fn()=>(new Books($db,'own-list-foreign'))->pdf(2025,5,false),'foreign club cannot download original');
    $office->change(2025,$action('hide',6));
    $no(fn()=>$member->page(2025),'withdrawal blocks future portal access');
    $office->change(2025,$action('reopen',7));
    $check($office->pdf(2025,5,false)===$pdf,'correction does not rewrite a signed original');
    $office->change(2025,$action('submit',8)+$fields);
    $office->change(2025,$record(9));
    $f->createTransaction(['account'=>$bank,'booked_on'=>'2025-07-01','direction'=>'income','amount'=>'14','description'=>'Nachtrag'],$key());
    $no(fn()=>$office->change(2025,$action('approve',10)),'late payment changes the source and blocks approval');
    $check($office->page(2025)['changed']&&$office->pdf(2025,5,false)===$pdf,'stale review visibly flagged and prior archive immutable');
    $f->createTransaction(['account'=>$bank,'booked_on'=>'2024-12-30','direction'=>'income','amount'=>'1','description'=>'Vorjahr'],$key());
    $changed=$office->page(2025)['data'];
    $office->change(2025,$action('reopen',10));
    $current=$office->page(2025)['data']['source'];
    $check(!$changed['source']['carry_issue']&&$current['carry_issue']
        &&str_contains(implode(' ',Report::issues($current,$changed['input'])),'Vorjahresabschluss'),
        'real discrepancy in existing account still blocks review after January opening');
    // Synthetic binary payload only. No image is sent to the renderer.
    $assetId=str_repeat('a',32);
    $db->exec("INSERT INTO club_settings VALUES('cash-club','paper',JSON_OBJECT('logo','$assetId'),1,'2026-01-01');
        INSERT INTO settings_assets SELECT 'cash-club','$assetId','image/png',payload,SHA2(payload,256)
        FROM (SELECT REPEAT(UNHEX('0001ffab'),131072) payload) s");
    $check($office->page(2024)['data']['source']['logo']===null,'changing the logo leaves the signed previous year untouched');
    $before=$stats();
    $source=$office->page(2025)['data']['source'];
    $check($stats()['Bytes_sent']-$before['Bytes_sent']<65000,'annual totals verify a 512 KiB logo without transferring the image');
    $asset=(new \Kulturhus\Native\Treasury\Figures($db,'cash-club','cash-admin'))->logo();
    $check(strlen($asset['bytes'])===524288 && hash('sha256',$asset['bytes'])===$source['logo'],'PDF generation receives the complete verified image');
    $check($source['logo']===hash('sha256',str_repeat(hex2bin('0001ffab'),131072)),'report binds the exact binary logo');
    $db->exec("UPDATE settings_assets SET bytes='changed' WHERE club_id='cash-club' AND id='$assetId'");
    $no(fn()=>$office->page(2025),'corrupt logo cannot enter the report');
    $db->exec("UPDATE settings_assets SET sha256=SHA2(bytes,256) WHERE club_id='cash-club' AND id='$assetId';
         INSERT INTO settings_revisions VALUES('cash-club','paper',1,JSON_OBJECT('signature','$assetId'),'cash-admin','2025-01-01')");
    $no(fn()=>$office->page(2025),'historic board signature cannot enter the report as a logo');
    $db->exec("DELETE FROM club_settings WHERE club_id='cash-club' AND section='paper'");
})();


(static function()use($db,$key,$check){
    $db->exec("INSERT INTO clubs VALUES('later-club','Testverein');
        INSERT INTO contacts(id,club_id,kind,name) VALUES ('later-contact','later-club','person','Prüfperson');
        INSERT INTO actors(id,club_id,role,is_superuser,contact_id) VALUES('later-admin','later-club','member',1,NULL),
        ('later-office','later-club','treasurer',0,NULL),
        ('later-auditor','later-club','member',0,'later-contact');
        INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on) VALUES
        ('later-check','later-club','later-contact','201','aktiv','2020-01-01')");
    $office=new Books($db,'later-office');
    $auditor=new Books($db,'later-auditor',true);
    $f=new Finance($db,'later-office');
    $cash=$f->createAccount('Vereinskasse','cash','10','2024-01-01');
    $bank=$f->createAccount('Girokonto','offline','75','2024-01-01');
    $entry=$f->createEntry(['kind'=>'income','description'=>'Intern','counterparty'=>'Zahlende Person','amount'=>'20','category'=>'culture','document_date'=>'2024-01-10','due_date'=>'2024-01-10'],$key());
    $f->recordPayment($entry,1,$bank,'2024-01-10');
    $db->exec("INSERT INTO document_folders(club_id,id,name,scope) VALUES ('later-club','folder','Originale','finance');
        INSERT INTO documents(club_id,id,folder_id,title,kind,document_date,scopes,origin,created_at)
            VALUES ('later-club','original','folder','Beleg','receipt','2024-01-10',JSON_ARRAY('finance'),'upload',NOW());
        INSERT INTO document_files VALUES ('later-club','original',1,'Original.pdf','application/pdf','Version 1',SHA2('Version 1',256),NOW(),NULL,'{}')");
    $db->prepare("INSERT INTO document_links VALUES ('later-club','original','entry',?)")->execute([$entry]);
    $office->change(2024,['source_hash'=>$office->page(2024)['source_hash'],'first'=>'later-auditor','actual_'.$bank=>'95','actual_'.$cash=>'10','place'=>'Musterort','plan_next_income'=>'55','decision'=>'submit','version'=>'0','confirm'=>'1']);
    $original=$office->page(2024)['data'];
    $new=$f->createTransaction(['account'=>$bank,'booked_on'=>'2024-11-30','direction'=>'income','amount'=>'7.25','description'=>'Nach Einreichung'],$key());
    $db->exec("INSERT INTO document_files VALUES ('later-club','original',2,'Original.pdf','application/pdf','Version 2',SHA2('Version 2',256),NOW(),NULL,'{}')");
    $a=$auditor->workspace(2024,'1');
    $o=$office->workspace(2024,'1');
    $check($a['journal']===$o['journal']&&$a['page']['data']===$original&&$o['page']['data']===$original
        &&$original['source']['accounts'][$bank]['end']===9500,'both roles retain the same submitted 95 euro account and original');
    $frozen=$a['journal']['submitted'];$live=$a['journal']['current'];
    $historic=$frozen;
    unset($historic[0]['source'],$historic[0]['bank_proved_cents']);
    $check(!\Kulturhus\Native\Treasury\Journal::changed($historic,$frozen)
        &&\Kulturhus\Native\Treasury\Journal::changed($historic,$live),
        'missing historical proof is unknown while a later payment is a change');
    $changedProof=$frozen;
    $changedProof[0]['bank_proved_cents']=1000;
    $changedProof[0]['source']='bank_partial_reconciled';
    $check(\Kulturhus\Native\Treasury\Journal::changed($frozen,$changedProof)
        &&!\Kulturhus\Native\Treasury\Journal::changed($historic,$changedProof),
        'only a saved bank proof establishes a later proof change');
    $check(count($frozen)===1&&$frozen[0]['receipts'][0]['id']===$entry&&$frozen[0]['receipts'][0]['paid']===2000
        &&count($live)===2&&$live[1]['id']===$new&&$live[1]['cents']===725,'later payment only in current ledger, submitted receipt retained');
    $check(array_column($frozen[0]['receipts'][0]['originals'],'revision')===[1]
        &&array_column($live[0]['receipts'][0]['originals'],'revision')===[1,2]
        &&$auditor->evidence(2024,'original:1')['bytes']==='Version 1','original receipt version pinned despite later upload');
    // Older invoices included by a payment, with unrelated next-year entries.
    // Two payments per invoice must not duplicate receipts or accounting lines.
    $db->beginTransaction();
    try{
        $db->exec("INSERT INTO finance_entries(id,club_id,number,kind,description,counterparty,amount_cents,document_date,due_date,status,category,request_key,display_number)
            WITH RECURSIVE seq(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM seq WHERE i<600)
            SELECT CONCAT('carry-',i),'later-club',1000+i,'income','Jahreswechsel','Testperson',200,
                IF(i<=200,'2023-12-31','2025-01-01'),'2025-01-01','open','general',CONCAT('carry-',i),CONCAT('ALT-',i) FROM seq");
        $db->prepare("INSERT INTO finance_transactions(id,club_id,account_id,booked_on,counterparty,description,cents,source,request_key,fingerprint)
            WITH RECURSIVE seq(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM seq WHERE i<400)
            SELECT CONCAT('paid-',i),'later-club',?,'2024-03-01','Testperson','Teilbetrag',100,'manual',CONCAT('paid-',i),SHA2(i,256) FROM seq")
            ->execute([$bank]);
        $db->exec("INSERT INTO finance_allocations(id,club_id,transaction_id,entry_id,cents,request_key)
            WITH RECURSIVE seq(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM seq WHERE i<400)
            SELECT CONCAT('part-',i),'later-club',CONCAT('paid-',i),CONCAT('carry-',CEIL(i/2)),100,CONCAT('part-',i) FROM seq");
        $scans=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Handler_read_rnd_next'")->fetchColumn(1);
        $start=$scans();
        $cross=$auditor->workspace(2024,'1');
        $cost=$scans()-$start;
        $entries=$cross['audit']['entries'];
        $check(count($entries)===201&&isset($entries[$entry],$entries['carry-1'],$entries['carry-200'])
            &&!isset($entries['carry-201'])&&$cross['journal']['submitted']===$frozen
            &&count($cross['journal']['current'])===count($live)+400,'cross-year split payments keep only relevant entries and exact frozen journal');
        $check($cost<100000,'annual review avoids one full allocation scan per unrelated entry');
        $db->exec("INSERT INTO documents(club_id,id,folder_id,title,kind,document_date,scopes,origin,created_at)
                VALUES ('later-club','prior','folder','Rechnung','receipt','2023-12-31',JSON_ARRAY('finance'),'upload',NOW());
            INSERT INTO document_files VALUES ('later-club','prior',1,'Alt.pdf','application/pdf','Alt',SHA2('Alt',256),NOW(),NULL,'{}');
            INSERT INTO document_sources SELECT club_id,'entry',id,description,document_date,'finance','folder',1 FROM finance_entries
                WHERE club_id='later-club' AND id IN ('carry-200','carry-201');
            INSERT INTO document_links VALUES ('later-club','prior','entry','carry-201')");
        try{$auditor->evidence(2024,'prior:1');throw new RuntimeException('unrelated future entry');}
        catch(DomainException $ex){$check($ex->getCode()===403,'future entry cannot admit an older proof');}
        $db->exec("INSERT INTO document_links VALUES ('later-club','prior','entry','carry-200')");
        $start=$scans();
        $check($auditor->evidence(2024,'prior:1')['bytes']==='Alt'&&$scans()-$start<400,
            'single proof follows split payments without scanning unrelated movements');
    }finally{$db->rollBack();}
    $check($auditor->workspace(2024,'1')['journal']===$a['journal'],'rolled-back journal and source receipts are exact');
    $select=static fn($rows,$filters)=>\Kulturhus\Native\Treasury\Journal::filter($rows,$original['source']['accounts'],2024,$filters);
    $query=['account'=>$bank,'bank_amount'=>'7,25','bank_direction'=>'income','assignment'=>'open','bank_q'=>'Einreichung','bank_from'=>'2024-11-30','bank_to'=>'2024-11-30'];
    $check($select($live,$query)['total']===1&&$select($frozen,$query)['total']===0,'account date direction amount search and status use selected basis');
    foreach([['account'=>'other'],['bank_from'=>'0'],['bank_from'=>'2023-01-01'],['bank_to'=>'2025-01-01'],['assignment'=>['open']]] as $bad){
        try{$select($live,$bad);throw new RuntimeException('Invalid filter accepted');}catch(DomainException){$check(true,'reject outside or malformed review filter');}
    }
    $check(!isset(Report::member($original)['journal']),'no payment journal in the member presentation');
    $invalid=$original;$invalid['journal'].='A';
    try{\Kulturhus\Native\Treasury\Journal::submitted($invalid);throw new RuntimeException('Invalid basis accepted');}
    catch(DomainException){$check(true,'journal bound by original review digest');}
})();
