<?php

namespace App\Modules\Agent\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Agent\Services\AssistantTranscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AssistantTranscriptionController extends Controller
{
    public function __invoke(Request $request, AssistantTranscriptionService $transcription): JsonResponse
    {
        $validated = $request->validate([
            // Browsers record short clips as webm/ogg/mp4; cap the size to keep turns bounded.
            'audio' => ['required', 'file', 'max:20480', 'mimetypes:audio/webm,audio/ogg,audio/mp4,audio/mpeg,audio/wav,audio/x-wav,video/webm'],
        ]);

        return $transcription->transcribe($validated['audio']);
    }
}
