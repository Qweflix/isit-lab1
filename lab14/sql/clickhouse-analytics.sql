-- =====================================================================
-- Лабораторная работа №14. SQL-запросы для анализа событий в ClickHouse (таблица events в базе analytics).
-- Запуск всех запросов: php bin/analytics-ch.php  (или по одному: docker compose exec clickhouse clickhouse-client --user app --password secret
--   --database analytics, затем вставить текст запроса).
-- Перед запуском наполните журнал и перенесите его в ClickHouse:
--   php bin/seed-events.php && php bin/seed-search-events.php && php bin/export-events.php --all
-- Каждый запрос начинается со строки «-- @query название» и заканчивается точкой с запятой.
-- SQL в ClickHouse очень похож на PostgreSQL. Отличия, которые пригодятся здесь:
--   count()                          считает строки (то же, что COUNT(*)); countIf(условие) считает строки, где условие верно
--   toDate(occurred_at)              дата без времени («день»);   toHour(occurred_at) — час суток (0–23)
--   now() - INTERVAL 7 DAY           момент семь дней назад
--   в SELECT можно использовать псевдоним, объявленный выше (например, errors / total), и в GROUP BY, и в ORDER BY
-- Время в таблице хранится в UTC: «день» и «час» считаются по UTC (в Москве часы на три больше).
-- =====================================================================

-- @query 0. сколько событий и какая доля ошибок по дням (последние 7 дней)
SELECT toDate(occurred_at)                    AS day,
       count()                                AS total,
       countIf(type = 'server_error')         AS errors,
       round(100 * errors / total, 2)         AS error_percent
FROM events
WHERE occurred_at >= now() - INTERVAL 7 DAY
GROUP BY day
ORDER BY day;

-- @query 1. Количество событий каждого типа (от самых частых)
SELECT type, count() AS total
FROM events
GROUP BY type
ORDER BY total DESC, type;

-- @query 2. Динамика: количество событий по дням за последние 14 дней
SELECT toDate(occurred_at) AS day, count() AS total
FROM events
WHERE occurred_at >= now() - INTERVAL 14 DAY
GROUP BY day
ORDER BY day;

-- @query 3. Пять самых активных участников (сколько действий выполнил каждый)
SELECT user_name AS name, user_role AS role, count() AS actions
FROM events
WHERE user_id != 0
GROUP BY user_id, user_name, user_role
ORDER BY actions DESC, user_id
LIMIT 5;

-- @query 4. Распределение событий по категориям за последние 7 дней (число и доля в процентах)
SELECT category,
       count() AS total,
       round(100.0 * total / sum(total) OVER (), 1) AS percent
FROM events
WHERE occurred_at >= now() - INTERVAL 7 DAY
GROUP BY category
ORDER BY total DESC, category;

-- @query 5. Часы пик: сколько событий приходится на каждый час суток (по UTC)
SELECT toHour(occurred_at) AS hour, count() AS total
FROM events
GROUP BY hour
ORDER BY hour;

-- @query 6. самые частые поисковые запросы, их среднее время и сколько раз ничего не нашлось
SELECT JSONExtractString(details, 'q')                            AS query,
       count()                                                    AS searches,
       round(avg(JSONExtractFloat(details, 'took_ms')), 1)         AS avg_ms,
       countIf(JSONHas(details, 'found') AND JSONExtractUInt(details, 'found') = 0)             AS not_found
FROM events
WHERE type = 'search'
GROUP BY query
ORDER BY searches DESC, query
LIMIT 10;

-- @query 7. Среднее число событий за полный день недели
SELECT weekday, count() AS days, round(avg(total), 1) AS average_events
FROM
(
    SELECT toDate(occurred_at) AS day, toDayOfWeek(day) AS weekday, count() AS total
    FROM events
    WHERE occurred_at >= today() - INTERVAL 28 DAY AND occurred_at < today()
    GROUP BY day, weekday
)
GROUP BY weekday
ORDER BY weekday;

-- @query 8. Причины всплеска серверных ошибок за последние 7 дней
SELECT toDate(occurred_at) AS day, JSONExtractString(details, 'path') AS path,
       description, count() AS errors
FROM events
WHERE type = 'server_error' AND occurred_at >= now() - INTERVAL 7 DAY
GROUP BY day, path, description
ORDER BY errors DESC, day, path, description
LIMIT 8;

-- @query 9. Доля действий среди идентифицированных участников
SELECT user_name AS name, user_role AS role, count() AS actions,
       round(100.0 * actions / sum(actions) OVER (), 2) AS percent
FROM events
WHERE user_id != 0
GROUP BY user_id, user_name, user_role
ORDER BY actions DESC, user_id;

-- @query 10. Популярные поиски без результата (демонстрационные данные)
SELECT lowerUTF8(JSONExtractString(details, 'q')) AS query,
       count() AS empty_results
FROM events
WHERE type = 'search' AND JSONExtractBool(details, 'synthetic')
    AND JSONHas(details, 'found') AND JSONExtractUInt(details, 'found') = 0
GROUP BY query
ORDER BY empty_results DESC, query;
