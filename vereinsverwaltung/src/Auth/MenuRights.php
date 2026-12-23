<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;

/** Menu choices can narrow a role. They never confer an office, a technical
 * privilege, a website grant or access to somebody else's personal records. */
final class MenuRights
{
    // One immutable, indexed row per role version. Legacy revisions have no limits.
    public const JOIN=" LEFT JOIN settings_revisions mr ON mr.club_id=r.club_id AND mr.section=CONCAT('role:',r.id) AND mr.version=r.version ";
    public const COLUMN="JSON_EXTRACT(mr.payload,'$.menu_limits') AS menu_limits";
    public const GROUPS=[
        'people'=>['Mitglieder & Kontakte',[
            'people:members'=>'Mitglieder','people:contacts'=>'Kontakte','people:applications'=>'Mitgliedsanträge',
            'people:occasions'=>'Geburtstage & Jubiläen']],
        'finance'=>['Finanzen',[
            'finance:bank'=>'Bank & Kasse','finance:inbox'=>'Rechnungseingang',
            'finance:contributions'=>'Beitragsabrechnung','finance:contribution-mails'=>'Beitragsmails & Erinnerungen',
            'finance:debit'=>'Lastschriften','finance:receipts'=>'Belege','finance:outgoing'=>'Ausgangsrechnungen',
            'finance:money'=>'Geldspenden','finance:goods'=>'Sachspenden','finance:donation-forms'=>'Zuwendungsbescheinigungen',
            'finance:donation-collections'=>'Sammelbestätigungen & Aufwandsverzicht',
            'finance:reports'=>'Auswertungen','finance:assets'=>'Vereinsvermögen','finance:book-values'=>'Anschaffungen & Abschreibungen (AfA)',
            'finance:export'=>'Export & DATEV','finance:finance_preferences'=>'Finanz-Vorauswahl & Kontenanzeige',
            'finance:bank-settings'=>'Bankverbindung','finance:rates'=>'Beitragssätze','finance:numbers'=>'Nummernkreis','finance:services'=>'Leistungen']],
        'tax'=>['Steuern',[
            'tax:entries'=>'Offene Belegzuordnung','tax:review'=>'Kassenprüfung','tax:annual'=>'Jahresabschluss & Steuern',
            'tax:accounts'=>'Steuerkonten','tax:keys'=>'Buchungsschlüssel','tax:profile'=>'Steuerdaten & Freistellung']],
        'organisation'=>['Organisation',[
            'organisation:documents'=>'Dokumente & Nachweise','organisation:workflows'=>'Gefährdungsbeurteilung',
            'organisation:inspections'=>'Gefährdungsprüfung','organisation:activity-reports'=>'Tätigkeitsberichte',
            'organisation:inventory'=>'Inventar & Lagerbestand','organisation:loans'=>'Ausleihen & Rückgaben',
            'organisation:gema'=>'GEMA','organisation:lists'=>'Freie Listen']],
        'portal'=>['Vereinsportal',[
            'portal:vouchers'=>'Tickets & Gutscheine','portal:signatures'=>'Meine Unterschriften',
            'portal:chat'=>'Chat','portal:calendar'=>'Kalender','portal:minutes'=>'Protokolle','portal:safety'=>'Sicher helfen','portal:own'=>'Mein Profil & Belege']],
        'communication'=>['Kommunikation',[
            'portal:messages'=>'E-Mails & Briefe']],
        'settings'=>['Einstellungen',[
            'settings:club'=>'Vereinsdaten','settings:fields'=>'Zusatzfelder','settings:salutations'=>'Briefanreden',
            'settings:texts'=>'Textbausteine','settings:paper'=>'Briefpapier','settings:status'=>'Status & Verfügbarkeit',
            'settings:api'=>'API-Zugänge','settings:languages'=>'Website & Sprache']],
    ];
    public static function labels():array
    {
        static $labels=null;
        return $labels??=array_merge(...array_column(self::GROUPS,1));
    }

    /** Require a complete form. A truncated submission must never clear a restriction. */
    public static function capture(mixed $raw):array
    {
        if(!is_array($raw)||count($raw)!==count(self::labels()))throw new DomainException('Bitte alle Menürechte prüfen.',422);
        $out=[];
        foreach(self::labels() as $key=>$label){
            $value=$raw[$key]??null;
            if(!in_array($value,['inherit','none','read'],true))throw new DomainException('Bitte alle Menürechte prüfen.',422);
            $out[$key]=$value;
        }
        return $out;
    }

    public static function stored(?string $json):array
    {
        if($json===null)return [];
        $limits=json_decode($json,true,8,JSON_THROW_ON_ERROR);
        if(!is_array($limits)||array_diff_key($limits,self::labels()))throw new DomainException('Ungültige Menürechte.',403);
        foreach($limits as $level)if(!in_array($level,['none','read'],true))throw new DomainException('Ungültige Menürechte.',403);
        return $limits;
    }

    public static function limits(array $form):array
    {
        return array_filter(self::capture($form),static fn($level)=>in_array($level,['none','read'],true));
    }

    public static function key(array $route):string
    {
        $view=$route['view']??'';$tab=$route['tab']??'';$section=$route['section']??'';
        if(!is_string($view)||!is_string($tab)||!is_string($section))return '';
        if($view==='settings'){
            if(in_array($tab,['rates','numbers','services','donation-forms'],true))return 'finance:'.$tab;
            if($tab===''){
                if($section==='bank')return 'finance:bank-settings';
                if($section==='finance_preferences')return 'finance:finance_preferences';
                if($section!=='tax')return 'settings:'.($section?:'club');
            }elseif(!in_array($tab,['booking-keys','tax-accounts'],true))return 'settings:'.$tab;
        }
        if($view==='inventory'&&$tab==='loans')return 'organisation:loans';
        if($view==='inventory'&&$tab==='assets')return 'finance:assets';
        if($view==='pos')return 'portal:vouchers';
        if($view==='donations'||($view==='finance'&&$tab!=='tax'))return 'finance:'.($tab?:($view==='finance'?'bank':'money'));
        require_once dirname(__DIR__).'/Web/ManagerNavigation.php';
        return ManagerNavigation::key($route);
    }

    public static function setting(string $section):array
    {
        if(str_starts_with($section,'texts_'))return ['view'=>'settings','tab'=>'texts'];
        if(in_array($section,['numbers','paper','roles'],true))return ['view'=>'settings','tab'=>$section];
        return ['view'=>'settings','section'=>$section];
    }

    public static function cap(string $base,string $limit):string
    {
        if($base==='none'||$limit==='none')return 'none';
        return $base==='read'||$limit==='read'?'read':'write';
    }

    public static function allows(array $actor,array $route,bool $write=false):bool
    {
        if(empty($actor['menu_limits']))return true;
        $key=self::key($route);
        $level=$actor['menu_limits'][$key]??'write';
        return $level==='write'||(!$write&&$level==='read');
    }
}
