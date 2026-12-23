<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;
use ZipArchive;

/** Packages files already selected and authorised by the individual finance export. */
final class FinanceArchive
{
    /** Consumes the entries in archive order. ZipArchive keeps its own buffers,
     * so release each source immediately instead of retaining a second copy. */
    public static function consume(array &$files):string
    {
        if(!class_exists(ZipArchive::class))throw new DomainException('ZIP-Laufzeit fehlt.');
        $path=tempnam(sys_get_temp_dir(),'kh-finance-');
        if($path===false)throw new DomainException('Arbeitsdatei fehlt.');
        try{
            if(!chmod($path,0600))throw new DomainException('Arbeitsdatei konnte nicht geschützt werden.');
            $zip=new ZipArchive();
            if($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)throw new DomainException('ZIP konnte nicht erstellt werden.');
            foreach(array_keys($files) as $name){
                if(!$zip->addFromString($name,$files[$name]))throw new DomainException('Datei konnte nicht gebündelt werden.');
                unset($files[$name]);
            }
            if(!$zip->close())throw new DomainException('ZIP konnte nicht abgeschlossen werden.');
            unset($zip);
            $bytes=file_get_contents($path);
            if($bytes===false||$bytes==='')throw new DomainException('Export konnte nicht gelesen werden.');
            return $bytes;
        }finally{
            unset($zip);
            if(is_file($path))unlink($path);
        }
    }
}
