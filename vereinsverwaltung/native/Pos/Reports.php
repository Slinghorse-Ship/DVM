<?php declare(strict_types=1);
namespace Kulturhus\Native\Pos;

use Kulturhus\Native\Shared\Db;

/** A multi-day original is sealed once. Per-day references remain scoped to the same merchant. */
final class Reports
{
    public function __construct(private Desk $desk){}
    public static function inspect(string $bytes,string $day):array
    {
        [$days,$manual]=ClosingFile::read($bytes);
        if($days&&!isset($days[$day]))throw new \DomainException('Kein Z-Abschluss für den gewählten Tag enthalten.');
        return $days[$day]??$manual;
    }
    public function upload(int $version,string $day,string $bytes):string
    {
        $meta=self::inspect($bytes,Desk::day($day));
        return $this->archive($version,$bytes,[$day=>$meta],false)[$day];
    }
    public function batch(int $version,string $bytes,?string $fallback=null,string $type='auto'):array
    {
        $cfg=$this->desk->current($version,false);
        [$days,$manual]=ClosingFile::read($bytes,$cfg['merchant']);
        if($days&&$type!=='auto'&&$type!==(reset($days)['kind']??'z'))
            throw new \DomainException('Berichtsart und Datei stimmen nicht überein.');
        if(!$days){
            if($fallback===null)throw new \DomainException('Unbekanntes Format. Bericht manuell prüfen.');
            if($type==='auto'&&$manual['ext']!=='tar')
                throw new \DomainException('Bericht nicht eindeutig. Tag prüfen, Berichtsart auswählen und Original erneut hochladen.');
            if($type==='payout'&&in_array($manual['ext'],['pdf','csv'],true)){
                // Only a deliberate upload can attach unreadable evidence. It cannot authorize settlement.
                $manual+=['kind'=>'payout','items'=>[]];
            }elseif($type==='payout'||isset($manual['kind'])||!in_array($type,['auto','z'],true)){
                throw new \DomainException('Berichtsart prüfen und einzelne Originaldatei wählen.');
            }
            $days=[Desk::day($fallback)=>$manual];
        }
        return $this->archive($version,$bytes,$days,true);
    }
    private function archive(int $version,string $bytes,array $days,bool $sumup):array
    {
        $hash=hash('sha256',$bytes);
        return Db::atomic($this->desk->db,function()use($version,$bytes,$days,$hash,$sumup){
            $d=$this->desk;$cfg=$d->current($version);
            if($sumup&&$cfg['mode']!=='sumup')throw new \DomainException('SumUp-Einstellungen prüfen.');
            $source=null;$ids=[];
            foreach($days as$day=>$meta){
                if($sumup&&$day<$cfg['since_day'])throw new \DomainException('Der Bericht beginnt vor dem gewählten Abrufzeitraum.');
                $key=[$d->club,$cfg['merchant'],$day,$hash];
                $old=Db::run($d->db,'SELECT id,summary FROM pos_reports WHERE club_id=? AND merchant=? AND day=? AND fingerprint=?',$key)->fetch();
                if($old){
                    $stored=json_decode($old['summary'],true,16,JSON_THROW_ON_ERROR);
                    if(($stored['kind']??'z')!==($meta['kind']??'z'))throw new \DomainException('Original bereits als andere Berichtsart abgelegt.');
                    $ids[$day]=$old['id'];continue;
                }
                $id=bin2hex(random_bytes(16));
                if($source===null){
                    $cipher=$d->box()->seal('pos-proof:'.$d->club.':'.$id,['data'=>base64_encode($bytes)]);
                    $source=$id;
                }else{
                    $meta['archive']=$source;
                    $cipher='';
                }
                Db::run($d->db,'INSERT INTO pos_reports VALUES(?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
                    [$d->club,$id,$cfg['merchant'],$day,$d->actor,$hash,json_encode($meta,JSON_THROW_ON_ERROR),$cipher]);
                if($sumup&&$meta['ext']!=='tar'&&($meta['kind']??'z')!=='payout'){
                    Db::run($d->db,"UPDATE pos_statement SET changed=1 WHERE club_id=? AND merchant=? AND day=? AND scope='sales'",
                        [$d->club,$cfg['merchant'],$day]);
                }
                $ids[$day]=$id;
            }
            return $ids;
        });
    }
    public function download(string $id):array
    {
        $this->desk->config();
        $row=Db::run($this->desk->db,'SELECT * FROM pos_reports WHERE club_id=? AND id=?',[$this->desk->club,$id])->fetch();
        if(!$row)throw new \DomainException('Original nicht gefunden.');
        if($row['sealed']===''){
            $id=json_decode($row['summary'],true,16,JSON_THROW_ON_ERROR)['archive']??'';
            $row=Db::run($this->desk->db,'SELECT * FROM pos_reports WHERE club_id=? AND merchant=? AND fingerprint=? AND id=?',
                [$this->desk->club,$row['merchant'],$row['fingerprint'],$id])->fetch();
            if(!$row)throw new \DomainException('Sammelarchiv fehlt.');
        }
        $bytes=base64_decode($this->desk->box()->open('pos-proof:'.$this->desk->club.':'.$id,$row['sealed'])['data'],true);
        if(!is_string($bytes)||hash('sha256',$bytes)!==$row['fingerprint'])throw new \DomainException('Original prüfen.');
        $summary=json_decode($row['summary'],true,16,JSON_THROW_ON_ERROR);
        return ['bytes'=>$bytes,'name'=>(($summary['kind']??'z')==='payout'?'Auszahlung-':'Abschluss-').$row['day'].'.'.$summary['ext']];
    }
}
