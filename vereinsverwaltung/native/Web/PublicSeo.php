<?php
declare(strict_types=1);
namespace Kulturhus\Native\Web;

use DOMDocument;
use DOMXPath;
use DateTimeImmutable;

/** Metadata for the public HTML response. CMS drafts and delivery jobs are never changed. */
final class PublicSeo
{
    /** Split the event location and postal address provided by the organizer. */
    public static function venue(array $page):array
    {
        $name=trim(preg_replace('/\s+/u',' ',($page['event_location']??'')));
        $address=trim($page['event_address']??'');
        if($address===''){
            if(preg_match('/^(.+?),\s*([^,]+),\s*(\d{5}),\s*DE$/iu',$name,$m)){
                $address=trim($m[1]).', '.$m[3].' '.trim($m[2]);
                $name='';
            }elseif(preg_match('/^(.+?\s+\d+\w?),\s*(\d{5})\s+([^,]+)(?:,\s*(?:DE|Deutschland))?$/iu',$name,$m)){
                $address=$m[1].', '.$m[2].' '.$m[3];$name='';
            }
        }
        return [$name,$address];
    }

    public static function place(array $page):array
    {
        $place=['@type'=>'Place'];
        if(!empty($page['event_location']))$place['name']=$page['event_location'];
        $address=trim($page['event_address']??'');
        if(preg_match('/^(.+?)[,\s]+(\d{5})\s+([^,]+)(?:,\s*(DE|Deutschland))?$/iu',$address,$m)){
            $place['address']=['@type'=>'PostalAddress','streetAddress'=>trim($m[1]),'postalCode'=>$m[2],'addressLocality'=>trim($m[3])];
            if(isset($m[4]))$place['address']['addressCountry']='DE';
        }elseif($address!=='')$place['address']=$address;
        return $place;
    }

    private static function clean(string $s,int $limit=160):string
    {
        $s=trim(preg_replace('/\s+/u',' ',$s));
        if(mb_strlen($s)<=$limit)return $s;
        $short=mb_substr($s,0,$limit-1);
        $pos=mb_strrpos($short,' ');
        return rtrim($pos!==false&&$pos>$limit*.6?mb_substr($short,0,$pos):$short," ,-.").'…';
    }

    public static function apply(DOMDocument $dom,array $page,string $origin,array $identity):void
    {
        $xp=new DOMXPath($dom);
        $head=$dom->getElementsByTagName('head')->item(0);
        $titleNode=$dom->getElementsByTagName('title')->item(0);
        $descNode=$xp->query('//head/meta[@name="description"]')->item(0);
        $canonical=$xp->evaluate('string(//head/link[@rel="canonical"]/@href)');
        $origin=rtrim($origin,'/');
        if(!$head||!$titleNode||!$descNode||!str_starts_with($canonical,$origin.'/'))return;
        // Keep meaningful pagination and filters. Campaign parameters are not separate pages.
        $queryString=parse_url($canonical,PHP_URL_QUERY);
        if(is_string($queryString)&&$queryString!==''){
            $clean=[];
            foreach(explode('&',$queryString) as $pair){
                $key=urldecode(explode('=',$pair,2)[0]);
                if(preg_match('/^(utm_.*|fbclid|gclid|gbraid|wbraid|msclkid|dclid|mc_cid|mc_eid|igshid|_gl|_ga|yclid|ttclid|srsltid)$/iD',$key))continue;
                $clean[]=$pair;
            }
            $canonical=explode('?',$canonical,2)[0].($clean?'?'.implode('&',$clean):'');
            $xp->query('//head/link[@rel="canonical"]')->item(0)->setAttribute('href',$canonical);
        }
        $brand=$identity['name']??'Mein Verein';
        $path=trim(parse_url($canonical,PHP_URL_PATH),'/');
        if($path==='veranstaltungen'){
            parse_str(parse_url($canonical,PHP_URL_QUERY)??'',$query);
            $search=trim((string)($query['q']??''));
            $params=[];
            if(($query['archiv']??'')==='1')$params['archiv']='1';
            $year=(int)($query['jahr']??0);
            if($year>=1900&&$year<=2100)$params['jahr']=$year;
            foreach(['seite','page'] as $key)if((int)($query[$key]??0)>1)$params[$key]=(int)$query[$key];
            if($search!=='')$params['q']=$search;
            $canonical=$origin.'/veranstaltungen/'.($params?'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986):'');
            $xp->query('//head/link[@rel="canonical"]')->item(0)->setAttribute('href',$canonical);
            if($search!=='')$xp->query('//head/meta[@name="robots"]')->item(0)?->setAttribute('content','noindex,nofollow');
        }
        $title=trim($titleNode->textContent);
        $name=trim($xp->evaluate('string(//main//h1)'))?:$title;
        $desc=trim($descNode->getAttribute('content'));
        if($path==='veranstaltungen'&&isset($params['archiv'],$params['jahr'])){
            $title='Programmarchiv '.$params['jahr'].' | '.$brand;
            $desc='Veranstaltungen aus dem Jahr '.$params['jahr'].' · '.$brand;
        }
        if($path==='veranstaltungen'&&($number=$params['seite']??$params['page']??0)>1){
            $title.=' · Seite '.$number;
            $desc='Seite '.$number.' · '.$desc;
        }
        $manualTitle=trim($page['seo_title']??'')!=='';
        $manualDesc=trim($page['seo_description']??'')!=='';
        $source=$xp->evaluate('string(//main//img[starts-with(@src,"/media/")]/@src)');
        $image=$origin.'/assets/saxophone.jpg';
        $alt='Saxophon · '.$brand;
        if($path!==''&&preg_match('~^/media/([a-f0-9]{32})/(?:thumb|medium|large)$~D',$source,$m)){
            $image=$origin.'/media/'.$m[1].'/large';
            $alt=$xp->evaluate('string(//main//img[starts-with(@src,"/media/")]/@alt)')?:$name;
        }
        $event=null;
        foreach($xp->query('//script[@type="application/ld+json"]') as $node){
            $data=json_decode($node->textContent,true);
            if(($data['@type']??'')!=='Event')continue;
            $data['url']=$canonical;
            $data['@id']=$canonical.'#event';
            if(isset($data['organizer']))$data['organizer']['@id']=$origin.'/#verein';
            if(is_string($data['image']??null)&&str_starts_with($data['image'],$origin.'/media/'))$image=$data['image'];
            $event=$data;
            $node->textContent=self::json($data);
            break;
        }
        if($event&&isset($event['startDate'])){
            $time=new DateTimeImmutable($event['startDate']);
            $name=$event['name'];
            $place=$event['location']['name']??'';
            if(!$manualTitle)$title=$name.' · '.$time->format('d.m.Y').' | '.$brand;
            if(!$manualDesc){
                $status=match($event['eventStatus']??''){'https://schema.org/EventCancelled'=>'Abgesagt · ','https://schema.org/EventPostponed'=>'Verschoben · ',default=>''};
                $desc=$status.$name.' am '.$time->format('d.m.Y').' um '.$time->format('H:i').' Uhr';
                $desc=rtrim($desc.($place!==''?' · '.$place:''),'.').'.';
                $where=$event['location']['address']??null;
                if(is_array($where)&&isset($where['streetAddress'],$where['postalCode'],$where['addressLocality'])){
                    $address=$where['streetAddress'].', '.$where['postalCode'].' '.$where['addressLocality'];
                    $withAddress=$desc.' '.$address.'.';
                    if(mb_strlen($withAddress)<=160)$desc=$withAddress;
                }else{
                    $body=trim(preg_replace('/\s+/u',' ',$event['description']??''));
                    $first=preg_split('/(?<=[!?.])\s+/u',$body,2)[0]??'';
                    if($first!==''&&!str_starts_with($first,$name)&&mb_strlen($desc.' '.$first)<=160)$desc.=' '.$first;
                }
            }
        }
        if($desc==='')$desc=trim($xp->evaluate('string(//main//p[normalize-space()][1])'))?:$name.' · '.$brand;
        $desc=self::clean($desc,$manualDesc?500:160);
        $title=self::clean($title,240);
        $titleNode->textContent=$title;
        $descNode->setAttribute('content',$desc);
        $article=str_starts_with($path,'aktuelles/');
        foreach(['og:type'=>$article?'article':'website','og:locale'=>'de_DE','og:site_name'=>$brand,'og:title'=>$title,
            'og:description'=>$desc,'og:url'=>$canonical,'og:image'=>$image,'og:image:alt'=>$alt,
            'twitter:card'=>'summary_large_image','twitter:title'=>$title,'twitter:description'=>$desc,
            'twitter:image'=>$image,'twitter:image:alt'=>$alt] as $property=>$value){
            $meta=$dom->createElement('meta');
            $meta->setAttribute(str_starts_with($property,'og:')?'property':'name',$property);
            $meta->setAttribute('content',$value);
            $head->appendChild($meta);
        }
        $org=$origin.'/#verein';$site=$origin.'/#website';
        $type=match($path){'verein'=>'AboutPage','kontakt'=>'ContactPage','veranstaltungen','aktuelles','galerie'=>'CollectionPage',default=>'WebPage'};
        $web=['@type'=>$type,'@id'=>$canonical.'#seite','url'=>$canonical,'name'=>$title,'description'=>$desc,'inLanguage'=>'de-DE','isPartOf'=>['@id'=>$site],'image'=>$image];
        $graph=[['@type'=>'Organization','@id'=>$org,'name'=>$brand,'url'=>$origin.'/'],
            ['@type'=>'WebSite','@id'=>$site,'url'=>$origin.'/','name'=>$brand,'publisher'=>['@id'=>$org],'inLanguage'=>'de-DE']];
        if($event)$web['mainEntity']=['@id'=>$canonical.'#event'];
        if($path!==''){
            $links=['Startseite'=>$origin.'/'];
            $parent=explode('/',$path)[0];
            if(str_contains($path,'/')&&in_array($parent,['veranstaltungen','aktuelles','galerie','verein'],true)){
                $links[ucfirst($parent)]=$origin.'/'.$parent.'/';
            }
            $links[$name]=$canonical;$items=[];
            foreach($links as $label=>$href)$items[]=['@type'=>'ListItem','position'=>count($items)+1,'name'=>(string)$label,'item'=>$href];
            $web['breadcrumb']=['@id'=>$canonical.'#pfad'];
            $graph[]=['@type'=>'BreadcrumbList','@id'=>$canonical.'#pfad','itemListElement'=>$items];
        }
        if($article){
            $story=['@type'=>'Article','@id'=>$canonical.'#artikel','headline'=>$name,'image'=>$image,'url'=>$canonical,'publisher'=>['@id'=>$org]];
            if(!empty($page['news_date']))$story['datePublished']=$page['news_date'];
            $graph[]=$story;
            $web['mainEntity']=['@id'=>$story['@id']];
        }
        $graph[]=$web;
        $script=$dom->createElement('script');
        $script->setAttribute('type','application/ld+json');
        $script->appendChild($dom->createTextNode(self::json(['@context'=>'https://schema.org','@graph'=>$graph])));
        $head->appendChild($script);
    }

    private static function json(array $data):string
    {
        return json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);
    }
}
