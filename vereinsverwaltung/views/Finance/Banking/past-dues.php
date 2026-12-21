<?php declare(strict_types=1);
use Kulturhus\Verein\Finance;
$pastYear=(int)$hintYear;
if($t['account_kind']!=='offline'||$t['allocated_cents']||$pastYear<2020||$pastYear>=(int)substr(Finance::today(),0,4))return;
$people=$finance->pastPayers($pastYear);
$canAdd=isset($registry)&&$registry->canWrite();
$pastList=static function()use($people){
 foreach($people as $p): ?>
 <option value="<?= e($p['id']) ?>" <?= $p['display_number']?'disabled':'' ?>><?= e($p['name'].' · '.$p['member_number'].($p['display_number']?' · bereits erfasst '.$p['display_number']:'')) ?></option>
 <?php endforeach;
};
?>
<details class="card" data-past-dues <?= $reviewList&&!empty($pastSelected)?'open':'' ?>>
<summary><strong>Früherer Beitrag <?= $pastYear ?> · Ehemaliges Mitglied erfassen</strong></summary>
<p>Für frühere Tarife oder eine andere Familienzusammensetzung. Prüfe zuerst die vorhandenen Namen und Jahresbelege. Es wird keine Zugangsmail verschickt.</p>
<a href="<?= e(url(['view'=>'finance','tab'=>'bank','transaction'=>$t['id']])) ?>#open-receipts">Vorhandenen Beleg suchen</a>
<?php if($canAdd): ?><a href="?view=members&amp;tab=archive">Archiv prüfen</a><?php endif ?>
<form method="post" <?= $reviewList?'action="'.e(url(['view'=>'finance','tab'=>'bank','transaction'=>$t['id'],'dues_return'=>'1','dues_page'=>$review['page']]+array_diff_key($base,['dues_review'=>1]))).'"':'' ?>>
<?= csrf().hidden('action','assign-annual-payment').hidden('transaction_id',$t['id']).hidden('transaction_version',$t['version']).hidden('request_key',bin2hex(random_bytes(16))).hidden('past_dues','1').hidden('dues_year',$pastYear) ?>
<label>Wer hat für <?= $pastYear ?> bezahlt? <select name="past_payer" class="form-control" required><option value="">Bitte auswählen</option>
<?php $pastList();if($canAdd): ?><option value="new">Ehemaliges Mitglied neu erfassen</option><?php endif ?></select></label>
<?php if($canAdd): ?><details data-past-new><summary>Angaben nur bei Neuanlage</summary>
<label>Vor- und Nachname <input class="form-control" name="former_name" maxlength="150"></label>
<label>Eintritt <input class="form-control" type="date" name="former_start"></label>
<label>Austritt <input class="form-control" type="date" name="former_end"></label>
<label><input type="checkbox" name="exit_year_confirmed" value="1"> Nur der Austritt im Jahr <?= $pastYear ?> ist bestätigt. Beide Datumsfelder leer lassen und nur einen historischen Kontakt anlegen.</label></details><?php endif ?>
<label>Beitrag <select class="form-control" name="past_type" required><option value="">Bitte auswählen</option><option value="single">Einzelbeitrag</option><option value="family">Familienbeitrag</option></select></label>
<label>Weiteres bestätigtes Familienmitglied <select class="form-control" name="past_relative"><option value="">Keine weitere Person eintragen</option><?php $pastList(); ?></select></label>
<label>Jahresbetrag in € <input class="form-control" name="past_amount" required inputmode="decimal" value="<?= e(Finance::decimal((int)$t['remaining_cents'])) ?>"></label>
<label>Woraus ergeben sich Jahr, Person und Betrag? <input class="form-control" name="past_evidence" required maxlength="250" placeholder="z. B. damalige Beitragsliste"></label>
<label><input type="checkbox" name="confirm_past" required value="1"> Der gesamte Eingang ist als Beitrag für <?= $pastYear ?> ohne Gegenleistung bestätigt.</label>
<button class="btn btn-solid theme-primary">Beitrag <?= $pastYear ?> zuordnen</button>
</form></details>
