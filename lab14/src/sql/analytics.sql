-- Лабораторная работа №12. Все границы времени и группировки считаются в UTC.
-- Выполнить целиком: php bin/analytics.php (или запустить этот файл в psql).

-- @query 0. Доля серверных ошибок и число неудачных входов по дням за неделю
SELECT occurred_at::date AS day,
       COUNT(*) AS total,
       COUNT(*) FILTER (WHERE type = 'server_error') AS errors,
       ROUND(100.0 * COUNT(*) FILTER (WHERE type = 'server_error') / COUNT(*), 2) AS error_percent,
       COUNT(*) FILTER (WHERE type = 'login_failed') AS failed_logins
FROM events
WHERE occurred_at >= NOW() - INTERVAL '7 days'
GROUP BY day
ORDER BY day;

-- @query 1. Количество событий по типам
SELECT type, COUNT(*) AS total
FROM events
GROUP BY type
ORDER BY total DESC, type;

-- @query 2. Пять самых активных участников
SELECT u.name, u.role, COUNT(*) AS actions
FROM events e
JOIN users u ON u.id = e.user_id
GROUP BY u.id, u.name, u.role
ORDER BY actions DESC, u.id
LIMIT 5;

-- @query 3. Количество событий по дням за последние 14 суток
SELECT occurred_at::date AS day, COUNT(*) AS total
FROM events
WHERE occurred_at >= NOW() - INTERVAL '14 days'
GROUP BY day
ORDER BY day;

-- @query 4. Число событий и доля по категориям
SELECT category, COUNT(*) AS total,
       ROUND(100.0 * COUNT(*) / SUM(COUNT(*)) OVER (), 1) AS percent
FROM events
GROUP BY category
ORDER BY total DESC, category;

-- @query 5. В какие часы суток выше всего активность?
SELECT EXTRACT(HOUR FROM occurred_at)::integer AS hour, COUNT(*) AS total
FROM events
GROUP BY hour
ORDER BY hour;

-- @query 6. Адреса с пятью и более неудачными входами за календарный час
SELECT date_trunc('hour', occurred_at) AS hour_start, host(ip) AS ip, COUNT(*) AS failures
FROM events
WHERE type = 'login_failed' AND ip IS NOT NULL
GROUP BY hour_start, ip
HAVING COUNT(*) >= 5
ORDER BY failures DESC, hour_start, ip;

-- ЛР13. Самые частые поисковые запросы и число запросов без результата за 7 дней.
-- Запуск отдельно: php bin/analytics.php --search
-- @query Поисковые запросы
SELECT lower(details ->> 'q') AS query,
       count(*) AS requests,
       count(*) FILTER (WHERE (details ->> 'found')::integer = 0) AS no_results
FROM events
WHERE type = 'search' AND occurred_at >= now() - INTERVAL '7 days'
GROUP BY lower(details ->> 'q')
ORDER BY requests DESC, no_results DESC, query
LIMIT 20;
