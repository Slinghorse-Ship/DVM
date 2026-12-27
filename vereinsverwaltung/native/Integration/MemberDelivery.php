<?php declare(strict_types=1);
namespace Kulturhus\Native\Integration;

use PDO;
use DomainException;
use Kulturhus\Native\Auth\Service;
use Kulturhus\Native\Shared\{Db, SecretBox};
use Kulturhus\Verein\{MailPolicy, MembershipWelcome};
require_once dirname(__DIR__, 2) . "/src/autoload.php";

/** Private worker adapter for original admission, access-mail and contribution queues. */
final class MemberDelivery
{
    public static function run(
        PDO $db,
        Service $auth,
        SecretBox $box,
        string $club,
        string $origin,
        ?callable $membershipSend = null,
        ?callable $invoiceSend = null,
    ): array {
        $accounts = new MemberAccounts($db, $auth, $box);
        $enabled = $membershipSend !== null && MailPolicy::allowed($origin);
        $manual = $accounts->run(
            $club,
            $origin,
            $enabled ? $membershipSend : null,
        );
        if (!$enabled) {
            return [
                "accounts" => $manual,
                "welcome" => 0,
                "transport" => "disabled",
            ];
        }
        $adapt = static fn(callable $send): \Closure => static fn(
            $email,
            $subject,
            $text,
            $html,
            $attachments,
        ) => $send([
            "to" => $email,
            "subject" => $subject,
            "text" => $text,
            "html" => $html,
            "attachments" => $attachments,
        ]);
        $sent = MembershipWelcome::dispatchWithCleanup(
            $db,
            $club,
            $origin,
            $adapt($membershipSend),
            static function (string $application, string $contact) use (
                $accounts,
                $club,
                $origin,
            ): array {
                $account = $accounts->prepareWelcome($club, $contact, $application);
                if ($account === null) {
                    return MembershipWelcome::RETRY_ACCESS;
                }
                if (isset($account["setup_token"])) {
                    $account["setup_url"] =
                        $origin . "/invite?token=" . $account["setup_token"];
                } elseif ($account["created"]) {
                    throw new DomainException(
                        "Einladung vor Versand ausdrücklich prüfen.",
                    );
                }
                unset($account["setup_token"]);
                return $account;
            },
            static fn() => $accounts->cleanupWelcomes($club),
            $invoiceSend
                ? $adapt($invoiceSend)
                : static function (): never {
                    throw new \Kulturhus\Native\Delivery\DeliveryNotStarted('mail_configuration_missing');
                },
        );
        return [
            "accounts" => $manual,
            "welcome" => $sent,
            "transport" => "enabled",
        ];
    }
}
