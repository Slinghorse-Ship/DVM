<?php declare(strict_types=1);
use Kulturhus\Verein\Finance;
// Point reads verify only their actual physical proof, including immutable bytes.
$readCase=ownBankGroupCase($db,$actor,'domain-point-originals','net-income');$readRecord=ownBankGroupObserve($db,$actor,$readCase)['record'];$readReview=$service->groupPreview($readRecord,$readCase['transactions'],'Own original point read');$readFirst=$service->decideGroup($readRecord,1,$readCase['transactions'],'Own original point read','',$readReview['hash'],true);$readLink=$groups->active($readRecord)['link'];$all=ownOriginalDatabaseHash($db,$tables);
foreach($readCase['transactions']as$id){$point=$f->transactionDetail($id);$reader=(new Finance($db,'own-list-reader'))->transactionDetail($id);$listing=$f->transactionsPage(['account'=>$readCase['bank']]);$listed=array_column($listing['rows'],null,'id')[$id];$check($point['source']==='bank_reconciled'&&$point['recorded_source']==='manual'&&$reader===$point&&$listed['source']===$point['source'],'normal point reader and ledger retain exact actual grouped provenance without private original text');}
$check(hash_equals($all,ownOriginalDatabaseHash($db,$tables)),'normal grouped money and proof reads change no whole source cell');
$db->prepare('UPDATE bank_payment_group_links SET reason=? WHERE club_id=? AND id=?')->execute(['Own damaged occupied proof',$readLink['club_id'],$readLink['id']]);try{
    $deny(fn()=>$f->transactionDetail($readCase['transactions'][0]),'normal point source refuses a damaged original identity instead of silently relabelling it manual');$check($service->groupCandidatesPage($readRecord)['total']===0,'damaged existing group remains occupied and cannot appear as unproved components');
}finally{$db->prepare('UPDATE bank_payment_group_links SET reason=? WHERE club_id=? AND id=?')->execute([$readLink['reason'],$readLink['club_id'],$readLink['id']]);}
$check(hash_equals($all,ownOriginalDatabaseHash($db,$tables))&&$service->groupOriginal($readRecord,$readFirst)['original_json']===$readLink['original_json'],'point identity failure retains exact accepted original after restoring only the owned tamper');
$proofs=\Kulturhus\Verein\BankEvidence::proofs($db,'own-list-club',$forty);$check(count($proofs)===40&&count(array_unique(array_column(array_map(static fn(array $rows):array=>$rows[0],$proofs),'record_id')))===1,'bounded physical proof page includes every one of forty original components in the same bank net');

// A subset may start in the middle of a group. Its originals must come from
// this read, and every physical component still participates in validation.
(static function()use($db,$proofs,$tables,$check,$deny,$cases):void{
    $club='own-list-club';
    $ids=array_keys($proofs);
    sort($ids,SORT_STRING);
    $subset=array_reverse(array_slice($ids,-4));
    $expected=array_intersect_key($proofs,array_flip($subset));
    $group=$proofs[$ids[0]][0]['group_id'];
    $before=ownOriginalDatabaseHash($db,$tables);
    $aliasIds=$cases['many-expense']['transactions'];
    $aliases=\Kulturhus\Verein\BankEvidence::proofs($db,$club,array_reverse($aliasIds));
    $check(count($aliases)===count($aliasIds),'each payment has its grouped bank aliases');
    foreach($aliasIds as $id){
        $point=\Kulturhus\Verein\BankEvidence::proofs($db,$club,[$id]);
        $check(count($point[$id])===2&&$aliases[$id]===$point[$id],'each active binding keeps its own verified bank original');
    }
    $read=static fn(bool $current=false)=>\Kulturhus\Verein\BankEvidence::proofs($db,$club,$subset,$current);
    $db->beginTransaction();
    try{
        $check($read()===$expected&&$read(true)===$expected,'reverse partial page and physical locking read match all original proof fields');
        $check(\Kulturhus\Verein\BankEvidence::proofs($db,'own-group-foreign',$subset)===[],'another club cannot read this partial group');
    }finally{$db->rollBack();}
    foreach([
        'off-page amount'=>['UPDATE bank_payment_group_items SET cents=cents+1 WHERE club_id=? AND group_id=? AND transaction_id=?',[$club,$group,$ids[0]]],
        'group hash'=>["UPDATE bank_payment_groups SET original_sha256=REPEAT('0',64) WHERE club_id=? AND id=?",[$club,$group]],
        'binding hash'=>["UPDATE bank_payment_group_links SET original_sha256=REPEAT('0',64) WHERE club_id=? AND group_id=? AND released_at IS NULL",[$club,$group]],
        'bank amount'=>['UPDATE bank_import_records SET cents=cents+1 WHERE club_id=? AND id=?',[$club,$proofs[$ids[0]][0]['record_id']]],
    ] as $label=>[$sql,$args]){
        $db->beginTransaction();
        try{
            $q=$db->prepare($sql);
            $q->execute($args);
            $check($q->rowCount()===1,'changed only the selected synthetic '.$label);
            $deny($read,'partial page rejects a changed '.$label);
        }finally{$db->rollBack();}
    }
    $size=$db->prepare('SELECT OCTET_LENGTH(g.original_json)+OCTET_LENGTH(b.original_json)
        FROM bank_payment_groups g JOIN bank_payment_group_links b ON b.club_id=g.club_id AND b.group_id=g.id
        WHERE g.club_id=? AND g.id=? AND b.released_at IS NULL');
    $size->execute([$club,$group]);
    $originalBytes=(int)$size->fetchColumn();
    $sent=static fn()=>(int)$db->query("SHOW SESSION STATUS LIKE 'Bytes_sent'")->fetchColumn(1);
    $start=$sent();
    $actual=\Kulturhus\Verein\BankEvidence::proofs($db,$club,$ids);
    $bytes=$sent()-$start;
    $check($actual===$proofs&&$originalBytes>0&&$bytes>0&&$bytes<4*$originalBytes+65536,
        'forty components keep exact proof without forty copies of the originals ('.$bytes.' bytes for '.$originalBytes.' original bytes)');
    $check(hash_equals($before,ownOriginalDatabaseHash($db,$tables)),'fresh reads and rolled back probes preserve every original');
})();
