<?php

namespace App\Modules\Agent\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Records the provider's advertised rate-limit budget so the dashboard can show
 * remaining usage. Values come from the upstream response headers; they are a
 * provider snapshot, not an internally enforced quota.
 */
class AssistantUsageService
{
    private const KEY = 'assistant:usage-snapshot';

    private const TTL_MINUTES = 120;

    public function record(Response $response): void
    {
        $snapshot = array_filter([
            'requestsLimit' => $this->integer($response, 'x-ratelimit-limit-requests'),
            'requestsRemaining' => $this->integer($response, 'x-ratelimit-remaining-requests'),
            'requestsReset' => $this->text($response, 'x-ratelimit-reset-requests'),
            'tokensLimit' => $this->integer($response, 'x-ratelimit-limit-tokens'),
            'tokensRemaining' => $this->integer($response, 'x-ratelimit-remaining-tokens'),
            'tokensReset' => $this->text($response, 'x-ratelimit-reset-tokens'),
        ], fn ($value): bool => $value !== null);

        if ($snapshot === []) {
            return;
        }

        $snapshot['updatedAt'] = now()->toIso8601String();
        Cache::put(self::KEY, $snapshot, now()->addMinutes(self::TTL_MINUTES));
    }

    /** @return array<string,mixed>|null */
    public function snapshot(): ?array
    {
        $snapshot = Cache::get(self::KEY);

        return is_array($snapshot) ? $snapshot : null;
    }

    /**
     * Returns the cached budget, falling back to one minimal probe when no chat
     * has run yet. The probe costs a few tokens and is itself rate-limit aware.
     */
    public function snapshotOrProbe(): ?array
    {
        $snapshot = $this->snapshot();
        if ($snapshot !== null) {
            return $snapshot;
        }

        $key = config('services.groq.key');
        if (! is_string($key) || trim($key) === '') {
            return null;
        }

        try {
            $response = Http::withToken($key)
                ->acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout(10)
                ->post('https://api.groq.com/openai/v1/chat/completions', [
                    'model' => config('services.groq.model', 'openai/gpt-oss-120b'),
                    'messages' => [['role' => 'user', 'content' => 'ping']],
                    'max_completion_tokens' => 1,
                ]);
        } catch (ConnectionException) {
            return null;
        }

        $this->record($response);

        return $this->snapshot();
    }

    private function integer(Response $response, string $header): ?int
    {
        $value = $response->header($header);

        return is_numeric($value) ? (int) $value : null;
    }

    private function text(Response $response, string $header): ?string
    {
        $value = trim((string) $response->header($header));

        return $value === '' ? null : mb_substr($value, 0, 32);
    }
}
