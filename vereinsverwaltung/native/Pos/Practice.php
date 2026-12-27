<?php declare(strict_types=1);
namespace Kulturhus\Native\Pos;

/** No real articles, accounts, provider, sale identifier or submit endpoint. */
final class Practice
{
    public static function screen():string
    {
        return <<<'HTML'
        <a href="?view=pos">Zurück zur Kasse</a>
        <section class="pos-panel" data-practice>
          <h2>Barverkauf üben · keine echte Zahlung</h2>
          <p>Nur Beispielartikel. Keine Speicherung, keine Buchung, kein gültiger Beleg.</p>
          <div class="pos-products">
            <button type="button" disabled data-product="a" data-label="Eintritt" data-price="1200">Eintritt · 12 €</button>
            <button type="button" disabled data-product="b" data-label="Kaffee" data-price="250">Kaffee · 2,50 €</button>
            <button type="button" disabled data-product="c" data-label="Wasser" data-price="150">Wasser · 1,50 €</button>
          </div>
          <div id="pos-cart" aria-live="polite"></div><input id="pos-lines" type="hidden">
          <label>Gegeben in Euro<input inputmode="decimal" autocomplete="off" data-demo-given></label>
          <button type="button" disabled id="pos-save-cart">Rückgeld berechnen</button>
          <button type="button" class="secondary" data-demo-reset>Neu beginnen</button>
          <p role="status" class="desk-result" data-demo-out></p>
        </section>
        HTML;
    }
    public static function sheet():string
    {
        $h='<nav class="pos-actions"><a href="?view=pos&amp;desk=day">Zurück</a><button type="button" data-print>Drucken</button></nav>
            <section class="pos-panel desk-sheet"><h2>Tagesbericht · offene Barkasse</h2><p>Verein / Veranstaltung __________________________________</p>
            <p>Tag ____________ Kasse ____________ Verantwortlich ______________</p>
            <p>Jeden Tag und jede Kasse getrennt zählen. Einzelbelege, Eintrittsnachweise und Belege zu allen Geldbewegungen beifügen.</p>';
        foreach(['Gezählter Endbestand','− Anfangsbestand / Wechselgeld','− weitere Einlagen','+ Entnahmen','+ bar bezahlte Ausgaben','= Bareinnahmen laut Zählung',
            'Einnahmen laut Einzelbelegen','Klärungsvermerk bei Differenz','Belegnummern / Ablage','Datum und Unterschrift']as$label)$h.='<p>'.$label.'</p>';
        return $h.'</section>';
    }
}
