<?php
return [
    'name' => 'Система учёта заявок пользователей',
    'statuses' => ['new' => 'Новая', 'in_progress' => 'В работе', 'done' => 'Решена'],
    'priorities' => ['low' => 'Низкий', 'medium' => 'Средний', 'high' => 'Высокий', 'critical' => 'Критический'],
    'debug' => getenv('APP_DEBUG') === '1',
    'cache' => [
        'enabled' => getenv('CACHE_ENABLED') !== '0',
        'host' => getenv('REDIS_HOST') ?: '127.0.0.1',
        'port' => (int)(getenv('REDIS_PORT') ?: 6379),
        'prefix' => 'support:lab14:', 'timeout' => 0.3,
        'jitter' => true,
    ],
    'search' => [
        'url' => 'http://' . (getenv('OPENSEARCH_HOST') ?: '127.0.0.1') . ':' . (getenv('OPENSEARCH_PORT') ?: '9200'),
        'index' => 'tickets',
        'enabled' => getenv('SEARCH_ENABLED') !== '0',
        'connect_timeout' => 1,
        'timeout' => 5,
    ],
    'clickhouse' => [
        'url' => 'http://' . (getenv('CLICKHOUSE_HOST') ?: '127.0.0.1') . ':' . (getenv('CLICKHOUSE_PORT') ?: '8123'),
        'database' => 'analytics',
        'user' => getenv('CLICKHOUSE_USER') ?: 'app',
        'password' => getenv('CLICKHOUSE_PASSWORD') ?: 'secret',
        'enabled' => getenv('CLICKHOUSE_ENABLED') !== '0',
        'connect_timeout' => 2,
        'timeout' => 120,
        'export_batch' => 5000,
    ],
    'token_ttl' => 7200,
    'db' => [
        'host' => getenv('DB_HOST') ?: '127.0.0.1', 'port' => getenv('DB_PORT') ?: '5432',
        'name' => getenv('DB_NAME') ?: 'supportdb', 'user' => getenv('DB_USER') ?: 'support',
        'password' => getenv('DB_PASSWORD') ?: '',
    ],
];
