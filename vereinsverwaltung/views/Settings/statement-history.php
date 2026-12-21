<?php declare(strict_types=1);
if(!$finance->canWrite()||\Kulturhus\Verein\Permissions::actor($db,(string)$_SESSION['actor'])['role']==='editor')return;
$historyAccounts=array_filter($finance->paymentAccounts(),static fn($r)=>$r['kind']==='offline');
if(!$historyAccounts)return;
?>
<details class="card" data-statement-history id="alte-umsaetze">
 <summary>Alte Umsätze hinzufügen</summary>
 <p>Frühere Kontoauszüge lückenlos ergänzen. Beginnt mit dem jüngsten fehlenden Zeitraum. Originale bitte aufbewahren. Die Dateien werden nur in diesem Browser gelesen.</p>
 <form autocomplete="off" method="post">
  <?= csrf() ?>
  <label class="general-settings-field">Verknüpftes Bankkonto
   <select class="form-control" name="account"><?php foreach($historyAccounts as $historyAccount): ?>
    <option value="<?= e($historyAccount['id']) ?>" data-end="<?= e((new DateTimeImmutable($historyAccount['opened_on']))->modify('-1 day')->format('Y-m-d')) ?>" data-cents="<?= e($historyAccount['opening_cents']) ?>"><?= e($historyAccount['name']) ?></option>
   <?php endforeach ?></select>
  </label>
  <p data-boundary></p>
  <label class="general-settings-field">Auszüge auswählen · bis zu 20 Dateien
   <input type="file" class="form-control" multiple accept=".pdf,.jpg,.jpeg,.png,.webp,.xlsx,.xls,.ods,.csv,.tsv,.txt,.xml,.camt,.sta,.mt940,image/jpeg,image/png,image/webp,application/pdf">
  </label>
  <p>PDF, Foto (JPG, PNG, WebP), Excel, ODS, CSV, CAMT oder MT940. Für Fotos die ganze Seite gerade und gut beleuchtet aufnehmen. Bei fehlender Jahreszahl das Auszugsjahr angeben.</p>
  <label class="general-settings-field">Auszugsjahr für kurze Datumsangaben <input class="form-control" type="number" min="1900" max="<?= e(date('Y')) ?>" name="year"></label>
  <button type="button" class="btn btn-outline theme-secondary" data-read>Dateien auslesen</button>
  <p role="status" data-progress></p>
  <details data-original hidden><summary>Erkannten Text ansehen</summary><pre style="white-space:pre-wrap;overflow-wrap:anywhere;max-height:18rem;overflow:auto"></pre></details>
  <fieldset hidden data-review>
   <legend>Mit den Originalen abgleichen</legend>
   <p>Nur EUR. Einnahmen positiv, Ausgaben mit Minus. Prüft jede Zeile und ergänzt fehlende Umsätze. Zeilen ab dem bisherigen Buchungsbeginn werden beim Einlesen übersprungen.</p>
   <div class="general-settings-row">
    <label>Eigene IBAN laut Auszug<input class="form-control" name="iban" maxlength="50" required></label>
    <label>Von<input class="form-control" type="date" name="from" required></label>
    <label>Bis einschließlich<input class="form-control" type="date" name="until" readonly></label>
    <label>Anfangssaldo in €<input class="form-control" inputmode="decimal" name="opening" required></label>
    <label>Schlusssaldo in €<input class="form-control" inputmode="decimal" name="closing" required></label>
   </div>
   <div class="table-scroll" style="overflow:auto;max-height:32rem"><table class="table" style="min-width:52rem">
    <thead><tr><th>Quelle</th><th>Buchungstag</th><th>Betrag in €</th><th>Gegenpartei</th><th>Verwendungszweck</th><th></th></tr></thead>
    <tbody></tbody>
   </table></div>
   <button class="btn btn-outline theme-secondary" type="button" data-add>Zeile ergänzen</button>
   <p data-sum></p>
   <button type="button" class="btn btn-outline theme-secondary" data-check>Auszug prüfen</button>
   <p data-result role="status"></p>
   <div hidden data-final>
    <label><input type="checkbox" class="check" data-confirm> Konto, vollständiger Zeitraum, alle Beträge und Salden stimmen mit den Originalen überein.</label>
    <button class="btn btn-solid theme-primary" type="button" data-save disabled>Geprüfte Umsätze übernehmen</button>
   </div>
  </fieldset>
 </form>
</details>
<script type="module" src="statement-history.js"></script>
