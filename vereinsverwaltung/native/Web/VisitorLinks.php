<?php
declare(strict_types=1);
namespace Kulturhus\Native\Web;

final class VisitorLinks
{
    /** Keep calendar downloads, the programme and the front page in sync with event details. */
    public static function location(array $page):string
    {
        [$venue,$address]=PublicSeo::venue($page);
        $address=trim(preg_replace('/\s*\R\s*/u',', ',$address));
        if($address===''||($venue!==''&&str_contains(mb_strtolower($venue),mb_strtolower($address))))return $venue;
        if($venue===''||str_starts_with(mb_strtolower($address),mb_strtolower($venue)))return $address;
        return $venue.', '.$address;
    }

    public static function share(array $page,string $origin,?\DateTimeImmutable $start):string
    {
        if(!$start||!str_starts_with($origin,'https://'))return '';
        $url=rtrim($origin,'/').'/'.trim(PublishedLanguage::pagePath($page),'/').'/';
        $name=trim(preg_replace('/\s+/u',' ',$page['title']));
        $when=$start->format('d.m.Y · H:i').' Uhr';
        $status=match($page['event_status']??''){'cancelled'=>'Abgesagt · ','postponed'=>'Verschoben · ',default=>''};
        $subject=$status.$name;
        $body=implode("\r\n",array_filter([$subject,$when,self::location($page),$url]));
        $whats='https://wa.me/?text='.rawurlencode($body);
        $mail='mailto:?subject='.rawurlencode($subject).'&body='.rawurlencode($body);
        return '<details class="kh-share"><summary>Termin teilen</summary><div class="kh-share-tools">'
            .'<a href="'.Html::e($whats).'" target="_blank" rel="external noopener noreferrer">WhatsApp</a>'
            .'<a href="'.Html::e($mail).'">E-Mail</a>'
            .'<button type="button" hidden data-copy-event>Link kopieren</button></div>'
            .'<input type="text" aria-label="Link zur Veranstaltung" readonly value="'.Html::e($url).'">'
            .'<span role="status" aria-live="polite"></span></details>';
    }
}
