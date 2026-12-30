<?php declare(strict_types=1);
// $catalogue, $catalogueContext, $cataloguePageKey and $catalogueLabel belong to the caller.
if(!$catalogue)return;
$pagerAnchor=$cataloguePageKey==='bank_page'&&isset($catalogueContext['treasury'])?'#bank-journal':'';
$pagerText=$catalogueText??static fn(string $value):string=>$value;
?>
<div class="bank-catalogue-pager" aria-label="<?= e($catalogueLabel) ?>">
 <p data-bank-catalogue-summary><?=e($pagerText('Seite'))?> <?= (int)$catalogue['page'] ?> <?=e($pagerText('von'))?> <?= (int)$catalogue['pages'] ?> · <?= (int)$catalogue['total'] ?> <?=e($pagerText('Treffer'))?></p>
 <?php if($catalogue['pages']>1): ?>
 <nav class="actions" aria-label="<?= e($catalogueLabel) ?>">
 <?php if($catalogue['page']>1): ?><a class="btn btn-outline theme-secondary" rel="prev" href="<?= e(url(array_replace($catalogueContext,[$cataloguePageKey=>$catalogue['page']-1])) . $pagerAnchor) ?>"><?=e($pagerText('Vorherige Seite'))?></a><?php endif ?>
 <?php if($catalogue['page']<$catalogue['pages']): ?><a class="btn btn-outline theme-secondary" rel="next" href="<?= e(url(array_replace($catalogueContext,[$cataloguePageKey=>$catalogue['page']+1])) . $pagerAnchor) ?>"><?=e($pagerText('Nächste Seite'))?></a><?php endif ?>
 </nav>
 <form method="get" class="filter-form"<?= $pagerAnchor!=='' ? ' action="#bank-journal"' : '' ?>><?php foreach($catalogueContext as $key=>$value)if($key!==$cataloguePageKey)echo hidden($key,$value); ?>
 <label><?=e($pagerText('Seite'))?><?= managerPageSelect($cataloguePageKey,(string)((int)$catalogue['page']),(int)($catalogue['pages']??1)) ?></label>
 <button class="btn btn-outline theme-secondary"><?=e($pagerText('Seite anzeigen'))?></button>
 </form>
 <?php endif ?>
</div>
