<?php declare(strict_types=1);

/** Each cache operation needs its own token. A duplicate cannot cover another form. */
function cacheFormsProtected(DOMXPath $xpath,string $token):bool
{
    $expected=['cache-delete'=>10,'cache-cleanup'=>1,'cache-clear'=>1,
        'cache-invalidate-tag'=>1,'cache-warm-settings'=>1,'cache-warm-start'=>1];
    foreach ($xpath->query('//form[@method="post"]') as $form) {
        $csrf=$xpath->query('.//input[@name="csrf"]',$form);
        $actions=$xpath->query('.//input[@name="action"]',$form);
        if ($csrf->length!==1 || $actions->length!==1 || $csrf->item(0)->getAttribute('value')!==$token) return false;
        $action=$actions->item(0)->getAttribute('value');
        if (empty($expected[$action])) return false;
        --$expected[$action];
    }
    return array_sum($expected)===0;
}
