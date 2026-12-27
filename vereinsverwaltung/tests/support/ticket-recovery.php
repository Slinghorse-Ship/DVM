<?php declare(strict_types=1);
use Kulturhus\Native\Events\Tickets\Orders;
use Kulturhus\Native\Shared\{Db,Access};
use Kulturhus\Native\TestSupport;

$doorEvent=$makeEvent('reserved-at-the-door',0);
$limited=$offers->save($doorEvent['id'],['capacity'=>3,'door_capacity'=>2,'price_cents'=>0,'active'=>true],1);
$check($limited['remaining']===1,'external door quota kept outside the shared DVM pool');
$deny(fn()=>$orders->book($doorEvent['id'],2,2,'Door','door@example.invalid',bin2hex(random_bytes(32))),'online order cannot consume external cash quota');
$unknown=$makeEvent('missing-checkout',1000);
$simulated=static function($method){if($method!=='GET')throw new RuntimeException('Lost checkout');return ['status'=>200,'body'=>[]];};
$review=new Orders($db,$club,$box,$access,$simulated);
$held=$review->book($unknown['id'],1,1,'Missing','missing@example.invalid',bin2hex(random_bytes(32)));
try{$review->beginCheckout($held['access_token']);}catch(RuntimeException){}
$held=$review->view($held['access_token']);
$check($held['status']==='payment_uncertain','lost response keeps the original unissued');
$args=[$unknown['id'],$held['id'],$held['version'],'Original merchant report checked'];
$deny(fn()=>$review->reviewPayment(...$args),'no early release');
Db::run($db,'UPDATE native_ticket_orders SET expires_at=? WHERE club_id=? AND id=?',[time()-90000,$club,$held['id']]);
$deny(fn()=>(new Orders($db,$club,$box,new Access($db,'reader'),$simulated))->reviewPayment(...$args),'only current manager may release missing checkout');
$check($review->reviewPayment($args[0],$args[1],$args[2])==='payment_uncertain','empty search alone cannot free a seat');
$check($review->reviewPayment(...$args)==='expired'&&$offers->get($unknown['id'])['remaining']===1,'documented negative review releases stale hold');
$deny(fn()=>$review->reviewPayment(...$args),'stale review cannot repeat');
$lateGateway=static function($method,$path)use($held):array{
    if($method!=='GET')throw new RuntimeException('Unexpected provider write');
    $id='22222222-3333-4444-5555-666666666666';
    $tx=['id'=>'bbbbbbbb-bbbb-cccc-dddd-eeeeeeeeeeee','merchant_code'=>'MCNEW','currency'=>'EUR',
        'amount'=>10.0,'status'=>'SUCCESSFUL','payment_type'=>'ECOM','tip_amount'=>0];
    $row=['id'=>$id,'checkout_reference'=>'KH-T-'.$held['id'],'merchant_code'=>'MCNEW','currency'=>'EUR',
        'amount'=>10.0,'status'=>'PAID','hosted_checkout_url'=>'https://checkout.sumup.com/pay/'.$id,'transactions'=>[$tx]];
    return ['status'=>200,'body'=>str_contains($path,'/transactions?')?$tx:(str_contains($path,'/checkouts?')?[$row]:$row)];
};
$delayed=(new Orders($db,$club,$box,$access,$lateGateway))->reconcile($held['access_token']);
$check($delayed['status']==='paid_unallocated'&&$delayed['passes']===[]&&$offers->get($unknown['id'])['remaining']===1,
    'late SumUp proof after documented release cannot reclaim a seat or issue a ticket');
$events=[];
foreach(['left','right']as$side){
    $event=$makeEvent('parallel-entry-'.$side,0);
    $first=$orders->book($event['id'],1,1,'Checkin','checkin@example.invalid',bin2hex(random_bytes(32)));
    $events[]=[$event['id'],$first['passes'][0]['code'],1];
}
$otherDb=TestSupport::db();$otherDb->beginTransaction();
try{
    $otherOrders=new Orders($otherDb,$club,$box,new Access($otherDb,'admin'));
    $first=$otherOrders->checkIn(...$events[0]);
    $db->exec('SET SESSION innodb_lock_wait_timeout=2');
    $check($first['admitted_now']&&$orders->checkIn(...$events[1])['admitted_now'],'independent events admit simultaneously during an open transaction');
    $otherDb->commit();
}finally{
    if($otherDb->inTransaction())$otherDb->rollBack();
    $db->exec('SET SESSION innodb_lock_wait_timeout=DEFAULT');
}
