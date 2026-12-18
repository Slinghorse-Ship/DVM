<?php declare(strict_types=1);
namespace Kulturhus\Native\Cache;

use Kulturhus\Native\Cms\{Pages,Articles,PublishedAlbums,EventDetails};
use Kulturhus\Native\Integration\ProductionSite;
use Kulturhus\Native\Shared\Access;
use Kulturhus\Native\Routing\Resolver;

/** Settings and checkpoints live outside the disposable HTML store, scoped to the club. */
final class Warmup
{
    private string $base;
    private const DEFAULTS=['daily'=>false,'changes'=>false,'time'=>'00:01','manual'=>''];

    public function __construct(private string $root,private string $club)
    {
        if (!is_dir($root) || is_link($root) || $club==='') throw new \RuntimeException('Cachepfad prüfen.');
        $this->base=rtrim($root,'/').'/warmup-'.hash('sha256',$club);
    }

    private function read(string $type):array
    {
        $file=$this->base.'.'.$type.'.json';
        clearstatcache(true,$file);
        if (!is_file($file)) return [];
        if (is_link($file)) throw new \RuntimeException('Ungültiger Cachepfad.');
        return json_decode(file_get_contents($file),true,32,JSON_THROW_ON_ERROR);
    }

    private function write(string $type,array $data):void
    {
        $file=$this->base.'.'.$type.'.json';
        $temp=$file.'.'.bin2hex(random_bytes(6)).'.tmp';
        try {
            $bytes=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
            if (file_put_contents($temp,$bytes)!==strlen($bytes) || !chmod($temp,0600) || !rename($temp,$file))
                throw new \RuntimeException('Cacheeinstellungen konnten nicht gespeichert werden.');
        } finally { if (is_file($temp)) @unlink($temp); }
    }

    public function configure(string $action,array $input):void
    {
        $guard=fopen($this->base.'.settings.lock','c');
        if (!$guard || !flock($guard,LOCK_EX)) throw new \RuntimeException('Cacheeinstellungen nicht verfügbar.');
        try {
            $options=$this->read('settings')+self::DEFAULTS;
            if ($action==='cache-warm-start') {
                $options['manual']=bin2hex(random_bytes(10));
            } elseif ($action==='cache-warm-settings') {
                $time=Administration::scalar($input,'warm_time');
                if (!preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/D',$time)) throw new \DomainException('Gültige Uhrzeit angeben.');
                $options['time']=$time;
                foreach (['daily','changes'] as $name) {
                    $val=Administration::scalar($input,'warm_'.$name,'0');
                    if (!in_array($val,['0','1'],true)) throw new \DomainException('Cacheeinstellungen prüfen.');
                    $options[$name]=$val==='1';
                }
            } else throw new \DomainException('Unbekannte Cacheaktion.');
            $this->write('settings',$options);
        } finally { fclose($guard); }
    }

    public function report():array
    {
        $settings=$this->read('settings')+self::DEFAULTS;
        $state=$this->read('state');
        $pending=$settings['manual']!==($state['manual']??'');
        unset($settings['manual']);
        $status=array_intersect_key($state,array_flip(['started','finished','updated','total','done','reason','lastSuccess','phase','nextRetry','attempt','checked']));
        $status['pending']=$pending;
        $status['failures']=array_slice($state['failed']??[],0,5,true);
        $status['failureCount']=count($state['failed']??[]);
        return $settings+$status;
    }

    private static function eligible(string $slug):bool
    {
        if (!preg_match('~\A[a-z0-9]+(?:-[a-z0-9]+)*(?:/[a-z0-9]+(?:-[a-z0-9]+)*)*\z~D',$slug)) return false;
        $parts=explode('/',$slug);
        return !Resolver::systemPath($parts) && !in_array($parts[0],['site','account','newsletter','newsletter-confirm','newsletter-unsubscribe','mitglied-werden','suche','search','vereinsverwaltung','login','logout','preview','demo','tickets','api','system','status','webhook','feeds'],true);
    }

    /** Only build paths from published originals under the normal public actor. */
    private function plan(\PDO $db,Access $access,Pages $pages,\DateTimeImmutable $now):array
    {
        $roots=[];$featured=[];$more=[];$clock=[];$events=$pages->events();
        for ($offset=0;;$offset+=100) {
            $batch=$pages->publicList(100,$offset);
            foreach ($batch as $p) {
                $slug=$p['slug'];
                if (!self::eligible($slug) || !empty($p['noindex']) || $pages->presentation($p)['cache']==='off') continue;
                $url=$slug==='start'?'/':'/'.$slug.'/';
                $id=$p['id'];
                if (EventDetails::isEvent($p)) {
                    $start=EventDetails::start($p);
                    $end=EventDetails::end($p);
                    if ($start && $start>=$now->setTime(0,0)) $featured[$url]=$id;
                    else $more[$url]=$id;
                    if ($start) {
                        $end??=$start->setTimezone(new \DateTimeZone($p['event_timezone']??'Europe/Berlin'))->modify('+1 day')->setTime(0,0);
                        foreach ([$start,$end] as $at) if ($at>$now && $at<$now->modify('tomorrow midnight')) $clock[]=$at->getTimestamp();
                    }
                } else $roots[$url]=$id;

                if ($slug==='veranstaltungen') {
                    foreach ([false,true] as $archive) {
                        $args=$archive?['archiv'=>'1']:[];
                        $list=$events->listing($args,$now,20,programme:true);
                        $prefix=$archive?'?archiv=1':'';
                        $roots[$url.$prefix]=$id;
                        for ($i=2;$i<=$list['pages'];$i++) $more[$url.$prefix.($archive?'&':'?').'seite='.$i]=$id;
                        foreach ($list['years'] as $year) {
                            $suffix=($archive?'?archiv=1&':'?').'jahr='.$year;
                            $full='?archiv='.(int)$archive.'&q=&jahr='.$year.'&sort='.($archive?'desc':'asc');
                            if ($archive) { $more[$url.$suffix]=$id; $more[$url.$full]=$id; }
                            else { $roots[$url.$suffix]=$id; $roots[$url.$full]=$id; }
                        }
                    }
                }
                $last=1;
                if ($slug==='galerie') $last=(new PublishedAlbums($db,$access))->listing()['last'];
                elseif ($slug==='aktuelles') $last=(int)ceil((new Articles($db,$access))->publicCount()/12);
                elseif ($p['template']==='gallery') $last=(int)ceil(count($p['gallery_items']??[])/6);
                for ($i=2;$i<=$last;$i++) $more[$url.'?page='.$i]=$id;
            }
            if (count($batch)<100) break;
        }
        $items=array_intersect_key($roots,array_flip(['/','/veranstaltungen/','/veranstaltungen/?archiv=1','/aktuelles/','/galerie/']))+$featured+$roots+$more;
        if (!$items) throw new \RuntimeException('Keine öffentlichen Seiten.');
        return [$items,$clock?min($clock):0];
    }

    private static function fetch(string $origin,string $url,string $id,int $generation):?string
    {
        $path=trim(explode('?',$url,2)[0],'/');
        if (($path!==''&&!self::eligible($path)) || !preg_match('~\A/(?:[a-z0-9-]+/)*(?:\?[a-z0-9=&]+)?\z~D',$url)) return 'Ungültige Adresse';
        $ready=false;
        $ch=curl_init($origin.$url);
        curl_setopt_array($ch,[
            CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>8,CURLOPT_ENCODING=>'',
            CURLOPT_USERAGENT=>'DVM public cache warmup',
            CURLOPT_HTTPHEADER=>['X-KH-Cache-Check: 1','Accept: text/html'],
            CURLOPT_HEADERFUNCTION=>static function($ch,$line)use(&$ready){
                if (strcasecmp(trim($line),'X-KH-Cache-Ready: 1')===0) $ready=true;
                return strlen($line);
            }
        ]);
        $html=curl_exec($ch);
        $code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
        if ($html===false) return 'Abruf fehlgeschlagen';
        if ($code!==200) return 'HTTP '.$code;
        if (!$ready) return 'Cacheeintrag fehlt';
        $doc=new \DOMDocument();
        if (!$doc->loadHTML($html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)) return 'Antwort unvollständig';
        $main=$doc->getElementsByTagName('main')->item(0);
        $context=json_decode($main?->getAttribute('data-url-context')??'',true);
        if (($context['page_id']??null)!==$id || ($context['generation']??null)!==$generation ||
            !$main || !$main->getElementsByTagName('h1')->length) return 'Seitenstand prüfen';
        return null;
    }

    private function save(array &$state):void
    {
        $state['updated']=time();
        $this->write('state',$state);
    }

    private static function retry(array &$state):void
    {
        $state['phase']=$state['attempt']>=3?'failed':'waiting';
        $state['nextRetry']=match($state['attempt']){1=>time()+60,2=>time()+600,default=>0};
    }

    public function tick(\PDO $db,string $originalClub,string $origin,int $seconds=15):void
    {
        $origin=rtrim($origin,'/');
        if (PHP_SAPI!=='cli' || $origin!==rtrim((string)getenv('VEREIN_PUBLIC_URL'),'/')
            || !preg_match('~^https://[a-z0-9.-]+$~iD',$origin) || !filter_var($origin,FILTER_VALIDATE_URL) || getenv('VEREIN_MODE')!=='production'
            || getenv('KULTURHUS_DISABLE_WEBSITE')==='1' || is_file(dirname($this->root).'/recovery-hold')) return;
        $lock=fopen($this->base.'.run.lock','c');
        if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return;
        try {
            $settings=$this->read('settings')+self::DEFAULTS;
            $state=$this->read('state');
            $manual=$settings['manual']!==($state['manual']??'');
            $phase=$state['phase']??'idle';
            if (!$manual && !$settings['daily'] && !$settings['changes'] && !in_array($phase,['working','waiting'],true)) return;
            $access=new Access($db,ProductionSite::publicActor($originalClub));
            if ($access->require('website','read')['club_id']!==$this->club) throw new \DomainException('Cacheverein prüfen.');
            $pages=new Pages($db,$access);
            $generation=$pages->generation();
            $now=new \DateTimeImmutable('now',new \DateTimeZone('Europe/Berlin'));
            $day=$now->format('Y-m-d');
            $due=$settings['daily'] && $now->format('H:i')>=$settings['time'] && ($state['dailyDate']??'')!==$day;
            $changed=($state['generation']??null)!==$generation;
            $clock=($state['transition']??0)>0 && $state['transition']<=time();
            $active=in_array($phase,['working','waiting'],true);
            $restart=$manual || $due || (($settings['changes']||$active) && ($changed||$clock));
            if (!$restart && !$active) return;
            if ($restart) {
                $state=[
                    'manual'=>$settings['manual'],'generation'=>$generation,
                    'dailyDate'=>$due?$day:($state['dailyDate']??''),
                    'reason'=>$manual?'Manueller Start':($due?'Tageslauf':($changed?'Änderung der Website':'Beginn oder Ende einer Veranstaltung')),
                    'started'=>time(),'lastSuccess'=>$state['lastSuccess']??0,
                    'phase'=>'working','attempt'=>1,'total'=>0,'done'=>0,'failed'=>[],'queue'=>[],'nextRetry'=>0,
                ];
                $this->save($state);
            } elseif ($phase==='waiting') {
                if ($state['nextRetry']>time()) return;
                $state['attempt']++;
                $state['failed']=[];
                $state['phase']='working';
                $state['nextRetry']=0;
            }
            $deadline=microtime(true)+max(1,min(45,$seconds));
            if (!$state['total']) {
                try {
                    [$items,$next]=$this->plan($db,$access,$pages,$now);
                    $state['transition']=$next;
                    $state['queue']=$items;
                    $state['total']=count($items);
                } catch (\Throwable $e) {
                    $state['failed']=['Seitenliste'=>'Erstellung fehlgeschlagen'];
                    self::retry($state);
                    $this->save($state);
                    error_log('Cache warmup: plan failed '.get_class($e));
                    return;
                }
                $this->save($state);
            }
            $again=$state['again']??[];
            $batch=0;
            while ($state['queue'] && microtime(true)<$deadline) {
                if ($batch%5===0 && ($generation!==$pages->generation() || $settings['manual']!==($this->read('settings')['manual']??''))) return;
                $url=array_key_first($state['queue']);
                $id=$state['queue'][$url];
                try { $error=self::fetch($origin,$url,$id,$generation); }
                catch (\Throwable) { $error='Abruf fehlgeschlagen'; }
                unset($state['queue'][$url]);
                if ($error===null) $state['done']++;
                else { $state['failed'][$url]=$error; $again[$url]=$id; }
                $state['again']=$again;
                ++$batch;
                if ($batch%5===0) $this->save($state);
                usleep(30000);
            }
            if (!$state['queue']) {
                if ($generation!==$pages->generation()) return;
                if ($again) {
                    $state['queue']=$again;
                    $state['again']=[];
                    self::retry($state);
                } else {
                    $state['phase']='complete';
                    $state['finished']=$state['lastSuccess']=time();
                }
            }
            $this->save($state);
        } finally { fclose($lock); }
    }
}
