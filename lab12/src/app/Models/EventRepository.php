<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use PDO;

final class EventRepository
{
    public function search(array $filters, string $sort, int $limit, int $offset): array
    {
        [$where, $params] = $this->buildWhere($filters);
        $direction = $sort === 'time' ? 'ASC' : 'DESC';

        // Счётчик и страница видят один снимок. LEFT JOIN возвращает счётчик даже для пустой страницы.
        $sql = "WITH filtered AS NOT MATERIALIZED (SELECT e.* FROM events e $where)
            SELECT matching.total, page.*
            FROM (SELECT COUNT(*) AS total FROM filtered) matching
            LEFT JOIN LATERAL (
                SELECT e.id, e.occurred_at, e.type, e.category, e.user_id, u.name AS user_name,
                    e.entity_type, e.entity_id, e.description, e.details, host(e.ip) AS ip, e.request_id
                FROM filtered e
                LEFT JOIN users u ON u.id = e.user_id
                ORDER BY e.occurred_at $direction, e.id $direction
                LIMIT :limit OFFSET :offset
            ) page ON true
            ORDER BY page.occurred_at $direction, page.id $direction";
        $stmt = Database::connection()->prepare($sql);
        foreach ($params + ['limit' => $limit, 'offset' => $offset] as $name => $value) {
            $stmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        $rows = [];
        $total = 0;
        foreach ($stmt->fetchAll() as $row) {
            $total = (int) $row['total'];
            if ($row['id'] !== null) {
                unset($row['total']);
                $row['details'] = json_decode($row['details'], false, 512, JSON_THROW_ON_ERROR);
                $rows[] = $row;
            }
        }
        return ['rows' => $rows, 'total' => $total];
    }

    private function buildWhere(array $filters): array
    {
        $conditions = [
            'type' => 'e.type = :type',
            'user_id' => 'e.user_id = :user_id',
            'from' => 'e.occurred_at >= CAST(:from AS date)',
            'to' => 'e.occurred_at < CAST(:to AS date) + 1',
        ];
        $where = [];
        $params = [];
        foreach ($conditions as $name => $condition) {
            if (($filters[$name] ?? null) !== null) {
                $where[] = $condition;
                $params[$name] = $filters[$name];
            }
        }
        return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $params];
    }
}
