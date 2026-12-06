<?php
// bin/search-demo.php — поиск из консоли, без сервера и входа: удобно смотреть, как OpenSearch оценивает результаты.
// Запуск:
//     php bin/search-demo.php "принтер"
//     php bin/search-demo.php "принтре"                 # с опечаткой
//     php bin/search-demo.php "оборудование" --status=new --limit=5
//     php bin/search-demo.php "лицензии" --category=2

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

use App\Core\Search;

$q = trim($argv[1] ?? '');
$options = [];
foreach (array_slice($argv, 2) as $argument) {
    if (!preg_match('/^--(status|category|limit)=(.+)$/D', $argument, $match)) {
        fwrite(STDERR, "Неизвестный параметр: $argument\n");
        exit(1);
    }
    $options[$match[1]] = $match[2];
}
if ($q === '') {
    echo "Использование: php bin/search-demo.php \"слова для поиска\" [--status=done] [--category=1] [--limit=10]\n";
    exit(1);
}
if (!Search::ping()) {
    echo "OpenSearch не отвечает. Проверьте: php bin/search-check.php\n";
    exit(1);
}

try {
    $found = Search::search($q, (string) ($options['status'] ?? ''), isset($options['category']) ? (int) $options['category'] : null,
        max(1, min(100, (int) ($options['limit'] ?? 10))));
} catch (Throwable $e) {
    echo 'Поиск не удался: ' . $e->getMessage() . "\n";
    exit(1);
}

printf("запрос «%s»: найдено %d, OpenSearch искал %d мс\n\n", $q, $found['total'], $found['took']);
if ($found['results'] === []) {
    echo "Ничего не найдено. Попробуйте другие слова.\n";
}
// <mark>слово</mark> в консоли показываем ярко-жёлтым
$mark = fn(string $s): string => str_replace(['<mark>', '</mark>'], ["\033[1;33m", "\033[0m"], htmlspecialchars_decode($s));
foreach ($found['results'] as $hit) {
    $h = (array) $hit['highlight'];
    printf("  оценка %-6s №%-4d %s  [%s, категория «%s»]\n", $hit['score'] ?? '-', $hit['id'], $mark($h['title'] ?? $hit['title']), $hit['status'], $hit['category_title']);
    if (isset($h['description'])) {
        echo '                     … ', $mark($h['description']), "\n";
    }
}
