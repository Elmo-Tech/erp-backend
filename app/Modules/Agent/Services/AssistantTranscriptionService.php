<?php

namespace App\Modules\Agent\Services;

use App\Helpers\ApiResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Converts a short dictated clip into text for the chat composer. The result is
 * draft text for the employee to review; it never triggers an action by itself.
 */
class AssistantTranscriptionService
{
    private const MAX_CHARACTERS = 2000;

    public function __construct(private readonly AssistantUsageService $usage) {}

    public function transcribe(UploadedFile $audio): JsonResponse
    {
        $key = config('services.groq.key');
        if (! is_string($key) || trim($key) === '') {
            return ApiResponse::error('Voice input is not configured yet. Please contact your administrator.', 503);
        }

        $model = config('services.groq.transcription_model', 'whisper-large-v3-turbo');
        $language = config('services.groq.transcription_language', 'ar');
        $language = is_string($language) ? strtolower(trim($language)) : null;
        $payload = [
            'model' => $model,
            'response_format' => 'verbose_json',
            'temperature' => '0',
            // Vocabulary only: no records, names, or instructions that could bias dictation.
            'prompt' => 'مشروع، Project، عميل، تاسك، Task، مهمة، وصف، ساعات تقديرية، تايمر، Timer، وقت العمل، ميزانية، موعد نهائي.',
        ];
        if ($language !== null && $language !== '' && $language !== 'auto') {
            $payload['language'] = $language;
        }

        try {
            $response = Http::withToken($key)
                ->connectTimeout(5)
                ->timeout(45)
                ->attach('file', $audio->get(), $this->filename($audio))
                ->post('https://api.groq.com/openai/v1/audio/transcriptions', $payload);
        } catch (ConnectionException) {
            return ApiResponse::error('Could not reach the transcription service in time. Please try again.', 504);
        }

        $this->usage->record($response);

        if ($response->status() === 429) {
            return ApiResponse::error('Voice input has reached its usage limit. Please wait and try again later.', 429);
        }

        if (! $response->successful()) {
            // Provider bodies may contain dictated text; log only the status.
            Log::warning('Assistant transcription request failed', [
                'status' => $response->status(),
            ]);

            return ApiResponse::error('Could not transcribe the recording. Please try again.', 502);
        }

        $text = trim((string) $response->json('text'));
        if ($text === '') {
            return ApiResponse::error('No speech was detected in the recording.', 422);
        }

        $reviewReason = mb_strlen($text) > self::MAX_CHARACTERS
            ? 'truncated'
            : $this->reviewReason($response->json('segments'));
        $result = [
            'text' => mb_substr($text, 0, self::MAX_CHARACTERS),
            'needsReview' => $reviewReason !== null,
            'model' => $model,
        ];
        if ($reviewReason !== null) {
            $result['reviewReason'] = $reviewReason;
        }
        $detectedLanguage = $response->json('language');
        if (is_string($detectedLanguage) && trim($detectedLanguage) !== '') {
            $result['language'] = trim($detectedLanguage);
        } elseif ($language !== null && $language !== '' && $language !== 'auto') {
            $result['language'] = $language;
        }

        return ApiResponse::success($result);
    }

    private function reviewReason(mixed $segments): ?string
    {
        if (! is_array($segments)) {
            return null;
        }

        // Whisper diagnostic thresholds, not calibrated confidence percentages.
        // Missing diagnostics are unknown, not evidence of a bad transcription.
        foreach ($segments as $segment) {
            if (! is_array($segment)) {
                continue;
            }
            foreach ([
                'avg_logprob' => ['low_log_probability', -1.0],
                'no_speech_prob' => ['no_speech', 0.6],
                'compression_ratio' => ['high_compression_ratio', 2.4],
            ] as $metric => [$reason, $threshold]) {
                $value = $segment[$metric] ?? null;
                if (! is_numeric($value) || ! is_finite((float) $value)) {
                    continue;
                }
                if ($metric === 'avg_logprob' ? (float) $value < $threshold : (float) $value > $threshold) {
                    return $reason;
                }
            }
        }

        return null;
    }

    private function filename(UploadedFile $audio): string
    {
        $extension = strtolower($audio->getClientOriginalExtension() ?: $audio->extension() ?: 'webm');

        return 'recording.'.preg_replace('/[^a-z0-9]/', '', $extension);
    }
}
