-- Данные для сравнения поиска: 100 000 заявок при запуске скрипта без аргумента.
WITH vocabulary AS (
    SELECT ARRAY['Не работает', 'Проверить', 'Подключить', 'Обновить', 'Настроить', 'Диагностика'] AS actions,
           ARRAY['принтер', 'драйвер печати', 'сетевой сканер', 'рабочий компьютер',
                 'офисное приложение', 'корпоративную почту', 'антивирус', 'облачное хранилище',
                 'сетевой адаптер', 'VPN', 'доступ к сети', 'удалённый рабочий стол'] AS topics,
           ARRAY['в бухгалтерии', 'на складе', 'в учебном классе', 'в диспетчерской',
                 'в отделе кадров', 'в переговорной', 'в серверной'] AS places,
           ARRAY['Проблема появилась после перезагрузки.',
                 'Пользователь подтвердил нестабильное подключение.',
                 'После установки обновления требуется повторная проверка лицензии.',
                 'По регламенту нужна сверка настроек и инвентарного номера.',
                 'Инженеру переданы журнал ошибок и время обращения.'] AS notes,
           ARRAY(SELECT id FROM categories ORDER BY id) AS categories
)
INSERT INTO tickets (category_id, title, description, status, priority, due_date)
SELECT categories[1 + (g / 12) % cardinality(categories)],
       actions[1 + g % 6] || ' ' || topics[1 + (g / 6) % 12] || ' ' || places[1 + (g / 72) % 7],
       notes[1 + (g / 11) % 5] || ' Заявка поступила ' || places[1 + (g / 42) % 7] || '.',
       (ARRAY['new', 'in_progress', 'done'])[1 + (g / 5) % 3],
       (ARRAY['low', 'medium', 'high', 'critical'])[1 + (g / 13) % 4],
       CASE WHEN g % 5 <> 0 THEN CURRENT_DATE + g % 30 END
FROM generate_series(0, :count - 1) AS series(g)
CROSS JOIN vocabulary;
