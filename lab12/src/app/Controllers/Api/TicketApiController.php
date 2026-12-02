<?php
namespace App\Controllers\Api;
use App\Core\{Auth, Queue};

final class TicketApiController extends ResourceApiController
{
    protected string $resource = 'tickets';

    protected function afterUpdate(array $old, array $row): void
    {
        if ($old['status'] === $row['status']) {
            return;
        }
        try {
            $id = (new Queue())->push('notification', [
                'ticket_id' => $row['id'], 'status' => $row['status'], 'actor_id' => Auth::user()['id'],
            ]);
            header('X-Job-Id: ' . $id);
        } catch (\Throwable $error) {
            error_log('Очередь уведомлений недоступна: ' . get_class($error));
        }
    }
}
