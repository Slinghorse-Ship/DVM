<?php declare(strict_types=1);
namespace Kulturhus\Native\Treasury;
?>
<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Kassenbericht <?= $year ?></title><link rel="stylesheet" href="treasury.css?v=1"><script defer src="treasury.js?v=<?= \Kulturhus\Native\Web\PublicAssets::version(dirname(__DIR__,2).'/public/treasury.js') ?>"></script></head>
<body class="treasury tr-screen"><main data-slides>
<header><strong><?=e($data['source']['name'])?></strong> · Kassenbericht <?= $year ?> <?= empty($data['approved'])?'· Entwurf':''?></header>
<?php foreach($slides as$i=>$table): ?><section data-slide>
<?php self::table($table);if(!$i)self::chart($data['source']); ?>
</section><?php endforeach ?>
<nav hidden><button type="button" data-prev>← Zurück</button><output aria-live="polite"></output><button type="button" data-next>Weiter →</button><button type="button" data-full>Vollbild</button></nav>
</main></body></html>
