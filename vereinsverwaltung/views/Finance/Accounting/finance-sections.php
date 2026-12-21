<?php declare(strict_types=1);if($tab==='contributions'){$memberRates=\Kulturhus\Verein\ContributionRates::all($db,\Kulturhus\Verein\Permissions::actor($db,(string)$_SESSION['actor'])['club_id']);$singleRate=\Kulturhus\Verein\ContributionRates::label($memberRates['single']['amount_cents']);$familyRate=\Kulturhus\Verein\ContributionRates::label($memberRates['family']['amount_cents']);}use Kulturhus\Verein\Finance; ?>
<?php if($tab==='bank'&&input($_GET,'dues_review')==='1'&&empty($_GET['payment_order'])&&$finance->canWrite()){
 require __DIR__.'/../Banking/bank.php';return;
} ?>
<div class="page-heading"><h1><?= e($title) ?></h1><div class="actions">
<?php if($finance->canWrite()): ?><?php if($tab==='bank'): ?><a class="btn btn-solid theme-primary button" href="<?= e(url($base+['new_account'=>1])) ?>"><?= icon('plus') ?> <?= e(isset($bankLedgerText)?$bankLedgerText('Konto / Kasse'):'Konto / Kasse') ?></a>
<?php elseif($tab==='goods'): ?><a class="btn btn-solid theme-primary button" data-goods-new href="<?= e(url($base+['new_goods'=>1])) ?>"><?= icon('plus') ?> <?=e(\Kulturhus\Native\Language\GoodsDonationMessages::text('Sachspende',$financeFrameMessages))?></a>
<?php elseif(in_array($tab,['receipts','contributions','money'],true)): ?><details class="action-dropdown"><summary class="button"><?= icon('plus') ?> <?= e($financeFrameText($tab==='money'?'Geldspende':($tab==='contributions'?'Beitrag':'Belege'))) ?> <?= icon('chevron') ?></summary><div><?php foreach(($tab==='money'?['donation'=>'Geldspende']:($tab==='contributions'?['contribution'=>'Beitrag']:Finance::KINDS)) as $k=>$label): ?><a href="<?= e(url($base+['new_entry'=>1,'kind'=>$k])) ?>"><?= e($financeFrameText('{kind} erfassen',['kind'=>$financeFrameText($label)])) ?></a><?php endforeach ?><span><?= e($financeFrameText('Belege werden mit Positionen erfasst.')) ?></span></div></details><?php endif ?><?php endif ?></div></div>

<?php if($tab==='inbox'):require __DIR__.'/../Invoices/invoice-inbox.php';
elseif($tab==='bank'):require __DIR__.'/../Banking/bank.php';
elseif($tab==='goods'):require __DIR__.'/../../Inventory/goods.php';
elseif($tab==='reports'): ?>
<?php require __DIR__.'/finance-reports.php'; ?>
<?php elseif($tab==='export'):require __DIR__.'/finance-export.php'; ?>
<?php elseif($tab==='debit'): ?>
<div class="content"><section class="card"><h2>Bankdaten verwalten</h2><p><strong>Lieferanten:</strong> Öffnen Sie unter Kontakte die Firma. Im Bereich <strong>Bankverbindung des Lieferanten</strong> können Berechtigte IBAN und BIC ansehen, ändern oder entfernen.</p><?php if($workspaceAccess->allows(['view'=>'members'])): ?><p><a class="btn btn-outline theme-secondary button secondary" href="<?= e(url(['view'=>'members','list'=>'contacts'])) ?>">Kontakte öffnen</a></p><?php endif ?><p><strong>Mitglieder:</strong> Im Mitgliederprofil führt <strong>Bankverbindung &amp; SEPA</strong> zu den geschützten Angaben. Zugriff haben das Mitglied selbst, der Superuser und der aktuell bestätigte Kassenwart mit Finanz-Schreibrecht.</p><?php if($workspaceAccess->allows(['view'=>'portal','tab'=>'bank'])): ?><p><a class="btn btn-outline theme-secondary button secondary" href="<?= e(url(['view'=>'portal','tab'=>'bank'])) ?>">Mitgliederbankdaten öffnen</a></p><?php endif ?></section></div>
<?php require __DIR__.'/../Banking/sepa-orders.php'; ?>
<?php else: ?>
<?php if($tab==='contributions'): ?><div class="content"><div class="integration-note"><div><strong><?= e($financeFrameText('Einzeln erfasste Beiträge')) ?></strong><p><?= e($financeFrameText('Einzelbeitrag {single} / Jahr, Familienbeitrag insgesamt {family} / Jahr. Die geschützte Jahreszuordnung erfolgt im Mitgliederprofil unter Familie & Beitrag. Zahlungseingänge werden der gemeinsamen Forderung zugeordnet. Der Jahreslauf und Zahlungserinnerungen sind unter Beitragsmails vorbereitet.',['single'=>$singleRate,'family'=>$familyRate])) ?></p></div><a href="?view=finance&amp;tab=contribution-mails"><?= e($financeFrameText('Beitragsmails & Erinnerungen →')) ?></a></div></div><?php endif ?>
<?php require __DIR__.'/finance-table.php';endif ?>
