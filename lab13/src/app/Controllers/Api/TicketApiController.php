<?php
namespace App\Controllers\Api;
use App\Core\{Auth, Queue};
use App\Jobs\SearchIndexJob;

final class TicketApiController extends ResourceApiController
{
    protected string $resource = 'tickets';

    protected function afterCreate(array $row): void
    {
        SearchIndexJob::enqueue(['ticket_id' => $row['id']]);
    }

    protected function afterDelete(array $row): void
    {
        SearchIndexJob::enqueue(['ticket_id' => $row['id']]);
    }

    protected function afterUpdate(array $old, array $row): void
    {
        SearchIndexJob::enqueue(['ticket_id' => $row['id']]);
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
