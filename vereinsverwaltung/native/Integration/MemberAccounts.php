<?php declare(strict_types=1);
namespace Kulturhus\Native\Integration;

use PDO;
use DomainException;
use Kulturhus\Verein\Infrastructure\Database\{MemberAccessQueue, WelcomeQueue};
use Kulturhus\Native\Auth\Service;
use Kulturhus\Native\Shared\{Db, SecretBox, Identity};
use Kulturhus\Verein\{Permissions, BoardAccess, MemberLoginNames};
require_once dirname(__DIR__, 2) . "/src/autoload.php";

/** Original manual/admission requests, native credentials and personal family bindings. */
final class MemberAccounts
{
    public function __construct(
        private PDO $db,
        private Service $auth,
        private SecretBox $box,
    ) {}

    private function request(string $club, string $contact, bool $worker): array
    {
        $lock = $worker ? " FOR UPDATE NOWAIT" : " FOR UPDATE";
        $row = Db::run(
            $this->db,
            "SELECT requested_by,application_id,email,mail_status FROM manual_member_accounts WHERE club_id=? AND contact_id=?" .
                $lock,
            [$club, $contact],
        )->fetch();
        if (!$row) {
            throw new DomainException("Gespeicherter Zugangsauftrag fehlt.");
        }
        $actor = Permissions::actor($this->db, $row["requested_by"]);
        if ($actor["club_id"] !== $club) {
            throw new DomainException("Vereinsbindung geändert.");
        }
        if ($actor["members_access"] !== "write") {
            BoardAccess::require($this->db, $actor["id"]);
            if (
                !$row["application_id"] ||
                !Db::run(
                    $this->db,
                    "SELECT 1 FROM membership_applications WHERE club_id=? AND id=? AND contact_id=? AND reviewed_by=? AND status='accepted'" .
                        ($worker ? " FOR SHARE NOWAIT" : " FOR SHARE"),
                    [$club, $row["application_id"], $contact, $actor["id"]],
                )->fetchColumn()
            ) {
                throw new DomainException("Aufnahme nicht mehr gültig.");
            }
        }
        $person = Db::run(
            $this->db,
            "SELECT name,email,version FROM contacts WHERE club_id=? AND id=? AND kind='person' AND archived_at IS NULL" .
                $lock,
            [$club, $contact],
        )->fetch();
        if (
            !$person ||
            !filter_var($person["email"], FILTER_VALIDATE_EMAIL) ||
            strcasecmp(trim($person["email"]), trim($row["email"])) !== 0 ||
            !Db::run(
                $this->db,
                "SELECT 1 FROM memberships WHERE club_id=? AND contact_id=? AND status IN ('aktiv','passiv') AND ends_on IS NULL" .
                    ($worker ? " FOR SHARE NOWAIT" : " FOR SHARE"),
                [$club, $contact],
            )->fetchColumn()
        ) {
            throw new DomainException(
                "Persönliche Mitgliedschaft oder Adresse inzwischen geändert.",
            );
        }
        return $row + ["person" => $person];
    }

    private function linked(string $club, string $contact, bool $worker): ?array
    {
        $rows = Db::run(
            $this->db,
            "SELECT au.id,au.email,au.actor_id,au.login_name,au.verified,au.suspended,au.active,
                    a.active AS manager_active,u.active AS native_active
             FROM actors a JOIN native_manager_identities i ON i.manager_club_id=a.club_id AND i.manager_actor_id=a.id JOIN native_users u ON u.id=i.native_id JOIN native_auth_accounts au ON au.actor_id=u.id WHERE a.club_id=? AND a.contact_id=?" .
                ($worker ? " FOR UPDATE NOWAIT" : " FOR UPDATE"),
            [$club, $contact],
        )->fetchAll();
        if (count($rows) > 1) {
            throw new DomainException(
                "Mehrere persönliche Kontobindungen prüfen.",
            );
        }
        $row = $rows[0] ?? null;
        if (
            $row &&
            ($row["suspended"] || !$row["manager_active"] ||
                !$row["native_active"] ||
                ($row["verified"] && !$row["active"]))
        ) {
            throw new DomainException(
                "Gesperrter Zugang wird nicht reaktiviert.",
            );
        }
        return $row;
    }

    private function checkSharedAddress(
        string $club,
        string $contact,
        string $email,
        bool $worker,
    ): void {
        $others = Db::run(
            $this->db,
            "SELECT au.login_name,i.manager_club_id,a.contact_id,a.active,relative.family_id shared_family
               FROM native_auth_accounts au
               JOIN native_users u ON u.id=au.actor_id
               LEFT JOIN native_manager_identities i ON i.native_id=u.id
               LEFT JOIN actors a ON a.id=i.manager_actor_id AND a.club_id=i.manager_club_id
               LEFT JOIN member_family_people own ON own.club_id=a.club_id AND own.club_id=? AND own.contact_id=?
               LEFT JOIN member_family_people relative ON relative.club_id=own.club_id
                 AND relative.contact_id=a.contact_id AND relative.family_id=own.family_id
               WHERE au.email=?" . ($worker ? " FOR SHARE NOWAIT" : " FOR SHARE"),
            [$club, $contact, strtolower(trim($email))],
        )->fetchAll();
        foreach ($others as $other) {
            if (
                $other["manager_club_id"] === $club &&
                $other["contact_id"] === $contact
            ) {
                continue;
            }
            if (
                $other["manager_club_id"] !== $club ||
                !$other["active"] ||
                !$other["login_name"] ||
                $other["shared_family"] === null
            ) {
                throw new DomainException(
                    "Bestehendes E-Mail-Konto ausdrücklich zuordnen; nur bestätigte Familienzugehörigkeit erlaubt eine gemeinsame Adresse.",
                );
            }
        }
    }

    public function prepare(string $club, string $contact): array
    {
        return Db::atomic($this->db, $this->preparation($club, $contact, false));
    }

    /** Null means the access request is still in use. The welcome worker
     * owns its own review state for invalid admissions. */
    public function prepareWelcome(string $club, string $contact, string $application): ?array
    {
        if ($this->db->inTransaction()) {
            throw new DomainException("Zugangsaufträge benötigen eine eigene Transaktion.");
        }
        return $this->runStep($club, $contact, $this->preparation($club, $contact, true, $application));
    }

    private function preparation(string $club, string $contact, bool $worker, ?string $application = null): \Closure
    {
        return function () use ($club, $contact, $worker, $application): array {
            $request = $this->request($club, $contact, $worker);
            if ($application !== null) {
                // Check the invitation and its intended recipient with the same
                // locked request as the account, even after a profile edit.
                $email = Db::run(
                    $this->db,
                    "SELECT w.email FROM membership_applications a
                     JOIN membership_welcome w ON w.club_id=a.club_id AND w.application_id=a.id AND w.contact_id=a.contact_id
                     WHERE a.club_id=? AND a.id=? AND a.contact_id=? AND a.status='accepted'
                       AND w.welcome_status='preparing' FOR SHARE NOWAIT",
                    [$club, $application, $contact],
                )->fetchColumn();
                if ($request["application_id"] !== $application || !is_string($email)
                    || strcasecmp(trim($request["email"]), trim($email)) !== 0) {
                    throw new DomainException("Originaler Aufnahmeauftrag fehlt.");
                }
            }
            $account = $this->linked($club, $contact, $worker);
            $old = Db::run(
                $this->db,
                "SELECT * FROM native_member_onboarding WHERE club_id=? AND contact_id=? FOR UPDATE" . ($worker ? " NOWAIT" : ""),
                [$club, $contact],
            )->fetch();
            if ($old && (!$account || $account["id"] !== $old["account_id"])) {
                throw new DomainException(
                    "Originale Kontobindung inzwischen geändert.",
                );
            }
            if (
                $account &&
                strcasecmp($account["email"], $request["email"]) !== 0
            ) {
                throw new DomainException(
                    "Kontoadresse und aktuelles Profil ausdrücklich abgleichen.",
                );
            }
            if (
                $old &&
                !$account["verified"] &&
                (int) $old["expires_at"] <= time() &&
                in_array(
                    $request["mail_status"],
                    ["sending", "sent", "uncertain"],
                    true,
                )
            ) {
                throw new DomainException(
                    "Abgelaufene bereits versendete Einladung ausdrücklich erneuern.",
                );
            }
            if (
                $old &&
                ($account["verified"] ||
                    ((int) $old["expires_at"] > time() &&
                        ($old["invite_cipher"] !== null ||
                            in_array(
                                $request["mail_status"],
                                ["sending", "sent", "uncertain", "disabled"],
                                true,
                            ))))
            ) {
                if (!$account["verified"]) {
                    $this->checkSharedAddress(
                        $club,
                        $contact,
                        $request["email"],
                        $worker,
                    );
                }
                Db::run(
                    $this->db,
                    "UPDATE manual_member_accounts SET state='ready',username=? WHERE club_id=? AND contact_id=?",
                    [$old["username"], $club, $contact],
                );
                return $this->result($old, $account);
            }
            if (!$account) {
                $this->checkSharedAddress($club, $contact, $request["email"], $worker);
                if (
                    Db::run(
                        $this->db,
                        "SELECT 1 FROM actors a JOIN processwire_identities p ON p.actor_id=a.id WHERE a.club_id=? AND a.contact_id=? FOR SHARE" . ($worker ? " NOWAIT" : ""),
                        [$club, $contact],
                    )->fetchColumn()
                ) {
                    throw new DomainException(
                        "Vorhandene ältere Kontobindung ausdrücklich übernehmen.",
                    );
                }
                $actor =
                    "member-" .
                    substr(hash("sha256", $club . "\0" . $contact), 0, 56);
                $native = ManagerBridge::actorKey($actor, $club);
                if (
                    Db::run(
                        $this->db,
                        "SELECT 1 FROM actors WHERE id=? FOR UPDATE" . ($worker ? " NOWAIT" : ""),
                        [$actor],
                    )->fetchColumn()
                ) {
                    throw new DomainException(
                        "Vorhandene Personenbindung prüfen.",
                    );
                }
                Db::run(
                    $this->db,
                    "INSERT INTO actors(id,club_id,role,contact_id,is_superuser) VALUES(?,?,'member',?,0)",
                    [$actor, $club, $contact],
                );
                Db::run(
                    $this->db,
                    "INSERT INTO native_users(id,club_id,name,active) VALUES(?,?,?,1)",
                    [
                        $native,
                        ManagerBridge::clubKey($club),
                        $request["person"]["name"],
                    ],
                );
                Db::run(
                    $this->db,
                    "INSERT INTO native_manager_identities VALUES(?,?,?)",
                    [$native, $actor, $club],
                );
            } else {
                $native = $account["actor_id"];
            }
            $username =
                $old["username"] ??
                ($account["login_name"] ??
                    MemberLoginNames::fromName($request["person"]["name"]) .
                        "-" .
                        substr(hash("sha256", $club . "\0" . $contact), 0, 8));
            $cipher = null;
            $expires = null;
            if (!$account || !$account["verified"]) {
                $this->checkSharedAddress($club, $contact, $request["email"], $worker);
                $invite = $this->auth->createInvitation(
                    new MemberInvitationAccess($this->db, $club, $contact),
                    $native,
                    $request["email"],
                    172800,
                    $username,
                );
                $account = $invite["account"];
                $expires = $invite["expires_at"];
                $cipher = $this->box->seal(
                    "member-invite:" . $club . ":" . $contact,
                    ["token" => $invite["token"]],
                );
            }
            Db::run(
                $this->db,
                "INSERT INTO native_member_onboarding VALUES(?,?,?,?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE invite_cipher=VALUES(invite_cipher),expires_at=VALUES(expires_at)",
                [
                    $club,
                    $contact,
                    $account["id"],
                    $username,
                    strtolower(trim($request["email"])),
                    $cipher,
                    $expires,
                ],
            );
            Db::run(
                $this->db,
                "UPDATE manual_member_accounts SET state='ready',username=? WHERE club_id=? AND contact_id=?",
                [$username, $club, $contact],
            );
            Db::run(
                $this->db,
                "INSERT INTO audit_events(club_id,actor_id,action,object_id,object_version,happened_at) VALUES(?,?,?,?,?,?)",
                [
                    $club,
                    $request["requested_by"],
                    "identity.native.member.prepared",
                    $contact,
                    (int) $request["person"]["version"],
                    gmdate("c"),
                ],
            );
            return $this->result(
                Db::run(
                    $this->db,
                    "SELECT * FROM native_member_onboarding WHERE club_id=? AND contact_id=?",
                    [$club, $contact],
                )->fetch(),
                $account,
            );
        };
    }

    private function result(array $row, array $account): array
    {
        $result = [
            "account_id" => $row["account_id"],
            "username" => $row["username"],
            "created" => !$account["verified"],
            "password_change_required" => false,
        ];
        if (!$account["verified"] && $row["invite_cipher"] !== null) {
            $result["setup_token"] = $this->box->open(
                "member-invite:" . $row["club_id"] . ":" . $row["contact_id"],
                $row["invite_cipher"],
            )["token"];
        }
        return $result;
    }

    public function acknowledge(string $club, string $contact): void
    {
        Db::run(
            $this->db,
            "UPDATE native_member_onboarding SET invite_cipher=NULL WHERE club_id=? AND contact_id=?",
            [$club, $contact],
        );
    }

    /** Clear only the encrypted setup copy. Authentication, accounts and
     * the send outcome remain untouched even when a batch must be retried. */
    public function cleanupWelcomes(string $club): void
    {
        if ($this->db->inTransaction() || !$this->db->getAttribute(PDO::ATTR_AUTOCOMMIT)) {
            throw new \LogicException("Einladungen nach dem Versand separat bereinigen.");
        }
        $ids = array_column(WelcomeQueue::cleanups($this->db, $club, true), 'application_id');
        if ($ids) {
            $this->clearConfirmed($club, $ids);
        }
    }

    private function clearConfirmed(string $club, array $ids): void
    {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $binding = WelcomeQueue::NATIVE_CLEANUP_JOIN;
        // LIMIT forces materialization before either update. Recheck both
        // originals and skip any new contention after the initial selection.
        // One InnoDB statement commits the two changes or neither.
        try {
            Db::run($this->db, "UPDATE (
                    SELECT w.club_id,w.application_id,w.contact_id
                    FROM membership_welcome w FORCE INDEX (PRIMARY)
                    $binding
                    WHERE w.club_id=? AND w.application_id IN ($marks)
                      AND w.welcome_status='sent' AND w.account_ack_at IS NULL
                    LIMIT 20 FOR UPDATE SKIP LOCKED
                ) ready
                STRAIGHT_JOIN membership_welcome w ON w.club_id=ready.club_id AND w.application_id=ready.application_id
                STRAIGHT_JOIN native_member_onboarding o ON o.club_id=ready.club_id AND o.contact_id=ready.contact_id
                SET o.invite_cipher=NULL,w.account_ack_at=?",
                [$club, ...$ids, gmdate('c')]);
        } catch (\PDOException $error) {
            if ($this->db->inTransaction()) {
                throw $error;
            }
            $code = (int)($error->errorInfo[1] ?? 0);
            if (in_array($code, [1205, 1213, 3572], true)) {
                return;
            }
            // Only explicit row rejections imply a failed statement. Do
            // not replay a transport or an unknown write outcome.
            if ($code !== 1644 && $code !== 3819 && $error->getCode() !== '23000') {
                // In case the server committed but the acknowledgement was
                // lost, check the durable result without repeating the write.
                $done = Db::run($this->db, "SELECT COUNT(*) FROM membership_welcome
                    WHERE club_id=? AND application_id IN ($marks) AND welcome_status='sent'
                      AND account_ack_at IS NOT NULL", [$club, ...$ids])->fetchColumn();
                if ((int)$done !== count($ids)) {
                    throw $error;
                }
                return;
            }
            if (count($ids) > 1) {
                foreach ($ids as $id) {
                    $this->clearConfirmed($club, [$id]);
                }
            }
        }
    }

    /** Only the two database steps before transport are retryable. Never
     * classify an unsuccessful commit or rollback as a safe retry. */
    private function runStep(string $club, string $contact, callable $work, ?array &$result = null): ?array
    {
        $workFailure = null;
        try {
            return Db::atomic($this->db, static function () use ($work, &$workFailure): ?array {
                try {
                    return $work();
                } catch (\Throwable $failure) {
                    $workFailure = $failure;
                    throw $failure;
                }
            });
        } catch (\Throwable $failure) {
            if ($failure !== $workFailure || $this->db->inTransaction()) {
                throw $failure;
            }
            for ($cause = $failure; $cause; $cause = $cause->getPrevious()) {
                if ($cause instanceof \PDOException &&
                    in_array((int)($cause->errorInfo[1] ?? 0), [1205, 1213, 3572], true)) {
                    if ($result !== null) {
                        $result["held"] = ($result["held"] ?? 0) + 1;
                    }
                    return null;
                }
            }
            if ($result === null) {
                throw $failure;
            }
            Db::run(
                $this->db,
                "UPDATE manual_member_accounts SET state='needs_review' WHERE club_id=? AND contact_id=? AND mail_status<>'sending'",
                [$club, $contact],
            );
            $result["blocked"]++;
            return null;
        }
    }

    private function candidates(string $club, bool $send, int $limit, array &$result): \Generator
    {
        $rows = MemberAccessQueue::next($this->db, $club, $send, $limit);
        yield from $rows;
        // Only a full batch of confirmed pre-transport lock rollbacks may
        // open a second window. Held mail and ambiguous sends never qualify.
        if (count($rows) === $limit && ($result['held'] ?? 0) === $limit
            && $result['ready'] === 0 && $result['blocked'] === 0) {
            yield from MemberAccessQueue::next($this->db, $club, $send, $limit, array_column($rows, 'contact_id'));
        }
    }

    public function run(
        string $club,
        string $origin,
        ?callable $send = null,
        int $limit = 20,
    ): array {
        if (
            $limit < 1 ||
            $limit > 20 ||
            !preg_match("~\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]+)?\z~D", $origin)
        ) {
            throw new DomainException(
                "Feste HTTPS-Adresse und höchstens 20 Zugangsaufträge erforderlich.",
            );
        }
        if ($this->db->inTransaction()) {
            throw new DomainException("Zugangsaufträge benötigen eine eigene Transaktion.");
        }
        $result = ["ready" => 0, "sent" => 0, "blocked" => 0];
        foreach ($this->candidates($club, $send !== null, $limit, $result) as $row) {
            $contact = $row["contact_id"];
            $account = $this->runStep($club, $contact, $this->preparation($club, $contact, true), $result);
            if ($account === null) {
                continue;
            }
            $result["ready"]++;
            // Imported accounts without a mail request are done. A later
            // request will be picked up on its own run. Always recheck an
            // actual delivery under lock below, even for an old queue row.
            if (!$send || !$row["send_mail"] || $row["mail_status"] !== "pending") {
                continue;
            }
            $message = $this->runStep($club, $contact, function () use (
                $club,
                $row,
                $account,
                $origin,
            ): ?array {
                $request = $this->request($club, $row["contact_id"], true);
                $current = $this->linked($club, $row["contact_id"], true);
                if (
                    !$current ||
                    $current["id"] !== $account["account_id"]
                ) {
                    throw new DomainException(
                        "Originales Konto vor Versand geändert.",
                    );
                }
                if (
                    Db::run(
                        $this->db,
                        "UPDATE manual_member_accounts SET mail_status='sending' WHERE club_id=? AND contact_id=? AND state='ready' AND send_mail=1 AND mail_status='pending'",
                        [$club, $row["contact_id"]],
                    )->rowCount() !== 1
                ) {
                    return null;
                }
                $link = isset($account["setup_token"])
                    ? $origin . "/invite?token=" . $account["setup_token"]
                    : $origin . "/login/";
                $name =
                    Identity::forClub(
                        $this->db,
                        ManagerBridge::clubKey($club),
                    )["name"] ?:
                    "Mein Verein";
                $text =
                    "Hallo " .
                    $request["person"]["name"] .
                    ",\n\ndein persönlicher Mitgliedszugang zu " .
                    $name .
                    " ist eingerichtet.\nBenutzername: " .
                    $account["username"] .
                    "\n\n" .
                    (isset($account["setup_token"])
                        ? "Lege über diesen einmaligen Link dein eigenes Passwort fest. Der Link ist zwei Tage gültig:"
                        : "Dein vorhandenes Passwort bleibt erhalten:") .
                    "\n" .
                    $link .
                    "\n\nDein " .
                    $name;
                return [
                    "to" => $request["email"],
                    "subject" => "Dein persönlicher Mitgliedszugang",
                    "text" => $text,
                    "html" =>
                        "<p>" .
                        nl2br(
                            htmlspecialchars(
                                $text,
                                ENT_QUOTES | ENT_SUBSTITUTE,
                                "UTF-8",
                            ),
                        ) .
                        "</p>",
                ];
            }, $result);
            if ($message === null) {
                continue;
            }
            try {
                $send($message);
                Db::run(
                    $this->db,
                    "UPDATE manual_member_accounts SET mail_status='sent',sent_at=? WHERE club_id=? AND contact_id=? AND mail_status='sending'",
                    [gmdate("c"), $club, $row["contact_id"]],
                );
                Db::run(
                    $this->db,
                    "UPDATE membership_welcome SET welcome_status='sent',welcome_sent_at=? WHERE club_id=? AND contact_id=? AND welcome_status='manual_access'",
                    [gmdate("c"), $club, $row["contact_id"]],
                );
                $this->acknowledge($club, $row["contact_id"]);
                $result["sent"]++;
            } catch (\Kulturhus\Native\Delivery\DeliveryNotStarted $e) {
                Db::run($this->db,"UPDATE manual_member_accounts SET mail_status=?,state=IF(?=1,state,'needs_review') WHERE club_id=? AND contact_id=? AND mail_status='sending'",[$e->retryable?'pending':'disabled',(int)$e->retryable,$club,$row['contact_id']]);if($e->retryable)$result['held']=($result['held']??0)+1;else$result['blocked']++;
            } catch (\Throwable) {
                Db::run(
                    $this->db,
                    "UPDATE manual_member_accounts SET mail_status='uncertain' WHERE club_id=? AND contact_id=? AND mail_status='sending'",
                    [$club, $row["contact_id"]],
                );
            }
        }
        return $result;
    }
}
