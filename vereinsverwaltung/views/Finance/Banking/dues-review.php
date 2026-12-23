<?php declare(strict_types=1);
$reviewList=true;
$bank=input($_GET,'account');$search=input($_GET,'dues_search');$year=input($_GET,'dues_filter');$all=input($_GET,'dues_all')==='1';
$choose=input($_GET,'dues_choose');
try{
    $review=$finance->possibleDues($bank,$search,$year,$all,input($_GET,'dues_page','1'),overviewOnly:$choose==='');
}catch(DomainException $error){
    if(http_response_code()<400)http_response_code(in_array($error->getCode(),[403,409,503],true)?$error->getCode():422);
    ?>
    <div class="content dues-review"><h1>Beiträge prüfen</h1>
    <p role="alert" class="error"><?= e($error->getMessage()) ?></p>
    <a class="btn btn-outline theme-secondary" href="?view=finance&amp;tab=bank&amp;dues_review=1">Ohne Filter erneut öffnen</a>
    <a class="dues-back" href="?view=finance&amp;tab=bank">Zurück zu Bank &amp; Kasse</a></div>
    <?php return;
}
$choices=$review['choices'];$stateCache=$review['states'];
$base=['view'=>'finance','tab'=>'bank','dues_review'=>1,'account'=>$bank,'dues_search'=>$search,'dues_filter'=>$year,'dues_all'=>(int)$all];
$filtered=$bank!==''||$search!==''||$year!==''||$all;
$showPast=input($_GET,'dues_form')==='past';
$duesListUrl=url($base+['dues_page'=>$review['page']]);
$currentDuesYear=(int)substr(\Kulturhus\Verein\Finance::today(),0,4);
?>
<div class="content dues-review">
<a class="dues-back" href="<?= e(url(['view'=>'finance','tab'=>'bank','account'=>$bank])) ?>">← Bank &amp; Kasse</a>
<h1>Beiträge prüfen</h1>
<p>Wähle einen Zahlungseingang. Prüfe Person, Beitragsjahr und Betrag vor dem Speichern.</p>
<form method="get" class="card dues-filters" role="search" aria-label="Beitragszahlungen suchen">
<?= hidden('view','finance').hidden('tab','bank').hidden('dues_review','1') ?>
<label>Name oder Verwendungszweck <input class="form-control" type="search" name="dues_search" maxlength="150" value="<?= e($search) ?>"></label>
<label>Beitragsjahr <input class="form-control" type="number" inputmode="numeric" name="dues_filter" min="2000" max="2099" placeholder="Alle Jahre" value="<?= e($year) ?>"></label>
<button class="btn btn-solid theme-primary">Suchen</button>
<details <?= $bank!==''||$all?'open':'' ?>><summary>Konto und weitere Eingänge</summary>
<label>Konto <select class="form-control" name="account"><option value="">Alle Bankkonten</option>
<?php foreach($accountRows as $b):if($b['kind']!=='offline')continue; ?><option value="<?= e($b['id']) ?>" <?= $bank===$b['id']?'selected':'' ?>><?= e($b['name']) ?></option><?php endforeach ?></select></label>
<label><input type="checkbox" name="dues_all" value="1" <?= $all?'checked':'' ?>> Alle offenen Eingänge zeigen, auch Bareinzahlungen und abweichende Beträge ohne Beitragstext</label>
</details>
<?php if($filtered): ?><a href="?view=finance&amp;tab=bank&amp;dues_review=1">Filter zurücksetzen</a><?php endif ?>
</form>
<?php if($choose!==''&&!in_array($choose,array_column($review['rows'],'id'),true)): ?>
<p class="notice" role="alert">Dieser Eingang ist hier nicht mehr offen oder auf einer anderen Seite. Prüfe den Umsatz vor einer neuen Zuordnung.</p>
<?php endif ?>
<div id="dues-results">
<?php if(!$review['total']): ?>
<section class="card" role="status"><h2>Keine passenden Eingänge</h2>
<p><?= $search!==''||$year!==''?'Prüfe die Schreibweise oder suche ohne Beitragsjahr.':($all?'Es gibt keine offenen Zahlungseingänge in dieser Auswahl.':'Für diese Auswahl gibt es keine offenen Beitragsvorschläge.') ?></p>
<?php if($all&&$search===''&&$year===''&&$bank===''): ?>
<a class="btn btn-outline theme-secondary" href="?view=finance&amp;tab=bank">Zurück zu Bank &amp; Kasse</a>
<?php else: ?><a class="btn btn-outline theme-secondary" href="?view=finance&amp;tab=bank&amp;dues_review=1&amp;dues_all=1">Alle offenen Eingänge anzeigen</a><?php endif ?>
</section>
<?php else: ?>
<p class="dues-count" role="status"><strong><?= $review['total']===1?'1 offener Eingang':$review['total'].' offene Eingänge' ?></strong> · Seite <?= $review['page'] ?> von <?= $review['pages'] ?></p>
<?php endif ?>
<?php foreach([true,false] as $certain):
$group=array_filter($review['rows'],static fn($row)=>$row['certain']===$certain);
if(!$group)continue; ?>
<h2><?= $certain?'Name und Beitrag passen':'Bitte einzeln prüfen' ?></h2>
<?php foreach($group as $t):$hint=$t['hints']; ?>
<section class="card dues-item" id="dues-<?= e($t['id']) ?>">
<h3><?= e(($t['counterparty']?:'Zahlungseingang').' · '.euro((int)$t['remaining_cents']).' zuzuordnen') ?></h3>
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
<?php
$canUsePast=$t['account_kind']==='offline'&&!$t['allocated_cents']&&!$hint['multiple']&&(int)$hint['year']>=2020&&(int)$hint['year']<$currentDuesYear;
$chooseRoute=$base+['dues_page'=>$review['page'],'dues_choose'=>$t['id']];
$pastSelected=$showPast&&$canUsePast&&$choose===$t['id'];
if($choose===$t['id']): ?>
 <a class="dues-back" href="<?= e($duesListUrl.'#dues-'.$t['id']) ?>">Auswahl schließen</a>
 <?php require __DIR__.'/dues-payment-form.php'; ?>
<?php else: ?>
<div class="dues-actions">
 <a class="btn btn-solid theme-primary" href="<?= e(url($chooseRoute).'#dues-'.$t['id']) ?>"><?= $certain?'Vorschlag prüfen':'Person und Jahr wählen' ?></a>
 <?php if($canUsePast): ?><a class="btn btn-outline theme-secondary" href="<?= e(url($chooseRoute+['dues_form'=>'past']).'#dues-'.$t['id']) ?>">Früherer Tarif oder Ehemalige</a><?php endif ?>
</div>
<?php endif ?>
<a class="dues-open" href="<?= e(url(['view'=>'finance','tab'=>'bank','transaction'=>$t['id']])) ?>">Umsatz öffnen</a>
</section>
<?php endforeach;endforeach ?>
<?php if($review['pages']>1): ?><nav aria-label="Beitragsseiten" class="dues-actions"><?php foreach([-1=>'Zurück',1=>'Weiter'] as $step=>$label):$next=$review['page']+$step;if($next>=1&&$next<=$review['pages']): ?>
<a class="btn btn-outline theme-secondary" href="<?= e(url($base+['dues_page'=>$next]).'#dues-results') ?>"><?= e($label) ?></a>
<?php endif;endforeach ?></nav><?php endif ?>
</div>
</div>
