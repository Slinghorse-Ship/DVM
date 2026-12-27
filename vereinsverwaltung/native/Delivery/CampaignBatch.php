<?php declare(strict_types=1);
namespace Kulturhus\Native\Delivery;

use Kulturhus\Native\Shared\{Access,Db,SecretBox};
use Kulturhus\Native\Integration\ManagerAccess;
use Kulturhus\Verein\Infrastructure\Database\PreparedQueries;
use PDO;

/** One locked newsletter edition. Job, link and exact original commit together. */
final class CampaignBatch
{
    private array $actor;
    private array $jobs=[];
    private array $links=[];
    private array $sources=[];
    private int $bytes=0;

    public function __construct(
        private PDO $db,private SecretBox $box,private Access $access,private array $item,private string $due
    ) {
        if (!$db->inTransaction()) throw new \LogicException('Versand benötigt eine Transaktion.');
        $this->actor=$access->require('newsletter','publish');
        if ($this->actor['club_id']!==$item['club_id']) throw new \DomainException('Falscher Verein.');
        $version=Db::run($db,"SELECT version FROM khn_newsletter_items
            WHERE club_id=? AND id=? AND status IN ('approved','scheduled') FOR SHARE",
            [$item['club_id'],$item['id']])->fetchColumn();
        if ($version===false || (int)$version!==$item['version']) throw new \DomainException('Aktuelle Ausgabe benötigt Freigabe.');
    }

    public function add(string $key,string $tokenHash,array $message):string
    {
        $club=$this->item['club_id'];
        $id=bin2hex(random_bytes(16));
        $cipher=$this->box->seal("job:$club:$id",$message);
        // Keep only a small group of encrypted bodies in PHP. A large individual
        // attachment travels alone, while its short references remain grouped.
        if ($this->bytes+strlen($cipher)>64*1024 || count($this->jobs)>=25) $this->flushJobs();
        $this->bytes+=strlen($cipher);
        $authority=$this->access instanceof ManagerAccess?'manager':'native';
        $this->jobs[]=[$id,$club,$key,'campaign',$this->actor['id'],$authority,'publish',$this->due,'pending',$cipher,
            NewsletterRecipients::key($this->box,$club,$message['subscriber'])];
        array_push($this->links,$tokenHash,$club,$message['subscriber']);
        $this->sources[]=[$id,$club,'newsletter',$this->item['id'],$this->item['version']];
        return $id;
    }

    private function flushJobs():void
    {
        if (!$this->jobs) return;
        PreparedQueries::insertRows($this->db,'INSERT INTO native_delivery_jobs
            (id,club_id,dedupe,kind,actor_id,authority,capability,due_at,status,ciphertext,recipient_key)',$this->jobs);
        $this->jobs=[];
        $this->bytes=0;
    }

    public function flush():void
    {
        if (!$this->sources) return;
        $this->flushJobs();
        $values=implode(',',array_fill(0,count($this->sources),"(?,?,?,'unsubscribe',UTC_TIMESTAMP())"));
        Db::run($this->db,"INSERT INTO khn_newsletter_tokens(token_hash,club_id,subscriber_id,kind,created_at)
            VALUES $values",$this->links);
        PreparedQueries::insertRows($this->db,'INSERT INTO native_delivery_sources
            (job_id,club_id,module,item_id,item_version)',$this->sources);
        $this->links=$this->sources=[];
    }
}
