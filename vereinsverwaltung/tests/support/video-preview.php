<?php declare(strict_types=1);
// Only the synthetic native-videos fixture. Leave its existing video sources untouched.
use Kulturhus\Native\Communication\VideoPreview;
use Kulturhus\Native\Web\VideoResponse;

$privateRoot=getenv('VEREIN_PRIVATE_ROOT');
$privateKey=getenv('KH_NATIVE_PRIVATE_KEY_FILE');
putenv('VEREIN_PRIVATE_ROOT='.$root);
putenv('KH_NATIVE_PRIVATE_KEY_FILE='.$root.'/private.key');
try{
    $file=$root.'/seek.mp4';
    $padding=2*1024*1024;
    $original=file_get_contents($silent).pack('N',$padding+8).'free'.str_repeat('0123456789abcdef',$padding/16);
    file_put_contents($file,$original);
    $video=$store->save($item['id'],$approved['version'],$identity['version'],$file,'Synthetic seek.mp4');
    $path=$store->file($video)['path'];
    // File stamps in the current second cannot reliably distinguish two changes.
    while(time()<=filectime($path))usleep(25000);
    $cold=$store->preview($video);
    $check($cold['preview']->read(0,31)===substr($original,0,32),'private video verifies the complete source on first seek');
    $slots=glob($root.'/cache/video-preview-*');
    $check(count($slots)===1&&(fileperms($slots[0])&0077)===0,'one private, bounded verification record');
    $slot=$slots[0];$sealed=file_get_contents($slot);
    $warm=$store->preview($video);
    $check(file_get_contents($slot)===$sealed,'repeat seek reuses authenticated block hashes');
    $start=524280;$end=524309;
    $one=$warm['preview']->read($start,$end);
    $two=$warm['preview']->read($start+strlen($one),$end);
    $check($one.$two===substr($original,$start,30),'unaligned seek spanning two verified blocks returns exact bytes');
    [$start,$end]=VideoResponse::range(strlen($original),'bytes=-19');
    $check($warm['preview']->read($start,$end)===substr($original,-19),'suffix uses the exact short final block');
    $denied(fn()=>$other->preview($video),'cached preview cannot cross clubs');
    file_put_contents($slot,'invalid');
    $checked=$store->preview($video);
    $check(file_get_contents($slot)!=='invalid'&&$checked['preview']->read(0,15)===substr($original,0,16),'invalid cache falls back to original verification');
    $mutate=fopen($path,'r+b');
    try{
        fseek($mutate,1100000);fwrite($mutate,'!');fflush($mutate);
        $denied(fn()=>$warm['preview']->read(1100000,1100001),'same-size edit after opening cannot release a changed block');
        $denied(fn()=>$store->preview($video),'file change invalidates the proof even for a seek elsewhere');
        $denied(fn()=>$store->file($video),'non-preview consumers always verify the entire original');
    }finally{
        fseek($mutate,1100000);fwrite($mutate,$original[1100000]);fclose($mutate);
    }
    putenv('KH_NATIVE_PRIVATE_KEY_FILE');
    $check($store->preview($video)['preview']->read(0,15)===substr($original,0,16),'full verification works without private cache credentials');
    $denied(fn()=>VideoPreview::open($path,'fixture','source',strlen($original),str_repeat('0',64)),'missing cache never trusts an incorrect database checksum');
}finally{
    putenv($privateRoot===false?'VEREIN_PRIVATE_ROOT':'VEREIN_PRIVATE_ROOT='.$privateRoot);
    putenv($privateKey===false?'KH_NATIVE_PRIVATE_KEY_FILE':'KH_NATIVE_PRIVATE_KEY_FILE='.$privateKey);
}
