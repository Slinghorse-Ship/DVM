<?php declare(strict_types=1);
use Kulturhus\Verein\Web\{MailingPage,MailingForm};
use Kulturhus\Native\Language\MailingMessages;
$mailingPageState??=MailingPage::prepare($db,(string)$_SESSION['actor'],$_GET);
$s=$mailingPageState;if($s['status']>=400&&http_response_code()<400)http_response_code($s['status']);
$t=static fn(string $text,array $values=[]):string=>MailingMessages::text($text,$managerLanguageMessages??MailingMessages::messages('de'),$values);
$mailboxText=static fn(string $source):string=>\Kulturhus\Native\Language\MailboxMessages::text($source,$managerLanguageMessages??[]);
$m=$s['mailing'];$f=$s['form'];$context=$s['context'];
$filters=$context===null?[]:array_filter(['mailing_q'=>$context['query'],'mailing_state'=>$context['state'],'mailing_page'=>(string)$context['page']],static fn($v)=>$v!=='');
$link=static fn(array $extra=[]):string=>MailingForm::url($extra+$filters);
$states=['draft'=>'Entwurf','queued'=>'Im Postausgang','sent'=>'An Mailserver übergeben','cancelled'=>'Abgebrochen','pending'=>'Ausstehend','sending'=>'Versand läuft','uncertain'=>'Ergebnis prüfen','blocked'=>'Gesperrt'];
?>
<link rel="stylesheet" href="mailbox-workflows.css?v=20261220-4">
<section data-mailbox-workspace>
<div class="mx-shell mx-send" data-mailbox>
<div class="mx-head">
 <h1><?= e($t('Rundmails & Briefe')) ?></h1>
 <nav class="mx-accounts" aria-label="<?= e($mailboxText('Postfach')) ?>">
 <?php foreach(\Kulturhus\Verein\Communication\Mailbox::ACCOUNTS as$mailboxId=>$mailboxLabel): ?>
  <a aria-label="<?= e($mailboxText('Postfach').' · '.$mailboxText($mailboxLabel)) ?>" href="<?= e('?'.http_build_query(['view'=>'messages','tab'=>'inbox','mailbox_account'=>$mailboxId])) ?>"><?= e($mailboxText($mailboxLabel)) ?></a>
 <?php endforeach ?>
 </nav>
 <a class="mx-out" href="?view=messages&amp;tab=letter"><?= e($t('Einzelbrief')) ?></a>
</div>
<div data-mailing-page data-mailing-mode="<?= e($s['mode']) ?>">
<?php if($s['error']!==''): ?><div class="error" role="alert" tabindex="-1"><?= e($t($s['error'])) ?></div><?php endif ?>
<?php if($s['notice']!==''): ?><p class="notice" role="status"><?= e($t($s['notice'])) ?></p><?php endif ?>
<?php if($s['mode']!=='list'): ?><a class="mx-back" href="<?= e($link()) ?>">← <?= e($t('Zur Sendungsübersicht')) ?></a><?php endif ?>
<?php if($s['mode']==='list'):$catalogue=$s['catalogue']; ?>
<section class="mx-list"><div class="mx-send-heading"><h2><?= e($t('Sendungen & Postausgang')) ?></h2><a class="btn btn-solid theme-primary mx-new" href="<?= e($link(['new_mailing'=>'1'])) ?>"><span aria-hidden="true">＋ </span><?= e($t('Neue Sendung')) ?></a></div>
<form method="get" role="search" data-mailing-search><?= hidden('view','messages') ?><label><span class="mx-sr"><?= e($t('Betreff suchen')) ?></span><input placeholder="<?= e($t('Betreff suchen')) ?>" class="form-control" type="search" name="mailing_q" value="<?= e($catalogue['query']) ?>" maxlength="200"></label><label><span class="mx-sr"><?= e($t('Status')) ?></span><select class="form-select form-control" name="mailing_state"><option value=""><?= e($t('Alle Status')) ?></option><?php foreach(MailingForm::STATES as$status): ?><option value="<?= e($status) ?>" <?= $catalogue['state']===$status?'selected':'' ?>><?= e($t($states[$status])) ?></option><?php endforeach ?></select></label><button class="mx-find btn btn-solid theme-primary" title="<?= e($t('Sendungen suchen')) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/></svg><span class="mx-sr"><?= e($t('Sendungen suchen')) ?></span></button></form>
<?php if(!$catalogue['rows']): ?><p><?= e($t($catalogue['total']===0&&$catalogue['query']===''&&$catalogue['state']===''?'Noch keine Sendungen. Wähle „Neue Sendung“, um Empfänger und Nachricht vorzubereiten.':'Keine Sendungen für diese Auswahl.')) ?></p><?php else: ?>
<table class="mx-mailings">
<thead class="mx-sr"><tr><th><?= e($t('Betreff')) ?></th><th><?= e($t('Erstellt')) ?></th><th><?= e($t('Status')) ?></th><th><?= e($t('Entwurf weiterbearbeiten')) ?></th></tr></thead>
<tbody>
<?php foreach($catalogue['rows'] as $row): ?>
<tr>
 <td><a href="<?= e($link(['mailing'=>$row['id']])) ?>"><strong><?= e($row['subject']) ?></strong></a></td>
 <td><time><?= e(dateDe(substr(localDateTime($row['created_at']),0,10))) ?></time></td>
 <td><span class="mx-state" data-state="<?= e($row['state']) ?>"><?= e($t($states[$row['state']]??$row['state'])) ?></span></td>
 <td><?php if($row['state']==='draft'): ?><a href="<?= e($link(['mailing'=>$row['id'],'edit_mailing'=>'1'])) ?>" aria-label="<?= e($t('Entwurf weiterbearbeiten').' · '.$row['subject']) ?>"><?= e($t('Bearbeiten')) ?></a><?php endif ?></td>
</tr>
<?php endforeach ?>
</tbody></table><?php endif ?>
<nav aria-label="<?= e($t('Seite')) ?>"><p><?= e($t('Seite {page} von {pages} · {total} Sendungen',$catalogue)) ?></p><div class="doc-actions"><?php if($catalogue['page']>1): ?><a class="btn btn-outline theme-secondary" href="<?= e($link(['mailing_page'=>(string)($catalogue['page']-1)])) ?>"><?= e($t('Zurück')) ?></a><?php endif ?><?php if($catalogue['page']<$catalogue['pages']): ?><a class="btn btn-outline theme-secondary" href="<?= e($link(['mailing_page'=>(string)($catalogue['page']+1)])) ?>"><?= e($t('Weiter')) ?></a><?php endif ?></div></nav></section>
<?php endif ?>
<?php if($s['mode']==='edit'&&$s['retry']&&$f!==null):$mailingPeople=$f['people'];$mailingAttachments=$f['attachments']; ?>
<form method="post" class="card" data-mailing-edit action="<?= e($link($f['id']===''?['new_mailing'=>'1']:['mailing'=>$f['id'],'edit_mailing'=>'1'])) ?>"><?= csrf().hidden('action','mailing-save').hidden('mailing',$f['id']).hidden('request_key',$f['key']) ?>
<h2><?= e($t('Sendungsentwurf')) ?></h2><?php require __DIR__.'/mailing-recipients.php'; ?>
<label><?= e($t('Betreff')) ?><input class="form-control" name="subject" value="<?= e($f['subject']) ?>" required></label><label><?= e($t('Nachricht')) ?><textarea class="form-control" name="body" rows="8" required><?= e($f['body']) ?></textarea></label><p><?= e($t('Betreff bis 200 Byte, Nachricht bis 10.000 Byte. Sonderzeichen können mehrere Byte belegen.')) ?></p>
<p><?= e($t('Die persönliche Anrede wird ergänzt. Bei gemeinsamer E-Mail-Adresse werden die Namen aller ausgewählten Personen gemeinsam angesprochen; es wird nur eine E-Mail versendet.')) ?></p>
<details><summary><?= e($t('Serienfelder')) ?></summary><p><?= e($t('Standardfelder: {{ANREDE}}, {{NAME}}, {{EMAIL}}, {{ADRESSE}}, {{MITGLIEDSNUMMER}}. Bei gemeinsamer E-Mail werden die Werte der ausgewählten Personen zusammengeführt.')) ?></p><label><?= e($t('Freie Felder (eine Zeile je FELD=Wert)')) ?><textarea class="form-control" name="merge_fields" rows="5"><?= e($f['merge_fields']) ?></textarea></label><p><?= e($t('Felder im Betreff oder Text einsetzen. Fehlende Werte werden vor dem Versand gemeldet.')) ?></p></details>
<fieldset><legend><?= e($t('Mailanhänge aus der Dokumentablage (zusammen bis 5 MB)')) ?></legend><p><?= e($t('Diese Dateien werden an alle ausgewählten Mail-Empfänger geschickt. Persönliche Mitglieder- und Finanzbelege bleiben in ihren eigenen Abläufen.')) ?></p>
<?php foreach($s['attachments']as$attachment): ?><label class="check"><input class="check" type="checkbox" name="mail_attachments[]" value="<?= e($attachment['id']) ?>" <?= in_array($attachment['id'],$mailingAttachments,true)?'checked':'' ?>><?= e($attachment['title']??$t('Ausgewählte Anlage nicht mehr verfügbar')) ?></label><?php endforeach ?><a href="?view=documents&amp;new_document=1" target="_blank" rel="noopener"><?= e($t('Dokument hochladen')) ?> ↗</a></fieldset>
<?= hidden('mailing_complete','1') ?><div class="doc-actions"><button class="btn btn-solid theme-primary"><?= e($t('Entwurf speichern und Vorschau öffnen')) ?></button></div></form>
<?php endif ?>
<?php if($s['mode']==='retained'): ?>
<section class="card"><h2><?= e($t('Übermittelte Angaben zur Korrektur')) ?></h2><p><?= e($t('Die übermittelten Angaben bleiben erhalten. Es wird keine neue Vorgangskennung eingesetzt.')) ?></p>
<?php if($f!==null): ?><h3><?= e($f['subject']) ?></h3><div class="mailing-original-text"><?= e($f['body']) ?></div><pre class="mailing-original-text"><?= e($f['merge_fields']) ?></pre><?php endif ?>
<?php if($f!==null): ?><h3><?= e($t('Ausgewählte Personen')) ?></h3><ul><?php foreach($s['contacts']as$person)if(in_array($person['id'],$f['people'],true)): ?><li><?= e($person['name']??$t('Ausgewählte Person nicht mehr verfügbar')) ?></li><?php endif ?></ul><h3><?= e($t('Anhänge')) ?></h3><ul><?php foreach($s['attachments']as$attachment)if(in_array($attachment['id'],$f['attachments'],true)): ?><li><?= e($attachment['title']??$t('Ausgewählte Anlage nicht mehr verfügbar')) ?></li><?php endif ?></ul><?php endif ?>
<?php if($s['metadata']!==null&&($f!==null||$s['metadata']['action']!=='mailing-save')): ?>
<form method="post" action="<?= e(MailingForm::url($_GET===[]?[]:array_diff_key($_GET,['view'=>true]))) ?>" data-mailing-recheck><?= csrf() ?><?php
foreach($_POST as$key=>$value){if(in_array($key,['csrf','mailing_recheck'],true))continue;if(is_string($value))echo hidden($key,$value);elseif(is_array($value)&&array_is_list($value))foreach($value as$item)if(is_string($item))echo hidden($key.'[]',$item);}
?><button class="btn btn-outline theme-secondary" name="mailing_recheck" value="1"><?= e($t('Speicherstand mit dieser Vorgangskennung prüfen')) ?></button></form>
<?php endif ?></section><?php endif ?>
<?php if($s['printed']!==null): ?><p><a href="<?= e(url(['view'=>'documents','doc'=>$s['printed']])) ?>"><?= e($t('Gespeichertes Sammel-PDF öffnen')) ?></a></p><?php endif ?>
<?php if($m!==null): ?><section class="card" data-mailing-saved><h2><?= e($m['subject']) ?></h2><p><?= e($t($states[$m['state']]??$m['state'])) ?></p>
<?php if($s['mode']!=='detail'): ?><a href="<?= e($link(['mailing'=>$m['id']])) ?>"><?= e($t('Aktuelle Sendung neu öffnen und prüfen')) ?></a><?php else: ?>
<?php if($m['state']==='draft'): ?><p><a class="btn btn-outline theme-secondary" href="<?= e($link(['mailing'=>$m['id'],'edit_mailing'=>'1'])) ?>"><?= e($t('Entwurf weiterbearbeiten')) ?></a></p><?php endif ?>
<?php if($s['preview']!==null):$preview=$s['preview']; ?><p class="notice"><?= e($t('2. Vorschau prüfen · Der Entwurf ist gespeichert.')) ?></p><p><?= e($t('{emails} E-Mails · {missing} Personen ohne gültige E-Mail.',['emails'=>count($preview['recipients']),'missing'=>count($preview['missing'])])) ?></p>
<?php foreach($preview['missing']as$person): ?><p><?= e($person['name']) ?>: <?= e($t('Postweg prüfen.')) ?></p><?php endforeach ?><h3><?= e($t('Geprüfte Anhänge')) ?></h3><?php if(!$preview['attachments']): ?><p><?= e($t('Keine Anhänge.')) ?></p><?php endif ?><?php foreach($preview['attachments']as$attachment): ?><p><?= e($attachment['title'].' · '.$attachment['name']) ?> · <?= (int)ceil($attachment['size']/1024) ?> KB</p><?php endforeach ?>
<?php foreach($preview['recipients']as$recipient): ?><details><summary><?= e($recipient['name'].' · '.$recipient['email']) ?></summary><p><strong><?= e($t('Betreff')) ?>: <?= e($recipient['subject']) ?></strong></p><div class="mailing-original-text"><?= e($recipient['body']) ?></div></details><?php endforeach ?>
<?php if(\Kulturhus\Verein\MailPolicy::allowed((string)getenv('VEREIN_PUBLIC_URL'))): ?><form method="post" action="<?= e($link(['mailing'=>$m['id']])) ?>"><?= csrf().hidden('action','mailing-queue').hidden('mailing',$m['id']).hidden('preview_hash',$m['preview_hash']) ?><label class="check"><input class="check" type="checkbox" name="confirmed" value="1" required><?= e($t('Ich habe Empfänger und vollständige Nachricht geprüft und möchte die E-Mails versenden.')) ?></label><?= hidden('mailing_complete','1') ?><button class="btn btn-solid theme-primary"><?= e($t('Geprüfte E-Mails in den Postausgang stellen')) ?></button></form><?php else: ?><p class="notice"><?= e($t('Die Vorbereitung ist möglich. Der Mailversand ist in dieser Entwicklungsumgebung gesperrt.')) ?></p><?php endif ?>
<?php endif ?>
<form method="post" action="<?= e($link(['mailing'=>$m['id']])) ?>"><?= csrf().hidden('action','mailing-print').hidden('mailing',$m['id']).hidden('preview_hash',$m['preview_hash']).hidden('print_key',bin2hex(random_bytes(16))).hidden('mailing_complete','1') ?><button class="btn btn-outline theme-secondary"><?= e($t('Serienbriefe als Sammel-PDF erstellen')) ?></button><p><?= e($t('Für alle ausgewählten Personen mit vollständiger Anschrift. Jede Person beginnt auf einem neuen Blatt für den beidseitigen Druck. Das Erstellen bestätigt keine postalische Zustellung.')) ?></p></form>
<?php if($m['state']!=='draft'): ?><h3><?= e($t('Postausgang')) ?></h3><?php foreach($s['deliveries']as$delivery): ?><p><?= e($delivery['name'].' · '.$delivery['email']) ?>: <?= e($t($states[$delivery['state']]??$delivery['state'])) ?> <?= e($delivery['error']) ?></p><?php endforeach ?>
<?php if($m['state']==='queued'): ?><form method="post" action="<?= e($link(['mailing'=>$m['id']])) ?>"><?= csrf().hidden('action','mailing-cancel').hidden('mailing',$m['id']).hidden('preview_hash',$m['preview_hash']).hidden('mailing_complete','1') ?><button class="btn btn-outline theme-secondary"><?= e($t('Noch ausstehende E-Mails abbrechen')) ?></button><p><?= e($t('Bereits begonnene oder an den Mailserver übergebene Nachrichten werden dadurch nicht zurückgerufen.')) ?></p></form><?php endif ?><?php endif ?>
<?php endif ?></section><?php endif ?>
<?php if($s['originals']!==null): ?><details data-mailing-originals><summary><?= e($t('Übermittelte Angaben zur Korrektur')) ?></summary><pre class="mailing-original-text"><?= e(json_encode($s['originals'],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)) ?></pre></details><?php endif ?>
</div>
</div></section>
