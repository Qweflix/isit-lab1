<?php
declare(strict_types=1);

namespace App\Core;

final class Events
{
    public const TYPES = [
        'login' => 'auth',
        'logout' => 'auth',
        'login_failed' => 'auth',
        'ticket_created' => 'data',
        'ticket_updated' => 'data',
        'ticket_deleted' => 'data',
        'category_created' => 'data',
        'category_updated' => 'data',
        'category_deleted' => 'data',
        'server_error' => 'system',
        'search' => 'search',
    ];

    private const SECRET_KEYS = [
        'password', 'passwordhash', 'oldpassword', 'newpassword', 'passwd',
        'token', 'tokenhash', 'accesstoken', 'refreshtoken', 'idtoken',
        'authorization', 'proxyauthorization', 'secret', 'clientsecret',
        'apikey', 'cookie', 'setcookie', 'sessionid',
    ];

    public static function requestId(): string
    {
        static $id = null;
        return $id ??= bin2hex(random_bytes(8));
    }

    public static function log(string $type, string $description, array $options = []): void
    {
        try {
            if (!isset(self::TYPES[$type])) {
                error_log('Журнал событий: неизвестный тип');
                return;
            }

            $userId = array_key_exists('user_id', $options) ? $options['user_id'] : (Auth::identifiedUser()['id'] ?? null);
            $details = self::clean($options['details'] ?? []);
            $ip = filter_var($_SERVER['REMOTE_ADDR'] ?? '', FILTER_VALIDATE_IP) ?: null;
            $sql = 'INSERT INTO events
                (type, category, user_id, entity_type, entity_id, description, details, ip, request_id)
                VALUES (:type, :category, :user_id, :entity_type, :entity_id, :description, :details, :ip, :request_id)';
            $pdo = Database::connection();
            $inTransaction = $pdo->inTransaction();
            if ($inTransaction) {
                $pdo->exec('SAVEPOINT event_write');
            }
            try {
                $pdo->prepare($sql)->execute([
                    'type' => $type,
                    'category' => self::TYPES[$type],
                    'user_id' => $userId,
                    'entity_type' => $options['entity_type'] ?? null,
                    'entity_id' => $options['entity_id'] ?? null,
                    'description' => $description,
                    'details' => json_encode((object) $details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'ip' => $ip,
                    'request_id' => self::requestId(),
                ]);
            } catch (\Throwable $error) {
                if ($inTransaction) {
                    $pdo->exec('ROLLBACK TO SAVEPOINT event_write');
                }
                throw $error;
            } finally {
                if ($inTransaction) {
                    $pdo->exec('RELEASE SAVEPOINT event_write');
                }
            }
        } catch (\Throwable $error) {
            // Ошибка драйвера может содержать значения из переданной строки.
            error_log('Журнал событий: не удалось записать ' . $type . ' (' . get_class($error) . ', ' . $error->getCode() . ')');
            return;
        }
        if (!$inTransaction) {
            self::scheduleExport();
        }
    }

    public static function scheduleExport(): void
    {
        if (!ClickHouse::enabled()) {
            return;
        }
        try {
            (new Queue())->scheduleExport();
        } catch (\Throwable $error) {
            error_log('Выгрузка событий: не удалось поставить задачу в очередь');
        }
    }

    public static function clean(array $details, int $depth = 0): array
    {
        if ($depth > 32) {
            throw new \InvalidArgumentException('Слишком много уровней вложенности details');
        }
        $clean = [];
        foreach ($details as $key => $value) {
            if (is_string($key) && in_array(preg_replace('/[^a-z0-9]/', '', strtolower($key)), self::SECRET_KEYS, true)) {
                continue;
            }
            $clean[$key] = match (true) {
                is_array($value) => self::clean($value, $depth + 1),
                $value instanceof \stdClass => (object) self::clean((array) $value, $depth + 1),
                is_scalar($value), $value === null => $value,
                default => throw new \InvalidArgumentException('Тип значения details не поддерживается'),
            };
        }
        return $clean;
    }
}
