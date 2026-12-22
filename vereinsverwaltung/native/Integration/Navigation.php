<?php declare(strict_types=1);
namespace Kulturhus\Native\Integration;
use Kulturhus\Native\Shared\Access;

/** Native website navigation and its administrative settings shortcut. */
final class Navigation
{
    private static function connections(): array
    {
        return ['id'=>'settings:connections','label'=>'Anbieter & Verbindungen','route'=>Routes::query('settings'),'anchor'=>'connections'];
    }
    /** These fields describe the same signed-in viewer for one header. */
    public static function header(\PDO $db, Access $access, array $groups, array $entries, bool $showAccount, ?array $appearance=null, ?string $clubName=null): array
    {
        $read = static function () use ($db, $access, $groups, $entries, $showAccount, $appearance, $clubName): array {
            [$groups,$entries] = self::menu($groups, $entries, $access);
            return [
                $groups, $entries,
                $appearance??(new \Kulturhus\Native\Appearance\Preferences($db,$access))->state(),
                $clubName??\Kulturhus\Native\Shared\Identity::displayName($db,$access),
                $showAccount ? $access->user()['name'] : '',
            ];
        };
        return $access instanceof ManagerAccess ? $access->readView($read) : $read();
    }

    /** Build the two views of a single menu with one set of current decisions. */
    public static function menu(array $groups, array $entries, Access $access): array
    {
        if ($access instanceof ManagerAccess) {
            try { $caps = $access->websiteCapabilities(); }
            catch (\DomainException) { $caps = []; }
            $read = in_array('read', $caps, true);
            $manage = in_array('manage', $caps, true);
        } else {
            $read = self::can($access, 'read');
            $manage = self::can($access, 'manage');
        }
        return [
            self::visibleGroups($groups, $read, $manage),
            self::visibleSearch($entries, $read, $manage),
        ];
    }

    public static function groups(array $groups,Access $access): array
    {
        return self::visibleGroups($groups, self::can($access, 'read'), self::can($access, 'manage'));
    }

    private static function visibleGroups(array $groups, bool $read, bool $manage): array
    {
        foreach($groups as &$group){
            if($group['id']==='settings' && $read && $manage && !in_array('settings:connections',array_column($group['items'],'id'),true)){
                $group['items'][]=self::connections();
            }
            if($group['id']!=='website')continue;
            $group['items']=array_values(array_filter($group['items'],static fn(array $item):bool=>$read&&($item['id']==='website:contents'||($manage&&$item['id']==='website:technical'))));
            foreach($group['items'] as &$item)if($item['id']==='website:technical')$item['label']='Felder & Vorlagen';unset($item);
        }unset($group);
        return array_values(array_filter($groups,static fn(array $group):bool=>$group['items']!==[]));
    }
    public static function search(array $entries,Access $access): array
    {
        return self::visibleSearch($entries, self::can($access, 'read'), self::can($access, 'manage'));
    }

    private static function visibleSearch(array $entries, bool $read, bool $manage): array
    {
        $entries=array_values(array_filter($entries,static fn(array $entry):bool=>($entry['route']['view']??'')!=='website'));
        if($read)foreach(['overview'=>'Website · Übersicht','website'=>'Website · Seiten','navigation'=>'Website · Menü','news'=>'Website · Aktuelles','media'=>'Website · Fotogalerie','events'=>'Website · Veranstaltungen'] as $view=>$label)$entries[]=['label'=>$label,'route'=>Routes::query($view)];
        if($manage)$entries[]=['label'=>'Website · Felder & Vorlagen','route'=>Routes::query('model')];
        if($read && $manage)$entries[]=self::connections();
        return $entries;
    }
    private static function can(Access $access,string $capability): bool {try{$access->require('website',$capability);return true;}catch(\DomainException){return false;}}
}
