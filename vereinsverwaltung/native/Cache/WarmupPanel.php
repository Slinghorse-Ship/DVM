<?php declare(strict_types=1);
namespace Kulturhus\Native\Cache;
use Kulturhus\Native\Web\Html;
use Kulturhus\Native\Language\CacheMessages;

final class WarmupPanel
{
    public static function render(array $data,string $csrf,array $messages=[],string $locale='de'):string
    {
        $e=static fn(string $source,array $values=[]):string=>Html::e(CacheMessages::text($source,$messages,$values));
        $en=explode('-',$locale,2)[0]==='en';
        $date=static fn(int $stamp):string=>$stamp
            ? (new \DateTimeImmutable('@'.$stamp))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format($en?'d/m/Y H:i':'d.m.Y H:i \U\h\r')
            : $e('noch kein erfolgreicher Lauf');
        $form='<form method="post" action="?view=settings&amp;tab=cache" class="mw-100">'.Html::hidden('csrf',$csrf);
        $h='<section class="cache-warmup border rounded p-3 mb-4 text-break" aria-labelledby="warm-title"><h2 id="warm-title">'.$e('Website vorladen').'</h2>'
            .'<p>'.$e('Öffentliche Seiten, Beiträge, Veranstaltungen, Archiv und Galerien bis Mitternacht zwischenspeichern. Veröffentlichte Änderungen gelten sofort. Suche, Anmeldeformulare und Vereinsverwaltung bleiben ausgenommen.').'</p>'
            .$form.Html::hidden('action','cache-warm-settings')
            .'<div class="d-flex flex-wrap gap-3 align-items-center mb-3">'
            .'<label class="d-flex align-items-center gap-2"><input class="check" type="checkbox" name="warm_daily" value="1"'.($data['daily']?' checked':'').'> '.$e('Täglich vorladen').'</label>'
            .'<label>'.$e('Uhrzeit in Berlin').' <input class="form-control mw-100" type="time" required name="warm_time" value="'.Html::e($data['time']).'"></label>'
            .'<label class="d-flex align-items-center gap-2"><input class="check" type="checkbox" name="warm_changes" value="1"'.($data['changes']?' checked':'').'> '.$e('Bei Änderungen und bei Veranstaltungsbeginn oder -ende vorladen').'</label></div>'
            .'<button type="submit" class="btn btn-solid theme-primary px-3 py-3 text-wrap">'.$e('Einstellungen speichern').'</button></form>';
        $status=$data['pending']?'Start vorgemerkt':match($data['phase']??'idle'){
            'working'=>'Läuft','complete'=>'Abgeschlossen','waiting'=>'Wartet auf Wiederholung','failed'=>'Mit Fehlern beendet',default=>'Bereit'
        };
        $h.='<div class="border-top mt-3 pt-3"><h3>'.$e($status).'</h3>';
        if (!empty($data['started'])) {
            $total=(int)$data['total']; $ok=(int)$data['done'];
            $h.='<p>'.$e($data['reason']).' · '.$e('Start am {date}',['date'=>$date($data['started'])]).' · '.$e('Versuch {attempt} von 3',['attempt'=>(int)$data['attempt']]).'</p>';
            if ($total) $h.='<p><progress aria-label="'.$e('Erfolgreich geprüft').'" max="'.$total.'" value="'.$ok.'"></progress> '.$e('{ok} von {total} Seiten erfolgreich geprüft',['ok'=>$ok,'total'=>$total]).'</p>';
            if (!empty($data['nextRetry'])) $h.='<p>'.$e('Nächster Versuch ab').' '.$date($data['nextRetry']).'</p>';
            if ($data['failureCount']) {
                $h.='<p>'.$e('Fehlgeschlagene Prüfungen').' ('.$data['failureCount'].')</p><ul>';
                foreach ($data['failures'] as $url=>$err) $h.='<li class="text-break">'.Html::e($url).' · '.Html::e($err).'</li>';
                $h.='</ul>';
            }
        }
        $h.='<p>'.$e('Letzter vollständiger Erfolg').' · '.$date($data['lastSuccess']??0).'</p>'
            .'<p class="small">'.$e('Der nächste Serverlauf startet die Vorbereitung im Hintergrund. Mit „Aktualisieren“ siehst du den Fortschritt. Bei Fehlern folgen bis zu zwei weitere Versuche nach einer und dann nach zehn Minuten.').'</p>'
            .$form.Html::hidden('action','cache-warm-start').'<button class="btn btn-outline theme-secondary px-3 py-3 mw-100 text-wrap" type="submit"'.($data['pending']?' disabled':'').'>'.$e('Jetzt vorladen').'</button></form></div></section>';
        return $h;
    }
}
