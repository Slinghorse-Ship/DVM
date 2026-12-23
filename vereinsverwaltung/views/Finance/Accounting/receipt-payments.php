<?php declare(strict_types=1);
if($r['kind']==='expense'){
    require __DIR__.'/../Banking/transfer-order.php';
}else{
    $positionType='entry';
    $positionId=$r['id'];
    $positionKind=$r['kind'];
    $positionEditable=!in_array($r['payment_state'],['cancelled','reversed'],true);
    $positionRoute=$base+['entry'=>$r['id']];
    $positionCompact=true;
    require __DIR__.'/../../Settings/positions-detail.php';
}
require __DIR__.'/entry-payments.php'; ?></div>