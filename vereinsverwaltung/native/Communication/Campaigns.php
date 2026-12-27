<?php declare(strict_types=1);
namespace Kulturhus\Native\Communication;
use PDO;
use Kulturhus\Native\Shared\{Access, Db, Identity, SecretBox, MailDesign};
use Kulturhus\Native\Delivery\Outbox;
final class Campaigns
{
    public function __construct(
        private PDO $db,
        private Access $access,
        private SecretBox $box,
        private ?string $mediaRoot = null,
    ) {}
    public function viewLink(string $id, bool $test = false): string
    {
        $item = (new Workspace($this->db, $this->access, "newsletter"))->get(
            $id,
        );
        $this->access->require("newsletter", $test ? "edit" : "publish");
        if (
            !$test &&
            !in_array($item["status"], ["approved", "scheduled"], true)
        ) {
            throw new \DomainException(
                "Browseransicht benötigt eine Freigabe.",
            );
        }
        $origin = Identity::forClub($this->db, $this->access->club())["origin"];
        if ($origin === "") {
            throw new \DomainException("Vereinsdomain fehlt.");
        }
        $token = bin2hex(random_bytes(32));
        $item["_media_usage"] = ImageUsage::item($this->db, $this->access->club(), $item, "newsletter");
        $item["_identity"] = Identity::forClub(
            $this->db,
            $this->access->club(),
        );
        if ($this->mediaRoot !== null) {
            $item = (new Assets(
                $this->db,
                $this->access,
                $this->mediaRoot,
            ))->freeze($item, $test);
        } elseif (
            $item["_identity"]["logo_id"] !== "" ||
            array_filter(
                $item["blocks"],
                static fn($b) => $b["type"] === "image",
            )
        ) {
            throw new \DomainException(
                "Bildspeicher für diese Ausgabe erforderlich.",
            );
        }
        $brand=$item['_identity'];if($brand['logo_id']!=='')$brand['logo_url']=$item['_image_urls'][$brand['logo_id']]??'';
        $item['_mail_design']=MailDesign::brand($brand);
        Db::run(
            $this->db,
            "INSERT INTO native_campaign_views(token_hash,club_id,item_id,item_version,snapshot_json,expires_at,is_test,created_at) VALUES(?,?,?,?,?,?,?,UTC_TIMESTAMP())",
            [
                hash("sha256", $token),
                $this->access->club(),
                $id,
                $item["version"],
                json_encode($item, JSON_THROW_ON_ERROR),
                $test ? gmdate("Y-m-d H:i:s", time() + 7 * 86400) : null,
                (int) $test,
            ],
        );
        return $origin . "/newsletter/ausgabe/?token=" . $token;
    }
    public static function publicView(
        PDO $db,
        string $club,
        string $token,
    ): ?array {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return null;
        }
        $r = Db::run(
            $db,
            "SELECT snapshot_json,is_test FROM native_campaign_views WHERE club_id=? AND token_hash=? AND (expires_at IS NULL OR expires_at>UTC_TIMESTAMP())",
            [$club, hash("sha256", $token)],
        )->fetch();
        return $r
            ? [
                "item" => json_decode(
                    $r["snapshot_json"],
                    true,
                    64,
                    JSON_THROW_ON_ERROR,
                ),
                "test" => (bool) $r["is_test"],
            ]
            : null;
    }
    /** A single edition owns the plan and all its delivery jobs. No club-wide writer lock. */
    public function schedule(string $id,string $at,int $version):int
    {
        $due=Content::time($at);
        return Db::rowLocked($this->db,function()use($id,$at,$version,$due):int{
            $work=new Workspace($this->db,$this->access,'newsletter',$this->mediaRoot);
            $work->schedule($id,$at,$version);
            $jobs=$this->queueLocked($id,$due,null);
            if (!$jobs) throw new \DomainException('Für diese Zielgruppe sind noch keine bestätigten Empfänger vorhanden.');
            return count($jobs);
        });
    }

    private function scheduledRecipients(array $item,string $due):?array
    {
        if ($item['status']!=='scheduled') return null;
        $row=Db::run($this->db,"SELECT JSON_EXTRACT(payload,'$.recipient_ids') AS recipients
            FROM khn_newsletter_jobs WHERE club_id=? AND item_id=? AND item_version=? AND due_at=?
            AND status IN ('pending','ready') FOR SHARE",[$item['club_id'],$item['id'],$item['version'],$due])->fetchColumn();
        $ids=is_string($row)?json_decode($row,true,8,JSON_THROW_ON_ERROR):null;
        if (!is_array($ids)||!array_is_list($ids)) throw new \DomainException('Versandauswahl erneut prüfen.');
        foreach ($ids as $id) Content::id($id);
        return $ids;
    }

    public function queue(
        string $id,
        string $due,
        ?string $testEmail = null,
    ): array {
        return Db::atomic($this->db,fn()=>$this->queueLocked($id,$due,$testEmail));
    }

    private function queueLocked(string $id,string $due,?string $testEmail):array
    {
        $item = (new Workspace($this->db, $this->access, "newsletter"))->get(
            $id,true,
        );
        $actor=$this->access->require(
            "newsletter",
            $testEmail === null ? "publish" : "edit",
        );
        if (
            $testEmail === null &&
            (!in_array($item["status"], ["approved", "scheduled"], true) ||
                empty($item["approved_by"]))
        ) {
            throw new \DomainException("Aktuelle Ausgabe benötigt Freigabe.");
        }
        $club=$actor['club_id'];
        if ($item['club_id']!==$club) throw new \DomainException('Falscher Verein.');
        $digest = Digests\Plans::edition($this->db, $club, $id);
        if ($testEmail === null && $digest) {
            Digests\Plans::guard($this->db, $club, $digest);
            $at = \DateTimeImmutable::createFromFormat(
                "!Y-m-d H:i:s",
                $due,
                new \DateTimeZone("UTC"),
            );
            if (
                !$at ||
                $at->format("Y-m-d H:i:s") !== $due ||
                $at < new \DateTimeImmutable($digest["schedule"]["send_at"]) ||
                $at > new \DateTimeImmutable($digest["schedule"]["deadline"])
            ) {
                throw new \DomainException(
                    "Diese Periodenausgabe nur im angezeigten Versandfenster einplanen.",
                );
            }
        }
        $identity = Identity::forClub($this->db, $club);
        $origin = $identity["origin"];
        if ($origin === "") {
            throw new \DomainException("Vereinsdomain fehlt.");
        }
        if ($testEmail!==null) {
            $email=Content::email($testEmail);
            if ($item['document_attachments']??[]) {
                // The edition is locked. A repeated test must not create orphaned mail copies.
                $hash=hash('sha256','test:'.$id.':'.$item['version'].':'.$email);
                $previous=Db::run($this->db,"SELECT id FROM native_delivery_jobs
                    WHERE club_id=? AND kind='test' AND dedupe=? FOR SHARE",[$club,$hash])->fetchColumn();
                if ($previous!==false) return [$previous];
            }
            $render=$this->renderer($item,$digest,$email);
            return [(new Outbox($this->db,$this->box))->enqueue(
                $club,'test',$id.':'.$item['version'].':'.$email,$render(['email'=>$email],''),$due,$this->access,'edit'
            )];
        }

        $subscribers=new Subscribers($this->db,$this->access);
        $jobs=[];
        $render=$batch=null;
        $selection=$this->scheduledRecipients($item,$due);
        foreach ($subscribers->campaignPages($club,$item['audience'],$selection) as $rows) {
            $keys=[];
            foreach ($rows as $row) {
                $keys[$row['id']]=hash('sha256','campaign:'.$id.':'.$item['version'].':'.$row['id']);
            }
            $marks=implode(',',array_fill(0,count($keys),'?'));
            // The locked edition serializes two scheduling attempts. Keep every accepted original,
            // including sent, uncertain and cancelled jobs, without issuing unused unsubscribe links.
            $existing=Db::run($this->db,"SELECT dedupe,id FROM native_delivery_jobs
                WHERE club_id=? AND kind='campaign' AND dedupe IN ($marks) FOR SHARE",
                [$club,...array_values($keys)])->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach ($rows as $row) {
                $key=$keys[$row['id']];
                if (isset($existing[$key])) {
                    $jobs[]=$existing[$key];
                    continue;
                }
                $batch??=new \Kulturhus\Native\Delivery\CampaignBatch($this->db,$this->box,$this->access,$item,$due);
                $render??=$this->renderer($item,$digest,null);
                $token=bin2hex(random_bytes(32));
                $message=$render($row,$origin.'/newsletter/abmelden/?token='.$token);
                $jobs[]=$batch->add($key,hash('sha256',$token),$message);
            }
            $batch?->flush();
        }
        // Recheck the session after rendering large editions, before committing any jobs.
        if ($jobs) {
            foreach (['publish','manage'] as $right) {
                if ($this->access->require('newsletter',$right)['club_id']!==$club) throw new \DomainException('Falscher Verein.');
            }
        }
        return $jobs;
    }

    /** Freeze one original only when a new message is actually needed. */
    private function renderer(array $item,?array $digest,?string $testEmail):\Closure
    {
        $club=$item['club_id'];
        $id=$item['id'];
        $link = $this->viewLink($id, $testEmail !== null);
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        $snapshot = self::publicView($this->db, $club, $query["token"])["item"];
        if(($snapshot['id']??null)!==$item['id']||(int)($snapshot['version']??0)!==(int)$item['version'])throw new \DomainException('Newsletterausgabe inzwischen geändert. Erneut öffnen.');
        $viewHash=hash('sha256',$query['token']);
        $snapshotHash=Db::run($this->db,'SELECT SHA2(snapshot_json,256) FROM native_campaign_views WHERE club_id=? AND token_hash=?',[$club,$viewHash])->fetchColumn();
        if(!is_string($snapshotHash)||!preg_match('/\A[a-f0-9]{64}\z/D',$snapshotHash))throw new \DomainException('Ursprüngliche Newsletterfassung prüfen.');
        $snapshot["browser_url"] = $link;
        $documents=($item['document_attachments']??[])?(new DocumentAttachments($this->db,$this->access,$this->mediaRoot??throw new \DomainException('PDF-Speicher fehlt.')))->freeze($item['document_attachments'],$testEmail!==null):[];
        if ($documents) $documents=(new EditionPdfs($this->db,$this->box))->store($club,$viewHash,$documents);
        $preview=Content::preview($snapshot);
        $designed=isset($snapshot['_mail_design'])?Content::preview($snapshot,null,false,false):null;
        return static function(array $recipient,string $unsubscribe) use (
            $item,$digest,$testEmail,$id,$link,$viewHash,$snapshotHash,$snapshot,$documents,$preview,$designed
        ):array {
            $body=$preview;
            $body .=
                '<p><a href="' .
                htmlspecialchars($link, ENT_QUOTES) .
                '">Im Browser lesen</a></p>';
            if ($unsubscribe !== "") {
                $body .=
                    '<p><a href="' .
                    htmlspecialchars($unsubscribe, ENT_QUOTES) .
                    '">Newsletter abmelden</a></p>';
            } else {
                $body =
                    "<p>TESTVORSCHAU · keine wirksame Abmeldung</p>" . $body;
            }
            $plainBody=$body;
            if($designed!==null)$body=MailDesign::newsletter($snapshot,$designed,$link,$unsubscribe,$testEmail!==null);
            $p = [
                'newsletter_original'=>['item'=>$id,'version'=>(int)$item['version'],'view_hash'=>$viewHash,'snapshot_sha256'=>$snapshotHash],
                "to" => $recipient["email"],
                "subject" =>
                    ($testEmail !== null ? "[Test] " : "") . $item["title"],
                "html" => $body,
                "text" => strip_tags(
                    str_replace(["</p>", "<br>"], "\n", $plainBody),
                ),
                "media_usage" => $snapshot["_media_usage"],
                "headers" =>
                    $unsubscribe !== ""
                        ? [
                            "List-Unsubscribe" => "<" . $unsubscribe . ">",
                            "List-Unsubscribe-Post" =>
                                "List-Unsubscribe=One-Click",
                        ]
                        : [],
            ];
            if(!empty($snapshot['_mail_design']['logo_png']))$p['logo_png']=$snapshot['_mail_design']['logo_png'];
            // A non-list marker makes an older MIME builder stop instead of silently omitting PDFs.
            if ($documents) $p['document_attachments']=['archive_v1'=>$documents];
            if ($testEmail === null && $digest) {
                $p["digest"] = [
                    "item_id" => $id,
                    "period_key" => $digest["period_key"],
                    "events" => Digests\Announcements::selected(
                        $digest,
                        $snapshot["blocks"],
                    ),
                ];
            }
            if ($testEmail === null) {
                $p += [
                    "subscriber" => $recipient["id"],
                    "audience" => $item["audience"],
                    "approval" => [
                        "actor" => $item["approved_by"],
                        "authority" => $item["approved_authority"] ?? "native",
                        "item" => $id,
                        "version" => $item["version"],
                    ],
                ];
            }
            return $p;
        };
    }

    public function remind(string $subscriber): string
    {
        return (new ConfirmationReminders(
            $this->db,
            $this->access,
            $this->box,
        ))->queue($subscriber);
    }
    public function planDigest(
        string $period,
        bool $paused = false,
        int $version = 0,
        int $prepareDays = 7,
        int $sendHour = 10,
    ): void {
        (new Digests\Plans($this->db, $this->access))->save(
            $period,
            $paused,
            $version,
            $prepareDays,
            $sendHour,
        );
    }
    public static function runDigests(
        PDO $db,
        SecretBox $box,
        ?\DateTimeImmutable $now = null,
        ?string $club = null,
    ): array {
        return Digests\Planner::run($db, $now, $club);
    }
}
