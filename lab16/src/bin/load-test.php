<?php
// Локальный нагрузочный тест. Только чтение, 256 запросов на каждую ступень.
declare(strict_types=1);

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8160', '/');
if (!preg_match('~^http://(localhost|127\.0\.0\.1):[0-9]+$~D', $base)) {
    exit("Укажите локальный адрес приложения с портом.\n");
}
$login = curl_init($base . '/api/auth/login');
curl_setopt_array($login, [
    CURLOPT_POSTFIELDS => json_encode(['email' => 'igor@example.com', 'password' => '123456']),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
]);
$token = json_decode((string) curl_exec($login), true)['token'] ?? '';
if (!$token) {
    throw new RuntimeException('Не удалось войти в Helpdesk');
}

function batch(string $base, string $token, int $parallel, int $n): int
{
    $multi = curl_multi_init();
    $times = [];
    $bad = 0;
    $sent = 0;
    $add = static function () use ($multi, $base, $token, &$sent): void {
        $ch = curl_init($base . '/api/tasks?limit=20');
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token],
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
        ]);
        curl_multi_add_handle($multi, $ch);
        $sent++;
    };
    $start = hrtime(true);
    for ($i = 0; $i < min($parallel, $n); $i++) {
        $add();
    }
    while (count($times) < $n) {
        if (curl_multi_exec($multi, $active) !== CURLM_OK) {
            throw new RuntimeException('Ошибка curl_multi');
        }
        while ($done = curl_multi_info_read($multi)) {
            $ch = $done['handle'];
            $rows = json_decode((string) curl_multi_getcontent($ch), true);
            if ($done['result'] !== CURLE_OK || curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200
                || !is_array($rows) || !isset($rows[0]['id'])) {
                $bad++;
            }
            $times[] = curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000;
            curl_multi_remove_handle($multi, $ch);
            if ($sent < $n) {
                $add();
            }
        }
        if ($active && curl_multi_select($multi, 0.1) === -1) {
            usleep(1000);
        }
    }
    $seconds = (hrtime(true) - $start) / 1e9;
    curl_multi_close($multi);
    sort($times, SORT_NUMERIC);
    printf("%8d %10d %10.1f %11.1f %10.1f %9d\n", $parallel, $n, ($n - $bad) / $seconds,
        array_sum($times) / $n, $times[(int) floor($n * 0.95)], $bad);
    return $bad;
}

echo "GET /api/tasks?limit=20\nПотоков   Запросов    Усп./с    Среднее мс    p95 мс    Ошибки\n";
$errors = 0;
foreach ([1, 4, 16, 64, 128] as $parallel) {
    $errors += batch($base, $token, $parallel, 256);
}
exit($errors > 0 ? 1 : 0);
