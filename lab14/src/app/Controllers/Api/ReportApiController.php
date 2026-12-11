<?php
declare(strict_types=1);
namespace App\Controllers\Api;

use App\Core\Auth;
use App\Core\Queue;
use App\Jobs\ReportJob;
use App\Models\{ReportRepository, ReportRequestRepository};

final class ReportApiController
{
    public function summary(): void
    {
        json_response((new ReportRepository())->summary());
    }

    public function store(): void
    {
        $user = Auth::user();
        $reports = new ReportRequestRepository();
        $id = $reports->create($user['id']);
        $payload = ['report_id' => $id];
        $sync = strtolower($_SERVER['HTTP_X_QUEUE_MODE'] ?? '') === 'sync';
        try {
            $jobId = $sync ? bin2hex(random_bytes(8)) : (new Queue())->push('report', $payload);
        } catch (\Throwable $error) {
            $reports->fail($id);
            throw $error;
        }
        header('Location: /api/reports/' . $id);
        header('X-Job-Id: ' . $jobId);
        if ($sync) {
            (new ReportJob())->handle($payload, $jobId);
            json_response($this->find((string) $id), 200);
        }
        json_response(['id' => $id, 'status' => 'queued'], 202);
    }

    private function find(string $id): array
    {
        $user = Auth::user();
        $row = (new ReportRequestRepository())->find(record_id($id));
        if (!$row) {
            json_error('Запись не найдена', 404);
        }
        if ((int) $row['requester_id'] !== $user['id'] && $user['role'] !== 'manager') {
            json_error('Нет доступа к отчёту', 403);
        }
        $row['id'] = (int) $row['id'];
        $row['requester_id'] = (int) $row['requester_id'];
        $row['download_url'] = $row['status'] === 'done' ? '/api/reports/' . $id . '/download' : null;
        return $row;
    }

    public function show(string $id): void
    {
        json_response($this->find($id));
    }

    public function download(string $id): void
    {
        $report = $this->find($id);
        if ($report['status'] !== 'done') {
            json_error('Отчёт ещё не готов', 409);
        }
        $path = BASE_PATH . '/storage/reports/' . basename($report['path']);
        if (!is_file($path)) {
            throw new \RuntimeException('Файл готового отчёта отсутствует');
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="report-' . $report['id'] . '.csv"');
        readfile($path);
    }
}
