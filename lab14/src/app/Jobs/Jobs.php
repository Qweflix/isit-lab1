<?php
declare(strict_types=1);
namespace App\Jobs;

final class Jobs
{
    public static function handle(array $job): void
    {
        $handler = match ($job['type']) {
            'events_export' => new EventsExportJob(),
            'notification' => new NotificationJob(),
            'search_index' => new SearchIndexJob(),
            'report' => new ReportJob(),
            'demo' => new DemoJob(),
            default => throw new \RuntimeException('Неизвестный тип задачи: ' . $job['type']),
        };
        $handler->handle($job['payload'], $job['id'], (int) $job['attempts']);
    }
}
