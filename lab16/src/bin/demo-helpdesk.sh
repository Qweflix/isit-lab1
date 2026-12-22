#!/usr/bin/env bash
# Техническая часть показа. Запускать в src с работающим сервером и отдельным воркером.
set -euo pipefail
base="${1:-http://127.0.0.1:8160}"
[[ "$base" =~ ^http://(localhost|127\.0\.0\.1):[0-9]+$ ]] || exit 2
SECONDS=0
api() {
  local token="$1" path="$2"
  shift 2
  curl -fsS --max-time 25 -H "Authorization: Bearer $token" -H 'Content-Type: application/json' "$@" "$base/api/$path"
}
field() {
  php -r 'echo json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR)[$argv[1]] ?? exit(1);' "$1"
}
login() {
  api '' auth/login -d "{\"email\":\"$1@example.com\",\"password\":\"123456\"}" | field token
}
wait_for() {
  for attempt in {1..30}; do
    if "$@"; then return 0; fi
    sleep 1
  done
  echo 'Не дождалась результата. Проверьте воркер и его подключение к Redis.' >&2
  return 1
}
igor=$(login igor)
anna=$(login anna)
mark="portal$(date +%s)"
id=$(api "$igor" tasks -d "{\"title\":\"Сбой доступа к порталу $mark\",\"project_id\":1,\"priority\":\"high\"}" | field id)
echo "Игорь создал заявку №$id с меткой $mark"
for i in 1 2; do api "$igor" "tasks/$id" -D - -o /dev/null | grep -i '^x-cache:'; done
api "$igor" "tasks/$id" -X PATCH -d '{"status":"in_progress"}' -D - -o /dev/null | grep -Ei '^x-(job-id|request-id):'
notified() { api "$anna" notifications | grep -F "$mark" >/dev/null; }
indexed() { api "$igor" "search?q=$mark" | grep -F "$mark" >/dev/null; }
wait_for notified
echo 'Анна получила уведомление'
api "$anna" 'events?type=task_updated&limit=10' | php -r '
foreach (json_decode(stream_get_contents(STDIN), true) as $e) {
    if ((int)$e["entity_id"] === (int)$argv[1]) {
        echo $e["type"], " · ", $e["user_name"], " · ", $e["request_id"], PHP_EOL;
        exit(0);
    }
}
exit(1);' "$id"
wait_for indexed
api "$igor" "search?q=$mark" -D - -o /dev/null | grep -i '^x-search-engine:'
api "$igor" "tasks/$id/ai/summary" -d '{}' | field summary
echo
report=$(api "$anna" reports -d '{}' | field id)
ready() { [[ "$(api "$anna" "reports/$report" | field status)" == done ]]; }
wait_for ready
api "$anna" "reports/$report/download" | grep -F "$mark"
echo "Заявка есть в CSV. Время показа через API — $SECONDS с."
