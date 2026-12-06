<?php
// bin/search-compare.php — сравнение двух способов поиска: PostgreSQL (ILIKE по названию) и OpenSearch.
// Запуск:
//     php bin/search-compare.php               # по 20 запросов на сценарий
//     php bin/search-compare.php --n=50
// Для сравнения скорости загрузите много заявок: php bin/load-searchdata.php 100000, затем php bin/reindex.php
// На маленькой базе (6 заявок) сравнивайте качество: что находит и что пропускает каждый способ.
// Для каждого сценария печатается: сколько заявок нашёл каждый способ и сколько миллисекунд занял запрос (медиана по n запросам).
// Поиск в PostgreSQL здесь — тот же запасной поиск, что в приложении (ILIKE по названию, TaskRepository::list).

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

use App\Core\Search;

$options = getopt('', ['n::']);
$n = max(3, (int) ($options['n'] ?? 20));

// Сценарии: запрос и пояснение «что проверяем» (названия и описания рассчитаны на тестовые данные из sql/seed.sql)
$scenarios = [
    ['компьютеры', 'словоформа: в названии «компьютер»'],
    ['принтре', 'опечатка в слове «принтер»'],
    ['доступа восстановление', 'обратный порядок слов'],
    ['оборудование', 'слово из названия категории'],
    ['лицензии', 'слово из описания'],
    ['печатает документы', 'точная фраза из темы'],
    ['антивирусом', 'другая форма слова из предметной области'],
    ['абракадабра', 'пустой результат'],
];

$bigScenarios = [
    ['принтер', 'частое слово из темы'],
    ['сетевой адаптер', 'фраза из темы'],
    ['сетевые адаптеры', 'множественное число'],
    ['настроить удалённый рабочий стол', 'длинная фраза из темы'],
    ['лицензии', 'совпадение в описании'],
    ['оборудование', 'совпадение в категории'],
];

if (!Search::ping()) {
    echo "OpenSearch не отвечает. Проверьте: php bin/search-check.php\n";
    exit(1);
}
$total = (int) App\Core\Database::connection()->query('SELECT COUNT(*) FROM tickets')->fetchColumn();
if ($total >= 10000) {
    $scenarios = $bigScenarios;
}
echo "Заявок в базе: $total. Запросов на сценарий: $n.\n";
if ($total < 10000) {
    echo "(Заявок мало: сравнивайте прежде всего результаты поиска. Для сравнения скорости: php bin/load-searchdata.php 100000 и php bin/reindex.php)\n";
}
echo "\n| Запрос | Что проверяем | PostgreSQL: найдено | PostgreSQL, мс (медиана) | OpenSearch: найдено | OpenSearch, мс (медиана) | Лучший результат OpenSearch |\n";
echo "|--------|---------------|--------------------:|---------------:|--------------------:|---------------:|-----------------------------|\n";

// Медиана: «типичное» время. Одно случайно медленное выполнение (занят компьютер) не портит картину, как портит среднее.
$median = function (array $values): float {
    sort($values);
    $middle = intdiv(count($values), 2);
    return count($values) % 2 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
};

foreach ($scenarios as [$q, $what]) {
    try {
        Search::findInPostgres($q);                   // прогрев: первый запрос всегда медленнее
        Search::search($q);

        $timesPg = $timesOs = [];
        for ($i = 0; $i < $n; $i++) {
            $t = hrtime(true);
            $pg = Search::findInPostgres($q);
            $timesPg[] = (hrtime(true) - $t) / 1e6;

            $t = hrtime(true);
            $os = Search::search($q);                            // время считаем вместе с передачей данных по сети, как увидит приложение
            $timesOs[] = (hrtime(true) - $t) / 1e6;
        }
    } catch (Throwable $e) {
        fwrite(STDERR, $q . ": " . $e->getMessage() . "\n");
        exit(1);
    }
    $best = $os['results'][0]['title'] ?? '—';
    printf("| %s | %s | %d | %.2f | %d | %.2f | %s |\n", $q, $what, $pg['total'], $median($timesPg), $os['total'], $median($timesOs),
        mb_strlen($best) > 45 ? mb_substr($best, 0, 42) . '...' : $best);
}
