<?php declare(strict_types=1);
namespace Kulturhus\Native\Cms;

use DomainException;
use InvalidArgumentException;
use Kulturhus\Native\Shared\{Access,Db};
use PDO;
use RuntimeException;

/** Scan only current public originals, with byte-limited groups of current payloads. */
final class PublicSearch
{
    public const PAGE_SIZE=20;
    public function __construct(private PDO $db,private Access $access){}

    public function page(string $query,mixed $requested=1,int $limit=self::PAGE_SIZE,?string $locale=null):array
    {
        if(preg_match('//u',$query)!==1||preg_match('/[\x00-\x1f\x7f]/',$query))throw new InvalidArgumentException('Suchtext prüfen.');
        $query=trim($query);
        if(strlen($query)>480||preg_match_all('/./us',$query)>120)throw new InvalidArgumentException('Suchtext auf höchstens 120 Zeichen kürzen.');
        if((!is_int($requested)&&!is_string($requested))||!preg_match('/\A[1-9][0-9]{0,6}\z/D',(string)$requested)||(int)$requested>1000000||$limit<1||$limit>50)throw new InvalidArgumentException('Gültige Suchseite angeben.');
        $requested=(int)$requested;$club=$this->access->require('website','read')['club_id'];
        $settings=$locale===null?null:new \Kulturhus\Native\Language\Settings($this->db,$this->access);
        if($settings!==null)$settings->language($locale);
        if($query==='')return ['query'=>'','rows'=>[],'total'=>0,'page'=>1,'pages'=>1,'limit'=>$limit,'locale'=>$locale];
        $pattern='/'.preg_quote($query,'/').'/iu';
        for($attempt=0;$attempt<4;++$attempt){
            $chain=[];$extraBytes='';$languageArgs=[];
            if($settings!==null){
                $source=$settings->state()['config']['source'];
                $chain=array_values(array_diff($settings->chain($locale),[$source]));
                if($chain){
                    $marks=implode(',',array_fill(0,count($chain),'?'));
                    $extraBytes='+COALESCE((SELECT SUM(OCTET_LENGTH(lr.payload_json)) FROM native_language_pages lp
                        JOIN native_language_revisions lr ON lr.club_id=lp.club_id AND lr.page_id=lp.page_id AND lr.locale=lp.locale AND lr.revision=lp.published_revision
                        WHERE lp.club_id=p.club_id AND lp.page_id=p.id AND lr.source_revision=p.published_revision AND lp.locale IN ('.$marks.')),0)';
                    $languageArgs=$chain;
                }
            }
            $generation=$this->generation($club);$total=0;$selected=[];$tail=[];$cursor=null;
            do{
                $this->allowed($club);
                if($settings!==null)$settings->language($locale);
                [$policy,$policyParameters]=TemplatePolicy::readFilter($this->db,$this->access,'p',true);
                $after=$cursor?' AND (p.published_at<? OR (p.published_at=? AND p.id COLLATE utf8mb4_bin>?))':'';
                if($locale!==null)$policy='('.$policy.') AND NOT EXISTS(SELECT 1 FROM khcms_archives a WHERE a.club_id=p.club_id AND a.page_id=p.id)
                    AND NOT EXISTS(SELECT 1 FROM khcms_trash t WHERE t.club_id=p.club_id AND t.page_id=p.id)';
                $args=[...$languageArgs,...$policyParameters];if($cursor)array_push($args,$cursor['published_at'],$cursor['published_at'],$cursor['id']);
                $batch=Db::run($this->db,'SELECT p.id,p.published_revision,p.published_at,OCTET_LENGTH(r.payload_json)'.$extraBytes.' payload_bytes FROM khcms_pages p JOIN khcms_revisions r ON r.page_id=p.id AND r.revision=p.published_revision AND r.club_id=p.club_id WHERE ('.$policy.') AND '.NewsChannels::where().$after.' ORDER BY p.published_at DESC,p.id COLLATE utf8mb4_bin LIMIT 100',$args)->fetchAll(PDO::FETCH_ASSOC);
                $chunk=[];$through=-1;
                foreach($batch as $offset=>$meta){
                    if($offset>$through){
                        $chunk=[];$patches=[];$bytes=0;$terms=[];$values=$policyParameters;$revisions=[];
                        for($i=$offset;$i<count($batch);++$i){
                            $row=$batch[$i];$bytes+=(int)$row['payload_bytes'];
                            if($i>$offset&&$bytes>524288)break;
                            $terms[]='(p.id=? AND p.published_revision=?)';
                            $revisions[$row['id']]=(int)$row['published_revision'];
                            array_push($values,$row['id'],$row['published_revision']);$through=$i;
                        }
                        $sql='SELECT p.id,r.payload_json FROM khcms_pages p JOIN khcms_revisions r ON r.page_id=p.id AND r.revision=p.published_revision AND r.club_id=p.club_id
                            WHERE ('.$policy.') AND ('.implode(' OR ',$terms).') AND '.NewsChannels::where();
                        $chunk=Db::run($this->db,$sql,$values)->fetchAll(PDO::FETCH_KEY_PAIR);
                        if($chain&&$chunk)$patches=$this->patches($club,$chain,array_intersect_key($revisions,$chunk));
                    }
                    $id=$meta['id'];
                    if(!isset($chunk[$id]))continue;
                    $page=json_decode($chunk[$id],true,512,JSON_THROW_ON_ERROR);unset($chunk[$id]);
                    if($chain){
                        foreach(array_reverse($chain) as $code){
                            if(!isset($patches[$id][$code]))continue;
                            $patch=json_decode($patches[$id][$code],true,64,JSON_THROW_ON_ERROR);
                            $page=\Kulturhus\Native\Language\Translations::publicOverlay($this->db,$club,$page,$patch);
                            if($code===$locale)$page['language_path']=$locale.'/'.$patch['slug'];
                            unset($patch);
                        }
                        $page['language_path']??=$locale.'/'.$page['slug'];
                        unset($patches[$id]);
                    }
                    if($locale!==null){
                        $page=FieldPolicy::publicSource($this->db,$club,$page);
                        $page['custom_fields']=FieldValues::publicValues($page['field_definitions']??[],$page['custom_fields']??[]);
                        if(isset($page['custom_field_text']))$page['custom_field_text']=array_intersect_key($page['custom_field_text'],$page['custom_fields']);
                    }
                    $page=FieldPolicy::publicSource($this->db,$club,$page);$texts=self::texts($page);$match=false;foreach($texts as$text)if(preg_match($pattern,$text)){$match=true;break;}
                    if(!$match){unset($page,$texts,$text);continue;}
                    $text=($page['excerpt']??'')!==''?$page['excerpt']:($page['body']??'');
                    if($text==='')foreach(array_slice($texts,3)as$part)if($part!==''){$text=$part;break;}
                    preg_match('/\A.{0,600}/us',$text,$snippet);unset($texts,$part);
                    $row=['id'=>$meta['id'],'slug'=>$page['language_path']??$page['slug'],'title'=>$page['title'],'excerpt'=>($snippet[0]??'').(strlen($text)>strlen($snippet[0]??'')?' …':''),'published_at'=>$meta['published_at']];
                    unset($page,$text,$snippet);++$total;
                    if(intdiv($total-1,$limit)+1===$requested)$selected[]=$row;
                    $tail[]=$row;if(count($tail)>$limit)array_shift($tail);
                }
                if($batch)$cursor=$batch[array_key_last($batch)];
            }while(count($batch)===100);
            $this->allowed($club);
            if($settings!==null)$settings->language($locale);
            if($generation!==$this->generation($club))continue;
            $pages=max(1,(int)ceil($total/$limit));$actual=min($requested,$pages);
            if($actual!==$requested)$selected=$total?array_slice($tail,-($total%$limit?:$limit)):[];
            return ['query'=>$query,'rows'=>$selected,'total'=>$total,'page'=>$actual,'pages'=>$pages,'limit'=>$limit,'locale'=>$locale];
        }
        throw new RuntimeException('Die Website wird gerade veröffentlicht. Bitte erneut laden.');
    }

    /** Published translations of these exact originals only. Never fetch drafts or stale overlays. */
    private function patches(string $club,array $chain,array $revisions):array
    {
        $languages=implode(',',array_fill(0,count($chain),'?'));
        $marks=implode(',',array_fill(0,count($revisions),'?'));
        $sql='SELECT lp.page_id,lp.locale,lr.source_revision,lr.payload_json FROM native_language_pages lp
            JOIN native_language_revisions lr ON lr.club_id=lp.club_id AND lr.page_id=lp.page_id AND lr.locale=lp.locale AND lr.revision=lp.published_revision
            JOIN khcms_pages original ON original.club_id=lp.club_id AND original.id=lp.page_id AND original.published_revision=lr.source_revision
            WHERE lp.club_id=? AND lp.locale IN ('.$languages.') AND lp.page_id IN ('.$marks.')';
        $out=[];
        foreach(Db::run($this->db,$sql,[$club,...$chain,...array_keys($revisions)]) as $r){
            if($revisions[$r['page_id']]===(int)$r['source_revision'])$out[$r['page_id']][$r['locale']]=$r['payload_json'];
        }
        return $out;
    }

    private function generation(string $club):int
    {
        return (int)(Db::run($this->db,'SELECT generation FROM khcms_state WHERE club_id=?',[$club])->fetchColumn()?:0);
    }

    /** Text from the projected presentation, never raw metadata, passwords or private repeater items. */
    private static function texts(array $page):array
    {
        $texts=[$page['title']??'',$page['excerpt']??'',$page['body']??'',ContentSections::plain($page['content_sections']??[]),FieldValues::publicText($page)];
        if(EventDetails::isEvent($page))array_push($texts,$page['event_location']??'',$page['event_address']??'');
        if(($page['slug']??null)==='start'&&isset($page['home_layout'])){
            $layout=$page['home_layout'];foreach(['hero_title','poster_top','poster_main','poster_sub']as$key)$texts[]=$layout[$key]??'';
            $texts[]=\Kulturhus\Native\Shared\RichText::plain($layout['hero_html']??'');
            if(in_array('highlights',$layout['sections'],true))array_push($texts,...$layout['highlights']);
            foreach(['events'=>['events_heading'],'news'=>['news_heading'],'newsletter'=>['newsletter_heading','newsletter_text']]as$section=>$keys)if(in_array($section,$layout['sections'],true))foreach($keys as$key)$texts[]=$layout[$key];
        }
        foreach($page['document_links']??[]as$link)$texts[]=$link['label'];
        return $texts;
    }
    private function allowed(string $club):void
    {
        if($this->access->require('website','read')['club_id']!==$club)throw new DomainException('Öffentlicher Vereinszugang nicht verfügbar.');
    }
}
