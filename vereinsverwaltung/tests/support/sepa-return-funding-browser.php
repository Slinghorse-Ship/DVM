<?php declare(strict_types=1);
require_once __DIR__.'/free-list-interface-browser-fixture.php';
$profiles=[];$browserCases=[];$selected=getenv('DVM_SEPA_RETURN_FUNDING_CASE');$indices=$selected===false?range(0,7):array_map('intval',explode(',',$selected));if(array_diff($indices,range(0,7)))throw new RuntimeException('Known actual returned-debit financial browser profiles required.');
foreach($indices as$index){$app=$index<4?'front':'direct';$js=$index%4<2;$locale=$index%2===0?'de':'en';$name=$app.'-'.($js?'js':'nojs').'-'.$locale;$profiles[]=compact('index','name','app','js','locale');$browserCases[]=['name'=>$name,'account'=>$fixture['account']]+ownSepaReturnFundingCase($db,$fixture,'browser-'.$name);}
$browser=ownFreeListInterfaceBrowser($db,['profiles'=>$profiles,'cases'=>$browserCases]);$bankHash=hash_file('sha256',$fixture['path']);$protected=array_values(array_diff($tables,['finance_entries','finance_transactions','finance_allocation_funding','finance_partial_returns','finance_partial_return_items','sepa_order_items','sepa_return_records','native_settings_requests','audit_events','native_auth_sessions','native_auth_limits','native_language_preferences','donation_preparation_status']));$before=ownOriginalDatabaseHash($db,$protected);$oldEntries=$db->query('SELECT * FROM finance_entries ORDER BY id')->fetchAll();$oldMoney=$db->query('SELECT * FROM finance_transactions ORDER BY id')->fetchAll();

$historyTable=\Kulturhus\Verein\NativeDebitReturnHistory::TABLE;
if(!in_array($historyTable,$protected,true))throw new RuntimeException('Missing protected return history');
$readEvents=static fn():array=>$db->query("SELECT * FROM $historyTable ORDER BY club_id,id")->fetchAll(PDO::FETCH_ASSOC);
$originalEvents=$readEvents();
// Compare complete rows by their compound key, independently of the browser's insert order.
$exactEvents=static function(array $actual,array $expected):bool{
    $index=static function(array $rows):array{
        $map=[];
        foreach($rows as $row)$map[serialize([$row['club_id'],$row['id']])]=$row;
        ksort($map);
        return $map;
    };
    return count($actual)===count($expected)&&count($index($actual))===count($actual)&&$index($actual)===$index($expected);
};
try{$p=proc_open(['node',dirname(__DIR__).'/sepa-return-funding-browser.mjs'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$pipes);if(!is_resource($p))throw new RuntimeException('Actual returned-debit financial browser required.');fwrite($pipes[0],json_encode($browser['input'],JSON_THROW_ON_ERROR));fclose($pipes[0]);$check(proc_close($p)===0,'actual returned-debit financial browser passes both original application dispatchers');
    $expected=$originalEvents;
    $added=[];
    foreach($browserCases as $c){
        $event=\Kulturhus\Verein\NativeDebitReturnHistory::latest($db,$fixture['club'],$c['item']);
        $q=$db->prepare('SELECT id FROM finance_partial_returns WHERE club_id=? AND counter_id=? AND voided_at IS NULL');
        $q->execute([$fixture['club'],$c['counter']]);
        $financial=$q->fetchAll(PDO::FETCH_COLUMN);
        $check($event&&$event['kind']==='return'&&(int)$event['ordinal']===1
            &&$event['item_id']===$c['item']&&$event['order_id']===$c['order']
            &&$event['counter_id']===$c['counter']&&$financial===[$event['financial_id']],
            'one original return event links the order, item, counter and financial outcome for '.$c['name']);
        $added[]=$event['id'];
        unset($event['request'],$event['review'],$event['result'],$event['record']);
        $expected[]=$event;
    }
    $actual=$readEvents();
    $check($exactEvents($actual,$expected),'all earlier return rows are identical with exactly one new event per case despite replay');
    $changed=$actual;
    $changed[0]['created_by'].='-changed';
    $check(!$exactEvents($changed,$expected)&&!$exactEvents([...$actual,$actual[0]],$expected),
        'return evidence rejects mutation and excess events');
    // Keep the whole original comparison, including invisible columns and schema.
    // Only the individually verified new events may be absent from the before image.
    $marks=implode(',',array_fill(0,count($added),'?'));
    $filter=static fn(string $table):array=>$table===$historyTable
        ?[" WHERE NOT (club_id=? AND id IN ($marks))",[$fixture['club'],...$added]]:['',[]];
    $check($before===ownOriginalDatabaseHash($db,$protected,$filter),'actual native financial browser preserves every whole original allocation account member mandate private file and original bank order');foreach($browserCases as$c){$current=$f->entry($c['entry']);$q=$db->prepare('SELECT id FROM finance_partial_returns WHERE club_id=? AND counter_id=? AND voided_at IS NULL');$q->execute([$fixture['club'],$c['counter']]);$id=$q->fetchColumn();$check($current['allocated_cents']===0&&$current['remaining_cents']===10000&&$f->transactionDetail($c['counter'])['remaining_cents']===0&&$service->get($c['order'])['items'][0]['state']==='returned'&&$id&&$f->partialReturnOriginal($c['counter'],$id)['request']['native_debit']['item_id']===$c['item'],'actual native financial browser retains the exact jointly classified100 return and payable original demand');}$check(hash_file('sha256',$fixture['path'])===$bankHash,'actual native financial browser retains its original installed bank key');}
finally{foreach($browser['servers']as[$server,$log]){proc_terminate($server);proc_close($server);fclose($log);}}
