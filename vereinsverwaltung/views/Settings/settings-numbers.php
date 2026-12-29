<?php declare(strict_types=1);use Kulturhus\Verein\{MenuRights,Numbering};
$numberActor=$settings->actor();
$numberWritable=$numberActor['finance_access']==='write' && MenuRights::allows($numberActor,MenuRights::setting('numbers'),true);
if(!$numberWritable)$sd=$saved['data'];
$numberExample=static function(array $rule)use($settingsText):string{try{$checked=$rule;$checked['width']=\Kulturhus\Verein\SettingsSchema::integer($rule['width'],1,9);$next=\Kulturhus\Verein\SettingsSchema::integer($rule['next'],1,999999999);$checked['date']=\Kulturhus\Verein\SettingsSchema::choice($rule['date'],['none','year','month']);return Numbering::format($checked,$next,date('Y-m-d'));}catch(DomainException){return $settingsText('Vorschau nach Korrektur der Eingaben');}};
if($numberWritable): ?>
<form method="post" class="settings-form" data-settings-form><?= csrf().hidden('action','settings-save').hidden('section','numbers').hidden('version',$sv) ?>
<?php else: ?><div data-number-current="<?= e((string)$saved['version']) ?>"><?php endif ?>
<?php foreach(['invoice'=>'Rechnungen & Einnahmen','expense'=>'Ausgaben','member'=>'Mitgliedsnummern'] as $key=>$label):$rule=$sd[$key]; ?><section class="card" data-number-rule><div class="section-heading"><h2><?= e($settingsText($label)) ?></h2><output class="number-example" data-number-example><?= e($numberExample($rule)) ?></output></div><div class="form-grid">
<?php foreach(['prefix'=>['Präfix','text',30,''],'date'=>['Datum','select',['none'=>'Kein Datum','year'=>'Jahr','month'=>'Jahr und Monat'],'year'],'width'=>['Stellen der laufenden Nummer','integer',[1,9],6],'next'=>['Nächste laufende Nummer','integer',[1,999999999],1],'suffix'=>['Suffix','text',20,'']] as $f=>$field):
 if($numberWritable){$settingsField($f,$field,$rule,'data['.$key.']');continue;}
 $value=$f==='date'?$settingsText($field[2][$rule[$f]]):$rule[$f]; ?>
 <dl><dt><?= e($settingsText($field[0])) ?></dt><dd><?= e((string)$value) ?></dd></dl>
<?php endforeach ?></div></section><?php endforeach ?>
<?php if(!$numberWritable): ?></div><?php return;endif ?>
<section class="card"><p><?= e($settingsText('Neue Belege bekommen ihre Nummer beim Speichern. Beiträge und Geldspenden verwenden den Rechnungsnummernkreis. Vorhandene Nummern bleiben unverändert; verwendete Werte können nicht erneut vergeben werden.')) ?></p><p><?= e($settingsText('Bei einer neuen Mitgliedschaft bedeutet eine leere Mitgliedsnummer: automatisch vergeben. Der Zähler läuft auch über Jahreswechsel weiter; das Datum stammt aus dem Beleg- bzw. Eintrittsdatum.')) ?></p><div class="settings-actions"><a class="btn btn-outline theme-secondary button secondary" href="?view=settings&amp;tab=numbers"><?= e($settingsText('Verwerfen')) ?></a><button class="btn btn-solid theme-primary"><?= e($settingsText('Nummernkreise speichern')) ?></button></div></section></form>
