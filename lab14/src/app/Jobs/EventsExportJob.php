<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Core\ClickHouse;
use App\Core\Database;
use App\Core\Queue;
use PDO;
use RuntimeException;
use Throwable;

final class EventsExportJob
{
    private const LOCK = 140014;

    private static function exportBatch(int $from): int
    {
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            // Дождаться завершения INSERT с меньшими ID перед чтением отметки.
            $pdo->exec("SET LOCAL lock_timeout = '2s'");
            $pdo->exec('LOCK TABLE events IN SHARE MODE');
            $stmt = $pdo->prepare(
                "SELECT e.id,
                        to_char(e.occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.MS') AS occurred_at,
                        e.type, e.category,
                        COALESCE(e.user_id, 0)       AS user_id,
                        COALESCE(u.name, '')         AS user_name,
                        COALESCE(u.role, '')         AS user_role,
                        COALESCE(e.entity_type, '')  AS entity_type,
                        COALESCE(e.entity_id, 0)     AS entity_id,
                        e.description,
                        e.details::text              AS details,
                        COALESCE(host(e.ip), '')           AS ip,
                        COALESCE(e.request_id, '')   AS request_id
                 FROM events e
                 LEFT JOIN users u ON u.id = e.user_id
                 WHERE e.id > :from
                 ORDER BY e.id
                 LIMIT :batch"
            );
            $stmt->bindValue('from', $from, PDO::PARAM_INT);
            $stmt->bindValue('batch', (int) config('clickhouse')['export_batch'], PDO::PARAM_INT);
            $stmt->execute();

            $rows = $stmt->fetchAll();
            $pdo->commit();
        } catch (Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }

        // Один INSERT на непрерывную группу ID одного раздела. Если выгрузка
        // оборвётся между разделами, max(id) укажет на последнюю завершённую группу.
        $group = [];
        $month = '';
        foreach ($rows as $row) {
            $rowMonth = substr($row['occurred_at'], 0, 7);
            if ($month !== $rowMonth && $group) {
                ClickHouse::insert('events', $group);
                $group = [];
            }
            $month = $rowMonth;
            $group[] = $row;
        }
        ClickHouse::insert('events', $group);
        return count($rows);
    }

    public static function exportAll(bool $reset = false, ?callable $progress = null): int
    {
        $pdo = Database::connection();
        if (!$pdo->query('SELECT pg_try_advisory_lock(' . self::LOCK . ')')->fetchColumn()) {
            throw new RuntimeException('Выгрузка уже выполняется', 409);
        }
        try {
            if ($reset) {
                ClickHouse::execute('TRUNCATE TABLE events');
            }
            $from = (int) ClickHouse::query('SELECT max(id) AS last_id FROM events')[0]['last_id'];
            $total = 0;
            while (($count = self::exportBatch($from)) > 0) {
                $total += $count;
                $from = (int) ClickHouse::query('SELECT max(id) AS last_id FROM events')[0]['last_id'];
                if ($progress !== null) {
                    $progress($count, $total);
                }
            }
            return $total;
        } finally {
            $pdo->query('SELECT pg_advisory_unlock(' . self::LOCK . ')');
        }
    }

    public function handle(array $payload, string $jobId, int $attempt): void
    {
        (new Queue())->clearExportSchedule();
        if (!ClickHouse::enabled()) {
            return;
        }
        try {
            self::exportAll();
        } catch (RuntimeException $error) {
            if ($error->getCode() !== 503) {
                throw $error;
            }
            error_log('Выгрузка событий отложена: ' . $error->getMessage());
        }
    }
}
