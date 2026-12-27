<?php declare(strict_types=1);
namespace Kulturhus\Native\Integration\Jobs;

use DomainException;
use PDO;
use Kulturhus\Native\Communication\{Schema, Workspace};
use Kulturhus\Native\Shared\{Authority, Db};

/** Discover due plans together, retaining separate authorization and execution per module. */
final class ScheduledSuggestions
{
    public static function run(PDO $db, ?string $club): array
    {
        $parts = [];
        $args = [];
        foreach (Schema::MODULES as $index => $module) {
            $table = Schema::table($module, 'automations');
            $parts[] = "SELECT DISTINCT $index AS module_index,club_id,actor_id,authority
                FROM $table WHERE status='enabled' AND due_at<=UTC_TIMESTAMP()".
                ($club !== null ? ' AND club_id=?' : '');
            if ($club !== null) $args[] = $club;
        }
        $plans = Db::run($db, implode(' UNION ALL ', $parts).' ORDER BY module_index', $args)->fetchAll(PDO::FETCH_ASSOC);
        $prepared = 0;
        $review = [];
        foreach ($plans as $plan) {
            $module = Schema::MODULES[(int) $plan['module_index']];
            try {
                $access = Authority::resolve($db, [
                    'created_by'=>$plan['actor_id'], 'authority'=>$plan['authority'], 'club_id'=>$plan['club_id'],
                ]);
                $access->require($module, 'manage');
                $prepared += (new Workspace($db, $access, $module))->runAutomations(gmdate('Y-m-d H:i:s'));
            } catch (DomainException) {
                $review[$module] = true;
            }
        }
        return ['prepared'=>$prepared, 'review'=>array_keys($review)];
    }
}
