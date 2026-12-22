<?php declare(strict_types=1);
if(http_response_code()<400)http_response_code(in_array($taxCatalogueFailure->getCode(),[403,404,409,422,503],true)?$taxCatalogueFailure->getCode():422);
?>
<link rel="stylesheet" href="tax-catalogues.css">
<section class="content" data-tax-catalogue-rejected><h1><?=e($taxCatalogueText('Katalogauswahl prüfen'))?></h1><p role="alert"><?=e($taxCatalogueText($taxCatalogueFailure->getMessage()))?></p>
<?php if(http_response_code()===422 && $_POST===[] && isset($_GET['q'])):
    // Only the visible search terms, never the whole request or a nested form.
    $terms=is_array($_GET['q'])?$_GET['q']:[$_GET['q']];
    $terms=array_filter($terms,static fn($term,$key)=>is_int($key)&&is_string($term),ARRAY_FILTER_USE_BOTH);
    if($terms): ?>
    <details open class="card"><summary><?=e($taxCatalogueText('Suche'))?></summary>
    <ul><?php foreach($terms as $term): ?><li><?=e($term)?></li><?php endforeach ?></ul></details>
    <?php endif;endif ?>
<a class="btn btn-outline" target="_blank" rel="noopener" href="<?=e(url(['view'=>'settings','tab'=>$taxCatalogueTab]))?>"><?=e($taxCatalogueText('Gespeicherten Kontenplan in neuem Fenster prüfen'))?></a></section>
