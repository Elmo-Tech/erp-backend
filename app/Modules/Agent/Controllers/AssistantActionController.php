<?php

namespace App\Modules\Agent\Controllers;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Agent\Services\AssistantActionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AssistantActionController extends Controller
{
    public function execute(Request $request, string $actionId, AssistantActionService $actions): JsonResponse
    {
        if (array_diff(array_keys($request->all()), ['confirm']) !== [] || $request->input('confirm') !== true) {
            throw ValidationException::withMessages([
                'confirm' => ['Explicit confirm:true is required. Replacement action payloads are not accepted.'],
            ]);
        }

        return ApiResponse::success(['action' => $actions->execute($request->user(), $actionId)]);
    }

    public function cancel(Request $request, string $actionId, AssistantActionService $actions): JsonResponse
    {
        if ($request->all() !== []) {
            throw ValidationException::withMessages(['action' => ['No replacement action data is accepted.']]);
        }

        return ApiResponse::success(['action' => $actions->cancel($request->user(), $actionId)]);
    }
}
