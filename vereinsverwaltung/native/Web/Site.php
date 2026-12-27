<?php declare(strict_types=1);
namespace Kulturhus\Native\Web;
use Kulturhus\Native\Cms\Pages;
use Kulturhus\Native\Cms\Media;
final class Site
{
    private ?string $initialDesign;
    public function __construct(
        private Pages $pages,
        private Media $media,
        private Cache $cache,
        private string $origin,
        private string $club,
        private ?Gallery $albums = null,
        private ?Articles $articles = null,
        private string $managerUrl = "/?view=website",
        private array $identity = [],
        private ?\Closure $designResolver = null,
        private ?\Kulturhus\Native\Language\PublicResolver $languages = null,
        private ?\Kulturhus\Native\Routing\Resolver $routes = null,
        private ?\Closure $commentLinks = null,
        private ?\Kulturhus\Native\TemplateRenderers\Runtime $templateRenderers = null,
    ) {$this->initialDesign=$identity['website_design']??null;}

    /** The authenticated dispatcher sets no-store; this path never consults the public cache. */
    public function preview(string $id,int $version,callable $privateMediaUrl):string
    {
        $payload=$this->pages->previewSource($id,$version);
        $identity=$this->identity;
        foreach(['language','language_path','language_alternates','content_language']as$key)unset($identity[$key]);
        if($this->designResolver)$identity['website_design']=($this->designResolver)();
        elseif($this->initialDesign!==null)$identity['website_design']=$this->initialDesign;
        else unset($identity['website_design']);
        $presentation=$this->pages->presentation($payload);
        if($presentation['theme']!==null)$identity['website_design']=$presentation['theme'];
        $identity['origin']=$this->origin;
        return (new Website\DraftPagePreview($this->pages,$this->media,$identity,$this->managerUrl,$this->articles))->render($payload,$privateMediaUrl);
    }
    /** Production uses the verified package stamp. Local edits still invalidate the cache immediately. */
    private static function rendererHash(): string
    {
        $version = PublicAssets::versions()['@website'] ?? null;
        if ($version !== null) return $version;
        $hash = hash_init('sha256');
        foreach ([
            dirname(__DIR__) . "/Routing/Markup.php",
            dirname(__DIR__) . "/Routing/Links.php",
            dirname(__DIR__) . "/Routing/Policy.php",
            dirname(__DIR__) . "/Routing/Context.php",
            dirname(__DIR__) . "/Routing/Resolver.php",
            dirname(__DIR__) . "/Routing/RequestPath.php",
            dirname(__DIR__) . "/Routing/TemplatePolicies.php",
            dirname(__DIR__) . "/Routing/Transport.php",
            __FILE__,
            __DIR__ . "/MediaCredit.php",
            dirname(__DIR__) . "/Cms/MediaMetadata.php",
            __DIR__ . "/Website/HomePage.php",
            __DIR__ . "/Website/ContentSectionsView.php",
            __DIR__ . "/Website/ContentSectionCrop.php",
            __DIR__ . "/Website/PublishedFields.php",
            dirname(__DIR__) . "/Cms/HomeLayout.php",
            dirname(__DIR__) . "/Cms/Navigation.php",
            __DIR__ . "/PublicLayout.php",
            __DIR__ . "/assets/site/site.css",
            __DIR__ . "/LanguageMarkup.php",
            __DIR__ . "/PublishedLanguage.php",
            dirname(__DIR__) . "/Language/PublicResolver.php",
            __DIR__ . "/WebsiteManifest.php",
            __DIR__ . "/BootstrapAssets.php",
            __DIR__ . "/Indexing.php",
            __DIR__ . "/Events.php",
            dirname(__DIR__) . "/Cms/Media.php",
            __DIR__ . "/assets/program-filter.js",
            __DIR__ . "/PublicSeo.php",
            __DIR__ . "/VisitorLinks.php",
            dirname(__DIR__) . "/Cms/EventDetails.php",
            dirname(__DIR__) . "/Cms/Events.php",
            __DIR__ . "/Gallery.php",
            dirname(__DIR__) . "/Cms/PublishedAlbums.php",
            dirname(__DIR__) . "/Cms/AlbumOrder.php",
            __DIR__ . "/Articles.php",
            dirname(__DIR__) . "/Cms/Articles.php",
            __DIR__ . "/Html.php",
            dirname(__DIR__) . "/Shared/RichText.php",
        ] as $file) {
            hash_update($hash, hash_file('sha256', $file));
        }
        return hash_final($hash);
    }

    public function page(
        string $slug,
        int $pageNumber = 1,
        array $eventQuery = [],
        ?\Kulturhus\Native\Routing\Context $routing = null,
    ): ?string {
        // Check generation on both sides: a concurrent publication must never put
        // an old snapshot under the new generation's cache key.
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $generation = $this->pages->generation();
            if ($this->designResolver) $this->identity['website_design']=($this->designResolver)();
            elseif($this->initialDesign!==null)$this->identity['website_design']=$this->initialDesign;
            else unset($this->identity['website_design']);
            foreach(['language','language_path','language_alternates','content_language']as$key)unset($this->identity[$key]);
            $language=$this->languages?->resolve($slug)??$this->languages?->contextBySourceSlug($slug);
            $page = $language['page'] ?? $this->pages->publicPage($slug);
            if($language){$this->identity['language']=$language['locale'];$this->identity['content_language']=$language['content_locale'];$this->identity['language_path']=$language['canonical_path'];$this->identity['language_alternates']=$language['alternates'];}
            if (!$page || \Kulturhus\Native\Cms\EventDetails::isEvent($page)) {
                $event = $this->pages->events()->publicPage($page['source_slug']??$page['slug']??$slug);
                if($event!==null)$page=(new PublishedLanguage($this->languages,$this->identity['language']??null))->event($event);
            }
            if($routing!==null){
                if($this->routes===null||!$page||$routing->generation!==$generation||!$routing->accepts($page,$this->routes->policy($page))||!$this->routes->isCurrent($routing))return null;
                $pageNumber=$routing->page;$eventQuery=$routing->eventQuery($eventQuery);
            }
            $presentation=$page?$this->pages->presentation($page):['theme'=>null,'cache'=>'inherit'];
            $rendererStamp=$page?$this->templateRenderers?->stamp($page):'native';
            if($page&&isset($page['template_definition']['frontend_renderer'])&&$rendererStamp===null)return null;
            $rendererListing=$page?$this->templateRenderers?->listing($page):'none';
            if($presentation['theme']!==null)$this->identity['website_design']=$presentation['theme'];
            $day = (new \DateTimeImmutable(
                "now",
                new \DateTimeZone("Europe/Berlin"),
            ))->format("Y-m-d");
            $key = implode("|", [
                "renderer-8",
                $rendererStamp??'native',
                hash('sha256',json_encode($eventQuery,JSON_THROW_ON_ERROR)),
                $routing?->fingerprint()??"exact",
                Indexing::enabled($this->identity, $this->origin)
                    ? "indexable"
                    : "blocked",
                $this->origin,
                $this->club,
                hash(
                    "sha256",
                    json_encode($this->identity, JSON_THROW_ON_ERROR),
                ),
                $generation,
                $slug,
                max(1, $pageNumber),
                $day,
                $page&&\Kulturhus\Native\Cms\EventDetails::isEvent($page)?\Kulturhus\Native\Cms\EventDetails::status($page):'no-event-clock',
                $this->managerUrl,
            ]);
            $programme=($page['slug']??null)==='veranstaltungen' && !isset($page['template_definition']['frontend_renderer']);
            $skipCache=$presentation['cache']==='off'||$rendererListing==='events'||(($page['slug']??null)==='veranstaltungen'&&!$programme);
            if ($programme) {
                // Only finite filter combinations. The routing fingerprint includes the original query.
                $skipCache=$skipCache || ($eventQuery['q']??'')!=='' ||
                    array_diff(array_keys($eventQuery),['archiv','jahr','sort','seite','q']) ||
                    !in_array($eventQuery['archiv']??'',['','0','1'],true) ||
                    !in_array($eventQuery['sort']??'',['','asc','desc'],true) ||
                    !is_scalar($eventQuery['jahr']??'') ||
                    !preg_match('/\A(?:0|19\d\d|20\d\d|2100)?\z/',(string)($eventQuery['jahr']??'')) ||
                    $pageNumber>100 || ($routing && strlen($routing->request->query)>120);
                if (!$skipCache) {
                    // Re-evaluate the public catalogue including start/end transitions and
                    // provider cancellations. Media, rights and edits also bump generation.
                    $snapshot=$this->pages->events()->listing($eventQuery,null,20,programme:true);
                    $key.='|programme:'.hash('sha256',json_encode($snapshot,JSON_THROW_ON_ERROR));
                    unset($snapshot);
                }
            }
            try{$html = $page
                ? ($skipCache
                    ? $this->renderRouted($page, max(1, $pageNumber), $eventQuery,$routing)
                    : $this->cache->remember(
                        $key.'|'.self::rendererHash(),
                        fn() => $this->renderRouted($page, max(1, $pageNumber),$programme?$eventQuery:[],$routing),
                        $this->club,
                        ['publication'=>$generation],
                        ['website','page:'.$page['id']],
                        $slug,
                    ))
                : null;}catch(\DomainException $error){if($page&&isset($page['template_definition']['frontend_renderer']))return null;throw $error;}
            if ($generation === $this->pages->generation()) {
                if($routing!==null&&!$this->routes->isCurrent($routing))return null;
                if($page&&isset($page['template_definition']['frontend_renderer'])&&$rendererStamp!==$this->templateRenderers?->stamp($page))return null;
                if($html!==null&&$this->commentLinks!==null){$invitation=($this->commentLinks)($page);if(!is_string($invitation))throw new \DomainException('Öffentliche Diskussion nicht verfügbar.');if($invitation!=='')$html=preg_replace_callback('~</main\s*>~i',static fn():string=>$invitation.'</main>',$html,1);}
                return $html;
            }
        }
        throw new \RuntimeException(
            "Website wird gerade veröffentlicht. Bitte erneut laden.",
        );
    }
    private function renderRouted(array $page,int $number,array $query,?\Kulturhus\Native\Routing\Context $routing):string
    {
        $link=$routing!==null&&$this->routes!==null?fn(int $n):string=>$this->routes->pageLink($routing,$n):null;
        $actual=$number;
        $html=$this->render($page,$number,$query,$link,static function(int $resolved)use(&$actual):void{$actual=$resolved;},$routing);
        if($routing!==null)$routing=$routing->withPage($actual);
        return $routing!==null&&$this->routes!==null?\Kulturhus\Native\Routing\Markup::apply($html,$routing,$this->routes):$html;
    }
    private function render(
        array $p,
        int $pageNumber = 1,
        array $eventQuery = [],
        ?\Closure $pageLink = null,
        ?\Closure $resolvedPage = null,
        ?\Kulturhus\Native\Routing\Context $routing = null,
    ): string {
        $e = Html::e(...);
        $language=new PublishedLanguage($this->languages,$this->identity['language']??null);
        $renderer = $p["template_definition"]["renderer"] ?? $p["template"];
        $isGallery = $this->albums && ($p["slug"] === "galerie" || $renderer === "gallery");
        $gallery = "";
        // Standard events render their own figure, including credits and responsive sizes.
        $ownImages=$isGallery || (!isset($p['template_definition']['frontend_renderer']) &&
            ($renderer==='event' || ($this->articles && ($p['slug']==='aktuelles'||$p['template']==='news'))));
        foreach ($ownImages ? [] : ($p["media_ids"] ?? []) as $id) {
            $picture=$this->media->publicPicture($id,$p,false);
            if (!$picture) continue;
            ['medium'=>$m,'thumb'=>$thumb]=$picture;
            $gallery .=
                '<figure><img loading="lazy" decoding="async" src="/media/' .
                $e($id) .
                '/medium" srcset="/media/' .
                $e($id) .
                "/thumb " .
                $e($thumb["width"]) .
                "w, /media/" .
                $e($id) .
                "/medium " .
                $e($m["width"]) .
                'w" sizes="(max-width: 700px) 90vw, 45vw" width="' .
                $e($m["width"]) .
                '" height="' .
                $e($m["height"]) .
                '" alt="' .
                $e($m["alt"]) .
                '"><figcaption>' .
                MediaCredit::render($m) .
                "</figcaption></figure>";
        }
        if ($isGallery) {
            $gallery = $this->albums->publicContent(
                $p["slug"] === "galerie" ? null : $p,
                $pageNumber,
                $language,
                $pageLink,
            );
            $resolvedPage?->__invoke($this->albums->publicPageNumber());
        }
        $localized=PublishedLanguage::pagePath($p)!==$p['slug'];
        $title = $p["slug"] === "galerie"&&!$localized ? "Bildergalerie" : $p["title"];
        $intro =
            $p["slug"] === "galerie"&&!$localized
                ? "Bilder aus dem Vereinsleben."
                : $p["excerpt"];
        $custom = (new Website\PublishedFields(
            $this->pages,
            $this->media,
        ))->render($p);
        if(isset($p['template_definition']['frontend_renderer'])){
            if($this->templateRenderers===null)throw new \DomainException('Frontenddarstellung derzeit nicht verfügbar.');
            $listing='';$actualPage=$isGallery?$this->albums->publicPageNumber():$pageNumber;$listingKind=$this->templateRenderers->listing($p);$listingPath='/site/'.PublishedLanguage::pagePath($p);
            if($listingKind==='news'&&$this->articles!==null)$listing=$this->articles->publicContent(null,$pageNumber,$language,$pageLink,$listingPath);
            elseif($listingKind==='events'){
                $eventQuery['seite']=(string)$pageNumber;
                $eventList=(new Events($this->pages->events(),$this->media,$this->origin,$this->identity,$language))->index(
                    $p,$eventQuery,$pageLink,static function(int $resolved)use(&$actualPage,$resolvedPage):void{
                        $actualPage=$resolved;$resolvedPage?->__invoke($resolved);
                    },$listingPath,static function(string $heading,string $description)use(&$title,&$intro):void{
                        $title=$heading;$intro=$description;
                    });
                $listing=\Kulturhus\Native\TemplateRenderers\HostFragments::listing($eventList);
            }
            $publicBody=Html::content($p);$fragments=['title'=>'<h1>'.$e($title).'</h1>','excerpt'=>$intro===''?'':'<p class="lead">'.$e($intro).'</p>','body'=>$publicBody===''?'':'<div class="prose kh-richtext">'.$publicBody.'</div>','fields'=>$custom,'media'=>$gallery===''?'':'<div class="gallery">'.$gallery.'</div>','documents'=>Website\DocumentLinks::render($p),'sections'=>(new Website\ContentSectionsView($this->media))->render($p)];
            $fragments['listing']=$listing;
            $context=$this->templateRenderers->context($p,$fragments,$this->pages,$this->media,$this->identity['language']??'de',$this->identity['content_language']??'de',$routing?->withPage($actualPage),$this->languages,$this->routes);
            $main='<main id="main" class="subpage"><section class="section site-content">'.$this->templateRenderers->render($p,$context).'</section></main>';
            $html=PublicLayout::render($listingKind==='events'?$title:($p['seo_title']?:$title),$listingKind==='events'?$intro:($p['seo_description']?:$intro),$main,$this->navigation(),$p['slug'],$this->origin,$this->managerUrl,$this->identity,(bool)($p['noindex']??false),$this->navigation(true),$actualPage);
            return str_replace('</head>',$this->templateRenderers->styles($p).'</head>',$html);
        }
        if ($renderer === "event" || $p["slug"] === "veranstaltungen") {
            $events = new Events(
                $this->pages->events(),
                $this->media,
                $this->origin,
                $this->identity,
                $language,
                cardLink: $routing!==null && $this->routes!==null && !$routing->transport->demo
                    ? function(array $row) use ($routing): string {
                        // This row is an already-authorized published original, never a request path.
                        $path=PublishedLanguage::pagePath($row);
                        $policy=$this->routes->policy($row);
                        if (!empty($row['cancellation_notice']) || $policy->definition['segments']!==[]) return '/site/'.$path;
                        return $routing->transport->slash($routing->transport->base($path),$policy);
                    } : null,
            );
            $programme=$p['slug']==='veranstaltungen';
            $main=$programme
                ? $events->index($p,$eventQuery,$pageLink,$resolvedPage,programmeInfo:static function(string $heading,string $description)use(&$title,&$intro):void{
                    $title=$heading;$intro=$description;
                })
                : $events->detail($p,$custom);
            return PublicLayout::render(
                $programme?$title:($p["seo_title"]?:$title),
                $programme?$intro:($p["seo_description"]?:$intro),
                $main,
                $this->navigation(),
                $p["slug"],
                $this->origin,
                $this->managerUrl,
                $this->identity,
                (bool) ($p["noindex"] ?? false),
                $this->navigation(true),
            );
        }
        $body =
            '<div class="prose kh-richtext">' . Html::content($p) . "</div>" . Website\DocumentLinks::render($p) . (new \Kulturhus\Native\Web\Website\ContentSectionsView($this->media))->render($p);
        $content = $isGallery
            ? ($p["slug"] === "galerie" ? "" : $body . $custom) . $gallery
            : $body . $custom . '<div class="gallery">' . $gallery . "</div>";
        if ($this->articles) {
            if ($p["slug"] === "aktuelles") {
                $content = $this->articles->publicContent(null, $pageNumber,$language,$pageLink);
            } elseif ($p["template"] === "news") {
                $content = $this->articles->publicContent($p,1,$language) . $custom;
            }
        }
        if ($p["slug"] === "start") {
            $main = (new \Kulturhus\Native\Web\Website\HomePage(
                $this->pages,
                $this->media,
                $this->articles,
                $this->identity,
                $language,
            ))->render($p, $body . $custom);
        } else {
            $isNews = $p["slug"] === "aktuelles" || $p["template"] === "news";
            $variant = $isNews
                ? "stories"
                : ($isGallery
                    ? "gallery"
                    : ($renderer === "event"
                        ? "event"
                        : "basic"));
            $eyebrow = $isNews
                ? "02 · Geschichten"
                : ($isGallery
                    ? "Verein in Bildern"
                    : ($renderer === "event"
                        ? "Veranstaltung"
                        : "Unser Verein"));
            $back = "";
            if ($p["template"] === "news") {
                $back =
                    '<a class="back-link" href="/site/'.Html::e($language->path('aktuelles')).'">← Alle Beiträge</a>';
                $eyebrow =
                    '<time datetime="' .
                    $e($p["news_date"]) .
                    '">' .
                    $e(
                        substr($p["news_date"], 8, 2) .
                            "." .
                            substr($p["news_date"], 5, 2) .
                            "." .
                            substr($p["news_date"], 0, 4),
                    ) .
                    "</time>";
            }
            $main =
                '<main id="main" class="subpage' .
                ($isGallery ? " gallery-page" : "") .
                '"><header class="page-hero page-hero--' .
                $variant .
                '">' .
                $back .
                '<p class="eyebrow">' .
                $eyebrow .
                "</p><h1>" .
                $e($title) .
                '</h1><p class="lead">' .
                $e($intro) .
                '</p></header><section class="section site-content' .
                ($isGallery ? " gallery-content" : "") .
                '">' .
                $content .
                "</section></main>";
        }
        return PublicLayout::render(
            $p["seo_title"] ?: $title,
            $p["seo_description"] ?: $intro,
            $main . ($isGallery ? Gallery::lightbox() : ""),
            $this->navigation(),
            $p["slug"],
            $this->origin,
            $this->managerUrl,
            $this->identity,
            (bool) ($p["noindex"] ?? false),
            $this->navigation(true),
            $isGallery ? $this->albums->publicPageNumber() : 1,
        );
    }

    private function navigation(bool $footer=false):array
    {
        $links=$footer?$this->pages->footerNavigation():$this->pages->navigation();
        foreach($links as&$link){
            $link['source_slug']=$link['slug'];
            if($link['slug']==='veranstaltungen'&&preg_match('/\AProgramm\s+\d{4}\z/u',$link['label'])){
                $programme=$this->pages->events()->currentProgramme();
                $link['label']='Programm '.$programme['year'];
            }
        }
        unset($link);
        return $this->languages&&isset($this->identity['language'])?$this->languages->navigation($links,$this->identity['language']):$links;
    }
    private function publicAddress(string $path, array $direct):string
    {
        $link=$direct['/site/'.$path]??null;
        if ($link!==null) return $this->routes->transport->absolute($link['path'],$link['https']);
        if($this->routes!==null){$resolved=$this->routes->resolve('/site/'.$path);if($resolved->context!==null)return $this->routes->transport->absolute($this->routes->pageLink($resolved->context,1),$resolved->context->policy->definition['https']==='https');}
        return $this->origin.'/site/'.$path;
    }
    public function sitemap(): string
    {
        for ($attempt = 0; $attempt < 4; ++$attempt) {
            $generation = $this->pages->generation();
            $xml =
                '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
            for ($offset = 0; ; $offset += 100) {
                $batch = $this->pages->publicList(100, $offset);
                $visible=array_filter($batch,static fn(array $p)=>!$p['noindex'] &&
                    !in_array($p['slug'],['mitglied-werden','newsletter','search','suche'],true));
                $alternates=$this->languages?->sitemapAlternates($visible)??[];
                $paths=array_column($visible,'slug');
                foreach($alternates as $translations) array_push($paths,...$translations);
                $direct=$this->routes?->directLinks(array_map(static fn(string $slug)=>'/site/'.$slug,$paths))??[];
                foreach ($visible as $p) {
                    $address=$this->publicAddress($p['slug'],$direct);
                    $lastmod = (new \DateTimeImmutable(
                        $p["published_at"],
                        new \DateTimeZone("UTC"),
                    ))->format(DATE_ATOM);
                    $xml .=
                        "<url><loc>" .
                        Html::e($address) .
                        "</loc><lastmod>" .
                        Html::e($lastmod) .
                        "</lastmod></url>";
                    foreach($alternates[$p['id']]??[] as $path){
                        if($path===$p['slug'])continue;
                        $xml.='<url><loc>'.Html::e($this->publicAddress($path,$direct)).'</loc></url>';
                    }
                }
                if (count($batch) < 100) {
                    break;
                }
            }
            if ($generation === $this->pages->generation()) {
                return $xml . "</urlset>";
            }
        }
        throw new \RuntimeException(
            "Website wird gerade veröffentlicht. Sitemap erneut laden.",
        );
    }
}
