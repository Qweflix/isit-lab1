-- Только для измерений после reset-db и load-bigdata. У участника 1 — 1% истории.
BEGIN;
INSERT INTO auth_tokens(token_hash, user_id, expires_at)
SELECT 'profile-' || i, 2, now() + interval '1 day' FROM generate_series(1, 20000) i;
INSERT INTO report_requests(user_id, status)
SELECT CASE WHEN i % 100 = 0 THEN 1 ELSE 2 END, 'done' FROM generate_series(1, 20000) i;
INSERT INTO ai_jobs(user_id, kind, status)
SELECT CASE WHEN i % 100 = 0 THEN 1 ELSE 2 END, 'project_summary', 'done' FROM generate_series(1, 20000) i;
COMMIT;
ANALYZE tasks;
ANALYZE auth_tokens;
ANALYZE report_requests;
ANALYZE ai_jobs;
