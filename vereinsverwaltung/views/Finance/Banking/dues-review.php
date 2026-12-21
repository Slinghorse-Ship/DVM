<?php declare(strict_types=1);
$reviewList=true;
$bank=input($_GET,'account');$search=input($_GET,'dues_search');$year=input($_GET,'dues_filter');$all=input($_GET,'dues_all')==='1';
$review=$finance->possibleDues($bank,$search,$year,$all,input($_GET,'dues_page','1'));
$choices=$review['choices'];$stateCache=$review['states'];
$base=['view'=>'finance','tab'=>'bank','dues_review'=>1,'account'=>$bank,'dues_search'=>$search,'dues_filter'=>$year,'dues_all'=>(int)$all];
?>
<div class="content">
<a href="?view=finance&amp;tab=bank">← Bank &amp; Kasse</a>
<h1>Beiträge prüfen</h1>
<p>Auch ohne richtige Mitgliedsnummer werden Namen, Verwendungszweck und Beitragshöhe verglichen. Vorschläge vor der Zuordnung prüfen. Einzahlungen am Geldautomaten sind nur unter „Alle offenen Eingänge“ sichtbar.</p>
<form method="get" class="card">
<?= hidden('view','finance').hidden('tab','bank').hidden('dues_review','1') ?>
<label>Konto <select class="form-control" name="account"><option value="">Alle Bankkonten</option>
<?php foreach($accountRows as $b):if($b['kind']!=='offline')continue; ?><option value="<?= e($b['id']) ?>" <?= $bank===$b['id']?'selected':'' ?>><?= e($b['name']) ?></option><?php endforeach ?></select></label>
<label>Name oder Verwendungszweck <input class="form-control" name="dues_search" maxlength="100" value="<?= e($search) ?>"></label>
<label>Vorgeschlagenes Jahr <input class="form-control" type="number" name="dues_filter" min="2000" max="2099" value="<?= e($year) ?>"></label>
<label><input type="checkbox" name="dues_all" value="1" <?= $all?'checked':'' ?>> Alle offenen Eingänge zeigen, auch abweichende Beträge ohne Beitragstext</label>
<button class="btn btn-solid theme-primary">Suchen</button>
</form>
<h2><?= $review['total'] ?> offene Eingänge</h2>
<p><?= $review['counts']['text'] ?> mit Beitragstext · <?= $review['counts']['rate'] ?> nur mit passendem Betrag · <?= $review['counts']['name'] ?> mit Namenshinweis</p>
<?php foreach([true,false] as $certain):
$group=array_filter($review['rows'],static fn($row)=>$row['certain']===$certain);
if(!$group)continue; ?>
<h2><?= $certain?'Name und Beitrag passen':'Bitte einzeln prüfen' ?></h2>
<?php foreach($group as $t):$hint=$t['hints']; ?>
<section class="card" id="dues-<?= e($t['id']) ?>">
<h3><?= e(($t['counterparty']?:'Zahlungseingang').' · '.euro((int)$t['remaining_cents']).' offen') ?></h3>
<p><?= e(dateDe($t['booked_on']).' · '.$t['account_name'].' · '.$t['description']) ?></p>
<p><strong><?= $hint['multiple']?'Mehrere Jahre':e($hint['year'].($hint['explicit']?' im Verwendungszweck':' nach Buchungsdatum')) ?></strong>
 · <?= e(['text'=>'Beitragstext','rate'=>'Nur Betrag passt · kein Namensnachweis','name'=>'Namenshinweis','other'=>'Manuell prüfen'][$t['reason']]) ?></p>
<?php foreach(array_slice($hint['names'],0,3,true) as $key=>$match): ?><p><?= e($match['reason'].' · '.$choices[$key]['name'].($choices[$key]['family_id']?' (Familie)':'')) ?>
<?php if(($match['state']??'')==='paid'): ?><strong> · <?= e($hint['year']) ?> bereits bezahlt. Jahr und Zahlung prüfen.</strong>
<?php elseif(($match['state']??'')==='partial'): ?><strong> · Bereits teilweise bezahlt.</strong><?php endif ?></p><?php endforeach ?>
<?php $named=array_filter($hint['names'],static fn($m)=>$m['score']>=5);
if(!$hint['multiple']&&count($named)===1&&!$t['allocated_cents']):
 $who=$choices[array_key_first($named)];$diff=$t['remaining_cents']-(int)$who['amount_cents'];
 if($diff>0&&mb_strtolower(trim($t['counterparty']))===mb_strtolower(trim($who['name']))&&in_array(reset($named)['state']??null,['open','unknown'],true)): ?>
 <p>Der Eingang ist <?= e(euro($diff)) ?> höher als der Jahresbeitrag. Kläre den Rest nach der Beitragszuordnung.</p>
 <a class="btn btn-solid theme-primary" href="<?= e(url(['view'=>'finance','tab'=>'bank','transaction'=>$t['id'],'quick_match'=>1])) ?>">Beitrag und Rest getrennt prüfen</a>
 <?php endif;endif ?>
<?php if(input($_GET,'dues_choose')===$t['id']): require __DIR__.'/dues-payment-form.php';else: ?>
<a class="btn btn-solid theme-primary" href="<?= e(url($base+['dues_page'=>$review['page'],'dues_choose'=>$t['id']]).'#dues-'.$t['id']) ?>">Beitrag zuordnen oder Ehemalige erfassen</a>
<?php endif ?>
<a href="<?= e(url(['view'=>'finance','tab'=>'bank','transaction'=>$t['id']])) ?>">Umsatz öffnen</a>
</section>
<?php endforeach;endforeach ?>
<nav><?php foreach([-1=>'Zurück',1=>'Weiter'] as $step=>$label):$next=$review['page']+$step;if($next>=1&&$next<=$review['pages']): ?>
<a class="btn btn-outline theme-secondary" href="<?= e(url($base+['dues_page'=>$next])) ?>"><?= e($label) ?></a>
<?php endif;endforeach ?></nav>
</div>
