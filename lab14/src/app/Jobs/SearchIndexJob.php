<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Core\{Queue, Search};

final class SearchIndexJob
{
    public static function enqueue(array $payload): void
    {
        if (!config('search')['enabled']) {
            return;
        }
        try {
            (new Queue())->push('search_index', $payload);
        } catch (\Throwable $error) {
            error_log('Индекс поиска не обновлён: очередь недоступна (' . get_class($error) . ')');
        }
    }

    public function handle(array $payload, string $jobId, int $attempt): void
    {
        Search::withIndexLock(static function () use ($payload): void {
            if (isset($payload['category_id'])) {
                foreach (array_chunk(Search::categoryDocuments((int) $payload['category_id']), 500) as $docs) {
                    Search::bulk($docs, Search::alias());
                }
                return;
            }

            // В очереди только ID. Воркер каждый раз читает текущее состояние PostgreSQL.
            $id = (int) $payload['ticket_id'];
            $doc = Search::ticketDocument($id);
            if ($doc === null) {
                Search::deleteDocument($id);
            } else {
                Search::indexDocument($doc);
            }
        });
    }
}
