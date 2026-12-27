<?php declare(strict_types=1);
require dirname(__DIR__) . "/native/bootstrap.php";
require dirname(__DIR__) . "/src/bootstrap.php";
use Kulturhus\Native\TestSupport;
use Kulturhus\Native\Shared\{Access, Db, Identity, SecretBox};
use Kulturhus\Native\Communication\{
    Subscribers,
    NewsletterGateway,
    ConfirmationReminders,
};
use Kulturhus\Native\Communication\Confirmations\{Renewals, Message};
use Kulturhus\Native\Delivery\Outbox;

$db = TestSupport::db();
$access = new Access($db, "admin");
$box = new SecretBox(str_repeat("w", 32));
if (($argv[1] ?? "") === "--queue") {
    echo json_encode(
        (new Renewals($db, $access, $box))->queue(
            $argv[2],
            $argv[3],
            $argv[4],
            true,
        ),
        JSON_THROW_ON_ERROR,
    );
    exit();
}
if (($argv[1] ?? "") === "--endpoint") {
    $input = json_decode(
        stream_get_contents(STDIN),
        true,
        16,
        JSON_THROW_ON_ERROR,
    );
    $_SERVER["REQUEST_METHOD"] = $input["method"];
    $_SERVER["REQUEST_URI"] = "/newsletter/bestaetigen/";
    putenv("KH_NATIVE_MANAGER_SESSION_ROOT=" . dirname(getenv("KH_NATIVE_TEST_CONFIG")));
    if ($input["session"] !== "") session_id($input["session"]);
    $_GET = ["token" => $input["token"]];
    $_POST = $input["post"] ?? [];
    ob_start();
    Kulturhus\Native\Web\NewsletterEndpoints::serve($db, $access->club(), $box);
    $html = ob_get_clean();
    echo json_encode(
        ["status" => http_response_code() ?: 200, "html" => $html, "session" => session_id()],
        JSON_THROW_ON_ERROR,
    );
    exit();
}
Kulturhus\Native\Installer\SchemaRegistry::install($db);
TestSupport::seed($db);
(new Identity($db, $access))->save(
    [
        "name" => "Gemeinsamer Bestätigungsverein",
        "origin" => "https://example.invalid",
        "address" => "Testweg 1\n00000 Musterort",
    ],
    0,
);
$club = $access->club();
$subscribers = new Subscribers($db, $access);
$gateway = new NewsletterGateway($db, $club, $box);
$renewals = new Renewals($db, $access, $box);
$worker = new Outbox($db, $box);
$count = 0;
function check(bool $ok, string $label): void
{
    global $count;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    ++$count;
    echo "PASS $label\n";
}
function denied(callable $action, string $label): void
{
    try {
        $action();
    } catch (DomainException) {
        check(true, $label);
        return;
    }
    throw new RuntimeException($label);
}
function pending(): array
{
    global $subscribers;
    static $number = 0;
    ++$number;
    $old = "";
    $row = $subscribers->requestConsent(
        "renewal" . $number . "@example.invalid",
        "Original Name " . $number,
        ["news", "events"],
        "Original synthetischer Einwilligungsantrag",
        static function ($token) use (&$old) {
            $old = $token;
        },
    );
    return [$row["id"], $old];
}
function queueOne(string $id): string
{
    global $renewals;
    $p = $renewals->preview($id);
    return $renewals->queue(
        $id,
        $p["hash"],
        bin2hex(random_bytes(16)),
        true,
    )[0];
}
function endpoint(string $method, string $token, array $post = [], string $session = ""): array
{
    $process = proc_open(
        [...TestSupport::phpCommand(), __FILE__, "--endpoint"],
        [0 => ["pipe", "r"], 1 => ["pipe", "w"], 2 => ["pipe", "w"]],
        $pipes,
    );
    fwrite(
        $pipes[0],
        json_encode(compact("method", "token", "post", "session"), JSON_THROW_ON_ERROR),
    );
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $errors !== "") {
        throw new RuntimeException("Synthetic public endpoint failed.");
    }
    return json_decode($output, true, 16, JSON_THROW_ON_ERROR);
}
function confirmToken(array $payload): string
{
    preg_match(
        "~/newsletter/bestaetigen/\?token=([a-f0-9]{64})~",
        $payload["text"],
        $m,
    );
    return $m[1] ?? "";
}

[$expired] = pending();
Db::run(
    $db,
    "UPDATE khn_newsletter_tokens SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY) WHERE club_id=? AND subscriber_id=? AND kind='confirm'",
    [$club, $expired],
);
denied(fn() => $renewals->preview($expired), "expired requests cannot be renewed");
[$first, $old] = pending();
$before = $subscribers->get($first);
$preview = $renewals->preview($first);
check(
    $preview["counts"]["eligible"] === 1,
    "pending signup with a valid link is eligible for explicit renewal",
);
check(
    !str_contains(json_encode($preview), $before["email"]) &&
        !str_contains(json_encode($preview), $old),
    "preview contains only counts and an opaque signature",
);
denied(
    fn() => $renewals->queue(
        $first,
        $preview["hash"],
        bin2hex(random_bytes(16)),
        false,
    ),
    "explicit unchecked confirmation is mandatory",
);
denied(
    fn() => (new Renewals($db, new Access($db, "editor"), $box))->preview(),
    "editor cannot inspect administrative pending signup selection",
);
denied(
    fn() => (new Renewals($db, new Access($db, "outsider"), $box))->preview(
        $first,
    ),
    "another club cannot select the request",
);
$request = bin2hex(random_bytes(16));
$ids = $renewals->queue($first, $preview["hash"], $request, true);
check(
    count($ids) === 1 &&
        $renewals->queue($first, $preview["hash"], $request, true) === $ids,
    "double click returns the exact original queued job",
);
denied(
    fn() => $renewals->queue("", $preview["hash"], $request, true),
    "batch cannot be reused for a different recipient scope",
);
check(
    $subscribers->get($first) === $before,
    "queue preserves name topics evidence dates status and version",
);
check(
    Db::run(
        $db,
        "SELECT token_hash FROM khn_newsletter_tokens WHERE subscriber_id=? AND kind='confirm'",
        [$first],
    )->fetchColumn() === hash("sha256", $old),
    "queue does not consume or replace the original token",
);
check(
    $renewals->preview($first)["counts"]["queued"] === 1,
    "pending renewal is counted and cannot be queued twice",
);
denied(
    fn() => (new ConfirmationReminders($db, $access, $box))->queue($first),
    "automatic reminder path cannot race a pending manual renewal",
);
$now = (new DateTimeImmutable("now", new DateTimeZone("UTC")))->modify(
    "+2 hours",
);
$messages = [];
$result = (new Outbox($db, $box, static fn() => $now))->run(
    function ($club, $payload) use (&$messages) {
        $independent = TestSupport::db();
        check(
            Db::run(
                $independent,
                "SELECT COUNT(*) FROM khn_newsletter_tokens WHERE token_hash=?",
                [$payload["confirmation_hash"]],
            )->fetchColumn() == 1,
            "usable renewed link is committed before any SMTP call",
        );
        $messages[] = $payload;
        return "synthetic-renewal-accepted";
    },
    50,
    ["renewal"],
);
check(
    count($messages) === 1 && $result[0]["status"] === "sent",
    "private worker delivers one synthetic renewed confirmation",
);
$token = confirmToken($messages[0]);
check(
    strlen($token) === 64 && $token !== $old,
    "processing generates a fresh random confirmation link",
);
$expiry = Db::run(
    $db,
    "SELECT expires_at FROM khn_newsletter_tokens WHERE subscriber_id=? AND kind='confirm'",
    [$first],
)->fetchColumn();
check(
    $expiry === $now->modify("+48 hours")->format("Y-m-d H:i:s"),
    "new link has 48 hours from processing rather than queue time",
);
check(
    $subscribers->get($first) === $before,
    "delivery preserves the original signup and version",
);
check(
    count($subscribers->history($first)) === 2 &&
        end($messages)["subject"] === "Newsletter-Anmeldung nochmal bestätigen",
    "renewal is separately audited without rewriting original consent",
);
check(
    str_contains($messages[0]["html"], Message::INSTRUCTION) &&
        str_contains($messages[0]["text"], Message::INSTRUCTION),
    "HTML and plain text both explain the required website confirmation",
);
check(
    str_contains($messages[0]["html"], "Jetzt nochmal bestätigen") &&
        str_contains($messages[0]["html"], "Gemeinsamer Bestätigungsverein") &&
        str_contains($messages[0]["text"], "/impressum/") &&
        str_contains($messages[0]["text"], "/datenschutz/"),
    "renewal uses common branding and legal footer links",
);
check(
    $renewals->preview($first)["counts"]["cooldown"] === 1,
    "successful transport starts the 48 hour manual cooldown",
);
check(
    $renewals->preview($first, $now->modify("+48 hours"))["counts"][
        "eligible"
    ] === 1,
    "another explicit renewal becomes available at the full 48 hour boundary",
);
check(
    !$gateway->redeem($old, "confirm"),
    "replaced original link cannot confirm after renewal",
);
foreach (["GET", "HEAD"] as $method) {
    $response = endpoint($method, $token);
    if ($method === "GET") {
        $session = $response["session"];
        $form = new DOMDocument();
        @$form->loadHTML($response["html"]);
        $csrf = (new DOMXPath($form))->evaluate('string(//input[@name="csrf"]/@value)');
        check($session !== "" && $csrf !== "", "public form issues a session and CSRF token");
    }
    check(
        $response["status"] === 200 &&
            $subscribers->get($first)["status"] === "pending",
        $method . " preview never consumes confirmation",
    );
}
$response = endpoint("POST", $token, ["token" => $token], $session);
check(
    $response["status"] === 403 &&
        $subscribers->get($first)["status"] === "pending",
    "POST without correct CSRF cannot confirm",
);
$response = endpoint("POST", $token, [
    "token" => $token,
    "csrf" => $csrf,
], $session);
check(
    $response["status"] === 200 &&
        $subscribers->get($first)["status"] === "confirmed",
    "actual public POST with CSRF confirms the renewed token",
);
check(
    !$gateway->redeem($token, "confirm"),
    "renewed confirmation is single use",
);
check(
    $renewals->preview($first)["counts"]["invalid"] === 1,
    "confirmed signup is excluded from manual renewal",
);

[$changed] = pending();
$p = $renewals->preview($changed);
Db::run(
    $db,
    "UPDATE khn_newsletter_subscribers SET name=?,version=version+1 WHERE id=?",
    ["Changed original", $changed],
);
denied(
    fn() => $renewals->queue(
        $changed,
        $p["hash"],
        bin2hex(random_bytes(16)),
        true,
    ),
    "stale selection cannot queue a changed original",
);
$changedJob = queueOne($changed);
Db::run(
    $db,
    'UPDATE khn_newsletter_subscribers SET purposes=JSON_ARRAY(\'events\'),version=version+1 WHERE id=?',
    [$changed],
);
$calls = 0;
$r = $worker->run(
    function () use (&$calls) {
        ++$calls;
        return "unexpected";
    },
    50,
    ["renewal"],
);
check(
    $calls === 0 &&
        $r[0]["id"] === $changedJob &&
        $r[0]["status"] === "cancelled",
    "worker rechecks the unchanged original topics and version",
);
[$revoked] = pending();
queueOne($revoked);
Db::run(
    $db,
    "DELETE FROM native_grants WHERE actor_id='admin' AND module='newsletter' AND capability='manage'",
);
$r = $worker->run(
    function () use (&$calls) {
        ++$calls;
        return "unexpected";
    },
    50,
    ["renewal"],
);
check(
    $calls === 0 && $r[0]["status"] === "cancelled",
    "worker rechecks current administrative authority before preparing a token",
);
Db::run($db, "INSERT INTO native_grants VALUES('admin','newsletter','manage')");
check(
    $renewals->preview($revoked)["counts"]["eligible"] === 1,
    "failure before preparation permits a new manual request",
);

[$uncertain] = pending();
$uncertainJob = queueOne($uncertain);
$uncertainMessage = [];
$r = $worker->run(
    function ($club, $payload) use (&$uncertainMessage) {
        $uncertainMessage = $payload;
        throw new RuntimeException("synthetic SMTP acceptance timeout");
    },
    50,
    ["renewal"],
);
check(
    $r[0]["status"] === "uncertain",
    "unknown SMTP result is recorded without asserting delivery",
);
$uncertainToken = confirmToken($uncertainMessage);
check(
    Db::run(
        $db,
        "SELECT COUNT(*) FROM khn_newsletter_tokens WHERE token_hash=?",
        [hash("sha256", $uncertainToken)],
    )->fetchColumn() == 1,
    "usable link survives transaction rollback after uncertain SMTP",
);
check(
    $renewals->preview(
        $uncertain,
        (new DateTimeImmutable())->modify("+90 days"),
    )["counts"]["uncertain"] === 1,
    "uncertain transport remains blocked even after the cooldown",
);
$worker->run(
    function () use (&$calls) {
        ++$calls;
        return "unexpected";
    },
    50,
    ["renewal"],
);
check($calls === 0, "uncertain SMTP attempt is never automatically replayed");
check(
    $gateway->redeem($uncertainToken, "confirm"),
    "recipient can confirm a link received from an uncertain transport",
);
check(
    $renewals->history($uncertain)[0]["status"] === "uncertain" &&
        !array_key_exists("ciphertext", $renewals->history($uncertain)[0]),
    "history exposes actual delivery state without private mail payload",
);

[$withdrawn] = pending();
$withdrawnJob = queueOne($withdrawn);
$cancel = $gateway->unsubscribeToken($withdrawn);
check(
    $gateway->redeem($cancel, "unsubscribe"),
    "public withdrawal applies before the queued reminder",
);
$r = $worker->run(
    function () use (&$calls) {
        ++$calls;
        return "unexpected";
    },
    50,
    ["renewal"],
);
check(
    !$r && $calls === 0,
    "withdrawal cancels queued renewal before any transport",
);
$cipher = Db::run(
    $db,
    "SELECT ciphertext FROM native_delivery_jobs WHERE id=?",
    [$withdrawnJob],
)->fetchColumn();
check(
    $cipher === false,
    "withdrawal deletes the entire queued renewal including private links",
);
[$blocked] = pending();
$email = $subscribers->get($blocked)["email"];
Db::run(
    $db,
    "INSERT INTO native_newsletter_blocks VALUES(?,?,UTC_TIMESTAMP())",
    [$club, $box->fingerprint("email:" . $email)],
);
check(
    $renewals->preview($blocked)["counts"]["invalid"] === 1,
    "suppressed address is excluded even when a pending request remains",
);
[$invalid] = pending();
Db::run(
    $db,
    "UPDATE khn_newsletter_subscribers SET consent_evidence='' WHERE id=?",
    [$invalid],
);
check(
    $renewals->preview($invalid)["counts"]["invalid"] === 1,
    "missing original evidence is excluded",
);

[$race] = pending();
$p = $renewals->preview($race);
$request = bin2hex(random_bytes(16));
$children = [];
for ($i = 0; $i < 2; $i++) {
    $process = proc_open(
        [
            ...TestSupport::phpCommand(),
            __FILE__,
            "--queue",
            $race,
            $p["hash"],
            $request,
        ],
        [0 => ["pipe", "r"], 1 => ["pipe", "w"], 2 => ["pipe", "w"]],
        $pipes,
    );
    fclose($pipes[0]);
    $children[] = [$process, $pipes];
}
$raceResults = [];
foreach ($children as [$process, $pipes]) {
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    check(
        proc_close($process) === 0 && $errors === "",
        "concurrent manual request completes without diagnostics",
    );
    $raceResults[] = json_decode($output, true, 16, JSON_THROW_ON_ERROR);
}
check(
    $raceResults[0] === $raceResults[1] && count($raceResults[0]) === 1,
    "two processes queue exactly the same single renewal",
);
$worker->run(static fn() => "synthetic-race", 50, ["renewal"]);

// Prepare 25 independent valid originals. Bulk selection is independent of UI pagination.
for ($i = 0; $i < 25; $i++) {
    pending();
}
$p = $renewals->preview();
$eligible = $p["counts"]["eligible"];
$bulkRequest = bin2hex(random_bytes(16));
$bulk = $renewals->queue("", $p["hash"], $bulkRequest, true);
check(
    count($bulk) === $eligible && $eligible >= 25,
    "bulk request includes all eligible originals rather than one contact page",
);
$sent = 0;
$r = $worker->run(
    function () use (&$sent) {
        ++$sent;
        return "synthetic-bulk";
    },
    200,
    ["renewal"],
);
check(
    count($r) === 20 && $sent === 20,
    "manual confirmation transport is bounded to 20 per background run",
);
$r = $worker->run(
    function () use (&$sent) {
        ++$sent;
        return "synthetic-bulk-next";
    },
    200,
    ["renewal"],
);
check(
    $sent === count($bulk) && count($r) === count($bulk) - 20,
    "remaining individual jobs resume in the next run without duplicates",
);
check(
    $renewals->queue("", $p["hash"], $bulkRequest, true) === $bulk,
    "bulk double click remains idempotent after every job has been processed",
);
pending();
$keyFile = dirname(getenv("KH_NATIVE_TEST_CONFIG")) . "/renewals-private.key";
file_put_contents($keyFile, str_repeat("w", 32));
chmod($keyFile, 0600);
putenv("KH_NATIVE_PRIVATE_KEY_FILE=" . $keyFile);
$_GET = ["q" => "Original", "page" => 1];
$html = (new Kulturhus\Native\Web\Communication\Contacts(
    $db,
    $access,
    "",
    str_repeat("c", 64),
))->manager("newsletter");
$document = new DOMDocument();
@$document->loadHTML($html);
$xpath = new DOMXPath($document);
$checkboxes = $xpath->query('//input[@name="renewal_confirmed"]');
check(
    $checkboxes->length >= 1,
    "recipient UI includes the explicit manual bulk preparation form",
);
foreach ($checkboxes as $checkbox) {
    check(
        $checkbox->hasAttribute("required") &&
            !$checkbox->hasAttribute("checked"),
        "manual consent checkbox is required and never preselected",
    );
}
check(
    str_contains($html, "für alle Seiten und ist unabhängig von der Suche") &&
        !str_contains($html, "confirmation_hash") &&
        !str_contains($html, $uncertainToken),
    "UI explains full scope and exposes no confirmation token",
);
denied(
    fn() => (new Kulturhus\Native\Web\Communication\Actions(
        $db,
        $access,
        "",
        str_repeat("c", 64),
    ))->action(
        "newsletter",
        ["operation" => "newsletter-renew-confirmation", "csrf" => "wrong"],
        [],
    ),
    "manual HTTP action requires the manager CSRF token",
);
[$failed, $failedOld] = pending();
$failedJob = queueOne($failed);
Db::run($db, "UPDATE native_delivery_jobs SET ciphertext=? WHERE id=?", [
    "damaged-preparation-payload",
    $failedJob,
]);
$r = $worker->run(
    static fn() => throw new RuntimeException("Unexpected transport"),
    50,
    ["renewal"],
);
check(
    $r[0]["status"] === "cancelled" &&
        $renewals->preview($failed)["counts"]["eligible"] === 1,
    "damaged preparation without transport can be queued again manually",
);
check(
    Db::run(
        $db,
        "SELECT token_hash FROM khn_newsletter_tokens WHERE subscriber_id=? AND kind='confirm'",
        [$failed],
    )->fetchColumn() === hash("sha256", $failedOld),
    "failed preparation retains the original signup token",
);
queueOne($failed);
$later = (new DateTimeImmutable("now", new DateTimeZone("UTC")))->modify(
    "+5 days",
);
$r = (new Outbox($db, $box, static fn() => $later))->run(
    static fn() => "synthetic-delayed-processing",
    50,
    ["renewal"],
);
check(
    $r[0]["status"] === "sent" &&
        Db::run(
            $db,
            "SELECT expires_at FROM khn_newsletter_tokens WHERE subscriber_id=? AND kind='confirm'",
            [$failed],
        )->fetchColumn() === $later->modify("+48 hours")->format("Y-m-d H:i:s"),
    "delayed processing still issues the full 48 hour link",
);
[$blockedLater] = pending();
queueOne($blockedLater);
Db::run(
    $db,
    "INSERT INTO native_newsletter_blocks VALUES(?,?,UTC_TIMESTAMP())",
    [
        $club,
        $box->fingerprint("email:" . $subscribers->get($blockedLater)["email"]),
    ],
);
$r = $worker->run(
    static fn() => throw new RuntimeException("Unexpected blocked transport"),
    50,
    ["renewal"],
);
check(
    $r[0]["status"] === "cancelled",
    "suppression added after queue is rechecked before token preparation",
);

// Real MIME bytes, without creating any SMTP connection.
require dirname(__DIR__, 2) . "/vendor/autoload.php";
Kulturhus\Native\Cms\Schema::install($db);
$mediaDirectory = dirname(getenv("KH_NATIVE_TEST_CONFIG")) . "/renewal-logo";
mkdir($mediaDirectory, 0700, true);
$image = imagecreatetruecolor(500, 100);
imagefill($image, 0, 0, imagecolorallocate($image, 22, 63, 51));
imagepng($image, $mediaDirectory . "/logo.png");
unset($image);
$logo = (new Kulturhus\Native\Cms\Media(
    $db,
    $access,
    $mediaDirectory . "/media",
))->upload(
    $mediaDirectory . "/logo.png",
    "logo.png",
    "Gemeinsames Vereinslogo",
);
(new Identity($db, $access))->save(
    [
        "name" => "Gemeinsamer Bestätigungsverein",
        "origin" => "https://example.invalid",
        "address" => "Original Vereinsanschrift",
        "logo_id" => $logo["id"],
    ],
    1,
);
$brand = Message::brand($db, $club, $mediaDirectory . "/media");
$mail = Message::compose(
    $brand,
    "https://example.invalid/newsletter/bestaetigen/?token=" .
        str_repeat("a", 64),
    "https://example.invalid/newsletter/abmelden/?token=" . str_repeat("b", 64),
    true,
) + ["to" => "mime@example.invalid"];
$mime = Kulturhus\Native\Delivery\MailMessage::compose(
    ["from" => "club@example.invalid", "reply_to" => "reply@example.invalid"],
    $mail,
)->toString();
check(
    str_contains($mime, "Content-ID: <newsletter-logo@kulturhus>") &&
        str_contains($mime, "Content-Disposition: inline"),
    "actual MIME contains the configured inline club logo",
);
check(
    str_contains($mime, "multipart/alternative") &&
        str_contains($mime, "Content-Type: image/png"),
    "actual mail retains both HTML and plain text alongside the image",
);
$pixels = getimagesizefromstring(base64_decode($brand["logo_png"], true));
check(
    $pixels[0] === 320 && $pixels[1] === 64,
    "mail uses checked local club pixels at the bounded original aspect ratio",
);
denied(
    fn() => Message::brand($db, $club, "/does-not-exist"),
    "configured club logo cannot silently disappear from a renewal",
);
denied(
    fn() => Kulturhus\Native\Delivery\MailMessage::compose(
        [
            "from" => "club@example.invalid",
            "reply_to" => "reply@example.invalid",
        ],
        array_replace($mail, ["logo_png" => "not-an-image"]),
    ),
    "invalid stored logo is rejected before opening SMTP",
);
denied(
    fn() => Kulturhus\Native\Delivery\MailMessage::compose(
        [
            "from" => "club@example.invalid",
            "reply_to" => "reply@example.invalid",
        ],
        array_replace($mail, [
            "headers" => [
                "List-Unsubscribe" =>
                    "https://example.invalid/\r\nBcc: forged@example.invalid",
            ],
        ]),
    ),
    "injected mail header is rejected before opening SMTP",
);
putenv("KH_NATIVE_MANAGER_MEDIA_ROOT");
putenv("KH_NATIVE_MEDIA_ROOT");
(new NewsletterGateway($db, $club, $box, $mediaDirectory . "/media"))->signup(
    "branded-signup@example.invalid",
    "Logo Anmeldung",
    ["events"],
    "192.0.2.99",
    true,
);
$initial = [];
$worker->run(
    function ($club, $payload) use (&$initial) {
        $initial[] = $payload;
        return "synthetic-branded-initial-confirmation";
    },
    50,
    ["confirm"],
);
check(
    count($initial) === 1 &&
        $initial[0]["logo_png"] === $brand["logo_png"] &&
        str_contains($initial[0]["text"], Message::INSTRUCTION),
    "initial signup also uses the trusted explicit private media root without environment fallbacks",
);
// More than one suppression lookup page. Keep all of this club's jobs synthetic.
$other = new Access($db, "outsider");
$tenant = $other->club();
Db::run($db, "INSERT INTO khn_newsletter_subscribers
    (club_id,id,email,name,status,purposes,consent_evidence,version,created_at,updated_at)
    WITH RECURSIVE seq AS (SELECT 1 n UNION ALL SELECT n+1 FROM seq WHERE n<502)
    SELECT ?,LPAD(n,32,'0'),CONCAT('bulk',n,'@example.invalid'),'Test Name','pending',
        JSON_ARRAY('news'),'Synthetic consent',1,UTC_TIMESTAMP(),UTC_TIMESTAMP() FROM seq", [$tenant]);
Db::run($db, "INSERT INTO khn_newsletter_tokens
    (token_hash,club_id,subscriber_id,kind,expires_at,created_at)
    SELECT LPAD(id,64,'b'),club_id,id,'confirm',UTC_TIMESTAMP()+INTERVAL 1 DAY,UTC_TIMESTAMP()
    FROM khn_newsletter_subscribers WHERE club_id=?", [$tenant]);
Db::run($db, "INSERT INTO native_newsletter_blocks VALUES
    (?,?,UTC_TIMESTAMP()),(?,?,UTC_TIMESTAMP()),(?,?,UTC_TIMESTAMP())", [
        $tenant, $box->fingerprint("email:bulk1@example.invalid"),
        $tenant, $box->fingerprint("email:bulk501@example.invalid"),
        $club, $box->fingerprint("email:bulk502@example.invalid"),
    ]);
foreach ([2 => ["confirm","pending"], 3 => ["reminder","uncertain"], 4 => ["confirm","sent"]] as $number => [$kind,$state]) {
    $id = str_pad((string)$number, 32, "0", STR_PAD_LEFT);
    $tokenHash = str_pad($id, 64, "b", STR_PAD_LEFT);
    $job = $worker->enqueue($tenant, $kind, $tokenHash, ["subscriber"=>$id], gmdate("Y-m-d H:i:s"), $other);
    Db::run($db, "UPDATE native_delivery_jobs SET status=? WHERE id=?", [$state,$job]);
}
$selects = static fn() => (int)$db->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
$start = $selects();
$summary = (new Renewals($db, $other, $box))->preview();
check($selects()-$start <= 6, "bulk suppression lookup stays bounded across a page boundary");
check($summary["counts"]["eligible"]===498 && $summary["counts"]["invalid"]===2
    && $summary["counts"]["queued"]===2,
    "only own suppressions and active original confirmations or reminders exclude pending signups");

(new Identity($db, $other))->save([
    "name" => "Synthetischer zweiter Verein",
    "origin" => "https://other.example.invalid",
    "address" => "Testweg 2",
], 0);
$otherRenewals = new Renewals($db, $other, $box);
$request = bin2hex(random_bytes(16));
$last = str_pad("502", 32, "0", STR_PAD_LEFT);
// Simulate a conflicting last job. All earlier pages and the request itself must roll back.
$conflict = $worker->enqueue($tenant, "renewal", "$request:$last", ["subscriber"=>$last],
    gmdate("Y-m-d H:i:s"), $other, "manage");
try {
    $otherRenewals->queue("", $summary["hash"], $request, true);
    check(false, "duplicate final job must abort the bulk request");
} catch (PDOException $error) {
    check(($error->errorInfo[1] ?? null) === 1062, "duplicate final job fails closed");
}
check((int)Db::run($db, "SELECT COUNT(*) FROM native_delivery_jobs WHERE club_id=? AND kind='renewal'", [$tenant])->fetchColumn() === 1
    && !Db::run($db, "SELECT 1 FROM native_newsletter_confirmation_batches WHERE club_id=?", [$tenant])->fetchColumn(),
    "no partial jobs or request after conflict on final page");
Db::run($db, "DELETE FROM native_delivery_jobs WHERE club_id=? AND id=?", [$tenant, $conflict]);
$start = $selects();
$queued = $otherRenewals->queue("", $summary["hash"], $request, true);
check($selects()-$start < 30 && count(array_unique($queued))===498,
    "queue authorization and suppression checks stay bounded across five pages");
check($otherRenewals->queue("", $summary["hash"], $request, true)===$queued,
    "multi-page replay returns the original job ids in order");
$stored = Db::run($db, "SELECT j.id,j.ciphertext,j.recipient_key,r.subscriber_id
    FROM native_delivery_jobs j
    JOIN native_newsletter_renewals r ON r.club_id=j.club_id AND r.job_id=j.id
    JOIN native_newsletter_renewal_events e ON e.club_id=r.club_id AND e.job_id=r.job_id AND e.subscriber_id=r.subscriber_id
    WHERE j.club_id=? AND j.kind='renewal' AND j.status='pending' AND j.actor_id='outsider'
        AND j.authority='native' AND j.capability='manage' ORDER BY r.subscriber_id", [$tenant])->fetchAll();
check(array_column($stored, 'id')===$queued, "each queued recipient has exactly one matching job and event");
foreach ($stored as $job) {
    $payload = $box->open("job:" . $tenant . ":" . $job["id"], $job["ciphertext"]);
    $number = (int)$job["subscriber_id"];
    if ($payload["subscriber"] !== $job["subscriber_id"] || $payload["to"] !== "bulk$number@example.invalid"
        || $job["recipient_key"]!==Kulturhus\Native\Delivery\NewsletterRecipients::key($box,$tenant,$job["subscriber_id"])
        || in_array($number, [1,2,3,501], true)) {
        throw new RuntimeException("Unexpected bulk recipient");
    }
}
check(end($stored)["subscriber_id"]===$last, "foreign suppression cannot exclude the last eligible recipient");
echo "$count native renewed confirmation checks passed; synthetic MySQL and fake mail transport only.\n";
