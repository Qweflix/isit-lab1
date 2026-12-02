<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\{Auth, Events};
use App\Models\EventRepository;

final class EventApiController
{
    public function index(): void
    {
        Auth::requireRole('manager');

        $errors = [];
        $type = $_GET['type'] ?? null;
        if ($type !== null && (!is_string($type) || !isset(Events::TYPES[$type]))) {
            $errors['type'] = 'Допустимые типы: ' . implode(', ', array_keys(Events::TYPES));
        }
        $sort = $_GET['sort'] ?? '-time';
        if (!in_array($sort, ['time', '-time'], true)) {
            $errors['sort'] = 'Сортировка: time или -time';
        }

        $filters = ['type' => $type];
        foreach (['from', 'to'] as $name) {
            $value = $_GET[$name] ?? null;
            if ($value !== null && (!is_string($value)
                || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]))) {
                $errors[$name] = 'Дата должна быть в формате ГГГГ-ММ-ДД';
            }
            $filters[$name] = $value;
        }
        if (!$errors && $filters['from'] !== null && $filters['to'] !== null && $filters['from'] > $filters['to']) {
            $errors['to'] = 'Конец периода не может быть раньше начала';
        }

        $numbers = [];
        foreach (['user_id' => [1, 2147483647], 'limit' => [1, PHP_INT_MAX], 'offset' => [0, PHP_INT_MAX]] as $name => [$min, $max]) {
            $value = $_GET[$name] ?? null;
            $numbers[$name] = $value === null ? null : filter_var($value, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => $min, 'max_range' => $max],
            ]);
            if ($numbers[$name] === false) {
                $errors[$name] = 'Недопустимое целое число';
            }
        }
        if ($errors) {
            json_error('Ошибка проверки параметров журнала', 422, $errors);
        }

        $filters['user_id'] = $numbers['user_id'];
        $result = (new EventRepository())->search($filters, $sort, min($numbers['limit'] ?? 50, 500), $numbers['offset'] ?? 0);
        header('X-Total-Count: ' . $result['total']);
        json_response($result['rows']);
    }
}
