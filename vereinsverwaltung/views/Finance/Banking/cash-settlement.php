<?php declare(strict_types=1);
use Kulturhus\Verein\{Finance,Registry};
$cashAccounts=array_values(array_filter($accountRows,static fn($r)=>$r['kind']==='cash'));
$cashRegistry=new Registry($db,(string)$_SESSION['actor']);
$cashPeople=$cashRegistry->canReadProfiles()?$cashRegistry->contacts():[];
$cashDate=Finance::today();
$cashBank=$finance->cashBankChoices();
$onlyEvent=count($cashAccounts)===1&&$cashAccounts[0]['name']==='Veranstaltungskasse';
$atmOptions=static function(array $choices):void{foreach($choices as $r): ?>
<option value="<?= e($r['id']) ?>" <?= input($_GET,$r['cents']<0?'withdrawal':'deposit')===$r['id']?'selected':'' ?> data-date="<?= e($r['booked_on']) ?>" data-version="<?= (int)$r['version'] ?>" data-amount="<?= abs((int)$r['cents']) ?>"><?= e(dateDe($r['booked_on']).' · '.euro(abs((int)$r['cents'])).' · '.$r['name']) ?></option>
<?php endforeach;};
$clubQuery=$db->prepare('SELECT name FROM clubs WHERE id=?');
$clubQuery->execute([\Kulturhus\Verein\Permissions::finance($db,(string)$_SESSION['actor'],true)['club_id']]);
$cashClub=(string)$clubQuery->fetchColumn();
$music=static fn($c)=>str_starts_with((string)($c['notes']??''),'Musik · ');
usort($cashPeople,static fn($a,$b)=>$music($b)<=>$music($a)?:strnatcasecmp($a['name'],$b['name']));
$cashExpenses=$finance->entriesPage(['kind'=>'expense','status'=>'open'],1,'document_date','desc',100);
?>
<link href="cash-settlement.css" rel="stylesheet">
<div class="content" data-cash-settlement data-club="<?= e($cashClub) ?>">
 <a href="?view=finance&amp;tab=bank">← Bank &amp; Kasse</a>
 <h1>Bargeld abrechnen</h1>
 <button type="button" class="btn btn-outline theme-secondary" data-blank>Leere Barquittung drucken</button>
 <p>Für schon bezahlte Ausgaben. Wähle eine vorhandene Bankabhebung oder eine bisher nicht gebuchte Übergabe aus der Vereinskasse. Das Restgeld muss schon zurückgegeben sein.</p>
 <form method="post" autocomplete="off">
  <?= csrf().hidden('request_key',bin2hex(random_bytes(16))) ?>
  <section class="card">
   <h2>1. Woher kam das Bargeld?</h2>
   <label>Geldquelle<select name="withdrawal" class="form-control">
    <option value="">Aus der Vereinskasse</option>
    <?php if($cashBank['withdrawal']): ?><optgroup label="Vorhandene Bankabhebungen"><?php $atmOptions($cashBank['withdrawal']); ?></optgroup><?php endif ?>
   </select></label>
   <p data-atm-help hidden>Die ausgewählte Abhebung wird mit der Veranstaltungskasse verbunden. Den Bankumsatz nur einmal verwenden. Eine Barabhebung allein ist noch keine Ausgabe.</p>
   <div class="cash-fields">
    <label>Name<input class="form-control" name="holder" maxlength="100" required></label>
    <label>Übergeben am<input class="form-control" type="date" name="date" value="<?= e($cashDate) ?>" max="<?= e($cashDate) ?>" required></label>
    <label>Übergeben in €<input class="form-control" name="advance" inputmode="decimal" placeholder="z. B. 1500" required></label>
   </div>
   <?php if(!$cashAccounts||$onlyEvent): ?>
    <p><?= $onlyEvent?'Die Veranstaltungskasse ist bereits angelegt.':'Die Veranstaltungskasse startet bei der ersten Abrechnung mit 0 €.' ?></p>
    <input type="hidden" name="source" value="first"><input type="hidden" name="target" value="<?= $onlyEvent?e($cashAccounts[0]['id']):'new' ?>">
    <label data-source>Gezählter Bestand der Vereinskasse vor der Übergabe oder Rückgabe in €<input class="form-control" name="opening" inputmode="decimal" required></label>
   <?php else: ?>
   <div class="cash-fields">
    <label data-source>Vereinskasse für Entnahme oder Rückgabe<select name="source" class="form-control"><?php foreach($cashAccounts as $ca): ?>
     <option value="<?= e($ca['id']) ?>" <?= $ca['name']==='Vereinskasse'?'selected':'' ?>><?= e($ca['name'].' · '.euro($ca['balance_cents'])) ?></option>
    <?php endforeach ?></select></label>
    <label>Abgerechnet über<select name="target" class="form-control">
     <?php if(!in_array('Veranstaltungskasse',array_column($cashAccounts,'name'),true)): ?><option value="new">Veranstaltungskasse neu anlegen (0 €)</option><?php endif ?>
     <?php foreach($cashAccounts as $ca): ?><option value="<?= e($ca['id']) ?>" <?= $ca['name']==='Veranstaltungskasse'?'selected':'' ?>><?= e($ca['name']) ?></option><?php endforeach ?>
    </select></label>
   </div>
   <?php endif ?>
  </section>
  <section class="card">
   <h2>2. Was wurde bezahlt?</h2>
   <div data-expenses></div>
   <button type="button" class="btn btn-outline theme-secondary" data-add>+ Weitere Ausgabe</button>
  </section>
  <section class="card">
   <h2>3. Wie viel kam zurück?</h2>
   <label>Rückgabe<select name="deposit" class="form-control">
    <option value="">An die Vereinskasse oder kein Restgeld</option>
    <?php if($cashBank['deposit']): ?><optgroup label="Bereits eingezahlt"><?php $atmOptions($cashBank['deposit']); ?></optgroup><?php endif ?>
   </select></label>
   <p data-deposit-help hidden>Nur auswählen, wenn die gesamte Einzahlung genau das Restgeld dieser Abrechnung ist. Eintrittsgelder und andere Einnahmen getrennt erfassen.</p>
   <div class="cash-fields">
    <label>Abgerechnet am<input class="form-control" name="returnedOn" type="date" value="<?= e($cashDate) ?>" max="<?= e($cashDate) ?>" required></label>
    <label>Tatsächlich zurückgegeben in €<input class="form-control" inputmode="decimal" name="returned" required></label>
   </div>
   <button type="button" class="btn btn-outline theme-secondary" data-use-rest hidden></button>
   <button type="button" class="btn btn-solid theme-primary" data-review>Abrechnung prüfen</button>
   <div hidden data-final>
    <h3>Bitte noch einmal prüfen</h3>
    <div data-list></div>
    <label><input class="check" type="checkbox" data-confirm> Ich habe die Belege und das Rückgeld geprüft. Alle Zahlungen sind bereits erfolgt.</label>
    <button class="btn btn-solid theme-primary" type="button" data-save disabled>Abrechnung speichern</button>
   </div>
   <p role="alert" data-message></p>
  </section>
  <div class="card cash-total" role="status" data-total></div>
 </form>
 <template>
  <fieldset>
   <legend>Ausgabe</legend>
   <div class="cash-fields">
    <label>Beleg<select data-key="entry" class="form-control" required>
     <option value="">Bitte auswählen</option>
     <?php if($cashRegistry->canReadProfiles()): ?><option value="new">Neuen Barbeleg anlegen</option><?php endif ?>
     <?php foreach($cashExpenses['rows'] as $ce):if($ce['reversed_on']||!$ce['remaining_cents'])continue; ?>
      <option value="<?= e($ce['id']) ?>" data-version="<?= e($ce['version']) ?>" data-cents="<?= e($ce['remaining_cents']) ?>"><?= e($ce['display_number'].' · '.$ce['counterparty'].' · '.$ce['description'].' · '.euro($ce['remaining_cents'])) ?></option>
     <?php endforeach ?>
    </select></label>
    <label>Veranstaltung oder Auftrag<input class="form-control" data-key="event" maxlength="110" required></label>
    <label>Bar bezahlt am<input type="date" data-key="date" max="<?= e($cashDate) ?>" class="form-control" required></label>
    <label>Betrag in €<input data-key="amount" class="form-control" inputmode="decimal" required></label>
   </div>
   <div data-new hidden>
    <label>Wer hat das Geld erhalten?<select class="form-control" data-key="contact" required>
     <option value="">Kontakt wählen</option>
     <?php if($cashRegistry->canWrite()): ?><option value="person">+ Musiker oder Person anlegen</option><option value="organisation">+ Band oder Firma anlegen</option><?php endif ?>
     <?php foreach($cashPeople as $cp): ?><option value="<?= e($cp['id']) ?>" data-version="<?= e($cp['version']) ?>" data-name="<?= e($cp['name']) ?>" data-address="<?= e($cp['address']??'') ?>" data-music="<?= (int)$music($cp) ?>"><?= e(($music($cp)?'Musik · ':'').$cp['name']) ?></option><?php endforeach ?>
    </select></label>
    <div class="cash-fields" data-person hidden>
     <label>Name<input class="form-control" data-key="name" maxlength="128" required></label>
     <label>E-Mail (optional)<input class="form-control" type="email" data-key="email" maxlength="254"></label>
     <label>Anschrift (optional)<input class="form-control" data-key="address" maxlength="500"></label>
    </div>
    <div class="cash-fields">
     <label>Wofür?<input class="form-control" data-key="description" placeholder="z. B. Gage" maxlength="160" required></label>
     <label>Belegnummer oder Kennzeichen<input class="form-control" data-key="receipt" maxlength="80" required></label>
     <label>Art der Ausgabe<select class="form-control" data-key="category"><?php foreach(Finance::CATEGORIES as $key=>$name):if(in_array($key,['membership','donations','bank_fees','bank_card'],true))continue; ?><option value="<?= e($key) ?>"><?= e($name) ?></option><?php endforeach ?></select></label>
     <label>Steuer laut Beleg<select class="form-control" data-key="tax" required><option value="">Bitte wählen</option><option value="0">Keine ausgewiesen / 0 %</option><option value="7">7 %</option><option value="19">19 %</option></select></label>
    </div>
    <label>Welcher Beleg liegt vor?
     <select class="form-control" data-key="proof">
      <option value="original">Originalrechnung oder vorhandener Beleg</option>
      <option value="signed">Barquittung zum Unterschreiben</option>
      <option value="own">Eigenbeleg – kein Fremdbeleg erhältlich</option>
     </select>
    </label>
    <div data-paper hidden>
     <p>Trage ein, wer das Geld tatsächlich erhalten hat. Bei einer Band bitte auch die empfangende Person angeben.</p>
     <p>Bitte Name und Anschrift auf der Quittung prüfen. Änderungen hier gelten nur für diesen Beleg.</p>
     <label>Vollständiger Name des Empfängers<input class="form-control" data-key="legalName" maxlength="150" required></label>
     <label>Anschrift des Empfängers<input class="form-control" data-key="legalAddress" maxlength="400" required></label>
     <label data-reason hidden>Warum fehlt der Fremdbeleg?<input class="form-control" data-key="reason" maxlength="350" required></label>
     <button type="button" class="btn btn-outline theme-secondary" data-print>Beleg drucken oder als PDF sichern</button>
     <p>Der Druck bucht nichts. Unterschriebenes Original aufbewahren. Kein Vorsteuerabzug. Eigenbelege nur im Ausnahmefall verwenden und weitere Nachweise beifügen.</p>
     <label><input type="checkbox" data-key="proofConfirmed" value="yes" required> <span data-confirm-text></span></label>
    </div>
    <label data-sphere hidden>Wofür wurde die selbständige künstlerische Leistung erbracht?
     <select data-key="artistSphere" class="form-control">
      <option value="">Noch zu prüfen</option><option value="3">Kulturelle Veranstaltung · Zweckbetrieb</option>
      <option value="1">Ideeller Bereich</option><option value="4">Wirtschaftlicher Geschäftsbetrieb</option>
      <option value="9">Gemischte Nutzung · später aufteilen</option>
     </select>
    </label>
    <p data-original>Original bitte aufbewahren. Rechnungen mit abweichendem Belegdatum vorher unter „Belege“ anlegen.</p>
   </div>
   <button type="button" class="btn btn-outline theme-secondary" data-remove>Ausgabe entfernen</button>
  </fieldset>
 </template>
</div>
<script src="cash-settlement.js?v=4" defer></script>
