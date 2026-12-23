<?php declare(strict_types=1);
require_once __DIR__.'/free-list-interface-browser-fixture.php';
$fixture=ownFreeListInterfaceBrowser($db,[]);
try{
    $process=proc_open(['node',dirname(__DIR__).'/menu-pages-browser.mjs'],[0=>['pipe','r'],1=>STDOUT,2=>STDERR],$pipes);
    fwrite($pipes[0],json_encode($fixture['input'],JSON_THROW_ON_ERROR));fclose($pipes[0]);
    if(proc_close($process)!==0)throw new RuntimeException('Navigation browser check failed.');
}finally{
    foreach($fixture['servers'] as [$server,$log]){proc_terminate($server);proc_close($server);fclose($log);}
}
