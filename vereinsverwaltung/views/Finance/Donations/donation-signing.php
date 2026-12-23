<?php declare(strict_types=1);
use Kulturhus\Verein\DonationSignature;
$receipt=$signingState['receipt'];
$guard=csrf().hidden('doc',$docId).hidden('receipt_id',$receipt);
?>
<div data-donation-signing>
<?php if($signingState['automatic']): ?>
<h3>Mit Vorstandsunterschrift ausgestellt</h3>
<p>Das Faksimile und der Hinweis auf die Anzeige beim Finanzamt vom <?= e(dateDe($signingState['date'])) ?> sind im PDF enthalten. Du brauchst nichts hochzuladen.</p>
<?php elseif($signingState['scan']): ?>
<h3>Unterschriebene Fassung hinterlegt</h3>
<p><a class="btn btn-solid theme-primary" href="<?= e(url(['document_file'=>$signingState['scan']])) ?>">Unterschriebenes PDF herunterladen</a></p>
<p>Die Druckvorlage bleibt als Original erhalten.</p>
<?php else: ?>
<?php if($signingState['paper']): ?>
<h3>Doppel auf Papier abgelegt</h3>
<p>Eine unterschriebene PDF-Datei ist noch nicht hinterlegt. Ein zusätzlicher Scan ist freiwillig.</p>
<?php else: ?>
<h3>Unterschrift noch offen</h3>
<?php if($signingState['personal']): ?>
<p>Bei Sachspenden und Aufwandsverzichten gilt die automatische Vorstandsunterschrift nicht.</p>
<?php endif ?>
<ol>
<li><a href="<?= e(url(['document_file'=>$docId])) ?>">Druckvorlage öffnen</a> und alle Seiten ausdrucken.</li>
<li>Von der zeichnungsberechtigten Person von Hand unterschreiben lassen und das Doppel aufbewahren.</li>
<?php if($signingState['personal']): ?>
<li>Den Ablageort im Verein eintragen oder alle Seiten zusammen als PDF hochladen. Die Nachweise zum Wert der Spende ebenfalls aufbewahren.</li>
<?php else: ?><li>Alle Seiten zusammen als PDF scannen und hochladen.</li><?php endif ?>
</ol>
<?php endif ?>
<?php if($finance->canWrite()): ?>
<?php if($signingState['personal']&&!$signingState['paper']): ?>
<details data-paper-archive><summary>Doppel auf Papier abgelegt? Ablageort eintragen</summary>
<form method="post" data-navigation-native class="doc-form">
<?= $guard.hidden('action','donation-paper-archive') ?>
<label>Wo liegt das Doppel?<input class="form-control" name="location" maxlength="120" placeholder="z. B. Spendenordner 2026, Fach 1" required></label>
<label><input type="checkbox" class="check" name="paper_checked" value="1" required> Ich habe die Unterschrift von Hand und alle Seiten der Nummer <?= e($receipt) ?> geprüft und das Doppel hier abgelegt.</label>
<button class="btn btn-solid theme-primary">Papierablage bestätigen</button>
</form>
</details>
<?php endif ?>
<?php if($signingState['paper']): ?><details><summary>Optional einen Scan hinzufügen</summary><?php endif ?>
<form method="post" enctype="multipart/form-data" data-navigation-native data-signed-upload class="doc-form">
<?= $guard.hidden('action','donation-sign-upload') ?>
<label>Unterschriebenes PDF auswählen (bis 10 MB)<input class="form-control" type="file" name="signed_receipt" accept=".pdf,application/pdf" required></label>
<label><input class="check" type="checkbox" name="checked" value="1" required> Ich habe die Unterschrift, die Anschrift, die Nummer <?= e($receipt) ?> und alle Seiten geprüft.</label>
<button class="btn btn-solid theme-primary"><?= $signingState['dues']?'Unterschriebenes PDF im Beitragszahlerkonto hinterlegen':'Unterschriebenes PDF hochladen' ?></button>
</form>
<?php if($signingState['paper']): ?></details><?php endif ?>
<?php else: ?><p>Für die Ablage ist Finanzschreibrecht erforderlich.</p><?php endif ?>
<?php if($signingState['personal']&&!$signingState['paper']&&!$signingState['review']&&$finance->canWrite()):
try{$personalBoard=(new DonationSignature($db,(string)$_SESSION['actor']))->personalSigner($signingState['signatory']);}catch(DomainException){$personalBoard=null;}
if($personalBoard): ?>
<details data-personal-approval><summary>Optional die interne Prüfung dokumentieren</summary>
<p>Diese interne Notiz ersetzt die Unterschrift von Hand auf der Bescheinigung nicht.</p>
<form method="post" data-navigation-native class="doc-form">
<?= $guard.hidden('action','donation-sign-review') ?>
<label><input type="checkbox" name="checked" class="check" value="1" required> Ich, <?= e($personalBoard['name']) ?>, habe die Bescheinigung <?= e($receipt) ?> und die Nachweise geprüft.</label>
<button data-approve class="btn btn-outline theme-secondary">Interne Prüfung speichern</button>
</form></details>
<?php endif;endif ?>
<?php endif ?>
<?php if($signingState['paper']): ?><p>Ablageort des Papierdoppels · <strong><?= e($signingState['location']) ?></strong>. <a href="<?= e(url(['document_file'=>$signingState['paper']])) ?>">Ablagevermerk ansehen</a></p><?php endif ?>
<?php if($signingState['review']): ?><p><a href="<?= e(url(['document_file'=>$signingState['review']])) ?>">Interne Prüfung ansehen</a></p><?php endif ?>
</div>
