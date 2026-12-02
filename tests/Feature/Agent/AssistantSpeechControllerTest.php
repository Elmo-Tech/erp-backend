<?php

namespace Tests\Feature\Agent;

use App\Modules\Agent\Services\AssistantUsageService;
use App\Modules\Settings\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AssistantSpeechControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.groq.key' => 'test-groq-key',
            'services.groq.speech_model' => 'canopylabs/orpheus-arabic-saudi',
            'services.groq.speech_voice' => 'fahad',
        ]);
        Http::preventStrayRequests();
        Http::fake([]);
    }

    public function test_speech_requires_authentication_and_permission(): void
    {
        $this->postJson('/api/v1/agent/speech', ['text' => 'مرحبا'])->assertUnauthorized();
        Permission::findOrCreate('use_ai_agent', 'web');
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/v1/agent/speech', ['text' => 'مرحبا'])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_success_returns_exact_private_wave_and_server_owned_payload_without_changing_chat_quota(): void
    {
        $this->signIn();
        $usage = app(AssistantUsageService::class);
        $usage->record(new Response(Http::response('', 200, ['x-ratelimit-remaining-tokens' => '123'])->wait()));
        $snapshot = $usage->snapshot();
        $wav = self::wave();
        Http::fake(['api.groq.com/*' => Http::response($wav, 200, [
            'Content-Type' => 'audio/wav',
            'x-ratelimit-remaining-tokens' => '9',
        ])]);
        $text = str_repeat('م', 200);
        $response = $this->postJson('/api/v1/agent/speech', ['text' => $text]);
        $response->assertOk()->assertHeader('Content-Type', 'audio/wav')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame($wav, $response->getContent());
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://api.groq.com/openai/v1/audio/speech'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer test-groq-key')
            && $request->data() === [
                'model' => 'canopylabs/orpheus-arabic-saudi',
                'voice' => 'fahad',
                'input' => $text,
                'response_format' => 'wav',
            ]);
        Http::assertSentCount(1);
        $this->assertSame($snapshot, $usage->snapshot());
    }

    #[DataProvider('invalidPayloads')]
    public function test_only_required_text_up_to_200_unicode_characters_is_accepted(array $payload): void
    {
        $this->signIn();
        $this->postJson('/api/v1/agent/speech', $payload)->assertUnprocessable();
        Http::assertNothingSent();
    }

    public static function invalidPayloads(): array
    {
        return [
            'missing' => [[]],
            'empty' => [['text' => '']],
            'blank' => [['text' => '   ']],
            'non-string' => [['text' => 123]],
            'array' => [['text' => ['مرحبا']]],
            'oversize Arabic' => [['text' => str_repeat('م', 201)]],
            'oversize Unicode' => [['text' => str_repeat('😀', 201)]],
            'provider' => [['text' => 'مرحبا', 'provider' => 'openai']],
            'model' => [['text' => 'مرحبا', 'model' => 'replacement']],
            'voice' => [['text' => 'مرحبا', 'voice' => 'replacement']],
            'format' => [['text' => 'مرحبا', 'response_format' => 'mp3']],
            'unexpected' => [['text' => 'مرحبا', 'other' => true]],
            'empty override' => [['text' => 'مرحبا', 'model' => null]],
        ];
    }

    public function test_missing_key_is_safe_and_does_not_call_provider(): void
    {
        $this->signIn();
        config(['services.groq.key' => null]);
        $this->postJson('/api/v1/agent/speech', ['text' => 'مرحبا'])->assertStatus(503);
        Http::assertNothingSent();
    }

    #[DataProvider('providerFailures')]
    public function test_provider_failures_are_sanitized(int $upstream, int $expected): void
    {
        $this->signIn();
        Http::fake(['api.groq.com/*' => Http::response('private-provider-body test-groq-key', $upstream)]);
        $response = $this->postJson('/api/v1/agent/speech', ['text' => 'مرحبا']);
        $response->assertStatus($expected)->assertDontSee('private-provider-body')->assertDontSee('test-groq-key');
        if (in_array($upstream, [401, 403], true)) {
            $response->assertJsonPath('message', 'Voice output is unavailable. Ask your administrator to check access and enable the speech model in the Groq console.');
        }
    }

    public function test_model_terms_required_is_actionable_without_exposing_provider_details(): void
    {
        $this->signIn();
        Http::fake(['api.groq.com/*' => Http::response(['error' => [
            'code' => 'model_terms_required',
            'type' => 'invalid_request_error',
            'message' => 'private-provider-body test-groq-key',
        ]], 400)]);
        $this->postJson('/api/v1/agent/speech', ['text' => 'مرحبا'])
            ->assertStatus(503)
            ->assertJsonPath('message', 'Voice output is unavailable. Ask your organization administrator to accept the speech model terms in the Groq console before enabling voice output.')
            ->assertDontSee('private-provider-body')->assertDontSee('test-groq-key');
    }

    public static function providerFailures(): array
    {
        return [[401, 503], [403, 503], [429, 429], [400, 502], [404, 502], [500, 502], [302, 502]];
    }

    #[DataProvider('retryHeaders')]
    public function test_only_safe_retry_metadata_is_forwarded(string $retry, ?string $expected): void
    {
        $this->signIn();
        Http::fake(['api.groq.com/*' => Http::response('private-provider-body', 429, ['Retry-After' => $retry])]);
        $response = $this->postJson('/api/v1/agent/speech', ['text' => 'مرحبا'])->assertStatus(429);
        $this->assertSame($expected, $response->headers->get('Retry-After'));
    }

    public static function retryHeaders(): array
    {
        return [['30', '30'], ['private-provider-body', null], ['999999999', null], ['-1', null], ['86401', null]];
    }

    public function test_timeout_is_safe(): void
    {
        $this->signIn();
        Http::fake(['api.groq.com/*' => Http::failedConnection('private-connection-details')]);
        $this->postJson('/api/v1/agent/speech', ['text' => 'مرحبا'])
            ->assertStatus(504)->assertDontSee('private-connection-details');
    }

    #[DataProvider('streamingAudio')]
    public function test_valid_streaming_wave_sizes_are_accepted_without_altering_audio(string $audio): void
    {
        $this->signIn();
        Http::fake(['api.groq.com/*' => Http::response($audio, 200, ['Content-Type' => 'audio/wav'])]);
        $response = $this->postJson('/api/v1/agent/speech', ['text' => 'مرحبا'])
            ->assertOk()->assertHeader('Content-Type', 'audio/wav');
        $this->assertSame($audio, $response->getContent());
    }

    public static function streamingAudio(): array
    {
        $wave = self::wave();
        $streaming = substr_replace($wave, pack('V', 0xFFFFFFFF), 4, 4);

        return [
            'unknown RIFF size with bounded data' => [$streaming],
            'unknown RIFF and final data sizes' => [substr_replace($streaming, pack('V', 0xFFFFFFFF), 40, 4)],
            'bounded RIFF with unknown final data size' => [substr_replace($wave, pack('V', 0xFFFFFFFF), 40, 4)],
        ];
    }

    #[DataProvider('invalidAudio')]
    public function test_invalid_audio_is_never_exposed_as_wave(string $audio): void
    {
        $this->signIn();
        Http::fake(['api.groq.com/*' => Http::response($audio, 200, ['Content-Type' => 'audio/wav'])]);
        $this->postJson('/api/v1/agent/speech', ['text' => 'مرحبا'])
            ->assertStatus(502)->assertHeader('Content-Type', 'application/json')->assertDontSee('private-provider-body');
    }

    public static function invalidAudio(): array
    {
        $wave = self::wave();
        $streamingRiff = substr_replace($wave, pack('V', 0xFFFFFFFF), 4, 4);
        $streaming = substr_replace($streamingRiff, pack('V', 0xFFFFFFFF), 40, 4);

        return [
            'empty' => [''],
            'json' => ['{"error":"private-provider-body"}'],
            'magic only' => ['RIFF'.pack('V', 4).'WAVE'],
            'truncated' => [substr($wave, 0, -1)],
            'fake chunks' => ['RIFF'.pack('V', 36).'WAVE'.str_repeat('x', 32)],
            'invalid encoding' => [substr_replace($wave, pack('v', 99), 20, 2)],
            'invalid rate' => [substr_replace($wave, pack('V', 0), 24, 4)],
            'empty samples' => ['RIFF'.pack('V', 36).substr($wave, 8, 32).pack('V', 0)],
            'streaming RIFF truncated bounded data' => [substr($streamingRiff, 0, -2)],
            'streaming RIFF truncated chunk header' => [substr($streamingRiff, 0, 42)],
            'streaming sample misalignment' => [substr($streaming, 0, -1)],
            'streaming empty samples' => [substr($streaming, 0, 44)],
            'streaming invalid format' => [substr_replace($streaming, pack('v', 99), 20, 2)],
            'streaming format sentinel' => [substr_replace($streaming, pack('V', 0xFFFFFFFF), 16, 4)],
            'streaming data before format' => ['RIFF'.pack('V', 0xFFFFFFFF).'WAVEdata'.pack('V', 0xFFFFFFFF).substr($wave, 12)],
            'streaming unknown chunk sentinel' => [substr_replace($streaming, 'JUNK', 36, 4)],
            'streaming duplicate data' => [substr($streamingRiff, 0, 36).'data'.pack('V', 2).pack('v', 0).'data'.pack('V', 0xFFFFFFFF).pack('v', 0)],
        ];
    }

    public function test_endpoint_is_throttled_at_twenty_requests_per_minute(): void
    {
        $this->signIn();
        Http::fake(['api.groq.com/*' => Http::response(self::wave())]);
        for ($i = 0; $i < 20; $i++) {
            $this->postJson('/api/v1/agent/speech', ['text' => 'مرحبا'])->assertOk();
        }
        $response = $this->withHeader('Origin', 'http://localhost:3001')
            ->postJson('/api/v1/agent/speech', ['text' => 'مرحبا'])
            ->assertStatus(429)->assertHeader('Retry-After');
        $this->assertStringContainsString('retry-after', strtolower((string) $response->headers->get('Access-Control-Expose-Headers')));
        Http::assertSentCount(20);
    }

    private static function wave(): string
    {
        $samples = pack('v*', 0, 1, 0, 1);
        $chunks = 'fmt '.pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16).'data'.pack('V', strlen($samples)).$samples;

        return 'RIFF'.pack('V', 4 + strlen($chunks)).'WAVE'.$chunks;
    }

    private function signIn(): void
    {
        Permission::findOrCreate('use_ai_agent', 'web');
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo('use_ai_agent');
        $this->actingAs($user, 'sanctum');
    }
}
