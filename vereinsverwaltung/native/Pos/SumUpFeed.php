<?php declare(strict_types=1);
namespace Kulturhus\Native\Pos;

use Kulturhus\Native\Shared\Db;
use Kulturhus\Native\Integration\JsonHttp;
use Kulturhus\Verein\Finance;
use Kulturhus\Native\System\PrivateFiles;
use PDO;

/** Pull-only. Network calls are outside business transactions and pagination stays on fixed paths. */
final class SumUpFeed
{
    private \Closure $read;
    public function __construct(private Desk $desk,?callable $transport=null)
    {
        $this->read=$transport===null?static fn($path,$headers)=>JsonHttp::request('sumup-online','GET',$path,$headers)
            :\Closure::fromCallable($transport);
    }
    public static function scheduled(PDO $db,string $club,?PrivateFiles $private=null):array
    {
        $cfg=Db::run($db,"SELECT actor,version FROM pos_preferences WHERE club_id=? AND automatic=1 AND mode='sumup'",[$club])->fetch();
        if(!$cfg)return ['status'=>'disabled'];
        $desk=new Desk($db,new Register($db,$cfg['actor']));
        if($club!==$desk->club)throw new \DomainException('Vereinszuordnung prüfen.');
        return (new self($desk))->run((int)$cfg['version'],true,$private);
    }
    private function binding(int $version,bool $automatic,bool $lock):array
    {
        $cfg=$this->desk->current($version,$lock);
        if($cfg['mode']!=='sumup'||($automatic&&(!$cfg['automatic']||$cfg['actor']!==$this->desk->actor)))
            throw new \DomainException('SumUp-Abruf deaktiviert.');
        $account=$this->desk->account($rev);
        if($rev!==(int)$cfg['revision']||$account['merchant_code']!==$cfg['merchant'])
            throw new \DomainException('SumUp-Verbindung geändert. Einstellungen erneut bestätigen.');
        return [$cfg,$account];
    }
    public function run(int $version,bool $automatic=false,?PrivateFiles $private=null):array
    {
        $db=$this->desk->db;
        if($db->inTransaction())throw new \LogicException('Abruf benötigt eigene Verbindung.');
        $lock='pos-'.substr(hash('sha256',$this->desk->club),0,56);
        if(!Db::acquireLock($db, $lock))return ['status'=>'busy'];
        try{
            [$cfg,$account]=$this->binding($version,$automatic,false);
            $total=0;$failed=0;$started=time();$payoutsReady=false;
            foreach(['sales'=>60,'transactions'=>300,'payouts'=>86400]as$kind=>$interval){
                $key=[$this->desk->club,$cfg['merchant'],$kind];
                $state=Db::run($db,'SELECT *,TIMESTAMPDIFF(SECOND,synced_at,UTC_TIMESTAMP()) age_seconds FROM pos_sync WHERE club_id=? AND merchant=? AND kind=?',$key)->fetch();
                $cursor=json_decode($state['cursor_json']??'{}',true,32,JSON_THROW_ON_ERROR);
                if($automatic&&!isset($cursor['run'])&&isset($state['age_seconds'])&&$state['age_seconds']<$interval)continue;
                try{
                    for($i=0;$i<5&&time()-$started<40;$i++){
                        [$path,$cursor]=$this->path($cfg,$kind,$cursor);
                        $reply=($this->read)($path,['Authorization: Bearer '.$account['token'],'User-Agent: DVM-SumUp/1.0']);
                        if(($reply['status']??0)!==200||!is_array($reply['body']??null))
                            throw new \DomainException('SumUp-Abruf nicht bestätigt. Leserechte und Verbindung prüfen.');
                        [$rows,$cursor]=$this->page($kind,$reply['body'],$cursor);
                        $total+=Db::atomic($db,function()use($key,$version,$automatic,$kind,$rows,$cursor,$cfg){
                            $this->binding($version,$automatic,true);
                            $n=$this->store($cfg,$kind,$rows);
                            $this->checkpoint($key,$cursor,'');
                            return $n;
                        });
                        if(!isset($cursor['run'])){
                            if($kind==='payouts')$payoutsReady=true;
                            break;
                        }
                    }
                }catch(\Throwable $error){
                    $failed++;
                    Db::run($db,"INSERT INTO pos_sync(club_id,merchant,kind,cursor_json,last_error)
                        VALUES(?,?,?,'{}',?) ON DUPLICATE KEY UPDATE last_error=VALUES(last_error)",
                        [...$key,'Abruf unvollständig. Zugang, Euro-Beträge und Verbindung prüfen.']);
                    if($error instanceof \PDOException)throw $error;
                }
            }
            $reports=0;
            if($automatic&&$private&&time()-$started<35){
                $this->binding($version,true,false);
                $reports=(new ReportInbox($this->desk,$private))->poll($version);
            }
            $settled=$automatic&&$payoutsReady&&!$failed&&$cfg['settle_bank']!==''?(new Statement($this->desk))->settle($version):0;
            return ['settled'=>$settled,'reports'=>$reports,'status'=>$failed?'incomplete':'processed','records'=>$total,'errors'=>$failed];
        }finally{Db::releaseLock($db, $lock);}
    }
    private function path(array $cfg,string $kind,array $c):array
    {
        $base='/merchants/'.$cfg['merchant'].'/';
        $start=(new \DateTimeImmutable($cfg['since_day'],new \DateTimeZone('Europe/Berlin')))->getTimestamp();
        $c['run']??=time();
        if($kind==='sales')return ['/v1.0'.$base.'sales?pagination_limit=25'.(isset($c['next'])?'&pagination_token='.rawurlencode($c['next']):''),$c];
        if($kind==='transactions'){
            $params=$c['next']??http_build_query(['limit'=>100,'order'=>'ascending','changes_since'=>gmdate('Y-m-d\TH:i:s\Z',max($start,($c['last']??$start)-600))]);
            if(!is_string($params)||!preg_match('/^[a-zA-Z0-9._%=&:+,-]{1,4000}$/D',$params))throw new \DomainException('Ungültige Folgeseite.');
            return ['/v2.1'.$base.'transactions/history?'.$params,$c];
        }
        $from=$c['next']??max($cfg['since_day'],isset($c['last'])?gmdate('Y-m-d',$c['last']-7*86400):$cfg['since_day']);
        $c['until']=min(Finance::today(),(new \DateTimeImmutable($from))->modify('+13 days')->format('Y-m-d'));
        return ['/v1.0'.$base.'payouts?start_date='.$from.'&end_date='.$c['until'].'&format=json&limit=9999',$c];
    }
    private function page(string $kind,array $body,array $c):array
    {
        $rows=$kind==='payouts'?$body:($body['items']??null);
        if(!is_array($rows)||!array_is_list($rows))throw new \DomainException('SumUp-Liste fehlt.');
        $next=null;
        if($kind==='sales'){
            $next=$body['pagination_token']??null;
            // Keep a page of anchors. Later changes are also picked up as transaction events.
            $found=false;
            foreach($rows as$row){
                $anchor=[$row['id'],hash('sha256',json_encode($row,JSON_THROW_ON_ERROR))];
                if(count($c['head']??[])<25)$c['head'][]=$anchor;
                if(in_array($anchor,$c['anchors']??[],true))$found=true;
            }
            if($found&&($c['full']??0)>time()-7*86400)$next=null;
            elseif(!$next)$c['full']=$c['run'];
        }elseif($kind==='transactions'){
            foreach($body['links']??[]as$link)if(($link['rel']??'')==='next'){
                $next=parse_url($link['href'],PHP_URL_QUERY);
                if(!$next)throw new \DomainException('Folgeabruf ohne Parameter.');
            }
        }else{
            if(count($rows)>=9999)throw new \DomainException('Zu viele Auszahlungen für das Abruffenster.');
            if($c['until']<Finance::today())$next=(new \DateTimeImmutable($c['until']))->modify('+1 day')->format('Y-m-d');
        }
        if($next===null||$next===''){
            $c=['last'=>$c['run'],'anchors'=>$c['head']??[],'full'=>$c['full']??0];
        }else{
            if(!is_string($next)||($c['next']??'')===$next||strlen($next)>4096)throw new \DomainException('Folgeabruf prüfen.');
            $c['next']=$next;
        }
        return [$rows,$c];
    }
    private function checkpoint(array $key,array $cursor,string $error):void
    {
        Db::run($this->desk->db,"INSERT INTO pos_sync VALUES(?,?,?,?,IF(?,NULL,UTC_TIMESTAMP()),?)
            ON DUPLICATE KEY UPDATE cursor_json=VALUES(cursor_json),synced_at=VALUES(synced_at),last_error=VALUES(last_error)",
            [...$key,json_encode($cursor,JSON_THROW_ON_ERROR),(int)isset($cursor['run']),$error]);
    }
    private function store(array $cfg,string $kind,array $rows):int
    {
        $db=$this->desk->db;
        $count=0;
        foreach($rows as$row){
            [$id,$day,$summary]=SumUpRecords::normalize($kind,$row,$cfg['merchant']);
            if($day<$cfg['since_day'])continue;
            $key=[$this->desk->club,$cfg['merchant'],$kind,$id];
            $hash=hash('sha256',json_encode($row,JSON_THROW_ON_ERROR));
            $old=Db::run($db,'SELECT fingerprint,day FROM pos_imports WHERE club_id=? AND merchant=? AND kind=? AND source_id=? FOR UPDATE',$key)->fetch();
            if($old&&$old['fingerprint']===$hash)continue;
            $cipher=$this->desk->box()->seal(json_encode([...$key,$hash],JSON_THROW_ON_ERROR),$row);
            Db::run($db,"INSERT INTO pos_originals VALUES(?,?,?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE fingerprint=VALUES(fingerprint)",[...$key,$hash,$cipher]);
            Db::run($db,"INSERT INTO pos_imports VALUES(?,?,?,?,?,?,?,UTC_TIMESTAMP())
                ON DUPLICATE KEY UPDATE day=VALUES(day),fingerprint=VALUES(fingerprint),summary=VALUES(summary),updated_at=UTC_TIMESTAMP()",
                [...$key,$day,$hash,json_encode($summary,JSON_THROW_ON_ERROR)]);
            Db::run($db,"UPDATE pos_statement SET changed=1 WHERE club_id=? AND merchant=? AND day IN (?,?) AND scope=?",
                [$key[0],$key[1],$day,$old['day']??$day,$kind==='payouts'?'bank':'sales']);
            ++$count;
        }
        return $count;
    }
}
