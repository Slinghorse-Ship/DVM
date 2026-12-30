<?php declare(strict_types=1);
use Kulturhus\Native\Treasury\{Books,Journal,Report};
use Kulturhus\Verein\{BankEvidence,BankImport,Finance};
require_once dirname(__DIR__,2).'/src/Web/View.php';

(static function()use($db,$check,$deny){
    ownBankGroupDatabase($db);
    $db->exec("INSERT INTO clubs VALUES('proof-club','Nachweisverein');
        INSERT INTO contacts(id,club_id,kind,name) VALUES ('proof-contact','proof-club','person','Prüfperson');
        INSERT INTO actors(id,club_id,role,is_superuser,contact_id) VALUES
        ('proof-admin','proof-club','member',1,NULL),('proof-office','proof-club','treasurer',0,NULL),
        ('proof-reader','proof-club','member',0,'proof-contact');
        INSERT INTO memberships(id,club_id,contact_id,member_number,status,starts_on) VALUES
        ('proof-check','proof-club','proof-contact','201','aktiv','2020-01-01')");
    $case=ownBankShareCase($db,'proof-admin','review150','income');
    $id=$case['transactions'][0];$bank=$case['bank'];
    $office=new Books($db,'proof-office');
    $reader=new Books($db,'proof-reader',true);
    $f=new Finance($db,'proof-office');
    $import=new BankImport($db,'proof-admin');
    $attach=static function(string $amount)use($db,$case,$import,$id,$deny){
        $record=ownBankGroupObserve($db,'proof-admin',$case,'bank'.$amount,'2026-01-20',Finance::cents($amount))['record'];
        $parts=[$id=>$amount];$reason='Own bank proof '.$amount;
        $review=$import->sharePreview($record,$parts,$reason);
        $deny(fn()=>(new BankImport($db,'proof-reader'))->decideShares($record,1,$parts,$reason,'',$review['hash'],true),
            'assigned reviewer cannot write a real pending bank proof '.$amount);
        $import->decideShares($record,1,$parts,$reason,'',$review['hash'],true);
    };
    $render=static function(array $workspace,bool $portal,string $mode)use($bank):string{
        $base=($portal?Books::PORTAL:Books::OFFICE)+['year'=>2025];
        $query=['journal'=>$mode,'account'=>$bank];
        $s=$workspace['page']['data']['source'];$audit=$workspace['audit'];$journal=$workspace['journal'];
        ob_start();
        try{require dirname(__DIR__,2).'/native/Treasury/review-journal.php';return ob_get_contents();}
        finally{ob_end_clean();}
    };
    $original=ownOriginalDatabaseHash($db,['finance_transactions','finance_entries','finance_allocations']);
    $attach('100');
    $office->change(2025,['source_hash'=>$office->page(2025)['source_hash'],'first'=>'proof-reader',
        'actual_'.$bank=>'1150','place'=>'Musterort','plan_next_income'=>'55','decision'=>'submit','version'=>'0','confirm'=>'1']);
    $saved=$office->page(2025)['data'];
    $frozen=Journal::submitted($saved);
    $check(count($frozen)===1&&$frozen[0]['id']===$id&&$frozen[0]['source']==='bank_partial_reconciled'
        &&$frozen[0]['bank_proved_cents']===10000,'submitted partial proof contains only the assigned club transaction');
    foreach([10000,15000] as $amount){
        if($amount===15000)$attach('50');
        $normal=$f->transactionsPage(['account'=>$bank])['rows'][0];
        $a=$reader->workspace(2025,'1');$o=$office->workspace(2025,'1');
        $check($a['journal']===$o['journal']&&$a['journal']['submitted']===$frozen&&$saved===$a['page']['data']
            &&$o['page']['data']===$saved&&$a['journal']['current'][0]['source']===$normal['source']
            &&$normal['bank_proved_cents']===$amount&&$a['journal']['current'][0]['bank_proved_cents']===$amount,
            'same bank evidence in office and assigned review with frozen original '.$amount);
        foreach([$o,$a] as $portal=>$state){
            foreach(['current','submitted'] as $mode){
                $html=$render($state,(bool)$portal,$mode);
                $partial=$amount===10000||$mode==='submitted';
                $check(substr_count($html,'data-bank-proof-partial')===(int)$partial
                    &&str_contains($html,'Banknachweis teilweise · 100,00 € / 150,00 €')===$partial
                    &&str_contains($html,'data-review-change')===($amount===15000)
                    &&!str_contains($html,'method="post"'),'rendered read-only proof '.$portal.' '.$mode.' '.$amount);
            }
        }
    }
    $legacy=$saved;$rows=$frozen;
    unset($rows[0]['source'],$rows[0]['bank_proved_cents'],$legacy['basis']);
    $legacy['journal']=Journal::pack($rows);$legacy['basis']=Report::hash($legacy);
    $a['journal']['submitted']=Journal::submitted($legacy);
    $html=$render($a,true,'submitted');
    $check(str_contains($html,'data-review-proof-unknown')&&!str_contains($html,'data-bank-proof-partial'),
        'old submitted journal explicitly lacks stored proof without backdating');
    $deny(fn()=>new Books($db,'proof-reader'),'assigned reviewer has no standing finance role');
    $check(hash_equals($original,ownOriginalDatabaseHash($db,['finance_transactions','finance_entries','finance_allocations'])),
        'bank evidence and both reviews preserve all original ledger rows');
    // Place the validated payment just beyond the 200-row evidence boundary.
    $db->prepare("INSERT INTO finance_transactions(id,club_id,account_id,booked_on,description,cents,source,request_key,fingerprint)
        WITH RECURSIVE seq(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM seq WHERE n<200)
        SELECT LPAD(n,32,'0'),'proof-club',?,'2025-11-01','Other movement',100,'manual',LPAD(n,32,'0'),SHA2(n,256) FROM seq")->execute([$bank]);
    // Match real annual volume on both sides of the join. An empty allocation table
    // cannot expose a club-wide scan repeated for every payment.
    $db->exec("INSERT INTO finance_entries(id,club_id,number,kind,description,amount_cents,document_date,due_date,paid_on,account_id,status,category,request_key,display_number)
        SELECT id,club_id,1000+CAST(id AS UNSIGNED),'income',description,cents,booked_on,booked_on,booked_on,account_id,'paid','general',id,CONCAT('B',CAST(id AS UNSIGNED))
        FROM finance_transactions WHERE club_id='proof-club' AND booked_on='2025-11-01';
        INSERT INTO finance_allocations(id,club_id,transaction_id,entry_id,cents,request_key)
        SELECT id,club_id,id,id,cents,id FROM finance_transactions WHERE club_id='proof-club' AND booked_on='2025-11-01';
        INSERT INTO finance_allocations(id,club_id,transaction_id,entry_id,cents,request_key,voided_at,void_reason)
        VALUES ('voided','proof-club',LPAD(1,32,'0'),LPAD(1,32,'0'),40,'voided','2025-12-31','Test');
        INSERT INTO finance_transactions(id,club_id,account_id,booked_on,description,cents,source,reversal_of,request_key,fingerprint)
        SELECT 'counter',club_id,account_id,'2026-01-01','Reversal',-cents,'reversal',id,'counter',SHA2('counter',256)
        FROM finance_transactions WHERE club_id='proof-club' AND id=LPAD(1,32,'0')");
    $stat=static fn()=>$db->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_select','Bytes_sent','Rows_sent','Handler_read_next')")->fetchAll(PDO::FETCH_KEY_PAIR);
    $before=$stat();
    $facts=(new \Kulturhus\Native\Treasury\Evidence($db,'proof-club',2025))->movements();
    $rows=$facts['payments'];
    $after=$stat();
    $check(isset($before['Handler_read_next'],$after['Handler_read_next'])&&$after['Handler_read_next']-$before['Handler_read_next']<10000,
        'annual links avoid a club scan per payment');
    $check(count($facts['links'])===201&&array_sum(array_map('count',$facts['links']))===201,
        'all active payment links survive and the voided allocation stays excluded');
    foreach($rows as $row){
        $link=$facts['links'][$row['id']][0];
        if($link['entry_id']!==($row['id']===$id?$case['entries'][0]:$row['id'])
            ||(int)$link['cents']!==(int)$row['cents'])throw new RuntimeException('Wrong annual payment link');
    }
    $next=Journal::capture((new \Kulturhus\Native\Treasury\Evidence($db,'proof-club',2026))->movements());
    $check(count($next)===1&&$next[0]['id']==='counter'&&count($next[0]['receipts'])===1
        &&$next[0]['receipts'][0]['id']===str_pad('1',32,'0',STR_PAD_LEFT)
        &&$next[0]['receipts'][0]['paid']===-100,'January reversal retains exactly its prior-year receipt with opposite sign');
    $check(count($rows)===201&&$rows[200]['id']===$id&&$rows[200]['bank_proved_cents']===15000
        &&array_sum(array_column($rows,'bank_proved_cents'))===15000,'annual ledger verifies the last payment beyond 200 rows exactly once');
    $batch=BankEvidence::annotate($db,'proof-club',$rows);
    $check(count($batch)===201&&$batch[200]['bank_proved_cents']===15000
        &&array_sum(array_column($batch,'bank_proved_cents'))===15000,'validated bank evidence crosses the 200 row batch limit');
    echo 'Annual movements 201 '.json_encode(array_combine(array_keys($after),array_map(static fn($v,$b)=>$v-$b,$after,$before)))."\n";

    // The January reversal reopens only the original 1 EUR. A separate
    // December receipt has a 2 EUR balance until its second payment in January.
    $db->exec("INSERT INTO finance_entries(id,club_id,number,kind,description,amount_cents,document_date,due_date,status,category,request_key,display_number)
        VALUES ('split','proof-club',1301,'income','Split',300,'2025-12-31','2026-01-01','open','general','split','B1301'),
               ('unpaid','proof-club',1302,'expense','Unpaid',450,'2026-01-01','2026-01-01','open','general','unpaid','B1302')");
    $movement=$db->prepare("INSERT INTO finance_transactions(id,club_id,account_id,booked_on,description,cents,source,request_key,fingerprint)
        VALUES (?,'proof-club',?,?,'Split',?,'manual',?,SHA2(?,256))");
    $portion=$db->prepare("INSERT INTO finance_allocations(id,club_id,transaction_id,entry_id,cents,request_key)
        VALUES (?,'proof-club',?,'split',?,?)");
    foreach([['dec','2025-12-31',100],['jan','2026-01-01',200]] as [$key,$date,$amount]){
        $movement->execute([$key,$bank,$date,$amount,$key,$key]);
        $portion->execute([$key,$key,$amount,$key]);
    }
    $figures=new \Kulturhus\Native\Treasury\Figures($db,'proof-club','proof-office');
    $category=Finance::CATEGORIES['general'];
    $start=$stat();
    $dec=$figures->read(2025);
    $jan=$figures->read(2026);
    $end=$stat();
    $check($dec['lines']['income'][$category]===[35100,0]&&$jan['lines']['income'][$category]===[100,35100],
        'annual categories retain prior-year amounts and net January reversals against current receipts');
    $check($dec['open']['income']===200&&$dec['open']['expense']===0
        &&$jan['open']['income']===100&&$jan['open']['expense']===450,
        'year-end open items include only the remaining portions and documents at the cutoff');
    $check($dec['accounts'][$bank]['end']===135100&&$jan['accounts'][$bank]['start']===135100
        &&$jan['accounts'][$bank]['end']===135200,'closing and opening account totals agree across the reversal');
    $check($end['Handler_read_next']-$start['Handler_read_next']<20000,
        'annual categories and outstanding amounts avoid repeated club-wide payment scans');
    $check($reader->page(2025)['data']===$saved,'later allocations and the January reversal leave the submitted original intact');
})();
