<?php

namespace App\Modules\Agent\Services;

use App\Helpers\ApiResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

class AssistantSpeechService
{
    public function synthesize(string $text): Response
    {
        $key = config('services.groq.key');
        if (! is_string($key) || trim($key) === '') {
            return $this->error('Voice output is not configured yet. Please contact your administrator.', 503);
        }

        try {
            $response = Http::withToken($key)
                ->asJson()
                ->withHeaders(['Accept' => 'audio/wav'])
                ->connectTimeout(5)
                ->timeout(30)
                ->withOptions(['allow_redirects' => false])
                ->post('https://api.groq.com/openai/v1/audio/speech', [
                    'model' => config('services.groq.speech_model', 'canopylabs/orpheus-arabic-saudi'),
                    'voice' => config('services.groq.speech_voice', 'fahad'),
                    'input' => $text,
                    'response_format' => 'wav',
                ]);
        } catch (ConnectionException) {
            return $this->error('The speech service did not respond in time. Please try again.', 504);
        }

        if ($response->status() === 400 && $response->json('error.code') === 'model_terms_required') {
            return $this->error('Voice output is unavailable. Ask your organization administrator to accept the speech model terms in the Groq console before enabling voice output.', 503);
        }

        if (in_array($response->status(), [401, 403], true)) {
            return $this->error('Voice output is unavailable. Ask your administrator to check access and enable the speech model in the Groq console.', 503);
        }

        if ($response->status() === 429) {
            $error = $this->error('Voice output has reached its usage limit. Please wait and try again later.', 429);
            // Forward only a bounded integer delay, never arbitrary provider headers.
            $retry = $response->header('Retry-After');
            if (is_string($retry) && preg_match('/\A[0-9]{1,5}\z/D', $retry) && (int) $retry <= 86400) {
                $error->headers->set('Retry-After', (string) (int) $retry);
            }

            return $error;
        }

        if (! $response->successful() || ! $this->isWave($response->body())) {
            return $this->error('Could not generate speech. Please try again.', 502);
        }

        return response($response->body(), 200, [
            'Content-Type' => 'audio/wav',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function error(string $message, int $status): Response
    {
        return ApiResponse::error($message, $status)->withHeaders([
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Validate the RIFF container, PCM/float format and complete, nonempty samples. */
    private function isWave(string $audio): bool
    {
        $length = strlen($audio);
        if ($length < 44 || substr($audio, 0, 4) !== 'RIFF' || substr($audio, 8, 4) !== 'WAVE') {
            return false;
        }
        $riffSize = unpack('V', substr($audio, 4, 4))[1];
        if ($riffSize !== 0xFFFFFFFF && $riffSize !== $length - 8) {
            return false;
        }

        $blockAlign = null;
        $dataLength = null;
        for ($offset = 12; $offset + 8 <= $length;) {
            $type = substr($audio, $offset, 4);
            $size = unpack('V', substr($audio, $offset + 4, 4))[1];
            $start = $offset + 8;
            if ($size === 0xFFFFFFFF) {
                // Groq streams WAV with unknown sizes. Only final audio samples may
                // consume the remaining complete response, after a validated format.
                return $type === 'data' && $blockAlign !== null && $dataLength === null
                    && $length > $start && ($length - $start) % $blockAlign === 0;
            }
            $end = $start + $size;
            if ($end > $length) {
                return false;
            }

            if ($type === 'fmt ') {
                if ($size < 16 || $blockAlign !== null) {
                    return false;
                }
                $format = unpack('vencoding/vchannels/Vrate/VbyteRate/valign/vbits', substr($audio, $start, 16));
                if (! in_array($format['encoding'], [1, 3], true) || $format['channels'] < 1
                    || $format['rate'] < 1 || ! in_array($format['bits'], [8, 16, 24, 32, 64], true)
                    || ($format['encoding'] === 3 && ! in_array($format['bits'], [32, 64], true))
                    || $format['align'] !== $format['channels'] * $format['bits'] / 8
                    || $format['byteRate'] !== $format['rate'] * $format['align']) {
                    return false;
                }
                $blockAlign = $format['align'];
            } elseif ($type === 'data') {
                if ($dataLength !== null || $size === 0) {
                    return false;
                }
                $dataLength = $size;
            }

            $offset = $end + ($size % 2);
        }

        return $offset === $length && $blockAlign !== null && $dataLength !== null && $dataLength % $blockAlign === 0;
    }
}
