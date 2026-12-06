<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

final class ReportRequestRepository
{
    public function create(int $requesterId): int
    {
        $query = Database::connection()->prepare('INSERT INTO reports (requester_id) VALUES (?) RETURNING id');
        $query->execute([$requesterId]);
        return (int) $query->fetchColumn();
    }

    public function find(int $id): ?array
    {
        $query = Database::connection()->prepare('SELECT * FROM reports WHERE id = ?');
        $query->execute([$id]);
        return $query->fetch() ?: null;
    }

    public function fail(int $id): void
    {
        $query = Database::connection()->prepare(
            "UPDATE reports SET status = 'failed', error = 'Очередь недоступна', finished_at = NOW() WHERE id = ?"
        );
        $query->execute([$id]);
    }
}
