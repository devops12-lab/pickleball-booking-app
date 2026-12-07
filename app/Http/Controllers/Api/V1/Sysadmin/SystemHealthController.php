<?php

namespace App\Http\Controllers\Api\V1\Sysadmin;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Services\Sysadmin\SystemHealthService;
use Illuminate\Http\JsonResponse;

class SystemHealthController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly SystemHealthService $health,
    ) {}

    public function dashboard(): JsonResponse
    {
        return $this->successResponse(
            data: $this->health->dashboard(),
            message: 'System operations dashboard retrieved.'
        );
    }

    public function index(): JsonResponse
    {
        return $this->successResponse(
            data: $this->health->collect(),
            message: 'System health retrieved.'
        );
    }
}
