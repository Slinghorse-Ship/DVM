<?php declare(strict_types=1);
namespace Kulturhus\Native\Pos;

use Kulturhus\Native\Shared\Db;
use Kulturhus\Native\System\PrivateFiles;

/** Optional private drop directory. No browser credentials, mail access or remote file URLs. */
final class ReportInbox
{
    public function __construct(private Desk $desk,private PrivateFiles $private){}

    public function poll(int $version):int
    {
        $d=$this->desk;
        $cfg=$d->current($version,false);
        if($cfg['mode']!=='sumup'||!$cfg['automatic']||$cfg['actor']!==$d->actor)return 0;
        $key=[$d->club,$cfg['merchant'],'reports'];
        $root=$this->private->root.'/sumup-z/'.$cfg['merchant'];
        $old=Db::run($d->db,'SELECT cursor_json,last_error FROM pos_sync WHERE club_id=? AND merchant=? AND kind=?',$key)->fetch();
        $seen=json_decode($old['cursor_json']??'{}',true,8,JSON_THROW_ON_ERROR);
        $next=[];$added=0;$error='';$remaining=0;
        try{
            if(!is_dir($root)&&!is_link($root)){
                if(!$old)return 0;
            }else{
                $dir=new PrivateFiles($root);
                $queue=[];
                foreach(new \DirectoryIterator($root)as$file){
                    $name=$file->getFilename();
                    if($file->isDot()||!preg_match('/\.(?:zip|csv|pdf)$/iD',$name))continue;
                    if(count($queue)>=100)throw new \DomainException('Bitte bereits archivierte Dateien aus dem Eingang verschieben.');
                    $path=$dir->file($name,false,ClosingFile::LIMIT);
                    $s=stat($path);
                    if(!$s||$s['nlink']!==1)throw new \DomainException('Einzelne Originaldatei erforderlich.');
                    $queue[$path]=hash('sha256',json_encode([$name,$s['ino'],$s['size'],$s['mtime'],$s['ctime']],JSON_THROW_ON_ERROR));
                }
                $read=0;
                foreach($queue as$path=>$fingerprint){
                    if(isset($seen[$fingerprint])){$next[$fingerprint]=$seen[$fingerprint];continue;}
                    if(++$read>2){$remaining++;continue;}
                    try{
                        $handle=fopen($path,'rb');
                        if(!$handle)throw new \DomainException('Datei nicht verfügbar.');
                        try{
                            $stat=fstat($handle);
                            if(!$stat||($stat['mode']&0170000)!==0100000||($stat['mode']&0077)||$stat['nlink']!==1
                                ||(function_exists('posix_geteuid')&&$stat['uid']!==posix_geteuid())||!flock($handle,LOCK_SH|LOCK_NB))
                                throw new \DomainException('Datei prüfen.');
                            $bytes=stream_get_contents($handle,ClosingFile::LIMIT+1);
                            if(!is_string($bytes)||strlen($bytes)!==$stat['size'])throw new \DomainException('Datei unvollständig.');
                        }finally{fclose($handle);}
                        (new Reports($d))->batch($version,$bytes);
                        $next[$fingerprint]=1;
                        $added++;
                    }catch(\DomainException|\InvalidArgumentException){
                        $next[$fingerprint]=0;
                    }
                }
                if(in_array(0,$next,true))$error='Bericht nicht eindeutig lesbar. Datei prüfen und erneut bereitstellen oder manuell hochladen.';
                elseif($remaining)$error='Weitere Originale werden beim nächsten Lauf bearbeitet.';
            }
        }catch(\DomainException|\LogicException|\UnexpectedValueException){
            $error='Privaten Z-Berichtseingang, Dateinamen, Rechte und Dateigröße prüfen.';
            $next=$seen;
        }
        if(!$old||$seen!=$next||$old['last_error']!==$error){
            Db::atomic($d->db,function()use($d,$version,$key,$next,$error){
                $d->current($version);
                Db::run($d->db,"INSERT INTO pos_sync VALUES(?,?,?,?,UTC_TIMESTAMP(),?)
                    ON DUPLICATE KEY UPDATE cursor_json=VALUES(cursor_json),synced_at=UTC_TIMESTAMP(),last_error=VALUES(last_error)",
                    [...$key,json_encode($next,JSON_THROW_ON_ERROR),$error]);
            });
        }
        return $added;
    }
}
