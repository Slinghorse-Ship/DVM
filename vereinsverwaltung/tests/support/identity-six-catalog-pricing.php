<?php declare(strict_types=1);
// Parent of 0ffde6afcfe0be0262916bb0b127373555d655c4, before assignment prices.
// 40cfb59931d5ea897142b1c7beb28c60539000c9:vereinsverwaltung/src/Finance/Contributions/CatalogPricing.php
// Blob a1cc4b4642c78c9c0d351e8059d43fea4d062846. Only the class name differs to load both calculators.
$fixture = __DIR__.'/../fixtures/identity-six-catalog-pricing.php';
$contents = is_file($fixture) ? file_get_contents($fixture) : false;
if ($contents === false) {
    throw new RuntimeException('Historischer Preisrechner (Identity 6) fehlt im Testpaket.');
}
$original = str_replace('final class PriorCatalogPricing', 'final class CatalogPricing',
    str_replace("\r\n", "\n", $contents), $renames);
if ($renames !== 1 || hash('sha256', $original) !== '610b481be939dc560181526be513193bb1a3c45041eea6730bdffd5447081e8b') {
    throw new RuntimeException('Historischer Preisrechner (Identity 6) weicht vom Original ab.');
}
require $fixture;
