<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\{Events, Search};

final class SearchApiController
{
    public function index(): void
    {
        $q = trim($this->param('q'));
        $status = $this->param('status');
        $priority = $this->param('priority');
        if ($q === '' || str_contains($q, "\0") || !mb_check_encoding($q, 'UTF-8') || mb_strlen($q) > 500) {
            json_error('Ошибка поискового запроса', 422, ['q' => 'Введите от 1 до 500 символов UTF-8.']);
        }
        foreach (['status' => ['statuses', $status], 'priority' => ['priorities', $priority]] as $field => [$config, $value]) {
            if ($value !== '' && !isset(config($config)[$value])) {
                json_error('Ошибка фильтра', 422, [$field => 'Недопустимое значение.']);
            }
        }
        $categoryId = $this->number('category_id', null, 1, 2147483647);
        $limit = $this->number('limit', 10, 1, 100);
        $offset = $this->number('offset', 0, 0, 10000 - $limit);

        $started = hrtime(true);
        $found = $this->find($q, $status, $categoryId, $limit, $offset, $priority);
        $elapsed = (int) round((hrtime(true) - $started) / 1e6);
        Events::log('search', 'Поиск по заявкам', ['details' => [
            'q' => mb_substr($q, 0, 200),
            'found' => $found['total'],
            'took_ms' => $elapsed,
            'engine' => $found['engine'],
            'status' => $status,
            'priority' => $priority,
            'category_id' => $categoryId,
        ]]);

        header('X-Total-Count: ' . $found['total']);
        header('X-Search-Engine: ' . $found['engine']);
        json_response([
            'query' => $q,
            'engine' => $found['engine'],
            'total' => $found['total'],
            'took_ms' => $elapsed,
            'message' => $found['total'] === 0 ? 'Ничего не найдено. Попробуйте другие слова или измените фильтры.' : null,
            'results' => $found['results'],
        ]);
    }

    private function find(string $q, string $status, ?int $categoryId, int $limit, int $offset, string $priority): array
    {
        $forced = config('debug') && ($_SERVER['HTTP_X_SEARCH_MODE'] ?? '') === 'postgres';
        if (config('search')['enabled'] && !$forced) {
            try {
                return ['engine' => 'opensearch'] + Search::search($q, $status, $categoryId, $limit, $offset, $priority);
            } catch (\RuntimeException $error) {
                if ($error->getCode() !== 503) {
                    throw $error;
                }
                error_log('OpenSearch недоступен: ' . $error->getMessage());
            }
        }
        return ['engine' => 'postgres'] + Search::findInPostgres($q, $status, $categoryId, $limit, $offset, $priority);
    }

    private function param(string $field): string
    {
        $value = $_GET[$field] ?? '';
        if (!is_string($value)) {
            json_error('Ошибка параметра', 422, [$field => 'Требуется строка.']);
        }
        return $value;
    }

    private function number(string $field, ?int $default, int $min, int $max): ?int
    {
        if (!isset($_GET[$field])) {
            return $default;
        }
        $value = filter_var($this->param($field), FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($value === false) {
            json_error('Ошибка параметра', 422, [$field => "Требуется целое число от $min до $max."]);
        }
        return $value;
    }
}
