<?php declare(strict_types=1);
require_once __DIR__.'/../../src/Documents/AnnualDuesPortal.php';
try{
    $duesFiles=(new \Kulturhus\Verein\AnnualDuesPortal($db,(string)$_SESSION['actor']))->listing();
}catch(Throwable){echo '<p role="status">Jahresnachweise sind vorübergehend nicht verfügbar.</p>';return;}
if(!$duesFiles)return;
?>
<section class="dwf-card personal-document-section" id="personal-dues">
<h2>Zuwendungsbestätigungen für Mitgliedsbeiträge</h2>
<p>Nach Zahlungsjahr geordnet. Familienbeiträge erscheinen nur beim hinterlegten Beitragszahler.</p>
<?php foreach($duesFiles as $annualFile):
 $link=['view'=>'portal','tab'=>'documents','dues_payment_year'=>$annualFile['year']]; ?>
<article class="personal-document-item">
<h3><?= e($annualFile['year'].' · '.$pdMoney($annualFile['amount'])) ?> bezahlt</h3>
<?php foreach($annualFile['files'] as $certificate): ?>
<a class="btn btn-solid theme-primary dwf-button" href="<?= e(url($link+['dues_certificate'=>$certificate])) ?>">Zuwendungsbestätigung <?= e($annualFile['year']) ?> als PDF herunterladen</a>
<?php endforeach ?>
<?php if($annualFile['waiting']): ?><p>Die unterschriebene Fassung steht noch aus.</p><?php endif ?>
<?php if($annualFile['draft']): ?>
<p>Entwurf über <?= e($pdMoney($annualFile['pending'])) ?>. Bitte noch nicht beim Finanzamt einreichen.</p>
<a class="btn btn-outline theme-secondary dwf-button" href="<?= e(url($link+['dues_certificate'=>'draft'])) ?>">Entwurf <?= e($annualFile['year']) ?> als PDF ansehen</a>
<?php endif ?>
</article><?php endforeach ?>
</section>
