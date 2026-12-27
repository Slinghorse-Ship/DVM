<?php declare(strict_types=1);
namespace Kulturhus\Verein;

use DomainException;
use PDO;
use Throwable;

/** Six current owned summaries; listing never calculates or creates a charge. */
final class CatalogAssignments
{
    public function __construct(private PDO $db, private string $actorId) {}

    public function page(string $tab, array $input = []): array
    {
        return $this->summaries($tab, $input, false, false);
    }

    public function billingPage(string $tab, array $input = []): array
    {
        return $this->summaries($tab, $input, true, false);
    }

    public function automationPage(string $tab, array $input = []): array
    {
        return $this->summaries($tab, $input, true, true);
    }

    private function summaries(string $tab, array $input, bool $rates, bool $plans): array
    {
        $page = $input['pricing_page'] ?? '1';
        $q = $input['pricing_q'] ?? '';
        if (
            !in_array($tab, ['rates', 'services'], true)
            || (!is_string($page) && !is_int($page))
            || !preg_match('/\A[1-9][0-9]{0,6}\z/D', (string)$page)
            || (int)$page > 1000000
            || !is_string($q)
            || !mb_check_encoding($q, 'UTF-8')
            || mb_strlen($q, 'UTF-8') > 150
            || preg_match('/[\x00-\x1f\x7f]/', $q)
        ) {
            throw new DomainException('Tarifzuweisungsseite und Suche prüfen.', 422);
        }
        $pageInput = (string)$page;
        $own = !$this->db->inTransaction();
        try {
            if ($own) $this->db->exec('START TRANSACTION READ ONLY');
            $actor = Permissions::actor($this->db, $this->actorId);
            if (!in_array($actor['finance_access'], ['read', 'write'], true) || $actor['members_access'] === 'none') {
                throw new DomainException('Finanz- und Mitgliederleserechte für Tarifzuweisungen erforderlich.', 403);
            }
            $club = $actor['club_id'];
            $args = [$club];
            $name = "JSON_UNQUOTE(JSON_EXTRACT(c.payload,'$.name'))";
            $from = ' FROM catalog_assignments a JOIN settings_catalog c ON c.club_id=a.club_id AND c.id=a.catalog_id JOIN contacts p ON p.club_id=a.club_id AND p.id=a.contact_id';
            $where = ' WHERE a.club_id=? AND p.archived_at IS NULL AND c.kind '
                . ($tab === 'services' ? "='service'" : "IN ('contribution','donation')");
            if ($q !== '') {
                $where .= ' AND LOCATE(LOWER(?),LOWER(CONCAT(p.name,CHAR(10),' . $name . '))) > 0';
                $args[] = $q;
            }
            // Rank without locking the entire club. The outer current read rechecks
            // membership of the page and locks only the visible source rows.
            $page = (int)$page;
            $window = 'SELECT a.club_id,a.id,COUNT(*) OVER() AS matches' . $from . $where
                . ' ORDER BY p.name,a.id LIMIT 6 OFFSET ' . (($page - 1) * 6);
            $extra = $joins = '';
            if ($rates) {
                $extra .= ',r.catalog_id IS NOT NULL AS linked';
                $joins .= ' LEFT JOIN membership_contribution_rates r ON r.club_id=a.club_id AND r.catalog_id=a.catalog_id';
            }
            if ($plans) {
                if (Database::tableExists($this->db, 'native_catalog_automation')) {
                    $extra .= ',b.status AS plan_status,b.next_on,b.reason';
                    $joins .= ' LEFT JOIN native_catalog_automation b ON b.club_id=a.club_id COLLATE utf8mb4_bin'
                        . ' AND b.assignment_id=a.id COLLATE utf8mb4_bin';
                } else {
                    $extra .= ',NULL AS plan_status,NULL AS next_on,NULL AS reason';
                }
            }
            $statement = $this->db->prepare(
                'SELECT w.matches,a.id,a.catalog_id,a.contact_id,a.starts_on,a.ends_on,a.version,p.name,'
                . $name . " AS catalog_name,JSON_UNQUOTE(JSON_EXTRACT(c.payload,'$.interval')) AS catalog_interval,c.active,c.kind"
                . $extra . ' FROM (' . $window . ') w'
                . ' STRAIGHT_JOIN catalog_assignments a ON a.club_id=w.club_id AND a.id=w.id'
                . ' STRAIGHT_JOIN settings_catalog c ON c.club_id=a.club_id AND c.id=a.catalog_id'
                . ' STRAIGHT_JOIN contacts p ON p.club_id=a.club_id AND p.id=a.contact_id'
                . $joins . $where . ' ORDER BY p.name,a.id FOR SHARE NOWAIT'
            );
            $statement->execute([...$args, ...$args]);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            $total = (int)($rows[0]['matches'] ?? 0);
            $pages = max(1, (int)ceil($total / 6));
            if ($page > $pages) throw new DomainException('Verfügbare Tarifzuweisungsseite auswählen.', 422);
            foreach ($rows as &$row) {
                unset($row['matches']);
                if ($rates) $row['linked'] = (bool)$row['linked'];
                if ($plans) {
                    $row['plan'] = $row['plan_status'] === null ? null
                        : ['status' => $row['plan_status'], 'next_on' => $row['next_on'], 'reason' => $row['reason']];
                    unset($row['plan_status'], $row['next_on'], $row['reason']);
                }
            }
            unset($row);
            if ($own) $this->db->commit();
            return ['rows' => $rows, 'total' => $total, 'pages' => $pages, 'page' => $page, 'page_input' => $pageInput, 'q' => $q];
        } catch (Throwable $failure) {
            if ($own && $this->db->inTransaction()) $this->db->rollBack();
            if ($failure instanceof \PDOException && in_array((int)($failure->errorInfo[1] ?? 0), [1205, 3572], true)) {
                throw new DomainException('Tarifzuweisungen werden gerade bearbeitet. Bitte erneut prüfen.', 503, $failure);
            }
            throw $failure;
        }
    }
}
