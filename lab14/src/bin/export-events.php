<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

use App\Core\ClickHouse;
use App\Core\Database;
use App\Jobs\EventsExportJob;

try {
    $reset = in_array('--reset', $argv, true);
    if ($reset || in_array('--all', $argv, true)) {
        $started = microtime(true);
        $total = EventsExportJob::exportAll($reset, static function (int $batch, int $total): void {
            echo "Перенесена пачка: $batch (всего $total)\n";
        });
        printf("Перенесено событий: %d за %.2f с\n", $total, microtime(true) - $started);
    }
    $source = (int) Database::connection()->query('SELECT count(*) FROM events')->fetchColumn();
    $copy = ClickHouse::query('SELECT count() AS total, max(id) AS last_id FROM events')[0];
    echo "PostgreSQL: $source событий\nClickHouse: {$copy['total']} событий (последний ID: {$copy['last_id']})\n";
    echo "Разница PostgreSQL − ClickHouse: " . ($source - $copy['total']) . "\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
