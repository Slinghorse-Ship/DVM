<?php declare(strict_types=1);
namespace Kulturhus\Native\Cache;
use Kulturhus\Native\Web\Html;

final class WarmupPanel
{
    private static function date(int $timestamp):string
    {
        if (!$timestamp) return 'noch kein erfolgreicher Lauf';
        return (new \DateTimeImmutable('@'.$timestamp))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i').' Uhr';
    }

    public static function render(array $data,string $csrf):string
    {
        $form='<form method="post" action="?view=settings&amp;tab=cache" class="mw-100">'.Html::hidden('csrf',$csrf);
        $h='<section class="border rounded p-3 mb-4" aria-labelledby="warm-title"><h2 id="warm-title">Website vorladen</h2>'
            .'<p>Öffentliche Seiten, Beiträge, Veranstaltungen, Archiv und Galerien bis Mitternacht zwischenspeichern. Veröffentlichte Änderungen gelten sofort. Suche, Anmeldeformulare und Vereinsverwaltung bleiben ausgenommen.</p>'
            .$form.Html::hidden('action','cache-warm-settings')
            .'<div class="d-flex flex-wrap gap-3 align-items-center mb-3">'
            .'<label><input type="checkbox" name="warm_daily" value="1"'.($data['daily']?' checked':'').'> Täglich vorladen</label>'
            .'<label>Uhrzeit in Berlin <input class="form-control" type="time" required name="warm_time" value="'.Html::e($data['time']).'"></label>'
            .'<label><input type="checkbox" name="warm_changes" value="1"'.($data['changes']?' checked':'').'> Bei Änderungen und bei Veranstaltungsbeginn oder -ende vorladen</label></div>'
            .'<button type="submit" class="btn btn-solid theme-primary px-3 py-3 text-wrap">Einstellungen speichern</button></form>';
        $status=$data['pending']?'Start vorgemerkt':match($data['phase']??'idle'){
            'working'=>'Läuft','complete'=>'Abgeschlossen','waiting'=>'Wartet auf Wiederholung','failed'=>'Mit Fehlern beendet',default=>'Bereit'
        };
        $h.='<div class="border-top mt-3 pt-3"><h3>'.$status.'</h3>';
        if (!empty($data['started'])) {
            $total=(int)$data['total']; $ok=(int)$data['done'];
            $h.='<p>'.Html::e($data['reason']).' · Start am '.self::date($data['started']).' · Versuch '.(int)$data['attempt'].' von 3</p>';
            if ($total) $h.='<p><progress aria-label="Erfolgreich geprüft" max="'.$total.'" value="'.$ok.'"></progress> '.$ok.' von '.$total.' Seiten erfolgreich geprüft</p>';
            if (!empty($data['nextRetry'])) $h.='<p>Nächster Versuch ab '.self::date($data['nextRetry']).'</p>';
            if ($data['failureCount']) {
                $h.='<p>Fehlgeschlagene Prüfungen ('.$data['failureCount'].')</p><ul>';
                foreach ($data['failures'] as $url=>$err) $h.='<li class="text-break">'.Html::e($url).' · '.Html::e($err).'</li>';
                $h.='</ul>';
            }
        }
        $h.='<p>Letzter vollständiger Erfolg · '.self::date($data['lastSuccess']??0).'</p>'
            .'<p class="small">Der nächste Serverlauf startet die Vorbereitung im Hintergrund. Mit „Aktualisieren“ siehst du den Fortschritt. Bei Fehlern folgen bis zu zwei weitere Versuche nach einer und dann nach zehn Minuten.</p>'
            .$form.Html::hidden('action','cache-warm-start').'<button class="btn btn-outline theme-secondary px-3 py-3" type="submit"'.($data['pending']?' disabled':'').'>Jetzt vorladen</button></form></div></section>';
        return $h;
    }
}
