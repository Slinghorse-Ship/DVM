<?php declare(strict_types=1);
namespace Kulturhus\Native\Pos;

use Kulturhus\Native\Communication\Mail\Mime;
use Kulturhus\Native\Shared\Db;
use Kulturhus\Verein\Database;
use PDO;

/** Mail can only supply evidence. The invoice reader owns the mailbox cursor and the original MIME bytes. */
final class ReportMail
{
    private function __construct(private Desk $desk,private array $cfg){}

    public static function mailbox(Desk $d):string
    {
        $r=Db::run($d->db,'SELECT mailbox_key,config FROM invoice_mailboxes WHERE club_id=?',[$d->club])->fetch();
        return $r&&!empty(json_decode($r['config'],true)['enabled'])?$r['mailbox_key']:'';
    }

    public static function connect(PDO $db,string $actor,string $club,string $mailbox):?self
    {
        if($mailbox===''||!Database::tableExists($db,'pos_mail_reports'))return null;
        $cfg=Db::run($db,"SELECT * FROM pos_preferences WHERE club_id=? AND mode='sumup' AND report_mailbox=?",[$club,$mailbox])->fetch();
        if(!$cfg)return null;
        try{$desk=new Desk($db,new Register($db,$actor));}
        catch(\DomainException){return null;}
        return $desk->club===$club?new self($desk,$cfg):null;
    }

    /** Sender and filename are filters, never proof of payment or authenticity. */
    public function candidate(array $headers,string $name):bool
    {
        if(!preg_match('/\.(?:zip|csv|pdf)$/iD',$name))return false;
        $sender=strtolower(trim($headers['from']??''));
        if(preg_match('/^[^<>]*<([^<>\s]+)>$/D',$sender,$m))$sender=$m[1];
        if(!filter_var($sender,FILTER_VALIDATE_EMAIL))return false;
        $direct=preg_match('/@(?:[a-z0-9-]+\.)*sumup\.(?:com|de)$/D',$sender);
        if(!$direct&&$this->cfg['report_forward']!==$sender)return false;
        $label=str_replace(['_', '-'],' ',$name.' '.($headers['subject']??''));
        if(!$direct&&!preg_match('/\bsumup\b/i',$label))return false;
        if(preg_match('/(?:rechnung|invoice|gebührenrechnung)/iu',$name))return false;
        return (bool)preg_match('/(?:tagesabschluss|z\s*(?:bericht|report)|kassenabschluss|dsfinv|cashpointclosing|end\s*of\s*day|auszahlung|payout|steuerexport)/iu',$label);
    }

    /** Called in the same transaction that stores the original. No file parsing while locked. */
    public function enqueue(string $uid,array $file):void
    {
        $d=$this->desk;
        // On concurrent reconfiguration abort the fetch. Never advance past an unqueued report.
        try{$cfg=$d->current((int)$this->cfg['version']);}
        catch(\DomainException $e){throw new \RuntimeException('Kassenweg erneut prüfen.',0,$e);}
        $hash=hash('sha256',$file['bytes']);
        Db::run($d->db,"INSERT INTO pos_mail_reports VALUES(?,?,?,?,?,?,'pending','[]',UTC_TIMESTAMP())
            ON DUPLICATE KEY UPDATE fingerprint=VALUES(fingerprint)",
            [$d->club,$cfg['merchant'],$cfg['report_mailbox'],$uid,$hash,mb_substr($file['name'],0,240)]);
    }

    private function bytes(array $job):string
    {
        $d=$this->desk;
        $source=Db::run($d->db,'SELECT sha256,bytes FROM invoice_mail_originals WHERE club_id=? AND mailbox_key=? AND message_uid=?',
            [$d->club,$job['mailbox_key'],$job['message_uid']])->fetch();
        if(!$source||!hash_equals($source['sha256'],hash('sha256',$source['bytes'])))
            throw new \DomainException('Originalmail prüfen.');
        foreach(Mime::attachments($source['bytes'])as$file){
            if(hash_equals($job['fingerprint'],$file['sha256']))return $file['bytes'];
        }
        throw new \DomainException('Originalanhang prüfen.');
    }

    public function process():array
    {
        $d=$this->desk;$cfg=$this->cfg;
        $result=['assigned'=>0,'review'=>0];
        $key=[$d->club,$cfg['merchant'],$cfg['report_mailbox']];
        $jobs=Db::run($d->db,"SELECT mailbox_key,message_uid,fingerprint FROM pos_mail_reports
            WHERE club_id=? AND merchant=? AND mailbox_key=? AND state='pending' ORDER BY created_at,message_uid LIMIT 4",$key)->fetchAll();
        if(!$jobs)return $result;
        $version=(int)$cfg['version'];
        $start=time();
        foreach($jobs as$job){
            if(time()-$start>20)break;
            if(self::mailbox($d)!==$cfg['report_mailbox']||$d->account($rev)['merchant_code']!==$cfg['merchant']||$rev!==(int)$cfg['revision'])
                throw new \DomainException('Postfach und SumUp-Verbindung erneut bestätigen.');
            $days=[];
            try{
                $bytes=$this->bytes($job);
                $days=array_keys((new Reports($d))->batch($version,$bytes));
            }catch(\DomainException|\InvalidArgumentException|\JsonException){
                // Keep the original and a visible review item. Do not retry unknown layouts indefinitely.
            }
            $state=$days?'assigned':'review';
            $result[$state]+=Db::run($d->db,"UPDATE pos_mail_reports SET state=?,days=?
                WHERE club_id=? AND merchant=? AND mailbox_key=? AND message_uid=? AND fingerprint=? AND state='pending'",
                [$state,json_encode($days,JSON_THROW_ON_ERROR),...$key,$job['message_uid'],$job['fingerprint']])->rowCount();
        }
        return $result;
    }
}
