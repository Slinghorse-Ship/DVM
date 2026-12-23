<?php declare(strict_types=1); ?>
<p role="status"><?php if(\Kulturhus\Verein\DonationSignature::enabled($signatureTax)): ?>
<strong>Faksimile eingeschaltet</strong> · Anzeige vom <?= e(dateDe($signatureTax['receipt_notified_on'])) ?>.
<?php if($mayIssue):try{(new \Kulturhus\Verein\DonationSignature($db,(string)$_SESSION['actor']))->procedure($signatureTax);}catch(DomainException $ex){ ?>
<strong>Ausstellung gesperrt.</strong> <?= e($ex->getMessage()) ?><?php }endif ?>
<?php else: ?><strong>Faksimile ausgeschaltet.</strong> Bescheinigungen von Hand unterschreiben.<?php endif ?></p>
<p>Die gespeicherte Vorstandsunterschrift erscheint nach dem Speichern auf neuen Geldspendenbescheinigungen und Bestätigungen für abziehbare Beiträge. Das gilt auch für Sammelbestätigungen ohne Verzicht. Für Sachspenden und Aufwandsverzichte bleibt die Unterschrift von Hand erforderlich.</p>
<?php if($mayIssue): ?>
<p>Dieselbe Unterschrift gilt für die Ehrenamtsbestätigung zur Hygienebelehrung.
<?php if((new \Kulturhus\Verein\BoardSignature($db,(string)$_SESSION['actor']))->canUse()): ?>
<a href="?view=settings&amp;tab=account#vorstands-unterschrift">Unter Mein Account einmal hochladen oder zeichnen</a>.
<?php else: ?>Der erste Vorstand oder ein Superuser verwaltet sie unter „Mein Account“.<?php endif ?></p>
<details><summary>Was muss der Verein vor dem Einschalten tun?</summary>
<p>Das Verfahren dem zuständigen Finanzamt anzeigen und den Nachweis aufbewahren. Der erste Vorstand oder ein Superuser mit Finanzschreibrecht setzt einmalig den Haken, trägt das tatsächliche Anzeigedatum ein und speichert. Danach genügt das Ausstellen der Bescheinigung. Zum Abschalten Haken entfernen und speichern.</p>
<p>Amtliche Muster verwenden, das Verfahren dokumentieren, vor fremden Zugriffen schützen und die Beträge mit der Buchhaltung abstimmen. Bewahrt die Nachweise für eine Prüfung auf.</p></details>
<?php endif ?>
