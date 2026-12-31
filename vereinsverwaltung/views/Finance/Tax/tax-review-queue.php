<?php declare(strict_types=1);
require_once __DIR__.'/../../../src/Finance/Tax/TaxReviewQueue.php';
if(input($_GET,'tax_entries')==='1'){
    $route=['view'=>'finance','tab'=>'tax','tax_entries'=>'1'];
    $labels=['missing'=>'Steuerkonto oder Vereinsbereich fehlt','provisional'=>'Sammelposten aufteilen','check'=>'Kontenplan oder Vorsteuer prüfen','history'=>'Historisch zugeordnet'];
    $yearFilter=input($_GET,'year');
    $search=mb_substr(trim(input($_GET,'q')),0,100);
    $selected=input($_GET,'issue');
    if(($yearFilter!==''&&!preg_match('/^\d{4}$/D',$yearFilter))||($selected!==''&&!isset($labels[$selected]))){
        ?><p role="alert" class="error">Ungültiger Filter. <a href="<?= e(url($route)) ?>">Alle offenen Belege anzeigen</a></p><?php return;
    }
    $result=(new \Kulturhus\Verein\TaxReviewQueue($db,(string)$_SESSION['actor']))->pendingEntryPage($yearFilter,$search,$selected,(int)input($_GET,'p'));
    ['years'=>$years,'counts'=>$counts,'total'=>$total,'rows'=>$rows,'page'=>$page,'pages'=>$pages]=$result;
    $filtered=$route+['year'=>$yearFilter,'q'=>$search];
    ?>
    <div class="page-heading"><h1>Steuer · Offene Belegzuordnung</h1></div>
    <div class="content">
    <section class="card">
    <p>Jeder Beleg steht einmal in der Liste. Auch bezahlte Belege können noch ein Steuerkonto oder den passenden Vereinsbereich brauchen.</p>
    <form method="get" class="book-filter"><?= hidden('view','finance').hidden('tab','tax').hidden('tax_entries','1').hidden('issue',$selected) ?>
    <label><?= e(\Kulturhus\Native\Language\InvoiceOverviewMessages::text('Belegjahr',$managerLanguageMessages??[])) ?><select class="form-control" name="year"><option value=""><?= e(\Kulturhus\Native\Language\InvoiceOverviewMessages::text('Alle Jahre',$managerLanguageMessages??[])) ?></option><?php foreach($years as $yr): ?><option <?= (string)$yr===$yearFilter?'selected':'' ?>><?= $yr ?></option><?php endforeach ?></select></label>
    <label>Belegnummer oder Name<input class="form-control" name="q" maxlength="100" value="<?= e($search) ?>"></label>
    <button class="btn btn-solid theme-primary"><?= e(\Kulturhus\Native\Language\InvoiceOverviewMessages::text('Suchen',$managerLanguageMessages??[])) ?></button><a href="<?= e(url($route)) ?>"><?= e(\Kulturhus\Native\Language\ContentMessages::text('Zurücksetzen',$managerLanguageMessages??[])) ?></a></form>
    <nav class="module-tabs" aria-label="Was fehlt?">
    <?php foreach([''=>'Alle offenen']+$labels as $key=>$label): ?><a class="nav-link <?= $selected===$key?'active':'' ?>" <?= $selected===$key?'aria-current="page"':'' ?> href="<?= e(url($filtered+['issue'=>$key])) ?>"><?= e($label) ?> (<?= $key===''?$total:$counts[$key] ?>)</a><?php endforeach ?>
    </nav>
    <?php if($counts['history']): ?><p>Für <?= $counts['history'] ?> ältere Belege ist die interne Zuordnung nach SKR42 <?= \Kulturhus\Verein\TaxCatalog::HISTORICAL_REFERENCE ?> erfasst. Den Kontenplan des jeweiligen Belegjahres vor dem Export prüfen. <a href="<?= e(url($filtered+['issue'=>'history'])) ?>">Historische Belege ansehen</a></p><?php endif ?>
    <p>Weitere offene Vorgänge findest du im <a href="<?= e(url(['view'=>'finance','tab'=>'inbox','status'=>'open'])) ?>"><?= e(\Kulturhus\Native\Language\RoleMessages::text('Rechnungseingang',$managerLanguageMessages??[])) ?></a> und bei der <a href="<?= e(url(['view'=>'finance','tab'=>'bank','assignment'=>'pending'])) ?>">Bankzuordnung</a>.</p>
    </section>
    <?php if(!$rows): ?><p role="status"><?= $selected==='history'?'Keine historischen Belege für diese Auswahl.':'Für diese Auswahl gibt es keine offenen Belegzuordnungen.' ?></p>
    <?php else: ?><section class="card"><div class="table-scroll"><table class="table"><thead><tr><th>Beleg</th><th>Betrag</th><th><?= $selected==='history'?'Vergleichskonto':'Was fehlt?' ?></th><th>Aktion</th></tr></thead><tbody>
    <?php foreach($rows as $row):
        $receipt=['view'=>'finance','tab'=>'receipts','entry'=>$row['id']]; ?>
    <tr><td><a href="<?= e(url($receipt)) ?>"><?= e($row['number']) ?></a><br><?= e(dateDe($row['date']).' · '.$row['who']) ?></td>
    <td><?= e(euro($row['amount'])) ?></td><td><?php if($selected==='history'): foreach($row['accounts'] as $code=>$name): ?><div><?= e($code.' · '.$name) ?></div><?php endforeach;else: foreach($row['issues'] as $code=>$msg): ?><div><?= e(match($code){
        'missing_account'=>'Steuerkonto wählen','missing_sphere'=>'Vereinsbereich wählen','technical_sphere'=>'Sammelposten durch passenden Vereinsbereich ersetzen',
        'unknown_catalog'=>'Kontenplan für das Belegjahr prüfen',default=>$msg}) ?></div><?php endforeach;endif ?></td>
    <td><?php if($result['can_write']): ?><a class="btn btn-outline theme-secondary" href="<?= e(url($receipt+['edit_positions'=>1])) ?>">Zuordnung bearbeiten</a><?php else: ?><a href="<?= e(url($receipt)) ?>">Ansehen</a><?php endif ?></td></tr>
    <?php endforeach ?></tbody></table></div>
    <nav><?php if($page>1): ?><a href="<?= e(url($filtered+['issue'=>$selected,'p'=>$page-1])) ?>">← Zurück</a><?php endif ?> Seite <?= $page ?> von <?= $pages ?> <?php if($page<$pages): ?><a href="<?= e(url($filtered+['issue'=>$selected,'p'=>$page+1])) ?>">Weiter →</a><?php endif ?></nav>
    </section><?php endif ?></div>
    <?php return;
}
$reviewYearRaw=input($_GET,'year',date('Y'));
if(!preg_match('/^[0-9]{4}$/D',$reviewYearRaw))throw new DomainException('Bitte ein gültiges Jahr auswählen.');
$review=(new \Kulturhus\Verein\TaxReviewQueue($db,(string)$_SESSION['actor']))->build((int)$reviewYearRaw);
$reviewSearch=mb_substr(input($_GET,'q'),0,200);
$reviewMatches=static fn($row)=>$reviewSearch===''||mb_stripos(implode(' ',[$row['number'],$row['title'],$row['counterparty'],$row['date'],...array_column($row['reasons'],'message')]),$reviewSearch)!==false;
$reviewRows=array_values(array_filter($review['rows'],$reviewMatches));
$reviewUndated=array_values(array_filter($review['undated_rows'],$reviewMatches));
?>
<link rel="stylesheet" href="tax-review-queue.css?v=1">
<div class="page-heading"><h1>Kassenprüfung – Nacharbeiten</h1></div>
<div class="content tax-review-queue">
<section class="card"><h2>Was muss noch geklärt werden?</h2><p>Hier stehen noch nicht erfasste Eingangsrechnungen und fehlende Zuordnungen aus den gespeicherten Belegen und Kontoumsätzen. Öffnen Sie einen Vorgang, korrigieren Sie die Angaben und kehren Sie zur Liste zurück. Erledigte Punkte verschwinden nach dem erneuten Anzeigen automatisch.</p>
<p>Auch noch nicht bezahlte Rechnungen werden geprüft. Eine leere Liste bestätigt noch keine vollständige oder korrekte Steuererklärung.</p>
<details><summary>Welche Daten werden geprüft?</summary><p>Belege werden nach ihrem Belegdatum berücksichtigt, Zahlungen nach ihrem Zahlungsdatum. Bei offenen Eingangsrechnungen wird das Rechnungsdatum aus einer aktuellen Erkennung verwendet. Ohne eindeutiges Rechnungsjahr erscheint die Datei gesondert unter „Rechnungsjahr noch prüfen“.</p><p>Die Beträge dieser Liste dürfen nicht zu einem Jahresergebnis addiert werden. Erkennungsvorschläge sind noch keine Buchung oder Zahlung.</p><p>Die Liste ist eine Arbeitshilfe für Kassenwart und Kassenprüfung. Nicht importierte Unterlagen kann sie nicht erkennen. Ein leerer BU-Schlüssel wird nicht pauschal als Fehler behandelt.</p></details>
<?php if(!$review['can_write']): ?><p>Sie können die Angaben ansehen. Bitte den Kassenwart um die erforderlichen Korrekturen bitten.</p><?php endif ?>
<form method="get" class="tax-review-filters"><?= hidden('view','finance').hidden('tab','tax').hidden('tax_review','1') ?><label><?= e(\Kulturhus\Native\Language\NumberingMessages::text('Jahr',$managerLanguageMessages??[])) ?><select class="form-control" name="year"><?php for($yr=(int)date('Y');$yr>=2000;--$yr): ?><option value="<?= $yr ?>" <?= $yr===$review['year']?'selected':'' ?>><?= $yr ?></option><?php endfor ?></select></label><label>Vorgang oder Hinweis suchen<input class="form-control" name="q" maxlength="200" value="<?= e($reviewSearch) ?>" type="search"></label><button class="btn btn-solid theme-primary">Liste anzeigen</button></form>
<p><strong><?= count($reviewRows) ?> von <?= $review['count'] ?> Vorgängen</strong> mit Nacharbeiten im Jahr <?= $review['year'] ?>.</p><?php if($review['undated_count']): ?><p>Zusätzlich: <a href="#tax-inbox-undated"><?= $review['undated_count'] ?> Eingangsrechnungen mit ungeklärtem Jahr prüfen</a>.</p><?php endif ?><a class="btn btn-outline theme-secondary button secondary" href="<?= e(url(['view'=>'finance','tab'=>'tax','tax_year'=>$review['year']])) ?>">Zur Steuervorbereitung</a></section>
<?php if(!$reviewRows): ?><section class="card"><h2><?= $reviewSearch!==''?'Keine Treffer im gewählten Jahr':'Keine zugeordneten Nacharbeiten im gewählten Jahr' ?></h2><p><?= $reviewSearch!==''?'Prüfen Sie auch die Rechnungen mit ungeklärtem Jahr oder entfernen Sie den Suchtext.':($review['undated_count']?'Bitte die Eingangsrechnungen mit ungeklärtem Jahr unten prüfen.':'Bitte zusätzlich nicht importierte Unterlagen und die Jahresangaben in der Steuervorbereitung prüfen.') ?></p></section><?php endif ?>
<?php $renderReviewRow=static function(array $row,bool $canWrite):void {
    // A payment reversal can be negative, including amounts below one euro.
    $cents=$row['cents'];
    $amount=$cents===null?'Betrag noch prüfen':sprintf('%s%d.%02d EUR',$cents<0?'-':'',abs(intdiv($cents,100)),abs($cents%100));
?><article class="card"><h2><?= e($row['title']) ?></h2><p><strong><?= e($row['number']) ?></strong> · <?= ($row['date_basis']??'')==='document_fallback'?'Dokumentdatum ':'' ?><?= e($row['date']) ?> · <?= e($amount) ?></p><?php if($row['counterparty']!==''): ?><p><?= e($row['counterparty']) ?></p><?php endif ?><?php foreach($row['basis'] as $basis): ?><p class="muted"><?= e($basis) ?></p><?php endforeach ?><ul><?php foreach($row['reasons'] as $reason): ?><li><?= e($reason['message']) ?></li><?php endforeach ?></ul><a class="btn btn-solid theme-primary button" href="<?= e($row['url']) ?>"><?= $canWrite?(str_starts_with($row['id'],'inbox:')?'Rechnung prüfen und erfassen':'Vorgang öffnen und korrigieren'):'Vorgang ansehen' ?></a></article><?php };
foreach($reviewRows as $row)$renderReviewRow($row,$review['can_write']); ?>
<?php if($review['undated_count']): ?><section class="card" id="tax-inbox-undated"><h2>Rechnungsjahr noch prüfen</h2><p><strong><?= count($reviewUndated) ?> von <?= $review['undated_count'] ?> offenen Eingangsrechnungen</strong> haben noch kein verlässlich erkanntes Rechnungsjahr. Sie sind keinem Steuerjahr zugeordnet und werden deshalb bei jeder Jahresauswahl hier angezeigt.</p></section><?php foreach($reviewUndated as $row)$renderReviewRow($row,$review['can_write']);endif ?>
</div>
