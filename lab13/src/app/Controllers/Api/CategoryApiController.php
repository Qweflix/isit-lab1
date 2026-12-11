<?php
namespace App\Controllers\Api;
use App\Jobs\SearchIndexJob;
final class CategoryApiController extends ResourceApiController
{
    protected string $resource = 'categories';

    protected function afterUpdate(array $old, array $row): void
    {
        if ($old['title'] !== $row['title']) {
            SearchIndexJob::enqueue(['category_id' => $row['id']]);
        }
    }

    public function tickets(string $id): void
    {
        if (!(new \App\Models\PgRepository('categories'))->find(record_id($id))) json_error('Запись не найдена',404);
        json_response((new \App\Models\CachedTicketRepository())->all(['category_id'=>record_id($id)]));
    }
}
