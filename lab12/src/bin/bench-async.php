<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

$url = getenv('BENCH_URL') ?: 'http://web:8000';
$password = getenv('DEMO_PASSWORD');
if (!$password) {
    fwrite(STDERR, "Задайте DEMO_PASSWORD.\n");
    exit(1);
}
$login = stream_context_create(['http' => [
    'method' => 'POST', 'header' => 'Content-Type: application/json', 'timeout' => 10,
    'content' => json_encode(['email' => 'manager@example.test', 'password' => $password], JSON_THROW_ON_ERROR),
]]);
$credentials = json_decode(file_get_contents($url . '/api/auth/login', false, $login) ?: '{}', true);
if (!isset($credentials['token'])) {
    throw new RuntimeException('Не удалось войти');
}
$authorization = 'Authorization: Bearer ' . $credentials['token'];
$rows = [];
foreach (['async', 'sync'] as $mode) {
    for ($i = 1; $i <= 5; $i++) {
        $headers = [$authorization,
            'Content-Type: application/json'];
        if ($mode === 'sync') {
            $headers[] = 'X-Queue-Mode: sync';
        }
        $context = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers),
            'content' => '{}', 'ignore_errors' => true, 'timeout' => 60]]);
        $start = microtime(true);
        $body = file_get_contents($url . '/api/reports', false, $context);
        $response = microtime(true);
        $status = (int) (explode(' ', $http_response_header[0])[1] ?? 0);
        $data = json_decode($body ?: '', true);
        if (!in_array($status, [200, 202], true) || !isset($data['id'])) {
            throw new RuntimeException('Заказ отчёта не выполнен: ' . $body);
        }
        $id = (int) $data['id'];
        while ($data['status'] !== 'done') {
            usleep(50000);
            $read = stream_context_create(['http' => ['header' => $authorization, 'timeout' => 10]]);
            $data = json_decode(file_get_contents($url . '/api/reports/' . $id, false, $read), true);
            if ($data['status'] === 'failed' || microtime(true) - $start > 60) {
                throw new RuntimeException('Отчёт не готов: ' . json_encode($data, JSON_UNESCAPED_UNICODE));
            }
        }
        $finish = microtime(true);
        $rows[] = ['mode' => $mode, 'run' => $i, 'report_id' => $id,
            'http_ms' => round(($response - $start) * 1000, 2),
            'wait_ms' => round(($finish - $response) * 1000, 2),
            'total_ms' => round(($finish - $start) * 1000, 2)];
    }
}
$path = getenv('BENCH_OUTPUT');
if ($path && file_put_contents($path, json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n") === false) {
    throw new RuntimeException('Не удалось записать результат измерений');
}
echo "Режим;Прогон;Отчёт;HTTP, мс;Ожидание, мс;Всего, мс\n";
foreach ($rows as $row) {
    echo implode(';', array_values($row)) . "\n";
}
