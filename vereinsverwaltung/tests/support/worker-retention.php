<?php declare(strict_types=1);

use Kulturhus\Native\Integration\Jobs\WorkerRuns;
use Kulturhus\Native\Shared\Db;
use Kulturhus\Native\TestSupport;
use Kulturhus\Native\Web\Settings\WorkerGuidance;

function ownWorkerRetention(PDO $db, string $club, string $foreignId, callable $check): void
{
    $finish = static function (array $input) use ($db, $club): array {
        $id = WorkerRuns::begin($db, $club, []);
        WorkerRuns::finish($db, $club, $id, $input);
        return Db::run($db, 'SELECT *,0 AS stale FROM native_worker_runs WHERE id=?', [$id])->fetch();
    };
    $row = $finish([
        'bank_sync'=>['status'=>'needs_review','counts'=>['needs_auth'=>1]],
        'catalog_billing'=>['paused'=>1],
        'original_jobs'=>['contributions'=>['status'=>'retry','blocked'=>1]],
        'ticket_mails'=>['uncertain'=>1],
    ]);
    $hint = WorkerGuidance::forRun($row);
    foreach (['Bankzugang', 'Preise und Freigabe', 'nächsten Lauf', 'Empfang klären'] as $label) {
        $check(str_contains($hint, $label), 'concurrent problems stay visible for '.$label);
    }
    foreach ([
        'Presse'=>['suggestions_review'=>['press']],
        'Newsletter'=>['newsletter_expiry'=>['status'=>'review','issues'=>1]],
        'Veranstaltung'=>['event_drafts'=>['review'=>1]],
        'Freigabe der Zahlungserinnerungen'=>['original_jobs'=>['invoice_reminders'=>['unavailable'=>1]]],
        'Empfang klären'=>['original_jobs'=>['invoice_reminders'=>['uncertain'=>1]]],
    ] as $label=>$result) {
        $row = $finish($result);
        $check($row['status']==='needs_review' && str_contains(WorkerGuidance::forRun($row), $label),
            'actionable review for '.$label);
    }
    $secret = 'own-private-sentinel';
    $row = $finish([
        'suggestions_review'=>[$secret],
        'events'=>['source'=>$secret],
        'event_publication'=>['prepared'=>1, 'event_news'=>$secret, 'content'=>$secret],
        'bank_sync'=>['status'=>$secret],
        'original_jobs'=>['contributions'=>['status'=>$secret]],
        'deliveries'=>[['status'=>'uncertain','recipient'=>$secret]],
    ]);
    $check(!str_contains($row['summary_json'], $secret), 'worker summary excludes private provider data');
    $check(!str_contains(WorkerGuidance::forRun(['stale'=>0,'status'=>'needs_review',
        'summary_json'=>json_encode(['events'=>['source'=>$secret]])]), $secret), 'legacy metadata is never shown');

    $running = WorkerRuns::begin($db, $club, []);
    Db::run($db, "UPDATE native_worker_runs SET started_at='2000-01-01' WHERE id IN (?,?)", [$running,$foreignId]);
    Db::run($db, "INSERT INTO native_worker_runs(id,club_id,status,modes_json,started_at,finished_at)
        WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i<550)
        SELECT LPAD(HEX(i+shift_by),32,'0'),?,'completed',JSON_OBJECT(),'2001-01-01','2001-01-02'
        FROM n CROSS JOIN (SELECT 0 AS shift_by UNION ALL SELECT 550) offsets", [$club]);
    $id = WorkerRuns::begin($db, $club, []);
    $ids = static fn()=>Db::run($db, 'SELECT id FROM native_worker_runs WHERE club_id=? AND finished_at IS NOT NULL
        ORDER BY started_at DESC,id DESC', [$club])->fetchAll(PDO::FETCH_COLUMN);
    $before = $ids();
    $held = $before[1050];
    $other = TestSupport::db();
    $other->beginTransaction();
    $db->exec('SET SESSION innodb_lock_wait_timeout=1');
    $deletes = static fn()=>array_sum($db->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_delete','Com_delete_multi')")->fetchAll(PDO::FETCH_KEY_PAIR));
    try {
        Db::run($other,'SELECT id FROM native_worker_runs WHERE id=? FOR UPDATE',[$held])->fetch();
        $count = $deletes();
        WorkerRuns::finish($db,$club,$id,[]);
        $after = $ids();
        $check($deletes()===$count+1 && count($after)===count($before)+1-99, 'one bounded delete skips one locked old entry');
        $check(in_array($held,$after,true) && in_array($id,$after,true)
            && array_slice(array_values(array_diff($after,[$id])),0,999)===array_slice($before,0,999),
            'newest thousand and locked result survive tied timestamps');
    } finally {
        $other->rollBack();
        $db->exec('SET SESSION innodb_lock_wait_timeout=DEFAULT');
    }
    WorkerRuns::finish($db,$club,$id,null);
    $check($after===$ids() && $deletes()===$count+1, 'repeated finish never triggers another cleanup');
    $finish([]);
    $remaining = $ids();
    $check(count($remaining)===1000 && !in_array($held,$remaining,true), 'next completion catches up after release');
    $check((int)Db::run($db, "SELECT COUNT(*) FROM native_worker_runs WHERE id=? OR (id=? AND status='running')",
        [$foreignId,$running])->fetchColumn()===2,'foreign and unfinished originals survive cleanup');
}
