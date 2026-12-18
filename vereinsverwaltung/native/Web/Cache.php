<?php declare(strict_types=1);
namespace Kulturhus\Native\Web;
final class Cache
{
    public function __construct(private string $root) {}
    public function remember(string $key, callable $render,string $scope='default',array $dependencies=[],array $tags=[],?string $label=null,int $ttl=-1): string
    {
        $store=new \Kulturhus\Native\Cache\Store($this->root,$scope);
        if ($ttl===-1) {
            $now=new \DateTimeImmutable('now',new \DateTimeZone('Europe/Berlin'));
            $ttl=max(1,$now->modify('tomorrow midnight')->getTimestamp()-$now->getTimestamp());
            $key='day-v1|'.$now->format('Y-m-d').'|'.$key;
        }
        $entry=($label===null?'html':(strlen($label)>200?hash('sha256',$label):$label)).':'.hash('sha256',$key);
        $html=$store->remember('website-html',$entry,$render,$ttl,$tags,$dependencies);
        if(!is_string($html))throw new \RuntimeException('Websitecache enthält kein HTML.');
        if (($_SERVER['HTTP_X_KH_CACHE_CHECK']??'')==='1' && !headers_sent() && $store->has('website-html',$entry,$dependencies)) {
            header('X-KH-Cache-Ready: 1');
        }
        return $html;
    }
}
