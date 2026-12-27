<?php declare(strict_types=1);
namespace Kulturhus\Native\Pos;

use Kulturhus\Native\Shared\{Db,SecretBox};
use Kulturhus\Native\Integration\{Accounts,ManagerBridge};
use Kulturhus\Verein\Finance;
use PDO;

final class Desk
{
    public const MODES=['paper'=>'Offene Barkasse · Tagesbericht nachtragen',
        'sumup'=>'SumUp · Verkäufe und Abschlüsse einlesen','external'=>'Digitale DVM-Kasse · externe TSE vorbereiten'];
    public readonly string $club;
    public readonly string $actor;
    public readonly Finance $finance;

    public function __construct(public readonly PDO $db,private Register $register,private ?SecretBox $vault=null)
    {
        $a=$register->manager();
        $this->club=$a['club_id'];
        $this->actor=$a['id'];
        $this->finance=new Finance($db,$this->actor);
    }
    public function box():SecretBox
    {
        return $this->vault??=SecretBox::fromFile(getenv('KH_NATIVE_PRIVATE_KEY_FILE')?:dirname(__DIR__,3).'/.local/native-cms-integration/private.key');
    }
    public static function day(string $value):string
    {
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        if(!$date||$date->format('Y-m-d')!==$value||$value>Finance::today()||$value<'2000-01-01')
            throw new \DomainException('Gültigen Kalendertag bis heute wählen.');
        return $value;
    }
    public function account(?int &$revision=null):array
    {
        return (new Accounts($this->db,$this->box()))->get(ManagerBridge::clubKey($this->club),'sumup',$revision);
    }
    public function config(bool $lock=false):array
    {
        if($this->register->manager()['club_id']!==$this->club)throw new \DomainException('Verein gewechselt.');
        return Db::run($this->db,'SELECT * FROM pos_preferences WHERE club_id=?'.($lock?' FOR UPDATE':''),[$this->club])->fetch()
            ?:['version'=>0,'mode'=>'paper','merchant'=>'','cash_account'=>'','clearing'=>'','since_day'=>Finance::today(),'automatic'=>0];
    }
    public function current(int $version,bool $lock=true):array
    {
        $cfg=$this->config($lock);
        if(!$version||$version!==(int)$cfg['version'])throw new \DomainException('Kasseneinstellungen geändert. Bitte neu öffnen.');
        return $cfg;
    }
    public function choices(string $kind):array
    {
        if($kind==='cash')return $this->finance->registerAccounts();
        return Db::run($this->db,"SELECT a.id,a.name FROM finance_accounts a LEFT JOIN finance_account_settings s
            ON a.club_id=s.club_id AND a.id=s.account_id WHERE a.club_id=? AND a.kind='offline' AND COALESCE(s.active,1)=1 ORDER BY a.name",[$this->club])->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    public function save(int $version,string $mode,string $cash,string $clearing,string $since,bool $automatic,string $bank='',bool $reports=false,string $forward=''):void
    {
        Db::atomic($this->db,function()use($version,$mode,$cash,$clearing,$since,$automatic,$bank,$reports,$forward){
            $old=$this->config(true);
            if($version!==(int)$old['version']||!isset(self::MODES[$mode]))throw new \DomainException('Kassenweg neu auswählen.');
            $merchant='';$revision=0;
            if($mode!=='external'&&!isset($this->choices('cash')[$cash]))throw new \DomainException('Aktive Handkasse auswählen.');
            if($mode==='sumup'){
                $accounts=$this->choices('offline');
                if($bank!==''&&(!$automatic||$bank===$clearing||!isset($accounts[$bank])))
                    throw new \DomainException('Für den automatischen Abgleich den Abruf aktivieren und ein anderes Bankkonto wählen.');
                if(!isset($accounts[$clearing]))throw new \DomainException('Separates SumUp-Verrechnungskonto auswählen.');
                $merchant=$this->account($revision)['merchant_code'];
                if(!preg_match('/^[A-Za-z0-9_-]{1,30}$/D',$merchant))throw new \DomainException('SumUp-Kennung prüfen.');
                if(self::day($since)<(new \DateTimeImmutable(Finance::today()))->modify('-2 years +1 day')->format('Y-m-d'))
                    throw new \DomainException('SumUp stellt Verkäufe für höchstens zwei Jahre bereit.');
            }else{
                $automatic=false;$clearing=$bank='';$since=Finance::today();
                if($mode==='external')$cash='';
            }
            $mailbox='';
            if($mode==='sumup'&&$reports){
                $mailbox=ReportMail::mailbox($this);
                if(!$mailbox)throw new \DomainException('Zuerst den Abruf des Rechnungspostfachs einrichten und aktivieren.');
                $forward=strtolower(trim($forward));
                if($forward!==''&&(!filter_var($forward,FILTER_VALIDATE_EMAIL)||strlen($forward)>254))
                    throw new \DomainException('Eine gültige Adresse für Weiterleitungen angeben oder das Feld leer lassen.');
            }else $forward='';
            $params=[$version+1,$this->actor,$mode,$merchant,$revision,$cash,$clearing,$since,(int)$automatic,$bank,$mailbox,$forward];
            if($version)Db::run($this->db,'UPDATE pos_preferences SET version=?,actor=?,mode=?,merchant=?,revision=?,cash_account=?,clearing=?,since_day=?,automatic=?,settle_bank=?,report_mailbox=?,report_forward=?,updated_at=UTC_TIMESTAMP() WHERE club_id=?',[...$params,$this->club]);
            else Db::run($this->db,'INSERT INTO pos_preferences(club_id,version,actor,mode,merchant,revision,cash_account,clearing,since_day,automatic,settle_bank,report_mailbox,report_forward,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',[$this->club,...$params]);
            if($mode==='sumup'&&($old['merchant']!==$merchant||$old['since_day']!==$since))
                Db::run($this->db,'DELETE FROM pos_sync WHERE club_id=? AND merchant=?',[$this->club,$merchant]);
            Db::run($this->db,'INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,?,?,?,?)',
                [$this->club,$this->actor,'pos.settings.'.$mode,substr(hash('sha256',$this->club),0,32),$version+1,gmdate('c')]);
        });
    }
}
