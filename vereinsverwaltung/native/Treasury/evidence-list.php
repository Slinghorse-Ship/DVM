<?php declare(strict_types=1);
namespace Kulturhus\Native\Treasury;
$money=static fn($amount)=>Report::euro((int)$amount);
// Accept only the projection of Pos\Settlement::post. Preserve unfamiliar reports as a whole.
$shiftReport=static function(string $json):?array{
    $report=json_decode($json,true,32,JSON_THROW_ON_ERROR);
    $cents=static fn($n)=>is_int($n)&&$n>=0;
    $id=static fn($value)=>is_string($value)&&preg_match('/^[a-f0-9]{32}$/D',$value);
    if(count($report)!==4||!is_array($report['groups']??null)||!is_array($report['entries']??null)
        ||!array_is_list($report['entries'])||!$cents($report['unassigned']??null)
        ||!array_key_exists('transfer',$report)||($report['transfer']!==null&&!$id($report['transfer'])))return null;
    foreach($report['entries']as$entry)if(!$id($entry))return null;
    foreach($report['groups']as$key=>$group){
        if(!is_string($key)||!preg_match('~^[1-4]/[0-9]{5}$~D',$key)||!is_array($group)||count($group)!==2
            ||!$cents($group['gross']??null)||!$cents($group['tax']??null))return null;
    }
    return $report;
};
// Keep even large integer cent values exact without a floating-point conversion.
$shiftMoney=static function(int $cents):string{
    $euros=preg_replace('/(?<=\d)(?=(?:\d{3})+$)/','.',(string)intdiv($cents,100));
    return $euros.','.sprintf('%02d',$cents%100).' €';
};
$proofLinks=static function(array $files)use($base){
    foreach($files as$file){
        $href=url($base+['treasury_file'=>'proof','proof'=>$file['id'].':'.$file['revision']]);
        echo '<p><a href="'.e($href).'">'.e($file['document_date'].' · '.$file['title'].' · '.$file['name'].' (V'.$file['revision'].')').'</a></p>';
    }
};
?>
<section data-audit class="tr-scroll">
<h3>Zahlungen auf Bankkonten und in Kassen</h3>
<?php foreach($audit['payments']as$t): ?>
<details id="payment-<?=bin2hex($t['id'])?>"><summary><?=e($t['booked_on'].' · '.$t['name'].' · '.$money($t['cents']).' · '.$t['description'])?></summary>
<p><?=e($t['counterparty'].' · '.$t['id'])?></p>
<?php foreach($audit['paymentShifts'][$t['id']]??[]as$shift): ?>
<p><a href="#shift-<?=bin2hex($shift)?>">Zum Schichtabschluss <?=e($shift)?></a></p>
<?php endforeach ?>
<?php if($t['reversal_of']): ?><p>Storno von <?=e($t['reversal_of'])?></p><?php endif ?>
<?php if($t['outgoing_id']): ?><p>Umbuchung <?=e($t['outgoing_id'].' → '.$t['incoming_id'].' · '.$t['reason'].' '.$t['voided_at'])?></p><?php endif ?>
<?php foreach($audit['links'][$t['id']]??[]as$link): $id=$link['entry_id']; ?>
<p><a href="#entry-<?=e(bin2hex($id))?>">Buchung <?=e($audit['entries'][$id]['description']??$id)?> · <?=e($money(($link['reversal_of']?-1:1)*$link['cents']))?></a></p>
<?php endforeach ?></details>
<?php endforeach ?>
<h3>Buchungen, Rechnungen und Originalbelege</h3>
<?php foreach($audit['entries']as$id=>$entry): ?>
<article id="entry-<?=bin2hex((string)$id)?>">
<h4><?=e($entry['document_date'].' · '.$entry['display_number'].' · '.$entry['description'].' · '.$money($entry['amount_cents']))?></h4>
<p><?=e($entry['counterparty'].' · '.$entry['status'].' · '.$entry['category'])?></p>
<?php if($entry['reversed_on']): ?><p>Storno <?=e($entry['reversed_on'].' · '.$entry['reason'])?></p><?php endif ?>
<p><?=nl2br(e((string)$entry['notes']))?></p>
<?php foreach($audit['positions'][$id]??[]as$r): ?>
<p><?=e($r['description'].' · '.$money($r['gross_cents']).' · Steuer '.$r['tax_rate'].' % / '.$money($r['tax_cents'])
    .' · Sphäre '.$r['sphere'].' · SKR42 '.$r['account_code'].' '.$r['account_name'].' · Buchungsschlüssel '.$r['booking_key'])?></p>
<?php endforeach; $proofLinks($audit['files'][$id]??[]); ?>
</article>
<?php endforeach ?>
<h3>Kontoauszüge und Belege ohne zugeordnete Jahresbuchung</h3>
<?php $proofLinks($audit['files']['']??[]); ?>
<h3 id="kassenbons">Kassenbons und Schichtabschlüsse</h3>
<?php
$receipts=$audit['receipts'];
$receiptUrl=static fn($number)=>url(($receiptRoute??$base)+['bon_page'=>(string)$number]);
$receiptNav=static function()use($receipts,$receiptUrl){
    if($receipts->pages===1)return; ?>
<nav aria-label="Kassenbons" data-receipt-pages>
<p>Bons <?=$receipts->first?> bis <?=$receipts->last?> von <?=$receipts->total?></p>
<?php if($receipts->all): ?>
<a href="<?=e($receiptUrl(1))?>#kassenbons">Seitenweise anzeigen</a>
<?php else: ?>
<?php if($receipts->number>1): ?><a rel="prev" href="<?=e($receiptUrl($receipts->number-1))?>#kassenbons">← Zurück</a><?php endif ?>
Seite <?=$receipts->number?> von <?=$receipts->pages?>
<?php if($receipts->number<$receipts->pages): ?><a rel="next" href="<?=e($receiptUrl($receipts->number+1))?>#kassenbons">Weiter →</a><?php endif ?>
<p><a href="<?=e($receiptUrl('all'))?>#kassenbons">Alle Bons anzeigen</a></p>
<?php endif ?>
</nav>
<?php };
$receiptNav();
foreach($receipts->visible as$group=>$rows):
foreach($rows as$r): ?>
<details id="bon-<?=bin2hex($r['id'])?>"><summary><?=e(($group==='linkedSales'?'Zugehöriger Bon · ':'')
    .($r['paid_at']??'Zahlungszeit unbekannt').' · Bon '.$r['id'].' · '.($r['state']==='refunded'?'storniert':'bezahlt').' · '.$money($r['total_cents']))?></summary>
<?php if($r['refunded_at']!==null): ?><p>Storno bestätigt am <?=e($r['refunded_at'])?></p><?php endif ?>
<?php if(isset($audit['closings'][$r['shift_id']])||isset($audit['linkedClosings'][$r['shift_id']])): ?>
<p><a href="#shift-<?=bin2hex($r['shift_id'])?>">Zum Schichtabschluss</a></p>
<?php endif ?>
<p><?=e('Schicht '.$r['shift_id'].' · Bar '.$money($r['cash_cents']).' · Gutschein '.$money($r['voucher_cents'])
    .' · Karte '.$money($r['total_cents']-$r['cash_cents']-$r['voucher_cents']))?></p>
<?php foreach($r['lines']as$line): ?>
<p><?=e($line['quantity'].' × '.$line['label'].' · '.$money($line['gross']).' · Steuer '.$line['mode'].' / '.$money($line['tax'])
    .' · Sphäre '.$line['sphere'].' · SKR42 '.$line['account'])?></p>
<?php endforeach ?></details>
<?php endforeach; endforeach;
if(!$receipts->all)$receiptNav();
foreach(['closings','linkedClosings']as$group):
foreach($audit[$group]as$r): ?>
<details id="shift-<?=bin2hex($r['shift_id'])?>"><summary><?=e(($group==='linkedClosings'?'Abschluss aus anderem Jahr · ':'')
    .$r['closed_at'].' · Schicht '.$r['shift_id'].' · gezählt '.$money($r['counted_cents']))?></summary>
<p><?=e('Soll '.$money($r['expected_cents']).' · Abweichung '.$money($r['variance_cents']))?></p>
<?php if((string)$r['reason']!==''): ?><p>Grund: <?=e($r['reason'])?></p><?php endif ?>
<?php $breakdown=$shiftReport($r['report_json']); if($breakdown===null): ?>
<details><summary>Gespeicherte Abschlussdaten im früheren oder unbekannten Format anzeigen</summary>
<p><code><?=e($r['report_json'])?></code></p></details>
<?php else: ?>
<h4>Barzahlungen beim Schichtabschluss</h4>
<?php foreach($breakdown['groups']as$key=>$groupTotals): [$sphere,$code]=explode('/',$key); ?>
<p><strong><?=e(\Kulturhus\Verein\TaxCatalog::SPHERES[$sphere].' · Sphäre '.$sphere.' · SKR42 '.$code)?></strong><br>
Brutto <?=e($shiftMoney($groupTotals['gross']))?> · darin enthaltene Umsatzsteuer <?=e($shiftMoney($groupTotals['tax']))?></p>
<?php endforeach ?>
<p>Beim Abschluss noch nicht zugeordnet: <?=e($shiftMoney($breakdown['unassigned']))?></p>
<?php foreach($breakdown['entries']as$entryId): ?><p>Buchungs-ID: <?=e($entryId)?></p><?php endforeach ?>
<?php if($breakdown['transfer']!==null): ?><p>Zahlungs-ID: <?=e($breakdown['transfer'])?></p>
<?php else: ?><p>Keine Barzahlung übertragen.</p><?php endif ?>
<?php endif ?>
<?php foreach($receipts->shiftLinks[$r['shift_id']]['here']??[]as$bon): ?>
<p><a href="#bon-<?=bin2hex($bon)?>">Zum Bon <?=e($bon)?></a></p>
<?php endforeach; foreach($receipts->shiftLinks[$r['shift_id']]['other']??[]as$number=>$bon): ?>
<p><a href="<?=e($receiptUrl($number))?>#bon-<?=bin2hex($bon)?>">Bons dieser Schicht auf Seite <?=$number?></a></p>
<?php endforeach; foreach($r['payments']as$payment): ?>
<p><a href="#payment-<?=bin2hex($payment)?>">Zur Zahlung <?=e($payment)?></a></p>
<?php endforeach ?></details>
<?php endforeach; endforeach ?>
</section>
