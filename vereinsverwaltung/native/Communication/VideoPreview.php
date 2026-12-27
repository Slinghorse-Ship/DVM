<?php declare(strict_types=1);
namespace Kulturhus\Native\Communication;

use DomainException;
use Kulturhus\Native\Shared\SecretBox;

/** A private preview checks every emitted block against a previously verified original. */
final class VideoPreview
{
    private const BLOCK=524288;
    private const LIFETIME=300;
    private const ERROR='Ursprüngliche Videobytes sind nicht verfügbar.';

    private function __construct(private mixed $handle,private int $bytes,private array $hashes,private ?string $small=null){}

    public static function open(string $path,string $club,string $source,int $bytes,string $sha256):self
    {
        if($bytes<1||$bytes>ReelFile::MAX_BYTES)throw new DomainException(self::ERROR);
        $handle=@fopen($path,'rb');
        if(!$handle)throw new DomainException(self::ERROR);
        try{
            $stat=self::identity($handle,$path,$bytes);
            if($bytes<=self::BLOCK){
                $data=self::block($handle,0,$bytes);
                if(!hash_equals($sha256,hash('sha256',$data)))throw new DomainException(self::ERROR);
                fclose($handle);
                return new self(null,$bytes,[],$data);
            }
            $cache=self::cache($club,$source,$sha256,$stat);
            $hashes=$cache?self::load(...$cache):null;
            if($hashes===null){
                $full=hash_init('sha256');
                $hashes=[];
                for($offset=0;$offset<$bytes;$offset+=self::BLOCK){
                    $block=self::block($handle,$offset,$bytes);
                    hash_update($full,$block);
                    $hashes[]=hash('sha256',$block);
                }
                if(!hash_equals($sha256,hash_final($full))||self::identity($handle,$path,$bytes)!==$stat)
                    throw new DomainException(self::ERROR);
                if($cache)self::save($hashes,...$cache);
            }
            return new self($handle,$bytes,$hashes);
        }catch(\Throwable $error){
            fclose($handle);
            throw $error;
        }
    }

    private static function identity($handle,string $path,int $bytes):array
    {
        clearstatcache(true,$path);
        $stat=fstat($handle);
        $entry=@lstat($path);
        if(!$stat||!$entry||($entry['mode']&0170000)!==0100000||$stat['size']!==$bytes
            ||$entry['dev']!==$stat['dev']||$entry['ino']!==$stat['ino'])throw new DomainException(self::ERROR);
        return array_intersect_key($stat,array_flip(['dev','ino','size','mtime','ctime']));
    }

    /** At most 256 slots in private disposable storage. No video, session or permission data. */
    private static function cache(string $club,string $source,string $sha256,array $stat):?array
    {
        // PHP stat timestamps have one-second precision. Never seed a still-changing second.
        if(max($stat['ctime'],$stat['mtime'])>=time())return null;
        $root=getenv('VEREIN_PRIVATE_ROOT');
        $key=getenv('KH_NATIVE_PRIVATE_KEY_FILE');
        if(!$root||!$key||realpath($root)!==$root||!is_file($key))return null;
        $directory=$root.'/cache';
        if(!is_dir($directory)&&!@mkdir($directory,0700)&&!is_dir($directory))return null;
        if(realpath($directory)!==$directory||is_link($directory))return null;
        $slot=$directory.'/video-preview-'.substr(hash('sha256',$club."\0".$source),0,2);
        if(is_link($slot))return null;
        if(!is_readable($key))return null;
        try{$box=SecretBox::fromFile($key);}catch(DomainException){return null;}
        $context=json_encode(['video-preview-v1',self::BLOCK,$club,$source,$sha256,$stat],JSON_THROW_ON_ERROR);
        return [$slot,$box,$context];
    }

    private static function load(string $slot,SecretBox $box,string $context):?array
    {
        if(!is_file($slot))return null;
        $data=@file_get_contents($slot,false,null,0,32768);
        if(!$data)return null;
        try{$proof=$box->open($context,$data);}
        catch(DomainException|\JsonException){return null;}
        return ($proof['expires']??0)>time() ? $proof['hashes'] : null;
    }

    private static function save(array $hashes,string $slot,SecretBox $box,string $context):void
    {
        $data=$box->seal($context,['expires'=>time()+self::LIFETIME,'hashes'=>$hashes]);
        $temp=$slot.'.'.bin2hex(random_bytes(12));
        $out=@fopen($temp,'xb');
        if(!$out)return;
        try{
            $written=@chmod($temp,0600)&&@fwrite($out,$data)===strlen($data);
        }finally{fclose($out);}
        if(!$written||!@rename($temp,$slot))@unlink($temp);
    }

    private static function block($handle,int $offset,int $bytes):string
    {
        $length=min(self::BLOCK,$bytes-$offset);
        if(ftell($handle)!==$offset&&fseek($handle,$offset)!==0)throw new DomainException(self::ERROR);
        $data=fread($handle,$length);
        if($data===false||strlen($data)!==$length)throw new DomainException(self::ERROR);
        return $data;
    }

    /** Check and return the very same buffer, including for unaligned and suffix requests. */
    public function read(int $start,int $end):string
    {
        if($start<0||$end<$start||$end>=$this->bytes)throw new DomainException(self::ERROR);
        if($this->small!==null)return substr($this->small,$start,$end-$start+1);
        $index=intdiv($start,self::BLOCK);
        $offset=$index*self::BLOCK;
        $data=self::block($this->handle,$offset,$this->bytes);
        if(!hash_equals($this->hashes[$index],hash('sha256',$data)))throw new DomainException(self::ERROR);
        return substr($data,$start-$offset,$end-$start+1);
    }
}
