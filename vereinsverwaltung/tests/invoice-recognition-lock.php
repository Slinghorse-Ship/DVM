<?php declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';
use Kulturhus\Verein\InvoiceRecognition;

$dir=sys_get_temp_dir().'/ocr-lock-test-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$config=$dir.'/runtime.json';
$old=getenv('VEREIN_OCR_RUNTIME');
putenv('VEREIN_OCR_RUNTIME='.$config);
$first=fopen($dir.'/invoice-recognition.lock','c');
$second=fopen($dir.'/invoice-recognition-2.lock','c');
$configure=static fn(array $settings)=>file_put_contents($config,json_encode(['python'=>PHP_BINARY]+$settings));
$extract=static function(bool $busy){
    try{
        InvoiceRecognition::extract('%PDF-1.4','application/pdf');
        throw new RuntimeException('Invalid test worker accepted');
    }catch(DomainException $e){
        // PHP_BINARY cannot execute the Python worker. An admitted job must fail and release its slot.
        if($busy!==str_contains($e->getMessage(),'gerade eine Rechnung'))throw $e;
        if(!$busy&&!str_contains($e->getMessage(),'nicht sicher erkannt'))throw $e;
    }
};
$hold=static function($lock){
    if(!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('Worker lock leaked');
};
try{
    $hold($first);
    $configure(['worker_limit'=>1]);
    $extract(true);
    $configure([]);
    $extract(false);
    $hold($second);
    $extract(true);
    flock($first,LOCK_UN);
    $configure(['worker_limit'=>2]);
    $extract(false);
    $hold($first);
    foreach([0,3,-1,'2',true,null] as $limit){
        $configure(['worker_limit'=>$limit]);
        try{
            InvoiceRecognition::runtime($config);
            throw new RuntimeException('Unsafe worker limit accepted');
        }catch(DomainException){}
    }
    echo "PASS one or two concurrent workers, busy refusal, failure releases each slot and invalid limits rejected\n";
}finally{
    fclose($first);
    fclose($second);
    putenv($old===false?'VEREIN_OCR_RUNTIME':'VEREIN_OCR_RUNTIME='.$old);
    foreach(glob($dir.'/*') as $path)unlink($path);
    rmdir($dir);
}
