<?php declare(strict_types=1);
use Kulturhus\Verein\{TaxAnnualReport,TaxAutoPreparation,TaxFilingScope,TaxFormSchema,TaxUsability};
$previewReturn=$previewMode==='return';
$previewActor=(string)$_SESSION['actor'];
$previewUrl=static fn(string $mode):string=>url($startRoute+['tax_preview'=>$mode]).'#tax-preview';
$previewMoney=static fn(int $amount):string=>number_format($amount/100,2,',','.').' €';
$previewAuto=null;$previewReport=null;
try{
    if($previewReturn&&$startYear===2025&&$startBasis!=='balance'){
        $previewAuto=(new TaxAutoPreparation($db,$previewActor))->preview($startYear);
    }else{
        $previewReport=(new TaxAnnualReport($db,$previewActor))->build($startYear);
    }
}catch(Throwable $failure){
    ?><p role="alert" class="error"><?= e($failure instanceof DomainException?$failure->getMessage():'Die Vorschau konnte nicht geladen werden. Bitte das Jahr erneut öffnen.') ?></p><?php return;
}
?>
<section class="card" id="tax-preview" data-tax-preview="<?= e($previewMode) ?>">
<h2><?= $previewReturn?'Steuererklärung':'Jahresabschluss' ?> <?= $startYear ?> · Vorschau</h2>
<p><strong>Vorläufiger Stand</strong> · Die Vorschau liest gespeicherte Daten. Sie löst keine Abgabe aus.</p>
<nav class="general-settings-actions">
<a class="btn btn-outline theme-secondary" href="<?= e($previewUrl($previewReturn?'annual':'return')) ?>"><?= $previewReturn?'Jahresabschluss ansehen':'Steuererklärung ansehen' ?></a>
<a class="btn btn-outline theme-secondary" href="<?= e(url($startRoute)) ?>">Zur Jahresauswahl</a></nav>
<?php if($previewReport):
    $totals=$previewReport['totals'];
    $moneyColumns=['income_cents'=>'Einnahmen','expense_cents'=>'Ausgaben','result_cents'=>'Saldo'];
    $unmatched=array_filter($previewReport['rows'],static fn($r)=>$r['entry_id']===null);
    $pending=count(array_unique(array_column($unmatched,'transaction_id')));
?>
<p>Abschlussart · <strong><?= e(match($startBasis){'euer'=>'Einnahmenüberschussrechnung (EÜR)','balance'=>'Bilanz und Gewinn- und Verlustrechnung',default=>'Noch zu klären'}) ?></strong></p>
<h3>Erfasste Zahlungen im Kalenderjahr <?= $startYear ?></h3>
<p>Der Saldo kann sich vom steuerlichen Ergebnis unterscheiden. Er umfasst auch noch nicht zugeordnete Umsätze. Private Auslagen ohne erfasste Erstattung sind im Zahlungsjournal nicht enthalten.</p>
<?php if(!$previewReport['rows']): ?><p role="status">Für dieses Jahr sind keine Zahlungen erfasst. Bitte die Vollständigkeit prüfen.</p>
<?php else: ?>
<div class="table-scroll"><table class="table"><thead><tr><th>Vereinsbereich</th><?php foreach($moneyColumns as $label): ?><th><?= e($label) ?></th><?php endforeach ?></tr></thead><tbody>
<?php foreach($previewReport['spheres'] as $s):if(!$s['row_count'])continue; ?>
<tr><th scope="row"><?= e($s['label']) ?></th><?php foreach($moneyColumns as $column=>$label): ?><td><?= e($previewMoney($s[$column])) ?></td><?php endforeach ?></tr>
<?php endforeach ?></tbody><tfoot><tr><th>Gesamt</th><?php foreach($moneyColumns as $column=>$label): ?><td><strong><?= e($previewMoney($totals[$column])) ?></strong></td><?php endforeach ?></tr></tfoot></table></div>
<?php if($pending): ?><p class="notice"><a href="<?= e(url(['view'=>'finance','tab'=>'bank','assignment'=>'pending','bank_from'=>$startYear.'-01-01','bank_to'=>$startYear.'-12-31'])) ?>"><?= $pending ?> Bankumsätze mit offenem Betrag ansehen</a></p><?php endif ?>
<?php if($previewReport['issues']): ?><details><summary>Hinweise zur Buchführung</summary><ul><?php foreach($previewReport['issues'] as $issue): ?><li><?= e($issue['message']) ?></li><?php endforeach ?></ul></details><?php endif ?>
<details><summary>Einzelne Konten ansehen</summary><ul><?php foreach($previewReport['accounts'] as $account): ?><li><?= e(trim($account['account_code'].' '.$account['account_name'])?:'Ohne Konto') ?> · <?= e($previewMoney($account['result_cents'])) ?></li><?php endforeach ?></ul></details>
<?php endif ?>
<p><a href="<?= e(url(['view'=>'finance','tab'=>'tax','tax_review'=>'1','year'=>$startYear])) ?>">Kassenprüfung <?= $startYear ?> öffnen</a></p>
<?php endif ?>
<?php if($previewReturn): ?>
<h3>Steuerliche Jahresangaben</h3>
<?php if(!$startProfile['version']): ?><p>Die Vorschläge aus den Vereinseinstellungen sind für dieses Jahr noch unbestätigt.</p><?php endif ?>
<dl class="data-list"><?php foreach(TaxFilingScope::questions() as $key=>$q):$v=$startProfile['scope']['answers'][$key]??'unknown'; ?>
<dt><?= e(TaxUsability::scopeLabel($key)) ?></dt><dd><?= e($q['options'][$v]??'Offen') ?></dd>
<?php endforeach ?></dl>
<?php if($previewAuto):
    $map=$previewAuto['mapping'];$from=(int)$previewAuto['bundle']['snapshot']['from'];
    $schemaFields=[];
    try{$schemaFields=TaxFormSchema::load($map['data_version'])->fields($map['counts']);}catch(Throwable){}
    $description=['E8000101'=>'Vereinsname','E8000501'=>'Geschäftsleitung','E8000601'=>'Sitz','E8001105'=>'Rechtsform','E8001505'=>'Steuerbefreiung','E8001506'=>'Umfang der Befreiung','E8400902'=>'Erstes Jahr','E8400903'=>'Letztes Jahr','E8401004'=>'Zweck','E8401601'=>'Satzung vom','E8401703'=>'Beitragsbeschluss vom','E8401901'=>'Einnahmengrenze','AbsName'=>'Absender','AbsOrt'=>'Ort','AbsStr'=>'Straße','AbsPlz'=>'PLZ','StNr'=>'Steuernummer'];
?>
<h3>Gemeinnützigkeit · KSt 1 und Anlage Gem · <?= $from===$startYear?$startYear:$from.'–'.$startYear ?></h3>
<p>Mit dem Hauptformular KSt 1 und der Anlage Gem macht der Verein Angaben zur Gemeinnützigkeit. Ob eine Erklärung ansteht, richtet sich nach dem Prüfungszeitraum und den Vorgaben des Finanzamts. Die Jahresauswahl allein bedeutet keine Abgabepflicht oder Steuerzahlung.</p>
<p>Berechneter Entwurf aus den gespeicherten Angaben. Dies ist keine amtlich geprüfte Formularansicht.</p>
<?php foreach($previewAuto['bundle']['snapshot']['reports'] as $y=>$r): ?><p><?= (int)$y ?> · Einnahmen <?= e($previewMoney($r['annual']['totals']['income_cents'])) ?> · Ausgaben <?= e($previewMoney($r['annual']['totals']['expense_cents'])) ?></p><?php endforeach ?>
<?php if($map['issues']): ?><details class="notice"><summary>Offene Prüfungen (<?= count($map['issues']) ?>)</summary><ul><?php foreach(array_unique($map['issues']) as $issue): ?><li><?= e($issue) ?></li><?php endforeach ?></ul></details><?php endif ?>
<div class="table-scroll"><table class="table"><thead><tr><th>Formular</th><th>Feld</th><th>Vorbereiteter Wert</th></tr></thead><tbody>
<?php foreach($map['fields'] as $key=>$value):
    $path=$map['origins'][$key]['path']??'';$field=basename($path);$meta=$schemaFields[$key]??[];
    $label=$meta['label']??$description[$field]??$field;
    if($field==='E8401004')$value=match((string)$value){'51'=>'Kunst und Kultur · Beiträge abziehbar (51)','52'=>'Kunst und Kultur · Beiträge nicht abziehbar (52)',default=>$value};
    if(preg_match('/^E840090([456])$/D',$field,$matches))$label='Gesamteinnahmen '.($startYear-((int)$matches[1]-4)).' in vollen Euro';
?>
<tr><td><?= e(explode('/',$path)[0]) ?></td><td><?= e($label) ?></td><td><?= e($value) ?></td></tr>
<?php endforeach ?></tbody></table></div>
<?php else: ?><p>Für dieses Jahr zeigt die Vorschau das Zahlungsjournal und die Jahresangaben. Gespeicherte Einzelformulare findest du unter Steuererklärungen.</p><?php endif ?>
<p><a href="<?= e(url($startRoute+['tax_filings'=>'1'])) ?>">Steuererklärungen und verfügbare PDF-Vorschauen öffnen</a></p>
<?php endif ?>
<a class="btn btn-solid theme-primary" href="<?= e(url($startNext)) ?>">Angaben ergänzen</a>
</section>
