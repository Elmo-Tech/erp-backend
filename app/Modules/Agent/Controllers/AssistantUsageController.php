<?php

namespace App\Modules\Agent\Controllers;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Agent\Services\AssistantUsageService;
use Illuminate\Http\JsonResponse;

class AssistantUsageController extends Controller
{
    public function __invoke(AssistantUsageService $usage): JsonResponse
    {
        return ApiResponse::success(['usage' => $usage->snapshotOrProbe()]);
    }
}
