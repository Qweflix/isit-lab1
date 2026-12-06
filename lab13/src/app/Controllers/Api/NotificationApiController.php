<?php
declare(strict_types=1);
namespace App\Controllers\Api;

use App\Core\Auth;
use App\Models\NotificationRepository;

final class NotificationApiController
{
    public function index(): void
    {
        $user = Auth::user();
        json_response((new NotificationRepository())->forUser($user['id']));
    }
}
