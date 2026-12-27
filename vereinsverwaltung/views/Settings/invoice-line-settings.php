<?php declare(strict_types=1);
use Kulturhus\Verein\{InvoiceLineRules,TaxCatalog};
$lineRows=is_array($lineSettings['invoice_rules']??null)?$lineSettings['invoice_rules']:[];
$lineEmpty=['term'=>'','sphere'=>'','account'=>''];
if(count($lineRows)<InvoiceLineRules::MAX_ROWS&&!in_array($lineEmpty,$lineRows,true))$lineRows[]=$lineEmpty;
$lineAccounts=TaxCatalog::selectedAccounts(TaxCatalog::YEAR,InvoiceLineRules::codes([]));
?>
<details class="card" data-invoice-line-settings <?=!empty($lineSettings['invoice_rules'])?'open':''?>>
<summary><?=e($lineText('Eigene Vorschläge für Rechnungsartikel'))?></summary>
<p><?=e($lineText('Geben Sie einen typischen Begriff von Ihren Rechnungen ein, zum Beispiel „Podestbein“. Wählen Sie den üblichen Vereinsbereich und das Konto zusammen mit der Kassenführung.'))?></p>
<p><?=e($lineText('Die eigene Regel hat Vorrang vor den Standardbegriffen. Sie gilt nur für diesen Verein und beeinflusst keine früheren Buchungen. Der Steuersatz bleibt unabhängig davon.'))?></p>
<p><?=e($lineText('Eine Zeile pro Begriff. Zum Löschen alle drei Felder der Zeile leeren. Nach dem Prüfen oder Speichern steht eine neue leere Zeile bereit.'))?></p>
<datalist id="invoice-line-accounts"><?php foreach($lineAccounts as$option):if(empty($option['active']))continue;?>
<option data-original-content value="<?=e($option['code'])?>"><?=e($option['name'])?></option>
<?php endforeach?></datalist>
<?php foreach($lineRows as$i=>$rule):
    $lineInput='data[invoice_rules]['.$i.']';
    $lineValue=static fn(string $key):string=>is_string($rule[$key]??null)?$rule[$key]:'';
    $lineAreas=TaxCatalog::costCenters();unset($lineAreas['9']);
?>
<fieldset class="general-settings-grid"><legend><?=e($lineText('Artikelvorschlag'))?> <?=e((string)($i+1))?></legend>
<label class="general-settings-field"><?=e($lineText('Wort oder Wortgruppe auf der Rechnung'))?>
<input class="form-control" name="<?=e($lineInput)?>[term]" value="<?=e($lineValue('term'))?>" maxlength="100"></label>
<label class="general-settings-field"><?=e($lineText('Vereinsbereich'))?>
<select class="form-control" data-no-select-search name="<?=e($lineInput)?>[sphere]"><option value=""><?=e($lineText('Bitte auswählen'))?></option>
<?php if($lineValue('sphere')!==''&&!isset($lineAreas[$lineValue('sphere')])):?><option selected><?=e($lineValue('sphere'))?></option><?php endif?>
<?php foreach($lineAreas as$key=>$caption):?><option value="<?=e((string)$key)?>" <?=$lineValue('sphere')===(string)$key?'selected':''?>><?=e($key.' · '.$lineText($caption))?></option><?php endforeach?>
</select></label>
<label class="general-settings-field"><?=e($lineText('SKR42-Konto für den Vorschlag'))?>
<input class="form-control" list="invoice-line-accounts" name="<?=e($lineInput)?>[account]" value="<?=e($lineValue('account'))?>" inputmode="numeric" maxlength="5"></label>
</fieldset>
<?php endforeach?>
</details>
