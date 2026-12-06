<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

final class NotificationRepository
{
    public function forUser(int $id): array
    {
        $query = Database::connection()->prepare(
            'SELECT n.id, n.job_id, n.ticket_id, n.body, n.created_at
             FROM notifications n JOIN users u ON u.staff_id = n.staff_id
             WHERE u.id = ? ORDER BY n.id DESC'
        );
        $query->execute([$id]);
        return $query->fetchAll();
    }
}
