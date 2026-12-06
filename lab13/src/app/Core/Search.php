<?php
declare(strict_types=1);

namespace App\Core;

final class Search
{
    public static function alias(): string
    {
        return config('search')['index'];
    }

    public static function request(string $method, string $path, array|string|null $body = null, array $query = []): array
    {
        $c = config('search');
        $url = $c['url'] . $path . ($query ? '?' . http_build_query($query) : '');

        $headers = ['Accept: application/json'];
        if ($body !== null) {
            $headers[] = 'Content-Type: ' . (is_string($body) ? 'application/x-ndjson' : 'application/json');
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_NOPROXY        => '*',
            CURLOPT_CONNECTTIMEOUT => $c['connect_timeout'],
            CURLOPT_TIMEOUT        => $c['timeout'],
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        }

        $text = curl_exec($ch);
        if ($text === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException('Поиск недоступен: OpenSearch не отвечает (' . $c['url'] . '): ' . $error, 503);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['status' => $status, 'json' => json_decode($text, true)];
    }

    public static function ping(): bool
    {
        try {
            $r = self::request('GET', '/');
            return $r['status'] === 200 && isset($r['json']['version']['number']);
        } catch (\RuntimeException $e) {
            return false;
        }
    }

    public static function version(): string
    {
        try {
            return (string) (self::request('GET', '/')['json']['version']['number'] ?? '?');
        } catch (\RuntimeException $e) {
            return '?';
        }
    }

    public static function mapping(): array
    {
        return [
            'settings' => [
                'number_of_shards'   => 1,
                'number_of_replicas' => 0,
            ],
            'mappings' => [
                'properties' => [
                    'id'            => ['type' => 'integer'],
                    'title'         => [
                        'type'     => 'text',
                        'analyzer' => 'russian',
                        'fields'   => ['raw' => ['type' => 'keyword', 'ignore_above' => 256]],
                    ],
                    'description'   => ['type' => 'text', 'analyzer' => 'russian'],
                    'category_title' => ['type' => 'text', 'analyzer' => 'russian'],
                    'category_id'    => ['type' => 'integer'],
                    'status'        => ['type' => 'keyword'],
                    'priority'      => ['type' => 'keyword'],
                    'due_date'      => ['type' => 'date', 'format' => 'yyyy-MM-dd'],
                    'created_at'    => ['type' => 'date'],
                ],
            ],
        ];
    }

    public static function createIndex(string $name): void
    {
        $r = self::request('PUT', '/' . $name, self::mapping());
        if ($r['status'] !== 200) {
            throw new \RuntimeException('Не удалось создать индекс «' . $name . '»: ' . ($r['json']['error']['reason'] ?? 'код ' . $r['status']), 502);
        }
    }

    public static function bulk(array $docs, string $index): void
    {
        $lines = [];
        foreach ($docs as $doc) {
            $lines[] = json_encode(['index' => ['_id' => $doc['id']]]);
            $lines[] = json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        $params = $index === self::alias() ? ['require_alias' => 'true', 'refresh' => 'wait_for'] : [];
        $r = self::request('POST', '/' . $index . '/_bulk', implode("\n", $lines) . "\n", $params);
        if ($r['status'] !== 200 || ($r['json']['errors'] ?? null) !== false) {
            $reason = 'код ' . $r['status'];
            foreach ($r['json']['items'] ?? [] as $item) {
                if (isset($item['index']['error'])) {
                    $reason = $item['index']['error']['reason'] ?? $reason;
                    break;
                }
            }
            throw new \RuntimeException('Пакетная загрузка не удалась: ' . $reason, 502);
        }
    }

    // Воркер и переиндексация последовательно обновляют поисковую копию.
    public static function withIndexLock(callable $action): mixed
    {
        $pdo = Database::connection();
        $pdo->query('SELECT pg_advisory_lock(130013)');
        try {
            return $action();
        } finally {
            $pdo->query('SELECT pg_advisory_unlock(130013)');
        }
    }

    public static function reindexAll(int $batchSize = 500): array
    {
        return self::withIndexLock(function () use ($batchSize): array {
            $batchSize = max(1, $batchSize);
            $started = microtime(true);
            $alias = self::alias();
            $new = $alias . '_v' . (int) (microtime(true) * 1000);
            self::createIndex($new);
            $count = $lastId = 0;
            $switchStarted = false;

            try {
                self::expectOk(self::request('PUT', '/' . $new . '/_settings', ['refresh_interval' => '-1']));
                $stmt = Database::connection()->prepare(self::SELECT . ' WHERE t.id > :last ORDER BY t.id LIMIT :size');
                $stmt->bindValue('size', $batchSize, \PDO::PARAM_INT);
                do {
                    $stmt->bindValue('last', $lastId, \PDO::PARAM_INT);
                    $stmt->execute();
                    $rows = $stmt->fetchAll();
                    if ($rows !== []) {
                        self::bulk(array_map([self::class, 'document'], $rows), $new);
                        $lastId = (int) end($rows)['id'];
                        $count += count($rows);
                    }
                } while (count($rows) === $batchSize);
                self::expectOk(self::request('PUT', '/' . $new . '/_settings', ['refresh_interval' => '1s']));
                self::expectOk(self::request('POST', '/' . $new . '/_refresh'));

                $current = self::request('GET', '/_alias/' . $alias);
                $old = $current['status'] === 404 ? [] : array_keys(self::expectOk($current));
                $actions = [['add' => ['index' => $new, 'alias' => $alias]]];
                foreach ($old as $name) {
                    $actions[] = ['remove' => ['index' => $name, 'alias' => $alias]];
                }
                $switchStarted = true;
                self::expectOk(self::request('POST', '/_aliases', ['actions' => $actions]));
            } catch (\Throwable $error) {

                if (!$switchStarted) {
                    try {
                        self::request('DELETE', '/' . $new);
                    } catch (\RuntimeException $ignored) {
                    }
                }
                throw $error;
            }

            $indices = self::expectOk(self::request('GET', '/_cat/indices/' . $alias . '_v*', null, ['format' => 'json']));
            $removed = [];
            foreach (array_column($indices, 'index') as $name) {
                if ($name !== $new) {
                    self::expectOk(self::request('DELETE', '/' . $name));
                    $removed[] = $name;
                }
            }
            return ['index' => $new, 'count' => $count, 'seconds' => microtime(true) - $started, 'removed' => $removed];
        });
    }

    private static function expectOk(array $response): array
    {
        if ($response['status'] !== 200 || !is_array($response['json'])) {
            $message = $response['json']['error']['reason'] ?? 'HTTP ' . $response['status'];
            throw new \RuntimeException('Ошибка OpenSearch: ' . $message, $response['status'] === 503 ? 503 : 502);
        }
        return $response['json'];
    }

    public static function document(array $row): array
    {
        return [
            'id'            => (int) $row['id'],
            'title'         => $row['title'],
            'description'   => $row['description'],
            'category_id'    => (int) $row['category_id'],
            'category_title' => $row['category_title'],
            'status'        => $row['status'],
            'priority'      => $row['priority'],
            'due_date'      => $row['due_date'],
            'created_at'    => date('c', strtotime((string) $row['created_at'])),
        ];
    }

    private const SELECT = 'SELECT t.id, t.category_id, t.title, t.description, t.status, t.priority, t.due_date, t.created_at, p.title AS category_title
                            FROM tickets t JOIN categories p ON p.id = t.category_id';

    public static function ticketDocument(int $ticketId): ?array
    {
        $stmt = Database::connection()->prepare(self::SELECT . ' WHERE t.id = :id');
        $stmt->execute(['id' => $ticketId]);
        $row = $stmt->fetch();
        return $row ? self::document($row) : null;
    }

    public static function categoryDocuments(int $categoryId): array
    {
        $stmt = Database::connection()->prepare(self::SELECT . ' WHERE t.category_id = :id ORDER BY t.id');
        $stmt->execute(['id' => $categoryId]);
        return array_map([self::class, 'document'], $stmt->fetchAll());
    }

    public static function indexDocument(array $doc): void
    {
        // PUT /tickets/_doc/5: документ с номером 5. require_alias — «работай только через псевдоним»: если индекса ещё нет, это ошибка,
        // а не молчаливое создание индекса со случайной структурой. refresh=wait_for — дождаться, пока документ станет виден поиску.
        $r = self::request('PUT', '/' . self::alias() . '/_doc/' . $doc['id'], $doc, ['refresh' => 'wait_for', 'require_alias' => 'true']);
        if (!in_array($r['status'], [200, 201], true)) {
            throw new \RuntimeException('Не удалось проиндексировать заявку №' . $doc['id'] . ': ' . ($r['json']['error']['reason'] ?? 'код ' . $r['status']), 502);
        }
    }

    public static function deleteDocument(int $ticketId): void
    {
        $r = self::request('DELETE', '/' . self::alias() . '/_doc/' . $ticketId, null, ['refresh' => 'wait_for']);
        if ($r['status'] !== 200 && ($r['status'] !== 404 || ($r['json']['result'] ?? null) !== 'not_found')) {
            throw new \RuntimeException('Не удалось удалить заявку №' . $ticketId . ' из поиска: ' . ($r['json']['error']['reason'] ?? 'код ' . $r['status']), 502);
        }
    }

    public static function search(string $q, string $status = '', ?int $categoryId = null, int $limit = 10, int $offset = 0, string $priority = ''): array
    {
        $filter = [];
        if ($status !== '') {
            $filter[] = ['term' => ['status' => $status]];
        }
        if ($categoryId !== null) {
            $filter[] = ['term' => ['category_id' => $categoryId]];
        }

        if ($priority !== '') {
            $filter[] = ['term' => ['priority' => $priority]];
        }

        $body = [
            'from'             => $offset,
            'size'             => $limit,
            'track_total_hits' => true,
            'query' => ['bool' => [
                'must' => [[
                    'multi_match' => [
                        'query'     => $q,
                        'fields'    => ['title^3', 'category_title^2', 'description'],
                        'fuzziness' => 'AUTO',
                    ],
                ]],
                'filter' => $filter,
            ]],
            'sort' => [['_score' => 'desc'], ['id' => 'asc']],
            'highlight' => [
                'encoder'   => 'html',
                'pre_tags'  => ['<mark>'],
                'post_tags' => ['</mark>'],
                'fields'    => [
                    'title'         => ['number_of_fragments' => 0],
                    'category_title' => ['number_of_fragments' => 0],
                    'description'   => ['number_of_fragments' => 1, 'fragment_size' => 150],
                ],
            ],
        ];
        $json = self::expectOk(self::request('POST', '/' . self::alias() . '/_search', $body));
        return [
            'total' => (int) $json['hits']['total']['value'],
            'took' => (int) $json['took'],
            'results' => array_map([self::class, 'formatHit'], $json['hits']['hits']),
        ];
    }

    public static function findInPostgres(string $q, string $status = '', ?int $categoryId = null, int $limit = 10, int $offset = 0, string $priority = ''): array
    {
        $started = hrtime(true);
        // ILIKE ищет буквальную подстроку. Экранируем управляющие символы шаблона.
        $params = ['q' => '%' . strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%'];
        $where = ["t.title ILIKE :q ESCAPE '!'"];
        foreach (['status' => $status, 'category_id' => $categoryId, 'priority' => $priority] as $field => $value) {
            if ($value !== null && $value !== '') {
                $where[] = "t.$field = :$field";
                $params[$field] = $value;
            }
        }
        $where = ' WHERE ' . implode(' AND ', $where);
        // Счётчик и строки читаются из одного снимка, включая пустую страницу.
        $sql = 'WITH matched AS NOT MATERIALIZED (' . self::SELECT . $where . ')
                SELECT matching.total, page.*
                FROM (SELECT count(*) AS total FROM matched) matching
                LEFT JOIN LATERAL (
                    SELECT * FROM matched ORDER BY id LIMIT :limit OFFSET :offset
                ) page ON true
                ORDER BY page.id';
        $stmt = Database::connection()->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue('limit', $limit, \PDO::PARAM_INT);
        $stmt->bindValue('offset', $offset, \PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll();
        $results = [];
        foreach ($rows as $row) {
            if ($row['id'] !== null) {
                $results[] = self::formatHit(['_source' => self::document($row)]);
            }
        }
        return [
            'total' => (int) $rows[0]['total'],
            'took' => (int) round((hrtime(true) - $started) / 1e6),
            'results' => $results,
        ];
    }

    // Один найденный документ в виде, удобном клиенту: поля заявки, оценка релевантности и подсвеченные фрагменты.
    public static function formatHit(array $hit): array
    {
        $doc = $hit['_source'];
        return [
            'id'            => $doc['id'],
            'title'         => $doc['title'],
            'description'   => $doc['description'],
            'status'        => $doc['status'],
            'priority'      => $doc['priority'],
            'category_id'    => $doc['category_id'],
            'category_title' => $doc['category_title'],
            'due_date'      => $doc['due_date'],
            'score'         => isset($hit['_score']) ? round((float) $hit['_score'], 3) : null,
            'highlight'     => (object) array_map(fn(array $parts): string => implode(' … ', $parts), $hit['highlight'] ?? []),
        ];
    }
}
