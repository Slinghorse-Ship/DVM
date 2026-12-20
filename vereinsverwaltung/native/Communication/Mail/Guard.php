<?php declare(strict_types=1);
namespace Kulturhus\Native\Communication\Mail;

use Kulturhus\Native\Shared\{Db,SecretBox};

/** Local classification only. No fetching links, attachments or external lists. */
final class Guard
{
    private const BRANDS = [
        'deutschebank'=>['deutsche-bank.de','deutsche-bank.com','deutschebank.de','db.com'],
        'paypal'=>['paypal.com','paypal.de'],
        'sparkasse'=>['sparkasse.de'],
        'commerzbank'=>['commerzbank.de','commerzbank.com'],
    ];

    public static function held(string $state):bool
    {
        return $state==='risk'||$state==='spam';
    }

    private static function sender(array $mail):string
    {
        $from=trim($mail['from']??'');
        if(preg_match('/<([^<>\s]+)>\s*$/D',$from,$m))$from=$m[1];
        return filter_var($from,FILTER_VALIDATE_EMAIL)?strtolower($from):'';
    }

    private static function under(string $host,array $roots):bool
    {
        foreach($roots as $root)if($host===$root||str_ends_with($host,'.'.$root))return true;
        return false;
    }

    /** Bound link inspection even for verbose marketing messages. */
    private static function links(string $raw,string $text):array
    {
        $hosts=[];
        $add=static function(string $source,string $pattern)use(&$hosts):void{
            $offset=0;
            for($i=0;$i<32&&preg_match($pattern,$source,$m,PREG_OFFSET_CAPTURE,$offset);$i++){
                $offset=$m[0][1]+strlen($m[0][0]);
                $host=parse_url(html_entity_decode($m[1][0],ENT_QUOTES|ENT_HTML5,'UTF-8'),PHP_URL_HOST);
                if(is_string($host)&&$host!=='')$hosts[rtrim(strtolower($host),'.')]=true;
            }
        };
        $add($text,'~(https?://[^\s<>"\']{1,1024})~i');
        // With larger attachments only scan a bounded prefix for ordinary HTML links.
        if(strlen($raw)>1048576){
            $prefix=quoted_printable_decode(substr($raw,0,131072));
            $add($prefix,'~\bhref\s*=\s*["\']?((?:https?:)?//[^\s<>"\']{1,1024})~i');
        }else{
            try{
                $html=Mime::htmlMessage($raw)['html']??'';
                $add(substr($html,0,131072),'~\bhref\s*=\s*["\']?((?:https?:)?//[^\s<>"\']{1,1024})~i');
            }catch(\DomainException){}
        }
        return array_keys($hosts);
    }

    /** Returns the destination and an explanation suitable for the recipient. */
    public static function assess(string $raw,array $mail,array $rules=[]):array
    {
        $sender=self::sender($mail);
        $host=$sender===''?'':substr(strrchr($sender,'@'),1);
        $reply=strtolower($mail['reply_to']??'');
        $other=$host!==''&&filter_var($reply,FILTER_VALIDATE_EMAIL)&&!str_ends_with($reply,'@'.$host);
        $text=mb_strtolower(substr(($mail['subject']??'').' '.($mail['text']??''),0,24000),'UTF-8');
        $text=preg_replace('/[\s\p{Z}\p{Cf}]+/u',' ',$text)??$text;
        $urgent=preg_match('~dringend|sofort|innerhalb von \d+ stunden|umgehend|vertraulich|urgent|immediately~u',$text);
        $payment=preg_match('~(?:neue[nrs]?|geänderte[nrs]?|ander[e]?[ns]?) (?:iban|konto(?:nummer)?|bankverbindung)|bankverbindung.{0,32}geändert|(?:gutschein|geschenk|gift)[ -]?(?:karten?|cards?)|change of bank details~u',$text);
        if($payment&&($other||$urgent))
            return ['risk','Geänderte Zahlungsdaten oder Gutscheinforderung mit Zeitdruck oder abweichender Antwortadresse.'];

        $account=preg_match('~online[ -]?banking|geschäftskonto|bankkonto|ihr(?:em?|en)? konto\b|kontozugang|postfach|passwort|kennwort|your account|password|photo[ -]?tan|securego|kundenkonto~u',$text);
        $action=preg_match('~aktualisier|bestätig|verifizier|einschränk|eingeschränkt|gesperrt|sperrung|entsperr|abgelaufen|deaktivier|anmelden|legitimier|validier|verify|suspended|expires|update your~u',$text);
        if($account&&$action){
            $links=self::links($raw,$text);
            $identity=preg_replace('/[^a-z0-9]/','',strtolower(($mail['from']??'').' '.$text));
            foreach(self::BRANDS as $brand=>$roots){
                if(!str_contains($identity,$brand)||self::under($host,$roots))continue;
                foreach($links as $target){
                    if(!self::under((string)$target,$roots)&&(!self::under((string)$target,[$host])||str_contains(str_replace('-','',$host),$brand)))
                        return ['risk','Die Nachricht fordert eine Kontoprüfung. Absender und verlinkte Seite passen nicht zum genannten Anbieter.'];
                }
            }
            if($links&&($other||$urgent||preg_match('~gesperrt|sperrung|eingeschränkt|deaktivier|suspended~u',$text))){
                foreach($links as $target)if(!self::under((string)$target,[$host]))
                    return ['risk','Die Nachricht fordert eine Kontoaktion über eine fremde Internetadresse und setzt unter Druck oder lenkt Antworten um.'];
            }
        }
        if($sender!==''&&($rules[hash('sha256',$sender)]??0)>time())
            return ['spam','Diese Absenderadresse wurde in diesem Postfach als Spam gemeldet.'];
        if(preg_match('~(?:garantiert[e]? (?:rendite|gewinne)|risikofrei verdienen|passives einkommen|guaranteed returns|online[ -]?casino|jackpot|krypto[ -]?gewinn|crypto profits?)~u',$text)
            &&preg_match('~bonus|registrier|auszahlung|einzahlung|investier|claim now|gratis|jetzt sichern|https?://~u',$text))
            return ['spam','Werbung mit Gewinnversprechen oder Glücksspielangebot.'];
        $head=preg_split('/\r?\n\r?\n/',substr($raw,0,65536),2)[0];
        if(preg_match('/^X-Spam(?:-Flag|-Status)?:[ \t]*yes\b/im',$head))
            return ['spam','Die Nachricht ist im Mailkopf als Spam gekennzeichnet.'];
        if(preg_match('~(?:^|\s)\*{2,}\s*spam\s*\*{2,}~i',$mail['subject']??''))
            return ['spam','Die Nachricht trägt im Betreff eine Spam-Markierung.'];
        return ['active',''];
    }

    /** One encrypted, size-limited set per club and mailbox. No positive allow-list. */
    public static function rules(\PDO $db,SecretBox $box,string $club,string $account,string $binding,bool $lock=false):array
    {
        $purpose='guard-'.$account;
        $cipher=Db::run($db,'SELECT ciphertext FROM native_private_settings WHERE club_id=? AND purpose=?'.($lock?' FOR UPDATE':''),[$club,$purpose])->fetchColumn();
        if(!$cipher)return [];
        $data=$box->open($purpose.':'.$club,$cipher);
        if(($data['binding']??null)!==$binding)return [];
        $now=time();
        return array_filter($data['rules'],static fn($expires)=>$expires>$now);
    }

    public static function feedback(\PDO $db,SecretBox $box,array $actor,string $account,array $row,bool $spam):void
    {
        $sender=self::sender($row['envelope']);
        if($sender==='')return;
        $club=$actor['club_id'];$purpose='guard-'.$account;
        $rules=self::rules($db,$box,$club,$account,$row['binding'],true);
        $key=hash('sha256',$sender);
        unset($rules[$key]);
        if($spam)$rules[$key]=time()+90*86400;
        $data=['binding'=>$row['binding'],'rules'=>array_slice($rules,-128,null,true)];
        Db::run($db,'INSERT INTO native_private_settings(club_id,purpose,version,ciphertext,updated_by) VALUES(?,?,1,?,?) ON DUPLICATE KEY UPDATE version=version+1,ciphertext=VALUES(ciphertext),updated_by=VALUES(updated_by)',
            [$club,$purpose,$box->seal($purpose.':'.$club,$data),$actor['id']]);
    }
}
