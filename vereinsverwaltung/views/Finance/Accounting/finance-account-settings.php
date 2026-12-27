<?php declare(strict_types=1);
$bankLedgerText??=static fn(string $source,array $values=[]):string=>\Kulturhus\Native\Language\BankLedgerMessages::text($source,[],$values);
if(!$selectedAccount||!$finance->canWrite())return;
$accountSetting=$finance->accountSettings($selectedAccount['id']);
$accountPosting=in_array($_POST['action']??null,\Kulturhus\Verein\Web\AccountSettingsForm::ACTIONS,true);
$accountEditingPosted=$accountPosting&&($_POST['action']??null)!=='finance-account-delete';
$accountDefaults=array_replace($accountSetting,['name'=>$selectedAccount['name'],'kind'=>$selectedAccount['kind'],'opening'=>\Kulturhus\Verein\Finance::decimal((int)$selectedAccount['opening_cents']),'opened_on'=>$selectedAccount['opened_on']]);
$accountDraft=$accountDefaults;if($accountEditingPosted)foreach(['version','name','kind','opening','opened_on','active','tax_account','fints_read','fints_write']as$accountField)$accountDraft[$accountField]=is_string($_POST[$accountField]??null)?$_POST[$accountField]:'';
elseif($accountPosting)$accountDraft['version']=is_string($_POST['version']??null)?$_POST['version']:'';
$accountUnsupported=$accountPosting?\Kulturhus\Verein\Web\AccountSettingsForm::unsupported($_POST):[];
if($accountPosting){foreach(\Kulturhus\Verein\Web\AccountSettingsForm::required($_POST)as$accountField)if(!array_key_exists($accountField,$_POST))$accountUnsupported[$accountField]=['missing'=>true];if(($_POST['account']??null)!==$selectedAccount['id'])$accountUnsupported['account']=$_POST['account']??['missing'=>true];if(!is_string($_POST['version']??null)||!preg_match('/\A(?:0|[1-9][0-9]{0,8})\z/D',$_POST['version']))$accountUnsupported['version']=$_POST['version']??['missing'=>true];}
if(($accountSettingsRefreshed??false)&&!$accountUnsupported)$accountDraft['version']=(string)$accountSetting['version'];
$accountUse=$finance->accountDeletionInfo($selectedAccount['id']);$accountUnused=$accountUse['blockers']===[];
$isBank=$selectedAccount['kind']==='offline';$accountTaxChoices=[];foreach($finance->taxAccounts()as$code=>$taxAccount)if($taxAccount['active']&&$taxAccount['category']==='current'&&!preg_match('/AM|AV/',$taxAccount['function']??''))$accountTaxChoices[(string)$code]=$taxAccount;
$accountUnknownOption=static function(string$value,array$allowed)use($bankLedgerText):string{if(in_array($value,$allowed,true))return'';return'<option value="'.e($value).'" selected>'.e($bankLedgerText('Ursprüngliche Auswahl nicht verfügbar: {value}',['value'=>$value])).'</option>';};
?>
<link rel="stylesheet" href="finance-account-settings.css?v=1"><script defer src="bank-opening.js?v=1"></script><section class="card account-settings-workspace" id="account-settings">
<h2><?= e($bankLedgerText($isBank?'Bankkonto bearbeiten':'Handkasse bearbeiten')) ?></h2>

<?php if($accountPosting):
 $originalFields=array_intersect_key($accountSubmittedOriginal??$_POST,array_flip(\Kulturhus\Verein\Web\AccountSettingsForm::FIELDS));
?>
<details data-account-original>
 <summary><?= e($bankLedgerText('Ursprüngliche Eingaben anzeigen')) ?></summary>
 <p><?= e($bankLedgerText('Hier kannst du deine Eingaben zum Vergleichen kopieren. Änderungen trägst du im Formular ein.')) ?></p>
 <textarea class="form-control" rows="6" readonly data-account-original-values aria-label="<?= e($bankLedgerText('Ursprüngliche Eingaben anzeigen')) ?>"><?= e(\Kulturhus\Verein\Web\AccountSettingsForm::original($originalFields)) ?></textarea>
</details>
<?php endif ?>
<?php if($accountUnsupported): ?><p class="error" role="alert" data-account-unsupported><?= e($bankLedgerText('Die Kontoeinstellungen konnten nicht übernommen werden. Öffne das Konto erneut und prüfe die Eingaben.')) ?></p><a class="btn btn-outline theme-secondary" href="<?= e(url(['view'=>'finance','tab'=>'bank','account'=>$selectedAccount['id'],'edit_account'=>1])) ?>"><?= e($bankLedgerText('Kontoeinstellungen neu öffnen')) ?></a><?php endif ?>
<?php if($accountSettingsRefreshed??false): ?><p class="notice" role="status"><?= e($bankLedgerText('Die aktuellen Kontoeinstellungen sind geladen. Prüfe deine Änderungen und speichere sie.')) ?></p><?php endif ?>
<form method="post" data-account-settings data-opening-kind="<?= e($selectedAccount['kind']) ?>"><fieldset class="account-mutation-controls" <?= $accountUnsupported?'disabled':'' ?>><legend class="sr-only"><?= e($bankLedgerText('Kontoeinstellungen bearbeiten')) ?></legend>
 <?= csrf().hidden('action','finance-account-settings').hidden('account',$selectedAccount['id']).hidden('version',input($accountDraft,'version',(string)$accountSetting['version'])) ?>
 <div class="form-grid">
  <label><?= e($bankLedgerText('Bezeichnung')) ?><input class="form-control" name="name" required maxlength="300" value="<?= e(input($accountDraft,'name')) ?>"></label>
  <label><?= e($bankLedgerText('Konto verwenden')) ?><select class="form-control" name="active"><?= $accountUnknownOption(input($accountDraft,'active'),['0','1']) ?><option value="1" <?= input($accountDraft,'active','1')==='1'?'selected':'' ?>><?= e($bankLedgerText('Aktiv')) ?></option><option value="0" <?= input($accountDraft,'active','1')==='0'?'selected':'' ?>><?= e($bankLedgerText('Deaktiviert – bisherige Umsätze bleiben erhalten')) ?></option></select></label>
 </div>
 <?php if($accountUnused): ?><div class="form-grid">
  <label><?= e($bankLedgerText('Kontoart')) ?><select class="form-control" name="kind"><?= $accountUnknownOption(input($accountDraft,'kind'),['offline','cash']) ?><option value="offline" <?= input($accountDraft,'kind')==='offline'?'selected':'' ?>><?= e($bankLedgerText('Bankkonto (Online / Offline)')) ?></option><option value="cash" <?= input($accountDraft,'kind')==='cash'?'selected':'' ?>><?= e($bankLedgerText('Handkasse (Bargeld)')) ?></option></select></label>
  <div><label for="account-edit-opening"><?= e($bankLedgerText('Anfangssaldo (EUR)')) ?></label><div class="bank-opening-controls"><input id="account-edit-opening" class="form-control" name="opening" required inputmode="text" value="<?= e(input($accountDraft,'opening')) ?>" aria-describedby="account-edit-opening-help"><button type="button" hidden class="btn btn-outline theme-secondary" data-opening-sign-toggle aria-pressed="false"><?= e($bankLedgerText('Vorzeichen wechseln')) ?></button></div><small class="field-help" id="account-edit-opening-help"><?= e($bankLedgerText('Für ein Bankkonto im Minus ein Minusvorzeichen verwenden. Eine Handkasse kann nicht im Minus beginnen.')) ?></small></div>
  <label><?= e($bankLedgerText('Bestand ab')) ?><input class="form-control" name="opened_on" placeholder="YYYY-MM-DD" type="<?= \Kulturhus\Verein\Web\AccountSettingsForm::dateInputType(input($accountDraft,'opened_on')) ?>" required max="<?= date('Y-m-d') ?>" value="<?= e(input($accountDraft,'opened_on')) ?>"></label>
 </div><?php else: ?><p><?= e($bankLedgerText($isBank?'Bankkonto':'Handkasse')) ?> · <?= e($bankLedgerText('Anfangssaldo {amount} ab {date}',['amount'=>euro((int)$selectedAccount['opening_cents']),'date'=>dateDe($selectedAccount['opened_on'])])) ?>.</p><p><?= e($bankLedgerText('Kontoart und Anfangssaldo sind geschützt:')) ?> <?= e(implode('; ',array_map($bankLedgerText,$accountUse['blockers']))) ?>.</p><?php endif ?>
 <?php if($isBank): ?>
 <fieldset><legend><?= e($bankLedgerText('Onlinebanking (FinTS)')) ?></legend><div class="form-grid">
  <label><?= e($bankLedgerText('Kontoumsätze abrufen')) ?><select class="form-control" name="fints_read"><?= $accountUnknownOption(input($accountDraft,'fints_read'),['0','1']) ?><option value="1" <?= input($accountDraft,'fints_read','1')==='1'?'selected':'' ?>><?= e($bankLedgerText('Erlaubt')) ?></option><option value="0" <?= input($accountDraft,'fints_read','1')==='0'?'selected':'' ?>><?= e($bankLedgerText('Gesperrt')) ?></option></select></label>
  <label><?= e($bankLedgerText('Überweisungen und Lastschriften senden')) ?><select class="form-control" name="fints_write"><?= $accountUnknownOption(input($accountDraft,'fints_write'),['0','1']) ?><option value="0" <?= input($accountDraft,'fints_write','0')==='0'?'selected':'' ?>><?= e($bankLedgerText('Gesperrt')) ?></option><option value="1" <?= input($accountDraft,'fints_write','0')==='1'?'selected':'' ?>><?= e($bankLedgerText('Erlaubt – nur freigegebene Aufträge')) ?></option></select></label>
 </div></fieldset>
 <?php else: echo hidden('fints_read',input($accountDraft,'fints_read')).hidden('fints_write',input($accountDraft,'fints_write')); endif ?>
 <details <?= $accountPosting&&($error??'')!==''?'open':'' ?>><summary><?= e($bankLedgerText('Buchhaltung')) ?></summary>
  <label><?= e($bankLedgerText('Buchhaltungskonto (SKR42)')) ?><select class="form-control" name="tax_account" data-searchable-select><option value=""><?= e($bankLedgerText('Noch nicht zugeordnet')) ?></option><?= $accountUnknownOption(input($accountDraft,'tax_account'),array_merge([''],array_map('strval',array_keys($accountTaxChoices)))) ?><?php foreach($accountTaxChoices as $code=>$taxAccount): ?><option value="<?= e((string)$code) ?>" <?= input($accountDraft,'tax_account')===(string)$code?'selected':'' ?>><?= e($code.' · '.$taxAccount['name']) ?></option><?php endforeach ?></select></label>
  <p><?= e($bankLedgerText('Kontonummer für Buchhaltung und DATEV-Export. Keine IBAN und kein Bankzugang.')) ?></p>
 </details>
 <?php if($accountPosting&&($error??'')!==''&&!$accountUnsupported): ?><p><button class="btn btn-outline theme-secondary" name="action" value="finance-account-settings-refresh" formnovalidate><?= e($bankLedgerText('Aktuellen Stand laden')) ?></button></p><?php endif ?>
 <p><button class="btn btn-solid theme-primary"><?= e($bankLedgerText('Änderungen speichern')) ?></button> <a class="btn btn-outline theme-secondary button secondary" href="<?= e(url(['view'=>'finance','tab'=>'bank','account'=>$selectedAccount['id']])) ?>"><?= e($bankLedgerText('Zur Kontoübersicht')) ?></a></p>
</fieldset></form>
<?php if($isBank): ?><hr><h3><?= e($bankLedgerText('Bankzugang')) ?></h3><p><?= e($bankLedgerText('Bank, Benutzername oder PIN ändern Sie bei der erneuten Anmeldung. Eingaben oben zuerst speichern.')) ?></p><a class="btn btn-outline theme-secondary button secondary" href="<?= e(url(['view'=>'finance','tab'=>'bank','account'=>$selectedAccount['id'],'fints'=>1,'edit_fints'=>1])) ?>#fints-manual"><?= e($bankLedgerText('Bankzugang einrichten oder ändern')) ?></a><?php endif ?>
<details><summary><?= e($bankLedgerText('Konto löschen')) ?></summary>
<?php if($accountUnused): ?><form method="post" data-confirm="<?= e($bankLedgerText('Dieses unbenutzte Konto mit seinem Anfangssaldo endgültig löschen?')) ?>">
 <fieldset class="account-mutation-controls" <?= $accountUnsupported?'disabled':'' ?>><legend class="sr-only"><?= e($bankLedgerText('Konto löschen')) ?></legend>
 <?= csrf().hidden('action','finance-account-delete').hidden('account',$selectedAccount['id']).hidden('version',input($accountDraft,'version')) ?>
 <p><?= e($bankLedgerText('Nur dieses unbenutzte Konto mit seinem Anfangssaldo wird gelöscht.')) ?></p>
 <label><?= e($bankLedgerText('Kontonamen zur Bestätigung eingeben')) ?><input class="form-control" name="confirm_name" required maxlength="300" autocomplete="off" value="<?= e($accountPosting?input($_POST,'confirm_name'):'') ?>" placeholder="<?= e($selectedAccount['name']) ?>"></label>
 <button class="btn btn-outline theme-danger danger"><?= e($bankLedgerText('Konto endgültig löschen')) ?></button>
</fieldset></form><?php else: ?><p><?= e($bankLedgerText('Dieses Konto wurde bereits verwendet. Statt Löschen oben „Deaktiviert“ wählen.')) ?></p><?php endif ?>
</details>
<details data-account-current <?= $accountPosting?'open':'' ?>><summary><?= e($bankLedgerText('Aktuell gespeicherte Kontoeinstellungen')) ?></summary><dl><dt><?= e($bankLedgerText('Fassung')) ?></dt><dd><?= (int)$accountSetting['version'] ?></dd><dt><?= e($bankLedgerText('Bezeichnung')) ?></dt><dd><?= e($selectedAccount['name']) ?></dd><dt><?= e($bankLedgerText('Buchhaltungskonto (SKR42)')) ?></dt><dd><?= e($accountSetting['tax_account']!==''?$accountSetting['tax_account']:$bankLedgerText('Noch nicht zugeordnet')) ?></dd><dt><?= e($bankLedgerText('Konto verwenden')) ?></dt><dd><?= e($bankLedgerText($accountSetting['active']?'Aktiv':'Deaktiviert – bisherige Umsätze bleiben erhalten')) ?></dd><dt><?= e($bankLedgerText('Kontoumsätze abrufen')) ?></dt><dd><?= e($bankLedgerText($accountSetting['fints_read']?'Erlaubt':'Gesperrt')) ?></dd><dt><?= e($bankLedgerText('Überweisungen und Lastschriften senden')) ?></dt><dd><?= e($bankLedgerText($accountSetting['fints_write']?'Erlaubt – nur freigegebene Aufträge':'Gesperrt')) ?></dd></dl></details>
</section>
