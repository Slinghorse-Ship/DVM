<?php declare(strict_types=1);
namespace Kulturhus\Verein\Documents;

use DomainException;
use Kulturhus\Verein\DocumentPreview;

/** A private renderer for one annual run. No daemon, shared files or cross-request state. */
final class ContributionPdfBatch
{
    private $process=null;
    private array $pipes=[];
    private int $count=0;
    private const FAILURE='PDF konnte nicht erstellt werden. Bitte Textlängen, Bilder und PDF-Laufzeit prüfen.';

    public function render(array $document):string
    {
        if(($document['kind']??null)!=='invoice'||isset($document['preview_group'])||!empty($document['general_invoice']))
            throw new \LogicException('Nur Beitragsrechnungen im Beitragslauf.');
        // Windows cannot select() on process pipes. Keep the existing single-file path there.
        if(PHP_OS_FAMILY==='Windows')return DocumentPreview::pdf($document);
        $input=json_encode($document,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if(strlen($input)>6500000)throw new DomainException('Dokument zu groß.');
        try{
            if(!$this->process)$this->start();
            $deadline=hrtime(true)+20000000000;
            $frame=pack('N',strlen($input)).$input;
            for($offset=0;$offset<strlen($frame);$offset+=$written){
                $this->wait(true,$deadline);
                $written=@fwrite($this->pipes[0],substr($frame,$offset,8192));
                if(!$written)throw new DomainException(self::FAILURE);
            }
            $length=unpack('N',$this->read(4,$deadline))[1];
            if($length<5||$length>15000000)throw new DomainException(self::FAILURE);
            $bytes=$this->read($length,$deadline);
            if(!str_starts_with($bytes,'%PDF-')||!str_ends_with(rtrim($bytes),'%%EOF'))throw new DomainException(self::FAILURE);
            if(++$this->count>=64)$this->close();
            return $bytes;
        }catch(\Throwable $failure){
            $this->close();
            throw $failure;
        }
    }

    private function start():void
    {
        $command=[DocumentPreview::python(),'-X','utf8',dirname(__DIR__,2).'/tools/render-document.py','--contributions'];
        $this->process=proc_open($command,[['pipe','r'],['pipe','w'],['file','/dev/null','w']],$this->pipes,dirname(__DIR__),null,['bypass_shell'=>true]);
        if(!is_resource($this->process))throw new DomainException('PDF-Erstellung nicht gestartet.');
        foreach($this->pipes as $pipe){
            if(!stream_set_blocking($pipe,false))throw new DomainException(self::FAILURE);
            stream_set_read_buffer($pipe,0);
        }
    }

    private function wait(bool $write,int $deadline):void
    {
        $read=$write?[]:[$this->pipes[1]];
        $send=$write?[$this->pipes[0]]:[];
        $except=null;
        $left=intdiv($deadline-hrtime(true),1000);
        if($left<=0)throw new DomainException('PDF-Erstellung dauerte zu lange.');
        $ready=stream_select($read,$send,$except,intdiv($left,1000000),$left%1000000);
        if(!$ready)throw new DomainException($ready===0?'PDF-Erstellung dauerte zu lange.':self::FAILURE);
    }

    private function read(int $length,int $deadline):string
    {
        $value='';
        while(strlen($value)<$length){
            $this->wait(false,$deadline);
            $chunk=fread($this->pipes[1],min(65536,$length-strlen($value)));
            if($chunk===false||$chunk==='')throw new DomainException(self::FAILURE);
            $value.=$chunk;
        }
        return $value;
    }

    public function close():void
    {
        foreach($this->pipes as $pipe)if(is_resource($pipe))fclose($pipe);
        if(is_resource($this->process)){
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->process=null;
        $this->pipes=[];
        $this->count=0;
    }

    public function __destruct(){ $this->close(); }
}
