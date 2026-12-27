<?php declare(strict_types=1);
use Kulturhus\Verein\Finance;
use Kulturhus\Verein\FinancePreferences;
use Kulturhus\Verein\TaxCatalog;
$preferenceWrite=$finance->canWrite();$preferenceData=array_replace(FinancePreferences::defaults(),$sd);
?>
<link rel="stylesheet" href="finance-preferences.css?v=1">
<form method="post" class="finance-preferences" data-finance-preferences>
<?= csrf().hidden('action','settings-save').hidden('section',FinancePreferences::SECTION).hidden('version',$sv) ?>
<?php if(!$preferenceWrite): ?><p class="notice"><?= e($settingsText('Sie können diese Einstellungen ansehen. Änderungen benötigen Finanz-Schreibrecht.')) ?></p><?php endif ?>
<fieldset <?= !$preferenceWrite?'disabled':'' ?>>
<section class="card"><h2><?= e($settingsText('1. Sphären-Voreinstellung')) ?></h2>
<p><?= e($settingsText('Die passenden Startwerte sind bereits vorgeschlagen. Sie können jeden Wert ändern. Bei gemischter Nutzung bleibt die Sphäre offen und wird je Position geprüft.')) ?></p>
<p class="notice"><strong><?= e($settingsText('Kulturhus-Standard:')) ?></strong> <?= e($settingsText('Mitgliedsbeiträge, Spenden, Verwaltung und Porto werden dem ideellen Bereich vorgeschlagen; Inventar dem Zweckbetrieb. Veranstaltung, Räume, GEMA, Honorare und Versicherungen bleiben zur Prüfung offen.')) ?></p>
<div class="finance-preference-categories">
<?php foreach(Finance::CATEGORIES as $category=>$label): ?><label><?= e($settingsText($label)) ?><select class="form-control" name="data[category_spheres][<?= e($category) ?>]" data-no-select-search><option value=""><?= e($settingsText('Offen lassen – einzeln prüfen')) ?></option><?php foreach(TaxCatalog::costCenters() as $sphere=>$name): ?><option value="<?= e($sphere) ?>" <?= (string)($preferenceData['category_spheres'][$category]??'')===(string)$sphere?'selected':'' ?>><?= e($settingsText($sphere.' · '.$name)) ?></option><?php endforeach ?></select></label><?php endforeach ?>
</div>
<?php $lineSettings=$preferenceData;$lineText=$settingsText;require __DIR__.'/invoice-line-settings.php';?>
<p><a href="?view=finance&amp;tab=help#hilfe-kontierung"><?= e($settingsText('Sphären und Kontierung verständlich erklärt')) ?></a></p>
</section>
<section class="card"><h2><?= e($settingsText('2. Steuerkonten in Formularen')) ?></h2>
<p><?= e($settingsText('Die häufig benötigten Vereinskonten sind voreingestellt. Sie können die Auswahl je Jahr ändern oder alle aktiven Konten anzeigen. Ausgeblendete Konten bleiben im Kontenplan, in vorhandenen Buchungen und im Export erhalten.')) ?></p>
<?php foreach(array_reverse(TaxCatalog::YEARS) as $preferenceYear):
 $accountPreference=$preferenceData['accounts'][$preferenceYear]??['mode'=>'all','codes'=>[]];
?><details class="finance-preference-year" data-account-preference data-year="<?= (int)$preferenceYear ?>" <?= $preferenceYear===TaxCatalog::YEAR?'open':'' ?>><summary><?= e($settingsText('Konten für')) ?> <?= (int)$preferenceYear ?></summary>
<div class="finance-preference-year-body">
<label><?= e($settingsText('Umfang der Kontenauswahl')) ?><select class="form-control" name="data[accounts][<?= (int)$preferenceYear ?>][mode]" data-account-mode data-no-select-search><option value="all" <?= $accountPreference['mode']==='all'?'selected':'' ?>><?= e($settingsText('Alle aktiven Steuerkonten anzeigen')) ?></option><option value="selection" <?= $accountPreference['mode']==='selection'?'selected':'' ?>><?= e($settingsText('Nur unsere ausgewählten Steuerkonten anzeigen')) ?></option></select></label>
<input type="hidden" name="data[accounts][<?= (int)$preferenceYear ?>][codes]" value="<?= e(implode(',',$accountPreference['codes'])) ?>" data-account-codes>
<div data-account-selection <?= $accountPreference['mode']==='all'?'hidden':'' ?>>
<label><?= e($settingsText('Steuerkonto suchen und hinzufügen')) ?><select class="form-control" data-account-picker data-select-search><option value="" disabled selected><?= e($settingsText('Kontonummer oder Bezeichnung eingeben')) ?></option></select></label>
<p role="status" data-account-feedback></p>
<details class="finance-preference-groups"><summary><?= e($settingsText('Mehrere Konten nach Bereich auswählen')) ?></summary><div class="finance-preference-bulk"><label><?= e($settingsText('Kontenbereich')) ?><select class="form-control" data-account-group data-no-select-search><option value=""><?= e($settingsText('Alle Bereiche')) ?></option><?php foreach(TaxCatalog::GROUPS as $group=>$label): ?><option value="<?= e($group) ?>"><?= e($settingsText($label)) ?></option><?php endforeach ?></select></label><button type="button" class="btn btn-outline theme-secondary secondary" data-account-add-group><?= e($settingsText('Bereich hinzufügen')) ?></button><button type="button" class="btn btn-outline theme-secondary secondary" data-account-remove-group><?= e($settingsText('Bereich entfernen')) ?></button></div></details>
<p data-account-count role="status" aria-live="polite"><?= count($accountPreference['codes']) ?> <?= e($settingsText('Steuerkonten ausgewählt.')) ?></p>
<ul class="finance-preference-selected" data-account-selected></ul><button type="button" class="btn btn-outline theme-secondary secondary" data-account-more hidden><?= e($settingsText('Weitere ausgewählte Konten anzeigen')) ?></button>
<noscript><p><?= e($settingsText('Zum Suchen und Ändern einzelner Steuerkonten bitte JavaScript einschalten. Die gespeicherte Kontenauswahl bleibt beim Speichern erhalten.')) ?></p></noscript>
</div>
</div></details><?php endforeach ?>
<p class="muted"><?= e($settingsText('„Nur unsere ausgewählten Steuerkonten“ ohne ausgewähltes Konto bietet zunächst keine neuen Steuerkonten an. Die Kontierung kann weiterhin als offen gespeichert werden. Konten aktivieren, umbenennen und eigene Konten ergänzen:')) ?> <a href="?view=settings&amp;tab=tax-accounts"><?= e($settingsText('vollständige Steuerkontenliste')) ?></a>.</p>
</section>
<div class="card finance-preference-actions"><button class="btn btn-solid theme-primary"><?= e($settingsText('Finanz-Vorauswahl speichern')) ?></button><p><?= e($settingsText('Gilt für diesen Verein. Es werden keine Buchungen oder Zahlungen ausgelöst.')) ?></p></div>
</fieldset></form>
<script defer src="finance-preferences.js?v=2"></script>
