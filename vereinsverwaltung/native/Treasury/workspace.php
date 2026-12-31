<?php declare(strict_types=1);
namespace Kulturhus\Native\Treasury;
use Kulturhus\Verein\Finance;
?>
<header class="tr-top">
<div><small><?= e($s['name']) ?> · <?= self::STATES[$state] ?></small><h1>Kassenbericht <?= $year ?></h1></div>
<form method="get" action="<?=e(url())?>">
<?php foreach($route+['treasury'=>1]as$key=>$v):?><input type="hidden" name="<?=e($key)?>" value="<?=e($v)?>"><?php endforeach ?>
<label>Geschäftsjahr<select name="year">
<?php foreach($portal?array_keys($years):range((int)Finance::today(),2001) as$y):?>
<option value="<?=$y?>" <?=$y===$year?'selected':''?>><?=$y?> <?=isset($years[$y])?' · '.e($portal?$years[$y]:self::STATES[$years[$y]]):''?></option>
<?php endforeach ?></select></label><button>Öffnen</button></form>
</header>
<section class="tr-panel">
<div class="tr-lead"><div><small><?= $s['totals'][0]['result_cents']<0?'Fehlbetrag':'Überschuss' ?></small>
<strong><?=e(Report::euro($s['totals'][0]['result_cents']))?></strong></div>
<a class="tr-btn" target="_blank" rel="noopener" href="<?=e(url($base+['treasury_file'=>'show']))?>">Präsentation öffnen ↗</a></div>
<p>01.01. bis 31.12.<?= $year ?> · Nur tatsächliche Zahlungen. Ein Strich steht für einen fehlenden Wert. Die Präsentation zeigt den gespeicherten Stand ohne Namen oder interne Hinweise.</p>
<?php self::chart($s); ?>
<?php if(in_array($state,['draft','review'],true)):?><p><a href="<?=e(url($base+['edition'=>$version,'treasury_file'=>'draft']))?>">Prüffassung als PDF herunterladen</a> · Änderungen zuerst speichern.</p><?php endif ?>
<?php if($state==='published'):?><a class="tr-btn" href="<?=e(url($base+['edition'=>$version,'treasury_file'=>'member']))?>">Mitgliederfassung als PDF</a><?php endif ?>
</section>
<?php if(!$portal):?>
<ol class="tr-steps"><?php foreach(['draft'=>'Bestände abgleichen','review'=>'Prüfen lassen','approved'=>'Freigeben und teilen']as$k=>$step):?><li <?=$k===$state?'aria-current="step"':''?>><?=$step?></li><?php endforeach ?></ol>
<?php if($page['changed']):?><p class="tr-warn" role="alert">Seit dem Speichern haben sich die Quelldaten geändert. <?= $state==='draft'?'Die aktuellen Zahlen stehen unten. Bitte erneut abgleichen.':'Die abgelegte Fassung bleibt unverändert. Für eine neue Freigabe zur Bearbeitung öffnen.'?></p><?php endif ?>
<?php if(!empty($data['feedback'])):?><p class="tr-warn">Rückfrage von <?=e($data['feedback']['name'])?> · <?=e($data['feedback']['note'])?></p><?php endif ?>
<?php if($state==='draft'&&($issues=Report::issues($s,$input))):?>
<details class="tr-panel" open><summary><?=count($issues)?> offene Punkte vor der Prüfung</summary>
<ul><?php foreach($issues as$message):?><li><?=e($message)?></li><?php endforeach ?></ul>
<?php if(isset($page['pendingBank'])): ?>
<p><a href="<?=e(url($page['pendingBank']))?>#bank-journal">Offene und teilweise zugeordnete Umsätze für <?= $year ?> anzeigen</a></p>
<?php endif ?>
<a href="<?=e(url(['view'=>'finance','tab'=>'bank']))?>">Bank &amp; Kasse öffnen</a></details>
<?php endif;endif ?>
<?php if($state==='review'&&$journal!==null)require __DIR__.'/review-journal.php'; ?>
<section class="tr-panel" id="auswertungen">
<?php foreach($tables as$i=>$table):?>
<?php if($edit&&$i===4)continue; ?>
<details <?=in_array($i,[0,2,3],true)||!$edit?'open':''?>><summary><?=e($table['title'])?></summary>
<?php self::table($table); ?></details>
<?php endforeach ?>
<?php if($changes=Report::highlights($s)):?><h3>Was hat sich besonders verändert?</h3>
<ul><?php foreach($changes as$text):?><li><?=e($text)?></li><?php endforeach ?></ul>
<p>Bis zu vier Abweichungen ab 100 € und 20 % zum Vorjahr. Bitte die Gründe selbst prüfen.</p><?php endif ?>
</section>
<?php if($edit):?>
<?=$start?>
<input type="hidden" name="source_hash" value="<?=e($page['source_hash'])?>">
<section class="tr-panel"><h2>Stimmt der Bestand am 31. Dezember?</h2>
<p>Den Endstand für jedes Konto vom Auszug übernehmen. Bei Bargeld zählt der tatsächlich gezählte Betrag. Das ändert keine Buchung.</p>
<?php foreach($s['accounts']as$id=>$a):$field='actual_'.$id;?>
<div class="tr-account"><div><strong><?=e($a['name'])?></strong><p>Anfang <?=e(Report::euro($a['start']))?> · Ende laut DVM <b><?=e(Report::euro($a['end']))?></b></p></div>
<label><?=$a['kind']==='cash'?'Gezählt':'Laut Auszug'?> (€)<input data-balance="<?=$a['end']?>" name="<?=e($field)?>" inputmode="decimal" maxlength="22" value="<?=$value($field,Report::input($input['balances'][$id]??null))?>"><output aria-live="polite"></output></label></div>
<?php endforeach ?>
<p><?= $s['prior_version']?'Die Anfangsbestände werden mit der archivierten Vorjahresfassung abgeglichen.':'Noch keine archivierte Vorjahresfassung. Anfangsbestände bitte anhand des letzten Berichts prüfen.'?></p>
</section>
<section class="tr-panel"><h2>Haushaltsplan und Ausblick</h2>
<p>Falls ein Plan beschlossen wurde, die geplanten Jahresbeträge eintragen. Der Plan für das Folgejahr wird dort als Vorschlag übernommen.</p>
<div class="tr-grid"><?php foreach(Report::PLAN as$key=>$label):?>
<label><?=e($label)?> · <?= str_starts_with($key,'next')?$year+1:$year ?> (€)
<input name="plan_<?=$key?>" inputmode="decimal" maxlength="22" value="<?=$value('plan_'.$key,Report::input($input['plan'][$key]??null))?>"></label>
<?php endforeach ?></div>
<h2>Notizen für den Vortrag und die Prüfung</h2>
<p>Diese Notizen sehen die Kassenprüfung und die Finanzverwaltung. Die Mitgliederfassung und die Präsentation enthalten nur die zusammengefassten Zahlen und das Prüfergebnis. Vorbelegte Jahresangaben bitte prüfen.</p>
<div class="tr-grid"><?php foreach(Report::TEXT as$key=>$label):?><label><?=e($label)?>
<textarea name="<?=$key?>" rows="4" maxlength="1600"><?=$value($key,$input['texts'][$key]??'')?></textarea></label><?php endforeach ?></div>
</section>
<section class="tr-panel"><h2>Wer prüft die Kasse?</h2>
<p>Nur lesend im Vereinsportal unter Meine Belege. Ohne Zeitangaben ab Freigabe für sieben Tage. Ortszeit Berlin.</p>
<label>Beginn<input type="datetime-local" name="audit_from" value="<?=$value('audit_from',$input['audit_from']??'')?>"></label>
<label>Ende (ohne Angabe sieben Tage nach Beginn)<input type="datetime-local" name="audit_until" value="<?=$value('audit_until',$input['audit_until']??'')?>"></label>
<?php if(!$page['people']):?><p class="tr-warn">Keine unabhängigen Mitglieder mit aktivem Zugang gefunden. Bitte Mitgliedschaft und Zugang prüfen.</p><?php endif ?>
<div class="tr-grid">
<?php foreach(['first','second']as$i=>$key):?>
<label><?=$i?'Zweite Person, falls vorgesehen':'Erste Person'?>
<select name="<?=$key?>"><option value="">Bitte auswählen</option>
<?php foreach($page['people']as$id=>$p):?><option value="<?=e($id)?>" <?=$value($key,$input['auditors'][$i]??'')===e($id)?'selected':''?>><?=e($p['name'])?></option><?php endforeach ?></select></label>
<?php endforeach ?>
<label>Ort<input name="place" maxlength="100" value="<?=$value('place',$input['place']??'')?>"></label>
</div>
<label class="tr-check"><input type="checkbox" name="confirm" value="1">Ich habe alle Konten und Kassen abgeglichen. Die ausgewählten Personen dürfen diesen Bericht intern prüfen.</label>
<div class="tr-actions"><button class="tr-alt" name="decision" value="save">Entwurf speichern</button>
<button name="decision" value="submit">Zur Prüfung geben</button></div></section></form>
<?php elseif($state==='review'&&$portal): ?>
<section class="tr-panel"><h2>Meine Kassenprüfung</h2>
<p>Nur lesen bis <?=e(date('d.m.Y H:i',$data['until']))?> Uhr. Bitte den schriftlichen Bericht der Finanzverwaltung übergeben.</p>
<h3 id="aktuelle-nachweise">Aktuelle Nachweise</h3>
<p>Diese Liste zeigt den heutigen Buchungsstand. Sie enthält auch spätere Änderungen.</p>
<?php if($journal===null):?><p>Für diesen älteren Bericht liegt keine eingereichte Umsatzliste vor.</p><?php endif ?>
<?php require __DIR__.'/evidence-list.php' ?>
</section>
<?php elseif(!$portal&&in_array($state,['review','approved'],true)): ?>
<section class="tr-panel">
<?php if($state==='review'):?><h2>Stand der Prüfung</h2>
<p><?=e(date('d.m.Y H:i',$data['from']??0))?> bis <?=e(date('d.m.Y H:i',$data['until']??0))?></p>
<?php foreach($data['people']as$id=>$p): $check=$data['checks'][$id]??null; ?>
<h3><?=e($p['name'])?></h3>
<?php if($check): ?><p><?=e($check['note'])?> · erfasst durch <?=e($check['recorded_by']??$id)?> am <?=e($check['at'])?></p>
<?php elseif($write): ?><?=$start?><input type="hidden" name="examiner" value="<?=e($id)?>">
<label>Schriftlicher Prüfbericht<textarea name="note" required maxlength="700"></textarea></label>
<label><input name="confirm" type="checkbox" value="1" required>Der schriftliche Bericht liegt vor. Der Lesezugang dieser Person endet.</label>
<button name="decision" value="record">Prüfbericht erfassen</button></form>
<?php endif; endforeach ?>
<?php if($write&&!$page['signer']):?><p>Freigeben kann der bestätigte Kassenwart mit Finanz-Schreibrecht oder die zentrale Vereinsverwaltung.</p><?php endif ?>
<?php if($page['signer']&&!$page['changed']&&count($data['checks'])===count($data['people'])): ?>
<?=$start?><label class="tr-check"><input type="checkbox" name="confirm" value="1" required>Ich, <?=e($page['signer']['name'])?>, bestätige diesen Bericht persönlich als <?=e($page['signer']['office'])?>. Name, Zeitpunkt und geprüfter Stand werden gespeichert. Dies ist eine einfache elektronische Bestätigung.</label>
<button name="decision" value="approve">Elektronisch bestätigen und PDF archivieren</button></form>
<?php endif;else: ?>
<h2><?= $page['published']?'Im Mitgliederportal veröffentlicht':'Nur intern freigegeben' ?></h2>
<a href="<?=e(url($base+['edition'=>$data['edition'],'treasury_file'=>'member']))?>">Mitgliederfassung vorab als PDF ansehen</a>
<?php if($page['signer']&&($page['published']||!$page['changed'])): ?>
<?=$start?><?php if($page['published']):?><p>Heruntergeladene Kopien bleiben bei den Mitgliedern.</p><button name="decision" value="hide">Veröffentlichung zurücknehmen</button>
<?php else: ?><label class="tr-check"><input type="checkbox" name="confirm" value="1" required>Ich habe die Mitgliederfassung geprüft. Alle aktuellen Mitglieder mit Portalzugang dürfen sie sehen und herunterladen.</label>
<button name="decision" value="publish">Für Mitglieder veröffentlichen</button><?php endif ?></form>
<?php endif;endif ?>
<?php if($write):?><details><summary>Bericht korrigieren</summary><?=$start?>
<label class="tr-check"><input type="checkbox" name="confirm" value="1" required>Die Veröffentlichung und laufende Prüfung enden. Archivierte Fassungen bleiben erhalten. Die neue Fassung muss erneut geprüft werden.</label>
<button name="decision" value="reopen">Zur Bearbeitung öffnen</button></form></details><?php endif ?>
</section>
<?php endif ?>
<?php if(!empty($page['editions'])):?><section class="tr-panel"><h2>Archiv der bestätigten Fassungen</h2>
<?php foreach($page['editions']as$edition=>$hash):?><p><a href="<?=e(url($base+['edition'=>$edition,'treasury_file'=>'original']))?>">Original · Fassung <?=$edition?> als PDF</a> ·
<a href="<?=e(url($base+['edition'=>$edition,'treasury_file'=>'member']))?>">Mitgliederfassung</a></p><small>SHA-256 <?=e($hash)?></small>
<?php endforeach ?></section><?php endif ?>
