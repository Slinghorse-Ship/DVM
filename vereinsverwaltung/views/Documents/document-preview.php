<?php declare(strict_types=1);use Kulturhus\Verein\SettingsSchema;
$previewLabel=$settingsText??static fn(string $source):string=>\Kulturhus\Native\Language\GeneralSettingsMessages::formLabel($source,$managerLanguageMessages??[]);
$p=$document['paper'];$v=$document['values']; ?>
<div class="document-scroll"><article class="document-sheet" aria-label="<?= e($previewLabel('Briefpapier Vorschau')) ?>" data-document-sheet>
<template data-paper-values><?= e(json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)) ?></template><template data-paper-config><?= e(json_encode($p,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)) ?></template>
<header class="document-header" data-document-header><?php if($p['logo']!==''): ?><img src="<?= e(url(['settings_asset'=>$p['logo']])) ?>" alt="<?= e($previewLabel('Vereinslogo')) ?>" data-document-logo><?php else: ?><img alt="<?= e($previewLabel('Vereinslogo')) ?>" hidden data-document-logo><?php endif ?><div data-document-header-text><?= nl2br(e($p['header_text'])) ?></div></header>
<div class="document-sender" data-document-sender><?= e(implode(' · ',array_filter([$p['sender_name'],$p['sender_street'],$p['sender_address2'],$p['sender_city']]))) ?></div>
<div class="document-address"><div>Alex Muster<br>Musterweg 1<br>00000 Musterort</div><dl><dt><?= e($previewLabel('Rechnungs-Nr.')) ?></dt><dd><?= e($v['RECHNUNGSNUMMER']) ?></dd><dt data-preview-contact <?= !$p['show_contact']?'hidden':'' ?>><?= e($previewLabel('Mitgl./Kontakt-Nr.')) ?></dt><dd data-preview-contact <?= !$p['show_contact']?'hidden':'' ?>><?= e($v['MITGLIEDSNUMMER']) ?></dd><dt><?= e($previewLabel('Rechnungsdatum')) ?></dt><dd><?= e($v['RECHNUNGSDATUM']) ?></dd><dt data-preview-delivery <?= !$p['show_delivery']?'hidden':'' ?>><?= e($previewLabel('Lieferdatum')) ?></dt><dd data-preview-delivery <?= !$p['show_delivery']?'hidden':'' ?>><?= e($v['LIEFERDATUM']) ?></dd></dl></div>
<div class="document-body"><h2 data-preview-title><?= e($previewLabel($document['title'])) ?></h2><div data-preview-message-body <?= ($document['preview_style']??($document['title']==='Spendenbegleitschreiben'?'message':'positions'))!=='message'?'hidden':'' ?>><?= SettingsSchema::html($document['text']['message']) ?></div><div data-preview-positions-body <?= ($document['preview_style']??'positions')==='message'?'hidden':'' ?>><p data-preview-intro><?= SettingsSchema::html($document['text']['intro']) ?></p><table class="table"><thead><tr><th><?= e($previewLabel('Bezeichnung')) ?></th><th><?= e($previewLabel('Menge')) ?></th><th><?= e($previewLabel('Einheit')) ?></th><th><?= e($previewLabel('MwSt.')) ?></th><th><?= e($previewLabel('Gesamt')) ?></th></tr></thead><tbody><?php foreach($document['positions'] as $row): ?><tr><?php foreach($row as $cell): ?><td><?= e($cell) ?></td><?php endforeach ?></tr><?php endforeach ?></tbody></table><div class="document-totals"><p><?= e($previewLabel('Nettobetrag')) ?> <span><?= e($document['net']) ?></span></p><p><?= e($previewLabel('Umsatzsteuer')) ?> <span><?= e($document['tax']) ?></span></p><p><strong><?= e($previewLabel('Gesamtbetrag')) ?> <span><?= e($document['gross']) ?></span></strong></p></div><div data-preview-closing><?= SettingsSchema::html($document['text']['closing']) ?></div></div>
<?php $transferSample=\Kulturhus\Verein\DocumentPreview::transferSample($document); ?>
<div data-preview-payment-reference <?= empty($document['payment_reference'])?'hidden':'' ?>>
<?php if($transferSample): ?>
<div class="document-transfer">
<div><strong><?= e($previewLabel('Mit der Banking-App überweisen')) ?></strong>
<br><?= e($previewLabel('Empfänger:')) ?> <?= e($transferSample['holder']) ?>
<br>IBAN: <?= e($transferSample['iban']) ?>
<br>Vorschau ohne Zahlbetrag im QR-Code
<br><?= e($previewLabel('Verwendungszweck bei Überweisung:')) ?> <span><?= e($previewLabel('VORSCHAU')) ?></span>
<br><strong><?= e($previewLabel('Muster · Bitte nicht überweisen.')) ?></strong></div>
<img src="data:image/png;base64,<?= e($transferSample['image']) ?>" width="96" height="96" alt="Überweisungs-QR-Code für die Vorschau ohne Betrag">
</div>
<?php else: ?>
<p><strong><?= e($previewLabel('Verwendungszweck bei Überweisung:')) ?></strong> <span><?= e($document['payment_reference']??'') ?></span></p>
<?php if(in_array($document['preview_group']??'', ['texts_invoices','texts_contributions'],true)): ?>
<p><?= e($previewLabel('Für den QR-Code müssen Kontoinhaber und gültige IBAN hinterlegt und für dich sichtbar sein.')) ?></p>
<?php endif;endif ?>
</div></div><div class="document-watermark" aria-hidden="true"><?= e($previewLabel('ENTWURF')) ?></div>
<footer class="document-footer"><?php foreach(['footer_left','footer_middle','footer_right'] as $key): ?><div data-document-footer="<?= $key ?>"><?= SettingsSchema::html($p[$key]) ?></div><?php endforeach ?></footer><div class="document-note"><?= e($previewLabel('Vorschau mit Musterempfänger · keine versendete Rechnung oder Zuwendungsbestätigung')) ?></div>
</article></div>
