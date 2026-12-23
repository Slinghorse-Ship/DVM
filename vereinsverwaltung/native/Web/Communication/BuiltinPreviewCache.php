<?php declare(strict_types=1);
namespace Kulturhus\Native\Web\Communication;

use Kulturhus\Native\Cache\Store;
use Kulturhus\Native\Web\PublicAssets;

/** Only the supplied, media-free designs, after the current social access check.
 * No draft, media file, credentials, form or complete HTML can enter this store. */
final class BuiltinPreviewCache
{
    private ?Store $store=null;

    public function __construct(private string $club) {}

    /** Return PNG bytes, never cached markup. Render outside all cache locks. */
    public function png(array $template,array $identity,int $width,bool $hasMedia,callable $render):string
    {
        if($hasMedia||($identity['logo_id']??'')!==''||($template['builtin']??false)!==true
            ||!in_array($template['id']??null,['social-post','social-story','social-reel','social-carousel'],true)
            ||!in_array($width,[270,540],true))return $render();
        $root=rtrim((string)getenv('VEREIN_PRIVATE_ROOT'),'/');
        $release=PublicAssets::versions()['@website']??null;
        if(!is_string($release)||!str_starts_with($root,'/')||!is_dir($root)||is_link($root))return $render();

        $key=$template['id'].'-'.$width;
        $depends=['release'=>$release,'design'=>hash('sha256',serialize([
            $template,$identity['name'],$identity['origin'],GD_VERSION,
        ]))];
        try{
            $this->store??=new Store($root.'/social-previews',$this->club,8,1048576,262144);
            $hit=$this->store->get('builtins',$key,$depends);
            if(is_array($hit)&&is_string($hit['png']??null)&&is_string($hit['digest']??null)){
                $bytes=base64_decode($hit['png'],true);
                if(is_string($bytes)&&str_starts_with($bytes,"\x89PNG\r\n\x1a\n")
                    &&hash_equals($hit['digest'],hash('sha256',$bytes)))return $bytes;
            }
        }catch(\RuntimeException|\InvalidArgumentException|\JsonException){
            return $render();
        }

        $bytes=$render();
        try{
            $this->store->set('builtins',$key,['png'=>base64_encode($bytes),'digest'=>hash('sha256',$bytes)],600,[],$depends);
        }catch(\RuntimeException|\InvalidArgumentException|\JsonException){
            // A full or read-only cache must not prevent a preview.
        }
        return $bytes;
    }
}
