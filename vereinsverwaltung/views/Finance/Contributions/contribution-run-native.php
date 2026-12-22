<?php declare(strict_types=1);
$crt=static fn(string$s):string=>\Kulturhus\Native\Language\ContributionMessages::text($s,$contributionrunMessages);$crurl=static fn(array$q=[]):string=>url(['view'=>'finance','tab'=>'contribution-mails']+$q);
$crPlan=static function(array $plan,string $title)use($crt):void{
    $annual=$plan['annual_candidates'];
    $new=array_filter($annual,static fn(array $item):bool=>$item['entry_id']==='');
    $missing=count(array_filter($annual,static fn(array $item):bool=>!filter_var(trim($item['email']??''),FILTER_VALIDATE_EMAIL)));
    ?>
<section class="card" data-contributionrun-plan><h2><?=e($title)?></h2>
<p><?=e($crt('Stichtag'))?> <time datetime="<?=e($plan['today'])?>"><?=e(dateDe($plan['today']))?></time></p>
<dl data-contributionrun-totals>
<?php if($plan['annual_due']): ?>
<dt><?=e($crt('Neue Jahresforderungen'))?></dt><dd><?=count($new)?> · <?=e(euro(array_sum(array_column($new,'amount_cents'))))?></dd>
<dt><?=e($crt('Schon angelegte Jahresforderungen'))?></dt><dd><?=count($annual)-count($new)?> · <?=e(euro(array_sum(array_column($annual,'amount_cents'))-array_sum(array_column($new,'amount_cents'))))?></dd>
<?php else: ?>
<dt><?=e($crt('Offener Betrag der fälligen Erinnerungen'))?></dt><dd><?=e(euro(array_sum(array_column($plan['reminders'],'remaining_cents'))))?></dd>
<?php endif ?>
<dt><?=e($crt('Zurückgestellte Beiträge'))?></dt><dd><?=count($plan['blocked'])?></dd>
</dl>
<?php if($missing): ?><p role="status"><?=e($crt('Bitte vor der Freigabe prüfen. So viele E-Mail-Adressen fehlen oder sind ungültig'))?> · <?=$missing?></p><?php endif ?>
<h3><?=e($crt('Jahresbeiträge'))?> · <?=count($plan['annual_candidates'])?></h3>
<?php if($plan['annual_due']&&$plan['annual_candidates']): ?><p><?=e($crt('Neue Rechnungen erhalten das heutige Datum. Bestehende Rechnungen behalten ihr Datum.'))?></p><?php endif ?>
<?php if(!$plan['annual_due']): ?><p><?=e($crt('Neue Jahresbeiträge werden nur für den 1. Januar vorbereitet. Bereits bestehende Forderungen bleiben unverändert.'))?></p><?php endif ?>
<?php foreach($plan['annual_candidates']as$row): ?><article class="card"><h4><?=e($row['name'])?></h4><p><?=e($crt($row['family_id']===''?'Einzelbeitrag':'Familienbeitrag'))?> · <?=e($row['email']?:$crt('E-Mail-Adresse fehlt'))?></p><p><?=e($crt('Beitragsjahr'))?> <?=e((string)$row['year'])?> · <?=e(euro($row['amount_cents']))?></p><p><?=e($row['entry_id']===''?$crt('Noch ohne Jahresforderung'):$crt('Bereits vorhandene Jahresforderung'))?></p></article><?php endforeach ?>
<h3><?=e($crt('Fällige Zahlungserinnerungen'))?> · <?=count($plan['reminders'])?></h3>
<?php if(!$plan['reminders']): ?><p><?=e($crt('Für diesen Stichtag ist keine Zahlungserinnerung fällig.'))?></p><?php endif ?>
<?php foreach($plan['reminders']as$row): ?><article class="card"><h4><?=e($row['name'])?></h4><p><?=e($row['recipient_email'])?></p><p><?=e($crt('Offener Betrag'))?>: <?=e(euro($row['remaining_cents']))?> · <?=e($crt('Fällig seit'))?> <time datetime="<?=e($row['due_date'])?>"><?=e(dateDe($row['due_date']))?></time></p><a class="btn btn-outline theme-secondary" href="<?=e(url(['view'=>'finance','tab'=>'contributions','entry'=>$row['entry_id']]))?>"><?=e($crt('Beitrag öffnen'))?></a></article><?php endforeach ?>
<?php if($plan['blocked']): ?><details><summary class="btn btn-outline theme-secondary"><?=e($crt('Zurückgestellte Beiträge'))?> · <?=count($plan['blocked'])?> <?=icon('chevron')?></summary><?php foreach($plan['blocked']as$row): ?><p><?=e($crt($row['reason']))?> <a href="<?=e(url(['view'=>'finance','tab'=>'contributions','entry'=>$row['entry_id']]))?>"><?=e($crt('Beitrag öffnen'))?></a></p><?php endforeach ?></details><?php endif ?>
</section><?php };
?>
<link rel="stylesheet" href="general-settings-native.css?v=3">
<div class="content general-settings-native" data-contributionrun-native>
<div class="page-heading"><div><h1><?=e($crt('Beitragsmails & Zahlungserinnerungen'))?></h1><p><?=e($crt('Empfänger prüfen, Nachrichten prüfen und Versand bestätigen'))?></p></div></div>
<?php if(!$contributionrunState): ?><p role="alert"><?=e($crt('Beitragsbereich konnte nicht geladen werden.'))?></p><?php return;endif ?>
<?php foreach($contributionrunState['errors']as$failure):if($crt($failure)!==$error): ?><p role="alert"><?=e($crt($failure))?></p><?php endif;endforeach ?>
<?php $crPolicy=(new \Kulturhus\Verein\Finance\Contributions\ContributionMailPolicy($db,(string)$_SESSION['actor']))->state(); ?>
<section class="card" data-contribution-mail-policy><h2><?=e($crt('Jahresrechnungen für Einzelmitglieder und Familien'))?></h2>
<p><?=e($crt('Für jede Familie erhält nur die zahlende Person eine Rechnung. Die Vorschau zeigt die Mitglieder zum 1. Januar.'))?></p>
<?php if($crPolicy['active']): ?><p><?=e($crt('FinTS ist aktuell. Jahresrechnungen und fällige Erinnerungen werden automatisch versendet.'))?></p>
<?php else: ?><?php if($crPolicy['automatic']): ?><p role="status"><?=e($crt('Automatischer Versand pausiert. Bitte den FinTS-Abruf, ungeklärte Geldeingänge, das Rechnungskonto und die Freigabe prüfen.'))?></p><?php endif ?>
<p><?=e($crt('Erst wenn du die Liste geprüft und den Versand bestätigt hast, werden die Nachrichten einzeln verschickt.'))?></p><?php endif ?>
<?php if($crPolicy['can_write']&&($crPolicy['available']||$crPolicy['automatic'])): ?>
<form method="post" action="<?=e($crurl())?>"><?=csrf().hidden('action','contribution-mail-policy').hidden('policy_version',(string)$crPolicy['version'])?>
<label class="general-settings-check"><input type="checkbox" name="automatic" value="1"<?=$crPolicy['automatic']?' checked':''?>> <?=e($crt('Jährliche Beitragsmails und fällige Zahlungserinnerungen automatisch versenden'))?></label>
<p><?=e($crt('Nur bei erfolgreichem FinTS-Abruf des Rechnungskontos in den letzten 15 Minuten und ohne ungeklärte Geldeingänge im Bankimport.'))?></p>
<button class="btn btn-outline theme-secondary"><?=e($crt('Versandeinstellung speichern'))?></button></form>
<?php elseif(!$crPolicy['available']): ?><p><?=e($crt('Ohne aktuellen FinTS-Abruf ist nur der manuelle Versand möglich.'))?></p><?php endif ?></section>
<?php if($first=$contributionrunState['receipt']):$r=$first['result']; ?>
<section class="card general-settings-values" data-contributionrun-receipt="<?=e($first['key'])?>"><h2><?=e($crt('Versandfreigabe'))?></h2><p><?=e($first['created_at'])?></p><dl><dt><?=e($crt('Stichtag'))?></dt><dd><?=e($first['input']['data']['day'])?></dd><dt><?=e($crt('Angelegte Beiträge'))?></dt><dd><?=e((string)$r['created'])?></dd><dt><?=e($crt('Zum Versand freigegebene Nachrichten'))?></dt><dd><?=e((string)$r['queued'])?></dd></dl>
<p><?=e($crt('Die Freigabe ist gespeichert. Den aktuellen Versandstatus siehst du unter „Beitragsmails“.'))?></p><a class="btn btn-outline theme-secondary" data-navigation-native download data-contributionrun-download href="<?=e($crurl(['contributionrun_original'=>$first['key']]))?>"><?=e($crt('Nachweis herunterladen'))?></a>
<?php foreach($r['deliveries']as$delivery): ?><article class="card"><h3><?=e($delivery['recipient_email'])?></h3><p><?=e($crt($delivery['type']==='invoice'?'Jahresbeitragsrechnung':'Zahlungserinnerung'))?> · <?=e($delivery['scheduled_for'])?></p><p><?=e($crt('Zum Versand freigegeben – aktuellen Versandstatus unten prüfen'))?></p><a href="<?=e(url(['view'=>'finance','tab'=>'contributions','entry'=>$delivery['entry_id']]))?>"><?=e($crt('Beitrag öffnen'))?></a></article><?php endforeach ?>
<?php foreach($r['errors']as$failure): ?><p role="alert"><?=e($crt($failure['reason']))?></p><?php endforeach ?>
<?php foreach($r['contributions']as$source):if(!$source['invoice'])continue; ?><a class="btn btn-outline theme-secondary" href="<?=e(url(['view'=>'documents','doc'=>$source['invoice']['document_id']]))?>"><?=e($source['entry']['display_number'].' · '.$crt($source['invoice']['state']==='issued'?'Ursprüngliches Rechnungsdokument öffnen':'Unvollständigen Rechnungsentwurf öffnen'))?></a><?php endforeach ?>
<?php if($contributionrunState['can_write']): ?><a class="btn btn-outline theme-secondary" href="<?=e($crurl(['contributionrun_new'=>'1']))?>"><?=e($crt('Weiteren Beitragslauf öffnen'))?></a><?php endif ?></section>
<?php endif ?>
<?php if(!$contributionrunState['receipt']&&($draft=$contributionrunDraft)):if($draft['accepted']===null):$review=$draft['review'];$readonly=$draft['pending']||!$contributionrunState['can_write']; ?>
<section class="card" data-contributionrun-editor>
<h2><?=e($crt('Was möchtest du prüfen?'))?></h2>
<p><?=e($crt('Für neue Jahresrechnungen wähle die Jahresprüfung. Für Erinnerungen wähle den Stichtag und prüfe die offenen Beträge. Die Vorschau löst keinen Versand aus.'))?></p>
<?php if($draft['pending']): ?><p role="status"><?=e($crt('Speichern noch nicht bestätigt. Prüfe den gespeicherten Stand, bevor du erneut freigibst.'))?></p><a class="btn btn-outline theme-secondary" href="<?=e($crurl(['contributionrun_draft'=>$draft['id'],'contributionrun_receipt'=>$draft['key']]))?>"><?=e($crt('Gespeicherten Stand prüfen'))?></a><?php endif ?>
<form method="post" action="<?=e($crurl())?>" novalidate data-contributionrun-form><?=csrf().hidden('action','contribution-run-native').hidden('contributionrun_draft',$draft['id'])?>
<?php $crDateType='text';try{\Kulturhus\Verein\Finance\Contributions\ContributionRunInput::normalize($draft['input']);$crDateType='date';}catch(DomainException){}$crToday=\Kulturhus\Verein\Finance\Contributions\ContributionRunInput::today(); ?>
<?php if(!$readonly): ?><button class="btn btn-solid theme-primary" name="contributionrun_intent" value="annual"><?=e($crt('Jahresrechnungen für alle prüfen'))?> · <?=e(substr($crToday,0,4))?></button><?php endif ?>
<p><?=e($crt('Für Zahlungserinnerungen wähle einen späteren Stichtag. Bereits bezahlte Beiträge werden übersprungen.'))?></p>
<label class="general-settings-field"><?=e($crt('Stichtag'))?><?php if(strpbrk($draft['input']['data']['day'],"\r\n")!==false): ?><textarea class="form-control" name="data[day]"<?=$readonly?' readonly':''?>><?="\n".e($draft['input']['data']['day'])?></textarea><?php else: ?><input class="form-control" type="<?=$crDateType?>" name="data[day]"<?=$crDateType==='date'?' min="'.e(substr($crToday,0,4).'-01-01').'" max="'.e($crToday).'"':''?> value="<?=e($draft['input']['data']['day'])?>"<?=$readonly?' readonly':''?>><?php endif ?></label><p><?=e($crt('Wähle einen Stichtag im laufenden Beitragsjahr bis einschließlich heute.'))?></p>
<div class="general-settings-actions"><?php if($contributionrunState['can_write']&&!$draft['pending']): ?><button class="btn btn-outline theme-secondary" name="contributionrun_intent" value="preview"><?=e($crt('Empfänger und Beträge prüfen'))?></button><?php endif ?><?php if(!$draft['pending']): ?><button class="btn btn-outline theme-secondary" name="contributionrun_intent" value="discard"><?=e($crt('Entwurf verwerfen'))?></button><?php endif ?><?php if($contributionrunState['can_write']&&($draft['pending']||$draft['conflicted'])): ?><button class="btn btn-outline theme-secondary" name="contributionrun_intent" value="current"><?=e($crt('Aktuellen Stand laden'))?></button><?php endif ?></div>
<?php if($review&&!$draft['pending']): ?><section data-contributionrun-review><?php $crPlan($review['plan'],$crt('Nachrichten vor dem Versand prüfen')); ?><?=hidden('contributionrun_key',$draft['key']).hidden('contributionrun_review',$review['hash'])?><p><?=e($crt('Prüfe die angezeigten Empfänger und Beträge. Mit deiner Bestätigung werden fehlende Jahresbeiträge angelegt und die erforderlichen Nachrichten zum Versand freigegeben.'))?></p><?php if($contributionrunState['can_write']&&($review['plan']['annual_candidates']||$review['plan']['reminders'])): ?><label class="general-settings-check"><input class="check" type="checkbox" name="contributionrun_approved" value="1"><span><?=e($crt('Ich habe Empfänger, Beiträge und offene Beträge geprüft und gebe die angezeigten Nachrichten zum Versand frei.'))?></span></label><button class="btn btn-solid theme-primary" name="contributionrun_intent" value="accept"><?=e($crt('Beiträge und Nachrichten freigeben'))?></button><?php endif ?></section><?php endif ?>
</form></section><?php endif;endif ?>
<?php if($current=$contributionrunState['current']): ?><details class="card"><summary><?=e($crt('Beiträge und offene Beträge'))?></summary><?php $crPlan($current,$crt('Aktueller Beitragsstand')); ?> </details><?php
$statuses=['pending'=>'Vorgemerkt','sending'=>'Versand läuft – Ergebnis ausstehend','sent'=>'Versendet','uncertain'=>'Versandergebnis prüfen','skipped'=>'Übersprungen']; ?>
<?php endif;require __DIR__.'/contribution-delivery-list-native.php'; ?>
<details class="card" data-contributionrun-history<?=isset($_GET['contributionrun_history_q'])||isset($_GET['contributionrun_history_page'])?' open':''?>><summary><?=e($crt('Verlauf'))?></summary>
<form method="get" class="general-settings-page-form" novalidate><?=hidden('view','finance').hidden('tab','contribution-mails').hidden('contributionrun_history_page','1')?><label><?=e($crt('Verlauf durchsuchen'))?><?php $q=is_string($_GET['contributionrun_history_q']??'')?($_GET['contributionrun_history_q']??''):'';if(strpbrk($q,"\r\n")!==false): ?><textarea class="form-control" name="contributionrun_history_q"><?="\n".e($q)?></textarea><?php else: ?><input class="form-control" name="contributionrun_history_q" value="<?=e($q)?>"><?php endif ?></label><button class="btn btn-outline theme-secondary"><?=e($crt('Suchen'))?></button></form>
<?php if($history=$contributionrunState['history']): ?><ul><?php foreach($history['rows']as$row): ?><li><a href="<?=e($crurl(['contributionrun_receipt'=>$row['request_key']]))?>"><?=e($row['created_at'].' · '.$crt('Versandfreigabe öffnen'))?></a></li><?php endforeach ?></ul><p><?=e($crt('Gespeicherte Versandfreigaben'))?>: <?=e((string)$history['total'])?></p><?php endif ?>
<?php if($history):$historyPage=$history['page'];$historyPages=$history['pages']; ?><nav class="general-settings-actions" aria-label="<?=e($crt('Verlaufsseiten'))?>">
<?php if($historyPage!==null&&$historyPage>1): ?><a class="btn btn-outline theme-secondary" href="<?=e($crurl(['contributionrun_history_q'=>$q,'contributionrun_history_page'=>(string)($historyPage-1)]))?>"><?=e($crt('Zurück'))?></a><?php endif ?>
<?php if($historyPage!==null): ?><span><?=e($crt('Seite'))?> <?=e((string)$historyPage)?> / <?=e((string)$historyPages)?></span><?php endif ?>
<?php if($historyPage!==null&&$historyPage<$historyPages): ?><a class="btn btn-outline theme-secondary" href="<?=e($crurl(['contributionrun_history_q'=>$q,'contributionrun_history_page'=>(string)($historyPage+1)]))?>"><?=e($crt('Weiter'))?></a><?php elseif($historyPage===null): ?><a class="btn btn-outline theme-secondary" href="<?=e($crurl(['contributionrun_history_q'=>$q,'contributionrun_history_page'=>'1']))?>"><?=e($crt('Erste Seite öffnen'))?></a><?php endif ?></nav><?php endif ?>
</details></div>
