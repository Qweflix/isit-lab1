<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

use App\Core\{Database, Events};

$pdo = Database::connection();
$pdo->beginTransaction();
try {
    Events::log('login', 'Проверка журнала (events-check)', [
        'user_id' => null,
        'details' => [
            'note' => 'проверка', 'password' => 'проверочный-пароль',
            'nested' => ['Token' => 'проверочный-токен', 'ok' => 1],
        ],
    ]);
    $stmt = $pdo->prepare('SELECT id, type, category, details, request_id FROM events WHERE request_id = ?');
    $stmt->execute([Events::requestId()]);
    $rows = $stmt->fetchAll();

    echo 'записано: ' . count($rows) . "\n";
    if (count($rows) !== 1) {
        throw new RuntimeException('Проверочная запись отсутствует или продублирована');
    }
    $row = $rows[0];
    echo "строка: id={$row['id']}, тип={$row['type']}, категория={$row['category']}, номер запроса={$row['request_id']}\n";
    $expected = ['note' => 'проверка', 'nested' => ['ok' => 1]];
    if (json_decode($row['details'], true) != $expected) {
        throw new RuntimeException('Состав details не соответствует ожидаемому');
    }
    echo "details: {$row['details']}\nсекретов в журнале нет\nЖурнал работает.\n";
    $status = 0;
} catch (Throwable $error) {
    fwrite(STDERR, 'Проверка не пройдена: ' . $error->getMessage() . "\n");
    $status = 1;
} finally {
    $pdo->rollBack();
}
exit($status);
