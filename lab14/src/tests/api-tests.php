<?php
declare(strict_types=1);
// Запускать только на отдельной учебной БД после reset-db.php.
$arguments = array_values(array_filter(array_slice($argv, 1), static fn(string $arg): bool => !str_starts_with($arg, '--')));
$base = rtrim($arguments[0] ?? 'http://127.0.0.1:8000','/');
$password = getenv('DEMO_PASSWORD');
if (!$password) { fwrite(STDERR,"Задайте DEMO_PASSWORD.\n"); exit(1); }
define('BASE_PATH',dirname(__DIR__));define('APP_PATH',BASE_PATH.'/app');
require APP_PATH.'/autoload.php';require APP_PATH.'/helpers.php';
$results=[]; $failed=0;
function callApi(string $method,string $path,mixed $body=null,?string $token=null, string $extraHeaders=''): array {
    global $base;
    $headers="Accept: application/json\r\n".$extraHeaders;
    if($token!==null)$headers.="Authorization: Bearer $token\r\n";
    if($body!==null)$headers.="Content-Type: application/json\r\n";
    $context=stream_context_create(['http'=>['method'=>$method,'header'=>$headers,'content'=>$body===null?'':(is_string($body)?$body:json_encode($body)),'ignore_errors'=>true,'timeout'=>10]]);
    $text=file_get_contents($base.$path,false,$context);
    if($text===false)throw new RuntimeException('Нет связи с сервером');
    preg_match('/\s(\d{3})\s/',$http_response_header[0],$match);
    return ['status'=>(int)$match[1],'data'=>json_decode($text,true),'body'=>$text,'headers'=>$http_response_header];
}
function check(string $name,bool $ok): void {
    global $failed,$results;
    $results[]=['test'=>$name,'passed'=>$ok]; if(!$ok)$failed++;
    echo ($ok?'PASS':'FAIL')." $name\n";
}
function expect(string $name,string $method,string $path,int $status,mixed $body=null,?string $token=null): array {
    $r=callApi($method,$path,$body,$token);check($name,$r['status']===$status);return $r;
}
$login=expect('Вход руководителя','POST','/api/auth/login',200,['email'=>'manager@example.test','password'=>$password]);$manager=$login['data']['token'];
check('Открытый токен: 64 hex',preg_match('/^[a-f0-9]{64}$/D',$manager)===1);
check('Срок токена около 2 часов',abs(strtotime($login['data']['expires_at'])-time()-7200)<10);
check('В ответе входа нет password_hash',!str_contains($login['body'],'password_hash'));
$operator=expect('Вход оператора','POST','/api/auth/login',200,['email'=>'operator@example.test','password'=>$password])['data']['token'];
foreach(['/api/tickets','/api/categories','/api/staff','/api/auth/me','/api/unknown'] as $p)expect('Без токена '.$p,'GET',$p,401);
expect('Поддельный токен','GET','/api/tickets',401,null,str_repeat('a',64));
$bad=expect('Неверный пароль','POST','/api/auth/login',401,['email'=>'manager@example.test','password'=>'wrong']);
$unknown=expect('Неизвестная почта','POST','/api/auth/login',401,['email'=>'absent@example.test','password'=>'wrong']);
check('Одинаковая ошибка почты и пароля',$bad['body']===$unknown['body']);
expect('SQL-инъекция при входе','POST','/api/auth/login',401,['email'=>"' OR 1=1 --",'password'=>$password]);
expect('Некорректный JSON','POST','/api/auth/login',400,'{');
expect('Массив вместо объекта','POST','/api/auth/login',400,'[]');
expect('Неверные типы входа','POST','/api/auth/login',422,['email'=>[], 'password'=>1]);
$me=expect('Пользователь /me','GET','/api/auth/me',200,null,$manager);
check('Нет пароля и хеша в /me',!str_contains($me['body'],'password'));
foreach(['tickets','categories','staff'] as $resource){
 $r=expect('Список '.$resource,'GET','/api/'.$resource,200,null,$operator);
 check('Нет хеша в '.$resource,!str_contains($r['body'],'password_hash'));
 expect('Одна запись '.$resource,'GET','/api/'.$resource.'/1',200,null,$manager);
 expect('Несуществующая запись '.$resource,'GET','/api/'.$resource.'/999999',404,null,$manager);
 expect('Запрет удаления '.$resource,'DELETE','/api/'.$resource.'/1',403,null,$operator);
}
$r=expect('Начальные 6 заявок','GET','/api/tickets',200,null,$manager);check('Количество равно 6',count($r['data'])===6);
$r=expect('Поиск кириллицей','GET','/api/tickets?q='.urlencode('КОМПЬЮТЕР'),200,null,$manager);check('Поиск без учёта регистра',count($r['data'])===1);
$r=expect('SQL-инъекция в поиске','GET','/api/tickets?q='.urlencode("' OR 1=1 --"),200,null,$manager);check('Инъекция не возвращает строки',$r['data']===[]);
foreach(['status=bad','category_id=x','sort=id%3BDROP%20TABLE%20tickets','order=bad','q%5B%5D=x'] as $q)expect('Неверный фильтр '.$q,'GET','/api/tickets?'.$q,422,null,$manager);
$r=expect('Фильтр статуса и категории','GET','/api/tickets?status=done&category_id=2',200,null,$manager);check('Совместные фильтры',count($r['data'])===1 && $r['data'][0]['id']===6);
$r=expect('Сортировка по ID desc','GET','/api/tickets?sort=id&order=desc',200,null,$manager);check('ID в обратном порядке',array_column($r['data'],'id')===[6,5,4,3,2,1]);
expect('Список заявок категории','GET','/api/categories/1/tickets',200,null,$manager);
expect('Неизвестная категория связанных записей','GET','/api/categories/999999/tickets',404,null,$manager);
expect('Защита категории с заявками','DELETE','/api/categories/1',409,null,$manager);
expect('Защита сотрудника с зависимостями','DELETE','/api/staff/1',409,null,$manager);
expect('Оператор не создаёт справочник','POST','/api/categories',403,['title'=>'Категория','owner_id'=>1],$operator);
expect('Оператор не меняет сотрудников','PATCH','/api/staff/1',403,['name'=>'Новый сотрудник'],$operator);
expect('Пустая заявка','POST','/api/tickets',422,(object)[],$manager);
$data=['title'=>'Проверка API','description'=>'Учебная проверка','category_id'=>1,'due_date'=>null];
foreach([['category_id'=>'1'],['due_date'=>''],['due_date'=>'2026-02-30'],['assignee_id'=>99999],['priority'=>'bad']] as $invalid)expect('Неверное поле '.key($invalid),'POST','/api/tickets',422,array_replace($data,$invalid),$manager);
$r=expect('Создание оператором','POST','/api/tickets',201,$data,$operator);$id=$r['data']['id'];
check('Location новой заявки',in_array('Location: /api/tickets/'.$id,$r['headers'],true));
check('Дата null сохраняется',$r['data']['due_date']===null);
expect('Изменение оператором','PATCH','/api/tickets/'.$id,200,['status'=>'done','due_date'=>'2026-12-01'],$operator);
$r=expect('PUT сохраняет остальные поля','PUT','/api/tickets/'.$id,200,['title'=>'Изменённая заявка','id'=>99999],$manager);
check('Защита ID и сохранение статуса',$r['data']['id']===$id&&$r['data']['status']==='done');
expect('Удаление руководителем','DELETE','/api/tickets/'.$id,204,null,$manager);
expect('Удалённая запись недоступна','GET','/api/tickets/'.$id,404,null,$manager);
foreach(['categories'=>['title'=>'Тестовая категория','owner_id'=>1],'staff'=>['name'=>'Тестовый сотрудник','email'=>'test@example.test']] as $res=>$body){
 $r=expect('Создание '.$res,'POST','/api/'.$res,201,$body,$manager);$id=$r['data']['id'];
 expect('Дубликат '.$res,'POST','/api/'.$res,409,$body,$manager);
 expect('PATCH '.$res,'PATCH','/api/'.$res.'/'.$id,200,$res==='staff'?['role'=>'Оператор']:['description'=>'Изменено'],$manager);
 expect('PUT '.$res,'PUT','/api/'.$res.'/'.$id,200,$res==='staff'?['name'=>'Изменённый сотрудник']:['title'=>'Изменённая категория'],$manager);
 expect('Удаление '.$res,'DELETE','/api/'.$res.'/'.$id,204,null,$manager);
}
expect('Метод не разрешён','OPTIONS','/api/tickets',405,null,$manager);
expect('Неизвестный маршрут','GET','/api/nothing',404,null,$manager);
// Дополнительные проверки ЛР10 выполняются на той же небольшой учебной БД.
use App\Core\Cache;
function cacheHeader(array $response): string {
    foreach ($response['headers'] as $line) if (stripos($line,'X-Cache:')===0) return trim(substr($line,8));
    return '';
}
$redis=Cache::redis();check('Redis доступен',$redis!==null);
if (!$redis) { echo "Redis обязателен для кеш-тестов\n"; exit(1); }
Cache::clear();
Cache::set('test:false',false,10);$found=false;$value=Cache::get('test:false',$found);
check('Кеш сохраняет false',$found && $value===false);
Cache::set('test:empty',[],10);$found=false;$value=Cache::get('test:empty',$found);
check('Кеш сохраняет пустой массив',$found && $value===[]);
$ttl=$redis->ttl(Cache::key('test:empty'));check('TTL с разбросом 10–11 секунд',$ttl>=9&&$ttl<=11);
Cache::set('test:expire','value',1);usleep(1100000);$found=false;Cache::get('test:expire',$found);check('TTL удаляет запись',!$found);
$redis->setex(Cache::key('test:corrupt'),30,'not-json');
$value=Cache::remember('test:corrupt',30,fn()=>['restored'=>true]);
check('Повреждённый JSON безопасно заменяется',$value===['restored'=>true]&&Cache::status()==='MISS');
Cache::clear();
foreach(['/api/categories','/api/tickets/1','/api/tickets?limit=2&page=1','/api/reports/summary'] as $path){
 $a=callApi('GET',$path,null,$manager);$b=callApi('GET',$path,null,$manager);
 check('Первый MISS '.$path,$a['status']===200&&cacheHeader($a)==='MISS');
 check('Повторный HIT '.$path,$b['status']===200&&cacheHeader($b)==='HIT'&&$a['body']===$b['body']);
}
$a=callApi('GET','/api/tickets?page=1&limit=2',null,$manager);$b=callApi('GET','/api/tickets?limit=2&page=1',null,$manager);
check('Порядок query-параметров не меняет ключ',cacheHeader($a)==='HIT'&&$a['body']===$b['body']);
$a=callApi('GET','/api/tickets?limit=2&page=2',null,$manager);
check('Страница включена в ключ',cacheHeader($a)==='MISS'&&$a['data'][0]['id']===3);
foreach(['page=0','page=abc','limit=101','limit=0'] as $q)expect('Неверная пагинация '.$q,'GET','/api/tickets?'.$q,422,null,$manager);
$a=callApi('GET','/api/tickets',null,$manager,"X-Cache-Mode: off\r\n");
check('Отладочный обход кеша',cacheHeader($a)===(config('debug')?'BYPASS':'MISS') || (!config('debug')&&cacheHeader($a)==='HIT'));
// Прогрев всех зависимых значений перед изменением.
foreach(['/api/tickets','/api/reports/summary','/api/tickets/1'] as $path)callApi('GET',$path,null,$manager);
$created=callApi('POST','/api/tickets',['title'=>'Кеш-тест','description'=>'Проверка инвалидации','category_id'=>1],$manager);
$id=$created['data']['id'];check('POST для проверки кеша',$created['status']===201);
$a=callApi('GET','/api/tickets',null,$manager);$b=callApi('GET','/api/reports/summary',null,$manager);
check('POST инвалидирует список',cacheHeader($a)==='MISS'&&count($a['data'])===7);
check('POST инвалидирует отчёт',cacheHeader($b)==='MISS'&&array_sum(array_column($b['data'],'total'))===7);
callApi('GET','/api/tickets/'.$id,null,$manager);
callApi('PATCH','/api/tickets/'.$id,['title'=>'Новое название кеш-теста'],$manager);
$a=callApi('GET','/api/tickets/'.$id,null,$manager);check('PATCH инвалидирует карточку',cacheHeader($a)==='MISS'&&$a['data']['title']==='Новое название кеш-теста');
$a=callApi('GET','/api/tickets',null,$manager);check('PATCH инвалидирует список',cacheHeader($a)==='MISS');
$a=callApi('GET','/api/reports/summary',null,$manager);check('PATCH инвалидирует отчёт',cacheHeader($a)==='MISS');
callApi('DELETE','/api/tickets/'.$id,null,$manager);
$a=callApi('GET','/api/tickets/'.$id,null,$manager);check('DELETE не оставляет старую карточку',$a['status']===404&&cacheHeader($a)==='MISS');
$a=callApi('GET','/api/tickets',null,$manager);check('DELETE инвалидирует список',cacheHeader($a)==='MISS'&&count($a['data'])===6);
$a=callApi('GET','/api/reports/summary',null,$manager);check('DELETE инвалидирует отчёт',cacheHeader($a)==='MISS'&&array_sum(array_column($a['data'],'total'))===6);
callApi('GET','/api/categories',null,$manager);
$c=callApi('POST','/api/categories',['title'=>'Категория кеш-теста','owner_id'=>1],$manager);$cid=$c['data']['id'];
$a=callApi('GET','/api/categories',null,$manager);check('POST категории инвалидирует справочник',cacheHeader($a)==='MISS'&&count($a['data'])===4);
callApi('GET','/api/reports/summary',null,$manager);
callApi('PATCH','/api/categories/'.$cid,['title'=>'Переименованная категория'],$manager);
$a=callApi('GET','/api/categories',null,$manager);check('PATCH категории обновляет справочник',cacheHeader($a)==='MISS'&&end($a['data'])['title']==='Переименованная категория');
$a=callApi('GET','/api/reports/summary',null,$manager);check('PATCH категории обновляет названия отчёта',cacheHeader($a)==='MISS'&&end($a['data'])['category_title']==='Переименованная категория');
callApi('DELETE','/api/categories/'.$cid,null,$manager);
$a=callApi('GET','/api/categories',null,$manager);check('DELETE категории инвалидирует справочник',cacheHeader($a)==='MISS'&&count($a['data'])===3);
$a=callApi('GET','/api/tickets',null,$operator);check('Данные кеша доступны обеим разрешённым ролям',$a['status']===200);
$a=callApi('DELETE','/api/tickets/1',null,$operator);check('Прогретый кеш не обходит авторизацию',$a['status']===403);
// clear не затрагивает чужой префикс.
$redis->set('other-lab12-test:keep','ok');Cache::clear();
check('Очистка ограничена префиксом',$redis->get('other-lab12-test:keep')==='ok');$redis->del('other-lab12-test:keep');
expect('Выход отзывает токен','POST','/api/auth/logout',204,null,$operator);
expect('Отозванный токен','GET','/api/tickets',401,null,$operator);
$again=expect('Повторный вход','POST','/api/auth/login',200,['email'=>'operator@example.test','password'=>$password]);
expect('Выход после повторного входа','POST','/api/auth/logout',204,null,$again['data']['token']);
expect('Выход руководителя','POST','/api/auth/logout',204,null,$manager);

echo "\nЛР11. Очередь и CSV-отчёт\n";
use App\Core\{ClickHouse, Database, Events, Queue, Search};
use App\Jobs\EventsExportJob;

function responseHeader(array $response, string $name): ?string
{
    foreach ($response['headers'] as $line) {
        if (stripos($line, $name . ':') === 0) {
            return trim(substr($line, strlen($name) + 1));
        }
    }
    return null;
}

function runCli(string $script, array $arguments = []): array
{
    $parts = [PHP_BINARY, BASE_PATH . '/bin/' . $script . '.php', ...$arguments];
    exec(implode(' ', array_map('escapeshellarg', $parts)) . ' 2>&1', $lines, $code);
    return [$code, implode("\n", $lines)];
}

function countWaitingJobs(string $type): int
{
    $jobs = Cache::redis()->lRange(Queue::READY, 0, -1);
    return count(array_filter($jobs, static fn(string $job): bool => json_decode($job, true)['type'] === $type));
}

$pdo = Database::connection();
$queue = new Queue();
$queue->clear();
[$queueCode, $queueOutput] = runCli('queue-check');
check('Очередь поддерживает push, BLMOVE и ack', $queueCode === 0 && str_contains($queueOutput, 'Очередь работает'));

$operatorLogin = expect('Вход оператора для ЛР12', 'POST', '/api/auth/login', 200, ['email' => 'operator@example.test', 'password' => $password]);
$managerLogin = expect('Вход руководителя для ЛР12', 'POST', '/api/auth/login', 200, ['email' => 'manager@example.test', 'password' => $password]);
$operator = $operatorLogin['data']['token'];
$operatorId = $operatorLogin['data']['user']['id'];
$manager = $managerLogin['data']['token'];
$managerId = $managerLogin['data']['user']['id'];

$ticket = expect('Создание заявки', 'POST', '/api/tickets', 201, $data, $operator);
$ticketId = $ticket['data']['id'];
$updated = expect('Смена статуса и приоритета', 'PATCH', "/api/tickets/$ticketId", 200, ['status' => 'done', 'priority' => 'high'], $operator);
$job = responseHeader($updated, 'X-Job-Id');
check('Задание уведомления ждёт воркера', $job !== null && countWaitingJobs('notification') === 1);
$nameOnly = expect('Изменение только темы заявки', 'PATCH', "/api/tickets/$ticketId", 200, ['title' => 'Итоговая тема'], $operator);
check('Правка темы не порождает уведомление', responseHeader($nameOnly, 'X-Job-Id') === null && countWaitingJobs('notification') === 1);

$report = expect('Заказ фонового отчёта', 'POST', '/api/reports', 202, (object) [], $manager);
$reportId = $report['data']['id'];
expect('Чужой отчёт закрыт для оператора', 'GET', "/api/reports/$reportId", 403, null, $operator);
expect('Отчёт ещё не готов', 'GET', "/api/reports/$reportId/download", 409, null, $manager);
[$workerCode, $workerOutput] = runCli('worker', ['--drain']);
check('Воркер выполнил уведомление и отчёт', $workerCode === 0 && str_contains($workerOutput, (string) $job)
    && str_contains($workerOutput, '(report)') && array_sum($queue->stats()) === 0);
$notifications = expect('Чтение уведомлений руководителем', 'GET', '/api/notifications', 200, null, $manager);
check('Уведомление связано с заявкой и заданием', count(array_filter(
    $notifications['data'], static fn(array $row): bool => $row['job_id'] === $job && $row['ticket_id'] === $ticketId
)) === 1);
$done = expect('Готовность отчёта', 'GET', "/api/reports/$reportId", 200, null, $manager);
check('Воркер обновил статус и путь скачивания', $done['data']['status'] === 'done'
    && $done['data']['download_url'] === "/api/reports/$reportId/download");
$csv = expect('Скачивание CSV', 'GET', "/api/reports/$reportId/download", 200, null, $manager);
check('В CSV есть BOM и кириллица', str_starts_with($csv['body'], "\xEF\xBB\xBF") && str_contains($csv['body'], 'Категория'));

echo "\nЛР12. Запись событий\n";
function eventFor(array $response, string $type): array
{
    $id = responseHeader($response, 'X-Request-Id');
    $query = Database::connection()->prepare('SELECT * FROM events WHERE request_id = ? AND type = ?');
    $query->execute([$id, $type]);
    $rows = $query->fetchAll();
    if (count($rows) !== 1) {
        return [];
    }
    $event = $rows[0];
    $event['details'] = json_decode($event['details'], true, 512, JSON_THROW_ON_ERROR);
    return $event;
}

$event = eventFor($managerLogin, 'login');
check('Вход записан с request_id, пользователем и ролью', ($event['user_id'] ?? null) === $managerId
    && $event['category'] === 'auth' && $event['entity_id'] === $managerId
    && $event['details'] === ['role' => 'manager', 'email' => 'manager@example.test']
    && preg_match('/^[a-f0-9]{16}$/D', $event['request_id']) === 1);
$serialized = json_encode($event, JSON_THROW_ON_ERROR);
check('В событии входа отсутствуют пароль и токен', !str_contains($serialized, $password)
    && !str_contains($serialized, $manager) && !str_contains($serialized, 'password_hash'));

$secret = 'event-test-private-sentinel';
$failedLogins = [
    ['operator@example.test', 'wrong_password', $operatorId],
    ['unknown@example.test', 'unknown_email', null],
];
foreach ($failedLogins as [$email, $reason, $userId]) {
    $response = expect('Неудачный вход: ' . $reason, 'POST', '/api/auth/login', 401, ['email' => $email, 'password' => $secret]);
    $event = eventFor($response, 'login_failed');
    check('Подробности неудачного входа: ' . $reason, $event !== [] && $event['user_id'] === $userId
        && $event['category'] === 'auth' && $event['details']['reason'] === $reason
        && $event['details']['email'] === $email && !str_contains(json_encode($event), $secret));
}

$event = eventFor($ticket, 'ticket_created');
check('Создание содержит автора, объект, тему и категорию', ($event['user_id'] ?? null) === $operatorId
    && $event['entity_type'] === 'ticket' && $event['entity_id'] === $ticketId
    && $event['details']['title'] === $data['title'] && $event['details']['category_id'] === 1);
$event = eventFor($updated, 'ticket_updated');
check('Обновление содержит фактические изменённые поля и переход статуса', ($event['entity_id'] ?? null) === $ticketId
    && $event['details']['changed'] === ['status', 'priority'] && $event['details']['status'] === ['new', 'done']);
$event = eventFor($nameOnly, 'ticket_updated');
check('Свой тест: при правке темы в changed только title', ($event['details']['changed'] ?? []) === ['title']
    && !isset($event['details']['status']));
$deleted = expect('Удаление заявки', 'DELETE', "/api/tickets/$ticketId", 204, null, $manager);
$event = eventFor($deleted, 'ticket_deleted');
check('Удаление сохраняет название удалённой заявки', ($event['entity_id'] ?? null) === $ticketId
    && $event['details']['title'] === 'Итоговая тема');
$missing = expect('Повторное удаление несуществующей заявки', 'DELETE', "/api/tickets/$ticketId", 404, null, $manager);
check('HTTP 404 не создаёт ticket_deleted', eventFor($missing, 'ticket_deleted') === []);

$category = expect('Создание категории', 'POST', '/api/categories', 201, ['title' => 'Категория журнала', 'owner_id' => 1], $manager);
$categoryId = $category['data']['id'];
$changedCategory = expect('Правка категории', 'PATCH', "/api/categories/$categoryId", 200, ['description' => 'Проверка'], $manager);
$removedCategory = expect('Удаление категории', 'DELETE', "/api/categories/$categoryId", 204, null, $manager);
foreach (['created' => $category, 'updated' => $changedCategory, 'deleted' => $removedCategory] as $action => $response) {
    $event = eventFor($response, 'category_' . $action);
    check("Событие категории: $action", ($event['entity_id'] ?? null) === $categoryId
        && $event['user_id'] === $managerId && $event['details']['title'] === 'Категория журнала'
        && ($action !== 'updated' || $event['details']['changed'] === ['description']));
}
$invalid = expect('Некорректная заявка', 'POST', '/api/tickets', 422, (object) [], $manager);
check('HTTP 422 не создаёт ticket_created или server_error', eventFor($invalid, 'ticket_created') === []
    && eventFor($invalid, 'server_error') === []);

if (config('debug')) {
    $failure = expect('Учебное исключение', 'GET', '/api/debug/error?private=' . $secret, 500, null, $manager);
    $event = eventFor($failure, 'server_error');
    check('Исключение содержит автора, путь без query, класс, файл и строку', ($event['category'] ?? null) === 'system'
        && $event['user_id'] === $managerId && $event['details']['path'] === '/api/debug/error'
        && $event['details']['method'] === 'GET' && $event['details']['code'] === 500
        && $event['details']['class'] === RuntimeException::class && $event['details']['line'] > 0
        && $event['details']['file'] === 'app/Controllers/Api/DebugController.php'
        && !str_contains(json_encode($event), $secret));
} else {
    expect('Учебный маршрут отключён без APP_DEBUG', 'GET', '/api/debug/error', 404, null, $manager);
}

$checkClean = Events::clean([
    'Authorization' => $secret, 'session_id' => $secret,
    'nested' => ['ToKeN' => $secret, (object) ['passwordHash' => $secret, 'priority' => 'medium']],
]);
check('Секретные ключи удалены из массивов и объектов', json_encode($checkClean) === '{"nested":[{"priority":"medium"}]}');
[$checkCode, $checkOutput] = runCli('events-check');
check('Скрипт events-check подтверждает реальную запись без секретов', $checkCode === 0 && str_contains($checkOutput, 'Журнал работает.'));

$logout = expect('Выход оператора', 'POST', '/api/auth/logout', 204, null, $operator);
check('При выходе сохранён автор', (eventFor($logout, 'logout')['user_id'] ?? null) === $operatorId);
$operator = expect('Вход для проверки отказа журнала', 'POST', '/api/auth/login', 200,
    ['email' => 'operator@example.test', 'password' => $password])['data']['token'];
// Ограничение запрещает новые logout даже при существующих строках: так проверяем отказ INSERT в ходе транзакции.
$pdo->exec("ALTER TABLE events ADD CONSTRAINT test_event_write CHECK (type <> 'logout') NOT VALID");
try {
    $failedAudit = expect('Выход сохраняет 204 при отказе INSERT в журнал', 'POST', '/api/auth/logout', 204, null, $operator);
    check('Откат записи события сохранил отзыв токена', eventFor($failedAudit, 'logout') === []
        && callApi('GET', '/api/auth/me', null, $operator)['status'] === 401);
} finally {
    $pdo->exec('ALTER TABLE events DROP CONSTRAINT test_event_write');
}

echo "\nЛР12. Чтение и аналитика\n";
expect('Журнал без авторизации', 'GET', '/api/events', 401);
$operator = expect('Вход оператора для проверки доступа', 'POST', '/api/auth/login', 200,
    ['email' => 'operator@example.test', 'password' => $password])['data']['token'];
expect('Журнал закрыт оператору', 'GET', '/api/events', 403, null, $operator);
$history = expect('Руководитель читает журнал', 'GET', '/api/events?limit=10', 200, null, $manager);
$totalEvents = (int) $pdo->query('SELECT COUNT(*) FROM events')->fetchColumn();
check('Лимит и X-Total-Count', count($history['data']) === 10
    && responseHeader($history, 'X-Total-Count') === (string) $totalEvents);
$second = callApi('GET', '/api/events?limit=5&offset=5', null, $manager);
check('Вторая страница совпадает со строками 6–10', $second['data'] === array_slice($history['data'], 5, 5));
$empty = callApi('GET', '/api/events?offset=2147483648', null, $manager);
check('Пустая страница сохраняет общий счётчик', $empty['status'] === 200 && $empty['data'] === []
    && responseHeader($empty, 'X-Total-Count') === (string) $totalEvents);
$trimmed = callApi('GET', '/api/events?limit=100000', null, $manager);
check('Большой положительный лимит ограничен 500', $trimmed['status'] === 200 && count($trimmed['data']) === min(500, $totalEvents));
$asc = callApi('GET', '/api/events?sort=time', null, $manager);
$actualOrder = array_map(static fn(array $row): array => [$row['occurred_at'], $row['id']], $asc['data']);
$expectedOrder = $actualOrder;
sort($expectedOrder);
check('Сортировка от старых событий с устойчивым порядком по id', $actualOrder === $expectedOrder);

$today = $pdo->query('SELECT CURRENT_DATE::text')->fetchColumn();
$f = callApi('GET', "/api/events?type=login&user_id=$managerId&from=$today&to=$today", null, $manager);
$sql = $pdo->prepare("SELECT COUNT(*) FROM events WHERE type = 'login' AND user_id = ? AND occurred_at::date = CURRENT_DATE");
$sql->execute([$managerId]);
check('Сочетаются тип, участник и обе включительные даты', $f['status'] === 200 && $f['data'] !== []
    && responseHeader($f, 'X-Total-Count') === (string) $sql->fetchColumn()
    && array_unique(array_column($f['data'], 'type')) === ['login']
    && array_unique(array_column($f['data'], 'user_id')) === [$managerId]);
check('Свой тест: руководитель находит свой вход по X-Request-Id и получает имя', in_array(
    responseHeader($managerLogin, 'X-Request-Id'), array_column($f['data'], 'request_id'), true
) && $f['data'][0]['user_name'] === $managerLogin['data']['user']['name']);
$unknown = callApi('GET', '/api/events?type=login_failed&limit=500', null, $manager);
check('LEFT JOIN возвращает события с неизвестным автором', count(array_filter($unknown['data'],
    static fn(array $row): bool => $row['user_id'] === null && $row['user_name'] === null
)) > 0);
foreach ([
    'type=wrong' => 'type', 'type%5B%5D=login' => 'type', 'sort=id' => 'sort', 'user_id=2147483648' => 'user_id',
    'from=2026-02-30' => 'from', 'from=2026-01-03&to=2026-01-01' => 'to', 'limit=0' => 'limit', 'offset=-1' => 'offset',
] as $case => $field) {
    $r = callApi('GET', '/api/events?' . $case, null, $manager);
    check("HTTP 422 и описание поля $field ($case)", $r['status'] === 422 && isset($r['data']['errors'][$field]));
}

$fixture = bin2hex(random_bytes(8));
$insert = $pdo->prepare("INSERT INTO events (occurred_at, type, category, description, ip, request_id)
    VALUES (CURRENT_DATE - INTERVAL '2 days' + CAST(? AS interval), 'login_failed', 'auth', 'Контроль аналитики', ?, ?)");
try {
    for ($i = 0; $i < 9; $i++) {
        $insert->execute(['10 hours 59 minutes', $i < 5 ? '198.51.100.27' : '198.51.100.28', $fixture]);
    }
    $sameDay = $pdo->query("SELECT (CURRENT_DATE - 2)::text")->fetchColumn();
    $dayRows = callApi('GET', "/api/events?type=login_failed&from=$sameDay&to=$sameDay&limit=500", null, $manager);
    check('События позднего часа входят в верхнюю границу фильтра', count(array_filter($dayRows['data'],
        static fn(array $row): bool => $row['request_id'] === $fixture
    )) === 9);

    [$analyticsCode, $analyticsOutput] = runCli('analytics', ['--json']);
    $analytics = json_decode($analyticsOutput, true) ?? [];
    check('analytics.php выполняет все семь запросов', $analyticsCode === 0 && count($analytics) === 7);
    $queries = array_values($analytics);
    $total = (int) $pdo->query('SELECT COUNT(*) FROM events')->fetchColumn();
    $byDay = (int) $pdo->query("SELECT COUNT(*) FROM events WHERE occurred_at >= NOW() - INTERVAL '14 days'")->fetchColumn();
    check('Суммы по типам, категориям, дням и часам совпадают с таблицей',
        array_sum(array_column($queries[1] ?? [], 'total')) === $total
        && array_sum(array_column($queries[3] ?? [], 'total')) === $byDay
        && array_sum(array_column($queries[4] ?? [], 'total')) === $total
        && array_sum(array_column($queries[5] ?? [], 'total')) === $total);
    check('Доли категорий округлены и дают около 100%', abs(array_sum(array_column($queries[4] ?? [], 'percent')) - 100) < 0.2);
    $bursts = array_column($queries[6] ?? [], 'failures', 'ip');
    check('Свой тест: порог срабатывает на пяти попытках, четыре остаются ниже порога',
        ($bursts['198.51.100.27'] ?? null) === 5 && !isset($bursts['198.51.100.28']));
} finally {
    $pdo->prepare('DELETE FROM events WHERE request_id = ?')->execute([$fixture]);
}
if (!in_array('--skip-search', $argv, true)) {
    echo "\nЛР13. Подключение и индекс\n";

    [$code, $output] = runCli('search-check');
    check('Связь с OpenSearch 2.17.1', $code === 0 && str_contains($output, '2.17.1'));
    [$code, $output] = runCli('reindex');
    check('Полная переиндексация шести заявок', $code === 0 && str_contains($output, 'заявок: 6'));
    $alias = Search::alias();
    $mapping = Search::request('GET', "/$alias/_mapping")['json'];
    $fields = reset($mapping)['mappings']['properties'];
    check('Один индекс и анализатор russian в трёх полях', count($mapping) === 1
        && $fields['title']['analyzer'] === 'russian' && $fields['description']['analyzer'] === 'russian'
        && $fields['category_title']['analyzer'] === 'russian');
    check('Типы полей фильтров и даты', $fields['status']['type'] === 'keyword'
        && $fields['priority']['type'] === 'keyword' && $fields['category_id']['type'] === 'integer'
        && $fields['due_date']['format'] === 'yyyy-MM-dd');
    $analysis = Search::request('POST', "/$alias/_analyze", ['analyzer' => 'russian', 'text' => 'компьютеры компьютером']);
    check('Словоформы сводятся к одной основе', array_unique(array_column($analysis['json']['tokens'], 'token')) === ['компьютер']);
    try {
        Search::bulk([['id' => 99999, 'due_date' => 'ошибка']], $alias);
        check('Ошибка даты в bulk обнаружена', false);
    } catch (RuntimeException $error) {
        check('Ошибка даты в bulk обнаружена', $error->getCode() === 502 && str_contains($error->getMessage(), 'due_date'));
    }
    $reindex = Search::reindexAll();
    check('Повторная индексация заменяет индекс и сохраняет число документов', $reindex['count'] === 6
        && count($reindex['removed']) === 1 && count(Search::request('GET', '/_cat/indices/tickets_v*', null, ['format' => 'json'])['json']) === 1);

    echo "\nЛР13. Полнотекстовый поиск\n";
    function searchApi(string $q, string $token, array $params = [], string $headers = ''): array
    {
        return callApi('GET', '/api/search?' . http_build_query(['q' => $q] + $params), null, $token, $headers);
    }
    expect('Поиск требует авторизации', 'GET', '/api/search?q=test', 401);
    foreach (['q=', 'q%5B%5D=x', 'q=test&limit=0', 'q=test&offset=10000',
        'q=test&status=bad', 'q=test&priority=bad', 'q=test&category_id=bad'] as $query) {
        expect('Ошибка параметра ' . $query, 'GET', '/api/search?' . $query, 422, null, $operator);
    }
    foreach ([
        ['компьютеры', 1, 'Название выше описания и учитывается словоформа'],
        ['принтре', 4, 'Опечатка в слове принтер'],
        ['доступа восстановление', 3, 'Обратный порядок слов'],
        ['оборудование', 1, 'Слово только из категории'],
        ['лицензии', 2, 'Слово только из описания'],
    ] as [$q, $expectedId, $label]) {
        $found = searchApi($q, $operator);
        check($label, $found['status'] === 200 && ($found['data']['results'][0]['id'] ?? null) === $expectedId);
    }
    $found = searchApi('оборудование', $manager, ['limit' => 1]);
    $next = searchApi('оборудование', $manager, ['limit' => 1, 'offset' => 1]);
    check('Пагинация стабильна, счётчик показывает обе заявки', $found['data']['total'] === 2
        && responseHeader($found, 'X-Total-Count') === '2' && count($found['data']['results']) === 1
        && ($next['data']['results'][0]['id'] ?? null) === 4);
    check('Подсветка совпадения в категории', ($found['data']['results'][0]['highlight']['category_title'] ?? null) === '<mark>Оборудование</mark>');
    $filtered = searchApi('оборудование', $operator, ['status' => 'new', 'priority' => 'high', 'category_id' => 1]);
    check('Три фильтра применяются одновременно', array_column($filtered['data']['results'], 'id') === [1]);
    check('Фильтр исключает подходящий текст другой категории',
        searchApi('оборудование', $operator, ['category_id' => 2])['data']['total'] === 0);
    $empty = searchApi('абракадабра', $operator);
    check('Пустой результат: 200 и сообщение', $empty['status'] === 200 && $empty['data']['results'] === []
        && $empty['data']['total'] === 0 && $empty['data']['message'] !== null);
    $event = eventFor($empty, 'search');
    check('Запись поискового события без результатов', ($event['category'] ?? null) === 'search'
        && $event['user_id'] === $operatorId && $event['details']['found'] === 0 && $event['details']['q'] === 'абракадабра'
        && $event['details']['engine'] === 'opensearch' && is_int($event['details']['took_ms']));
    $longQuery = str_repeat('а', 230);
    $long = searchApi($longQuery, $operator);
    check('Текст поискового события усечён до 200 символов', mb_strlen(eventFor($long, 'search')['details']['q'] ?? '') === 200);
    expect('Оператор не читает журнал поиска', 'GET', '/api/events?type=search', 403, null, $operator);
    $events = expect('Руководитель читает журнал поиска', 'GET', '/api/events?type=search', 200, null, $manager);
    check('В ответе журнала только поисковые события', $events['data'] !== [] && array_unique(array_column($events['data'], 'type')) === ['search']);
    [$analyticsCode, $analyticsOutput] = runCli('analytics', ['--search', '--json']);
    $frequent = json_decode($analyticsOutput, true)['Поисковые запросы'] ?? [];
    check('SQL считает популярные запросы и нулевые результаты', $analyticsCode === 0
        && (array_column($frequent, 'no_results', 'query')['абракадабра'] ?? null) === 1);

    if (config('debug')) {
        $fallback = searchApi('принтер', $manager, ['category_id' => 1], "X-Search-Mode: postgres\r\n");
        check('Резервный поиск возвращает те же поля и заголовок', $fallback['status'] === 200
            && responseHeader($fallback, 'X-Search-Engine') === 'postgres' && $fallback['data']['engine'] === 'postgres'
            && $fallback['data']['results'][0]['id'] === 4 && $fallback['data']['results'][0]['highlight'] === []);
        $literal = searchApi('%', $manager, [], "X-Search-Mode: postgres\r\n");
        check('Резервный поиск считает % буквальным символом', $literal['data']['total'] === 0);
    }

    echo "\nЛР13. Согласованность индекса\n";
    $queue->clear();
    $testTicket = expect('Создать заявку для поиска', 'POST', '/api/tickets', 201, [
        'title' => 'Калибровка <b>плоттера</b>', 'description' => 'Нужна новая настройка.', 'category_id' => 1,
    ], $operator);
    $testId = $testTicket['data']['id'];
    $docPath = "/$alias/_doc/$testId";
    check('Без воркера новая заявка ждёт и отсутствует в индексе', countWaitingJobs('search_index') === 1
        && Search::request('GET', $docPath)['status'] === 404);
    [$workerCode, $workerOutput] = runCli('worker', ['--until-empty']);
    check('Воркер записывает поисковый документ', $workerCode === 0 && str_contains($workerOutput, '(search_index)')
        && Search::request('GET', $docPath)['status'] === 200);
    $highlighted = searchApi('плоттер', $operator)['data']['results'][0]['highlight']['title'] ?? '';
    check('HTML в теме экранирован, тег mark сохранён', str_contains($highlighted, '&lt;b&gt;')
        && !str_contains($highlighted, '<b>') && str_contains($highlighted, '<mark>плоттера</mark>'));
    expect('Переименовать заявку', 'PATCH', "/api/tickets/$testId", 200, ['title' => 'Юстировка plotunit'], $operator);
    check('До воркера поиск читает старую копию', searchApi('плоттер', $operator)['data']['total'] === 1
        && searchApi('plotunit', $operator)['data']['total'] === 0);
    runCli('worker', ['--until-empty']);
    check('После воркера видна новая тема', searchApi('plotunit', $operator)['data']['total'] === 1
        && searchApi('плоттер', $operator)['data']['total'] === 0);
    expect('Переименовать категорию с заявками', 'PATCH', '/api/categories/1', 200, ['title' => 'Периферия'], $manager);
    runCli('worker', ['--until-empty']);
    check('Обновлено название категории во всех её документах',
        array_column(Search::search('периферия', '', 1)['results'], 'category_title') === ['Периферия', 'Периферия', 'Периферия']);
    expect('Восстановить исходное название категории', 'PATCH', '/api/categories/1', 200, ['title' => 'Оборудование'], $manager);
    expect('Удалить поисковую заявку', 'DELETE', "/api/tickets/$testId", 204, null, $manager);
    $queue->push('search_index', ['ticket_id' => $testId]);
    runCli('worker', ['--until-empty']);
    check('Удалённая заявка исчезла, повтор задания безопасен', Search::request('GET', $docPath)['status'] === 404
        && searchApi('plotunit', $operator)['data']['total'] === 0 && array_sum($queue->stats()) === 0);

}

if (!in_array('--skip-analytics', $argv, true)) {
    echo "\nЛР14. ClickHouse и экспорт\n";
    check('ClickHouse отвечает по HTTP', ClickHouse::ping());
    [$code, $output] = runCli('clickhouse-init');
    check('Схема ClickHouse создаётся', $code === 0);
    $expected = (int) $pdo->query('SELECT count(*) FROM events')->fetchColumn();
    check('Полный перенос из PostgreSQL', EventsExportJob::exportAll(true) === $expected);
    $copy = ClickHouse::query('SELECT count() AS total, uniqExact(id) AS unique_ids FROM events')[0];
    check('Повторная выгрузка не создаёт дубликаты', EventsExportJob::exportAll() === 0
        && $copy['total'] === $expected && $copy['unique_ids'] === $expected);
    $queue->clear();
    $eventLogin = expect('Вход создаёт событие для ClickHouse', 'POST', '/api/auth/login', 200,
        ['email' => 'operator@example.test', 'password' => $password]);
    expect('Вторая запись в той же очереди', 'POST', '/api/auth/logout', 204, null, $eventLogin['data']['token']);
    check('Два события ставят одно задание экспорта', countWaitingJobs('events_export') === 1);
    [$code, $output] = runCli('worker', ['--drain']);
    check('Воркер выполнил экспорт и подтвердил задачу', $code === 0
        && str_contains($output, '(events_export)') && array_sum($queue->stats()) === 0);
    $requestId = responseHeader($eventLogin, 'X-Request-Id');
    $row = ClickHouse::query('SELECT type, user_id, user_role FROM events WHERE request_id = {request:String}',
        ['request' => $requestId]);
    check('Параметр HTTP и поля перенесённого события', $row === [['type' => 'login', 'user_id' => $operatorId, 'user_role' => 'operator']]);
    $unknown = ClickHouse::query("SELECT count() AS n FROM events WHERE type = 'login_failed' AND user_id = 0")[0]['n'];
    check('Неизвестный участник перенесён как user_id = 0', $unknown > 0);
    $pgGroups = $pdo->query('SELECT type, count(*) AS total FROM events GROUP BY type ORDER BY type')->fetchAll();
    $chGroups = ClickHouse::query('SELECT type, count() AS total FROM events GROUP BY type ORDER BY type');
    check('Число событий каждого типа совпало с PostgreSQL', $pgGroups == $chGroups);
    [$code, $output] = runCli('analytics-ch', ['--json']);
    check('Все аналитические SQL выполняются', $code === 0 && count(json_decode($output, true) ?? []) >= 7);
    $queries = array_values(json_decode($output, true) ?? []);
    $comparison = [
        2 => "SELECT occurred_at::date AS day, count(*) AS total FROM events
            WHERE occurred_at >= now() - interval '14 days' GROUP BY day ORDER BY day",
        3 => "SELECT u.name, u.role, count(*) AS actions FROM events e JOIN users u ON e.user_id = u.id
            GROUP BY u.id, u.name, u.role ORDER BY actions DESC, u.id LIMIT 5",
        4 => "SELECT category, count(*) AS total, round(100.0 * count(*) / sum(count(*)) OVER (), 1) AS percent
            FROM events WHERE occurred_at >= now() - interval '7 days'
            GROUP BY category ORDER BY total DESC, category",
        5 => "SELECT extract(hour FROM occurred_at)::int AS hour, count(*) AS total
            FROM events GROUP BY hour ORDER BY hour",
    ];
    foreach ($comparison as $index => $sql) {
        check("Запрос $index совпадает с PostgreSQL", ($queries[$index] ?? null) == $pdo->query($sql)->fetchAll());
    }
}

expect('Завершение сессии оператора', 'POST', '/api/auth/logout', 204, null, $operator);
expect('Завершение сессии руководителя', 'POST', '/api/auth/logout', 204, null, $manager);
echo 'TOTAL '.count($results).'; FAILED '.$failed."\n";
if(getenv('TEST_REPORT'))file_put_contents(getenv('TEST_REPORT'),json_encode($results,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
exit($failed?1:0);
