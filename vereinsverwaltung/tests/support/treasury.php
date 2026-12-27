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
    $f->linkInternalMovement($out,1,$in,1,'10','Eigene Umbuchung',$key());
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
        'actual_'.$bank=>'95','place'=>'Musterort','plan_next_income'=>'55'];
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
    $competing=new Books($race,'auditor',true);
    $no(fn()=>$competing->change(2024,$action('check',1)),'concurrent membership end prevents confirmation');
    $check($change->fired&&!$race->inTransaction()&&(int)$db->query("SELECT version FROM treasury_years WHERE club_id='cash-club' AND period=2024")->fetchColumn()===1,
        'interrupted review leaves the version untouched and releases the annual lock');
    $db->exec("UPDATE memberships SET status='aktiv',ends_on=NULL WHERE club_id='cash-club' AND id='check'");
    $auditor->change(2024,$action('check',1));
    $no(fn()=>$office->change(2024,$action('approve',2)),'one confirmation cannot release a two-person review');
    $no(fn()=>$member->change(2024,$action('check',1)),'concurrent second review requires current version');
    $member->change(2024,$action('check',2));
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
    $auditor->change(2025,$action('return',1)+['note'=>'Bitte prüfen']);
    $check($office->page(2025)['data']['feedback']['note']==='Bitte prüfen','returned year preserves feedback');
    $office->change(2025,$action('submit',2)+$fields);
    $auditor->change(2025,$action('check',3));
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
    $auditor->change(2025,$action('check',9));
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
