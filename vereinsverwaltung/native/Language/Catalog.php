<?php declare(strict_types=1);
namespace Kulturhus\Native\Language;
use Kulturhus\Native\Shared\{Access,Db};
/** Explicit message identifiers. No HTML rewriting, executable pack or global translator replacement. */
final class Catalog
{
    private const MESSAGES=[
        'de'=>['languages'=>'Sprachen','settings'=>'Einstellungen','website'=>'Website','dashboard'=>'Übersicht','save'=>'Speichern','publish'=>'Veröffentlichen','unpublish'=>'Zurückziehen','restore'=>'Wiederherstellen','history'=>'Verlauf','source'=>'Originalfassung','translation'=>'Übersetzung','language'=>'Sprache','admin_language'=>'Meine Oberflächensprache','page'=>'Seite','title'=>'Seitentitel','slug'=>'Sprachpfad','excerpt'=>'Kurztext','body'=>'Inhalt','back'=>'Zurück','next'=>'Weiter','rights'=>'Sprachrechte','edit'=>'Bearbeiten','version'=>'Fassung','saved'=>'Gespeichert','fallback'=>'Rückfallsprache','enabled'=>'Aktiv','configuration'=>'Sprachen verwalten','empty'=>'Noch keine Übersetzung','cancel'=>'Abbrechen','custom_fields'=>'Weitere Textfelder','sections'=>'Inhaltsabschnitte'],
        'en'=>['languages'=>'Languages','settings'=>'Settings','website'=>'Website','dashboard'=>'Dashboard','save'=>'Save','publish'=>'Publish','unpublish'=>'Unpublish','restore'=>'Restore','history'=>'History','source'=>'Source revision','translation'=>'Translation','language'=>'Language','admin_language'=>'My interface language','page'=>'Page','title'=>'Page title','slug'=>'Language path','excerpt'=>'Summary','body'=>'Content','back'=>'Back','next'=>'Next','rights'=>'Language permissions','edit'=>'Edit','version'=>'Revision','saved'=>'Saved','fallback'=>'Fallback language','enabled'=>'Enabled','configuration'=>'Manage languages','empty'=>'No translation yet','cancel'=>'Cancel','custom_fields'=>'Additional text fields','sections'=>'Content sections'],
    ];
    public function __construct(private \PDO $db,private Access $access){}
    /** One pack for the exact manager access and read transaction. No writable or public request shares it. */
    private static ?\WeakMap $pages=null;
    private function page(): ?object
    {
        return $this->access instanceof \Kulturhus\Native\Integration\ManagerAccess
            && $this->db instanceof \Kulturhus\Verein\MySqlDatabaseConnection ? $this->db->pageRead() : null;
    }
    private function prepared(): ?array
    {
        $page=$this->page();
        if (!$page) return null;
        $data=self::$pages[$page]??null;
        return $data!==null && $data['access']->get()===$this->access ? $data : null;
    }
    public function preparePage(?string $configuration,?string $locale): array
    {
        $page=$this->page()??throw new \LogicException('Eine Manager-Lesetransaktion ist erforderlich.');
        $settings=['config_json'=>$configuration,'locale'=>$locale];
        $pack=$this->interfacePack(null,$settings);
        self::$pages??=new \WeakMap();
        self::$pages[$page]=['access'=>\WeakReference::create($this->access),'settings'=>$settings,'pack'=>$pack];
        return $pack;
    }
    public static function keys():array{return [...array_keys(self::MESSAGES['de']),'review_copy',...array_keys(ManagerLabels::messages('de')),...array_keys(AccountMessages::messages('de')),...array_keys(ManagerMessages::messages('de'))];}
    public function locale():string
    {
        if(\Kulturhus\Native\Demo\Runtime::active())return \Kulturhus\Native\Demo\Runtime::locale();
        return $this->language(null)[0];
    }
    /** One permission check and one configuration per translation operation. */
    private function language(?string $locale,?array $settings=null):array
    {
        $actor=$this->access->user();
        $settings??=$this->prepared()['settings']??null;
        if($settings===null&&$locale===null&&!\Kulturhus\Native\Demo\Runtime::active()){
            // Read the two optional values together, including when one row is absent.
            try{
                $settings=Db::run($this->db,'SELECT
                    (SELECT config_json FROM native_language_settings WHERE club_id=?) AS config_json,
                    (SELECT locale FROM native_language_preferences WHERE club_id=? AND actor_id=?) AS locale',
                    [$actor['club_id'],$actor['club_id'],$actor['id']])->fetch(\PDO::FETCH_ASSOC);
            }catch(\PDOException $error){
                // During upgrades either table can be missing. Retain the individual fallbacks.
                if($error->getCode()!=='42S02')throw $error;
            }
        }
        $config=$settings===null ? $this->configuration($actor) : self::decodeConfiguration($settings['config_json']);
        $available=array_column(self::choices($config),'code');
        if($locale===null){
            if(\Kulturhus\Native\Demo\Runtime::active())$locale=\Kulturhus\Native\Demo\Runtime::locale();
            else{
                if ($settings!==null) $locale=$settings['locale'];
                else try{$locale=Db::run($this->db,'SELECT locale FROM native_language_preferences WHERE club_id=? AND actor_id=?',[$actor['club_id'],$actor['id']])->fetchColumn();}catch(\PDOException $error){if($error->getCode()!=='42S02')throw $error;$locale=false;}
                if(!$locale||!in_array($locale,$available,true))$locale=$config['source'];
            }
        }
        Settings::code($locale);
        if(!in_array($locale,$available,true))throw new \DomainException('Diese Oberflächensprache ist nicht verfügbar.');
        return [$locale,$config];
    }
    public function select(string $locale):void
    {
        if(\Kulturhus\Native\Demo\Runtime::active()){if(!in_array($locale,['de','en'],true)||session_status()!==PHP_SESSION_ACTIVE)throw new \DomainException('Demosprache auswählen.');$_SESSION['demo_locale']=$locale;return;}
        Settings::code($locale);
        Db::rowLocked($this->db,function()use($locale):void{
            // The session holds a shared lock on this user. The unique key
            // (club_id,actor_id) serializes the single preference upsert.
            $actor=$this->access->user();
            $config=$this->configuration($actor,true);
            if(!in_array($locale,array_column(self::choices($config),'code'),true))throw new \DomainException('Diese Oberflächensprache ist nicht verfügbar.');
            Db::run($this->db,'INSERT INTO native_language_preferences (club_id,actor_id,locale) VALUES (?,?,?) ON DUPLICATE KEY UPDATE locale=VALUES(locale)',[$actor['club_id'],$actor['id'],$locale]);
        });
    }
    public static function choiceLabel(array $language,string $locale):string
    {
        if ($language['code']==='de' && $language['label']==='Deutsch' && explode('-',$locale,2)[0]==='en') {
            return 'German (Deutsch)';
        }
        return $language['label'];
    }

    /** Interface packs are independent of publicly enabling another website language. */
    public function available():array
    {
        $actor=$this->access->user();
        $settings=$this->prepared()['settings']??null;
        return self::choices($settings===null ? $this->configuration($actor) : self::decodeConfiguration($settings['config_json']));
    }
    private static function choices(array $config):array
    {
        $languages=['de'=>['code'=>'de','label'=>'Deutsch'],'en'=>['code'=>'en','label'=>'English']];foreach($config['languages'] as $language)if($language['enabled']||isset($languages[$language['code']]))$languages[$language['code']]=['code'=>$language['code'],'label'=>$language['label']];return array_values($languages);
    }
    public function messages(?string $locale=null):array
    {
        return $this->interfacePack($locale)['messages'];
    }

    /** Fixed labels that precede the manager messages in the source language. */
    public static function germanDefaults():array
    {
        return self::MESSAGES['de']
            + ['review_copy'=>'Kopierte Übersetzung prüfen und vor der Freigabe speichern.']
            + ManagerLabels::messages('de') + AccountMessages::messages('de');
    }

    /** Resolve labels and their locale from the same configuration for one render. */
    public function interfacePack(?string $locale=null,?array $settings=null):array
    {
        if ($locale===null && $settings===null && ($prepared=$this->prepared())!==null) {
            $this->access->user();
            return $prepared['pack'];
        }
        [$locale,$config]=$this->language($locale,$settings);$languages=array_column($config['languages'],null,'code');$chain=[];$next=$locale;
        while($next!==null){if(isset($chain[$next])||count($chain)>20)throw new \DomainException('Ungültiger Sprachpaketrückfall.');$chain[$next]=true;$next=$languages[$next]['fallback']??null;}
        // Cache only the immutable German source. Never retain a club override,
        // a chosen locale or a user's decision beyond the authorized page.
        static $german=null;
        $compiled=__DIR__.'/compiled-interface.php';
        $german??=getenv('VEREIN_MODE')==='production'&&is_file($compiled)
            ? require $compiled : self::germanDefaults()+ManagerMessages::messages('de');
        $messages=$german;
        if($locale==='de' && count($chain)===1 && ($languages['de']['messages']??[])===[]){
            // Only this exact, unmodified dictionary can use the built-in browser labels.
            return ['locale'=>$locale,'messages'=>$messages,'builtinGerman'=>true];
        }
        foreach(array_reverse(array_keys($chain)) as $code){
            $base=explode('-',$code,2)[0];$pack=self::MESSAGES[$code]??self::MESSAGES[$base]??[];
            // A locale without an installed pack keeps its declared fallback; it must not reset it to German.
            if(in_array($base,['de','en'],true))$pack+=ManagerLabels::messages($code)+AccountMessages::messages($code)+ManagerMessages::messages($code);
            if($base==='en')$pack['review_copy']='Review and save the copied translation before publishing.';
            $messages=array_replace($messages,$pack,$languages[$code]['messages']??[]);
        }
        return ['locale'=>$locale,'messages'=>$messages];
    }
    private function contentChain(?string $locale):array
    {
        [$locale,$config]=$this->language($locale);$languages=array_column($config['languages'],null,'code');$chain=[];$next=$locale;
        while($next!==null){if(isset($chain[$next])||count($chain)>20)throw new \DomainException('Ungültiger Sprachpaketrückfall.');$chain[$next]=true;$next=$languages[$next]['fallback']??null;}
        return [$languages,array_reverse(array_keys($chain))];
    }

    /** Resolve one action notice without building every editor label. */
    public function contentNotice(string $source,?string $locale=null):string
    {
        if (!isset(ContentMessages::ENGLISH[$source])) throw new \InvalidArgumentException('Unbekannter Oberflächentext.');
        [$languages,$chain]=$this->contentChain($locale);
        $key=ContentMessages::key($source);
        $value=$source;
        foreach ($chain as $code) {
            $value=match(explode('-',$code,2)[0]){
                'de'=>$source,
                'en'=>ContentMessages::ENGLISH[$source],
                default=>$value,
            };
            $value=$languages[$code]['messages'][$key]??$value;
        }
        return $value;
    }

    /** Only content controls for bounded editors; resolve the same live locale and overrides. */
    public function contentMessages(?string $locale=null):array
    {
        [$languages,$chain]=$this->contentChain($locale);
        // Editors on the same page share only the fixed labels. Resolve the
        // user's current language and each club's overrides on every call.
        static $installed=[];
        $messages=$installed['de']??=self::contentDefaults('de');
        foreach($chain as $code){
            $base=explode('-',$code,2)[0];
            // Installed packs contain identical keys. A built-in fallback
            // replaces all earlier labels, including any previous overrides.
            if(in_array($base,['de','en'],true)){
                $messages=$installed[$base]??=self::contentDefaults($base);
            }
            $overrides=$languages[$code]['messages']??[];
            if($overrides)$messages=array_replace($messages,array_intersect_key($overrides,$messages));
        }
        return $messages;
    }
    private static function contentDefaults(string $locale):array
    {
        return ManagerMessages::baseMessages($locale)+PhotoMessages::messages($locale)
            +MediaMessages::messages($locale)+ContentMessages::messages($locale);
    }

    public function text(string $id,?string $locale=null):string
    {
        if(!in_array($id,self::keys(),true))throw new \InvalidArgumentException('Unbekannter Oberflächentext.');return $this->messages($locale)[$id];
    }
    private function configuration(?array $actor=null,bool $lock=false):array
    {
        $actor??=$this->access->user();try{$json=Db::run($this->db,'SELECT config_json FROM native_language_settings WHERE club_id=?'.($lock?' FOR SHARE':''),[$actor['club_id']])->fetchColumn();}catch(\PDOException $error){if($error->getCode()!=='42S02')throw $error;$json=false;}
        return self::decodeConfiguration($json);
    }
    private static function decodeConfiguration(string|false|null $json):array
    {
        return $json?json_decode($json,true,32,JSON_THROW_ON_ERROR):['source'=>'de','languages'=>[['code'=>'de','label'=>'Deutsch','enabled'=>true,'fallback'=>null,'messages'=>[]]]];
    }
}
