<?php declare(strict_types=1);
namespace Kulturhus\Native\Web;

/** Native links and forms keep the entire search usable without JavaScript. */
final class PublicSearchView
{
    /** Shared by both real HTTP dispatchers; the locale comes from explicit club configuration. */
    public static function layout(array $list,\PDO $db,\Kulturhus\Native\Shared\Access $access,\Kulturhus\Native\Cms\Pages $pages,string $origin,string $managerUrl,array $identity,string $action='/search'):string
    {
        $navigation=$pages->navigation();$footer=$pages->footerNavigation();$locale=$list['locale']??null;
        if($locale!==null){
            $settings=new \Kulturhus\Native\Language\Settings($db,$access);$settings->language($locale);$config=$settings->state()['config'];
            $resolver=new \Kulturhus\Native\Language\PublicResolver($db,$access);
            foreach($navigation as&$link)$link['source_slug']=$link['slug'];unset($link);
            foreach($footer as&$link)$link['source_slug']=$link['slug'];unset($link);
            $navigation=$resolver->navigation($navigation,$locale);$footer=$resolver->navigation($footer,$locale);
            $identity['language']=$locale;$identity['content_language']=$locale;
            $identity['language_path']=($locale===$config['source']?'':$locale.'/').'search';
            $identity['language_alternates']=[];foreach($config['languages']as$language)if($language['enabled'])$identity['language_alternates'][$language['code']]='search';
            $identity['language_search']=['query'=>$list['query'],'source'=>$config['source']];
        }
        return PublicLayout::render('Suche','Veröffentlichte Vereinsinhalte durchsuchen.',self::render($list,$action),$navigation,'search',$origin,$managerUrl,$identity,true,$footer,1,'/search');
    }

    public static function render(array $list,string $action='/search'):string
    {
        $e=Html::e(...);$lang=$list['locale']??null;
        return '<main id="main" class="subpage" data-public-search><header class="page-hero page-hero--basic kh-search-head"><div class="kh-find">'
            .'<p class="eyebrow">Im Kulturhus</p><h1>Suche</h1>'
            .'<form role="search" method="get" action="'.$e($action).'">'.($lang===null?'':Html::hidden('lang',$lang))
            .'<input type="search" name="q" aria-label="Website durchsuchen" value="'.$e($list['query']).'" maxlength="120" placeholder="Was suchst du?" autocomplete="off">'
            .'<button type="submit" class="button"><svg aria-hidden="true" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><circle cx="10" cy="10" r="7"/><path d="M15 15l6 6"/></svg>Suchen</button></form></div></header>'
            .'<section class="kh-find kh-found" aria-label="Suchergebnisse"><p data-search-notice role="status" hidden></p>'
            .self::results($list,$action).'</section></main>';
    }

    public static function results(array $list,string $action):string
    {
        $e=Html::e(...);$q=$list['query'];
        $html='<div data-search-results tabindex="-1">';
        if($q==='')return $html.'<h2>Direkt zu</h2><nav class="kh-topics" aria-label="Direkt zu"><a href="/veranstaltungen/">Programm</a><a href="/newsletter/">Newsletter</a><a href="/mitglied-werden/">Mitglied werden</a><a href="/verein/satzung/">Satzung</a><a href="/kontakt/">Kontakt</a></nav></div>';
        $html.='<p class="kh-count" role="status">'.($list['total']?$list['total'].' Treffer':'Keine Treffer').' für „'.$e($q).'“'.($list['pages']>1?' · Seite '.$list['page'].' von '.$list['pages']:'').'</p>';
        if(!$list['total'])return $html.'<p>Prüfe die Schreibweise oder versuche es mit einem kürzeren Begriff.</p></div>';
        $rows=$list['rows'];
        $score=static fn(array $r):int=>mb_strtolower(trim($r['title']))===mb_strtolower($q)?0:(mb_stripos($r['title'],$q)!==false?1:2);
        usort($rows,static fn($a,$b)=>$score($a)<=>$score($b));
        foreach($rows as $row){
            $text=preg_replace('/\s+/u',' ',trim($row['excerpt']));
            $text=str_replace('unterstuetze','unterstütze',$text);
            $excerpt=mb_substr($text,0,180).(mb_strlen($text)>180?' …':'');
            $html.='<article class="kh-hit" data-search-result="'.$e($row['id']).'"><h2><a href="'.$e($row['url']).'">'.$e($row['title']).'</a></h2>'.($excerpt!==''?'<p>'.$e($excerpt).'</p>':'').'</article>';
        }
        return $html.self::pagination($list,$action,'bottom').'</div>';
    }

    private static function pagination(array $list,string $action,string $position):string
    {
        $e=Html::e(...);$query=$list['query'];$html='';
        if($list['pages']>1){
            $html.='<nav class="program-filters" data-search-pagination="'.$position.'" aria-label="Weitere Suchergebnisse">';
            $link=static fn(int $page):string=>$action.'?'.http_build_query(['q'=>$query,'seite'=>$page]+(isset($list['locale'])?['lang'=>$list['locale']]:[]),'','&',PHP_QUERY_RFC3986);
            if($list['page']>1)$html.='<a class="button button--outline" rel="prev" href="'.$e($link($list['page']-1)).'">Zurück</a>';
            $numbers=array_unique([1,...range(max(1,$list['page']-1),min($list['pages'],$list['page']+1)),$list['pages']]);sort($numbers);$previous=0;
            foreach($numbers as$number){
                if($previous&&$number>$previous+1)$html.='<span aria-hidden="true">…</span>';
                $html.='<a class="button button--outline" href="'.$e($link($number)).'" aria-label="Seite '.$number.'"'.($number===$list['page']?' aria-current="page"':'').'>'.$number.'</a>';$previous=$number;
            }
            if($list['page']<$list['pages'])$html.='<a class="button button--outline" rel="next" href="'.$e($link($list['page']+1)).'">Weiter</a>';
            $html.='</nav>';
        }
        return $html;
    }
}
