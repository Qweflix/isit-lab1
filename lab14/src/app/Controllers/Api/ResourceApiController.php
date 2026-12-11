<?php
declare(strict_types=1);
namespace App\Controllers\Api;
use App\Core\{Auth, Cache, Database, Events};
use App\Models\PgRepository;
abstract class ResourceApiController
{
    protected string $resource;
    private function repo(): PgRepository
    {
        return match($this->resource) {
            'tickets' => new \App\Models\CachedTicketRepository(),
            'categories' => new \App\Models\CachedCategoryRepository(),
            default => new PgRepository($this->resource),
        };
    }
    private function find(string $id): array
    {
        $row = $this->repo()->find(record_id($id));
        if (!$row) json_error('Запись не найдена', 404);
        return $row;
    }
    public function index(): void
    {
        $query = [];
        if ($this->resource === 'tickets') {
            foreach (['q','status','category_id','sort','order','page','limit'] as $key) {
                if (isset($_GET[$key])) {
                    if (!is_string($_GET[$key])) json_error('Ошибка проверки фильтра', 422, [$key => 'Требуется строка.']);
                    $query[$key] = trim($_GET[$key]);
                }
            }
            if (isset($query['status']) && !isset(config('statuses')[$query['status']])) json_error('Ошибка фильтра',422,['status'=>'Недопустимый статус.']);
            if (isset($query['category_id']) && !filter_var($query['category_id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]])) json_error('Ошибка фильтра',422,['category_id'=>'Нужен положительный ID.']);
            if (isset($query['sort']) && !in_array($query['sort'], ['id','title','due_date','created_at'],true)) json_error('Ошибка сортировки',422,['sort'=>'Недопустимое поле.']);
            if (isset($query['order']) && !in_array($query['order'],['asc','desc'],true)) json_error('Ошибка сортировки',422,['order'=>'Допустимы asc и desc.']);
        }
        if ($this->resource === 'tickets') {
            foreach (['page'=>1000000,'limit'=>100] as $field=>$max) {
                if (isset($query[$field]) && !filter_var($query[$field],FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>$max]])) json_error('Ошибка страницы',422,[$field=>'Недопустимое число.']);
            }
            $data = $this->repo()->page($query);
            header('X-Total-Count: '.$data['total']);
            json_response($data['items']);
        }
        json_response($this->repo()->all($query));
    }
    public function show(string $id): void { json_response($this->find($id)); }
    public function store(): void
    {
        $this->writePermission();
        $defaults = match($this->resource) {
            'tickets' => ['status'=>'new','priority'=>'medium','assignee_id'=>null,'due_date'=>null],
            'categories' => ['description'=>null],
            'staff' => ['role'=>'Инженер поддержки'],
        };
        $data = array_replace($defaults, json_input());
        $this->validate($data);
        $row = $this->repo()->add($data);
        $this->logChange('created', $row);
        $this->afterCreate($row);
        header('Location: /api/' . $this->resource . '/' . $row['id']);
        json_response($row,201);
    }
    public function update(string $id): void
    {
        $this->writePermission();
        $id = record_id($id);
        $repo = $this->repo();
        $pdo = Database::connection();
        $pdo->beginTransaction();
        try {
            $old = $repo->findForUpdate($id);
            if (!$old) {
                $pdo->rollBack();
                json_error('Запись не найдена', 404);
            }
            $data = array_replace($old, json_input());
            $this->validate($data);
            $row = $repo->update($id, $data);
            $pdo->commit();
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
        if (!$row) json_error('Запись не найдена', 404);
        Cache::invalidate($this->resource);
        $this->logChange('updated', $row, $old);
        $this->afterUpdate($old, $row);
        json_response($row);
    }

    protected function afterCreate(array $row): void {}
    protected function afterDelete(array $row): void {}
    protected function afterUpdate(array $old, array $row): void {}

    public function destroy(string $id): void
    {
        Auth::requireRole('manager');
        $row = $this->repo()->delete(record_id($id));
        if (!$row) json_error('Запись не найдена', 404);
        $this->logChange('deleted', $row);
        $this->afterDelete($row);
        no_content();
    }
    private function logChange(string $action, array $row, ?array $old = null): void
    {
        $entity = match ($this->resource) {
            'tickets' => 'ticket',
            'categories' => 'category',
            default => null,
        };
        if ($entity === null) {
            return;
        }
        $details = ['title' => $row['title']];
        if ($entity === 'ticket') {
            $details['category_id'] = $row['category_id'];
        }
        if ($old !== null) {
            $details['changed'] = array_values(array_filter(
                array_keys($row), static fn(string $field): bool => $row[$field] !== $old[$field]
            ));
            if ($entity === 'ticket' && $old['status'] !== $row['status']) {
                $details['status'] = [$old['status'], $row['status']];
            }
        }
        $description = match ($action) {
            'created' => $entity === 'ticket' ? 'Создана заявка' : 'Создана категория',
            'updated' => $entity === 'ticket' ? 'Изменена заявка' : 'Изменена категория',
            'deleted' => $entity === 'ticket' ? 'Удалена заявка' : 'Удалена категория',
        };
        Events::log($entity . '_' . $action, $description . ' №' . $row['id'], [
            'entity_type' => $entity, 'entity_id' => $row['id'], 'details' => $details,
        ]);
    }

    private function writePermission(): void
    {
        if ($this->resource !== 'tickets') Auth::requireRole('manager');
    }
    private function validate(array $data): void
    {
        $errors = [];
        $required = $this->resource === 'staff' ? ['name'=>100,'email'=>255,'role'=>100] : ['title'=>$this->resource === 'tickets' ? 200 : 150];
        foreach ($required as $key=>$max) {
            $v = $data[$key] ?? null;
            $min = in_array($key,['name','title']) ? 3 : 1;
            if (!is_string($v) || mb_strlen(trim($v))<$min || mb_strlen($v)>$max) $errors[$key]="Длина от $min до $max символов.";
        }
        if ($this->resource === 'staff' && (!is_string($data['email'] ?? null) || !filter_var($data['email'],FILTER_VALIDATE_EMAIL))) $errors['email']='Некорректный email.';
        if ($this->resource === 'tickets') {
            foreach (['status'=>'statuses','priority'=>'priorities'] as $field=>$cfg) {
                if (!is_string($data[$field] ?? null) || !isset(config($cfg)[$data[$field]])) $errors[$field]='Недопустимое значение.';
            }
            if (!is_string($data['description'] ?? null) || trim($data['description'])==='') $errors['description']='Опишите проблему.';
            foreach (['category_id'=>'categories','assignee_id'=>'staff'] as $key=>$table) {
                $v=$data[$key] ?? null;
                if ($key === 'assignee_id' && $v === null) continue;
                if (!is_int($v) || $v<1 || !(new PgRepository($table))->find($v)) $errors[$key]='Укажите числовой ID существующей записи.';
            }
            $v=$data['due_date'] ?? null;
            if ($v !== null) {
                $d=is_string($v) ? \DateTimeImmutable::createFromFormat('!Y-m-d',$v) : false;
                if (!$d || $d->format('Y-m-d')!==$v) $errors['due_date']='Дата YYYY-MM-DD или null.';
            }
        }
        if ($this->resource === 'categories') {
            $v=$data['owner_id'] ?? null;
            if (!is_int($v) || $v<1 || !(new PgRepository('staff'))->find($v)) $errors['owner_id']='Укажите числовой ID владельца.';
            if (($data['description'] ?? null) !== null && !is_string($data['description'])) $errors['description']='Требуется строка или null.';
        }
        if ($errors) json_error('Ошибка проверки данных',422,$errors);
    }
}
