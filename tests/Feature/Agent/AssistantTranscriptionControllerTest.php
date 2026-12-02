<?php

namespace Tests\Feature\Agent;

use App\Modules\Settings\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AssistantTranscriptionControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.groq.key' => 'test-groq-key',
            'services.groq.transcription_model' => 'whisper-large-v3-turbo',
            'services.groq.transcription_language' => 'ar',
        ]);
        Http::preventStrayRequests();
        Http::fake([]);
    }

    public function test_authentication_and_permission_are_required(): void
    {
        $this->postJson('/api/v1/agent/transcribe')->assertUnauthorized();
        Permission::findOrCreate('use_ai_agent', 'web');
        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/v1/agent/transcribe')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_audio_upload_validation(): void
    {
        $this->signIn();
        foreach ([[], ['audio' => 'not-a-file'], ['audio' => UploadedFile::fake()->create('notes.txt', 1, 'text/plain')], ['audio' => UploadedFile::fake()->create('large.wav', 20481, 'audio/wav')]] as $payload) {
            $this->postJson('/api/v1/agent/transcribe', $payload)->assertUnprocessable();
        }
        Http::assertNothingSent();
    }

    public function test_arabic_payload_and_exact_recognized_names_numbers_are_preserved_without_rewriting(): void
    {
        $this->signIn();
        config(['services.groq.transcription_model' => 'whisper-large-v3']);
        $text = 'كلم چورچ وعبد الرحمن عن INV-0042 بمبلغ ١٢٣٫٤٥ و123.45 EGP';
        Http::fake(['api.groq.com/*' => Http::response(['text' => "  $text \n", 'language' => 'arabic', 'segments' => [['avg_logprob' => -0.2, 'no_speech_prob' => 0.01, 'compression_ratio' => 1.3]]])]);
        $this->transcribe()->assertOk()->assertJsonPath('data.text', $text)
            ->assertJsonPath('data.needsReview', false)->assertJsonMissingPath('data.reviewReason')
            ->assertJsonPath('data.model', 'whisper-large-v3')->assertJsonPath('data.language', 'arabic');
        Http::assertSent(function (ClientRequest $request): bool {
            $fields = collect($request->data())->keyBy('name');

            return $request->url() === 'https://api.groq.com/openai/v1/audio/transcriptions'
                && $request->hasHeader('Authorization', 'Bearer test-groq-key')
                && $fields['model']['contents'] === 'whisper-large-v3'
                && $fields['language']['contents'] === 'ar'
                && $fields['response_format']['contents'] === 'verbose_json'
                && $fields['temperature']['contents'] === '0'
                && $fields['prompt']['contents'] === 'مشروع، Project، عميل، تاسك، Task، مهمة، وصف، ساعات تقديرية، تايمر، Timer، وقت العمل، ميزانية، موعد نهائي.';
        });
        Http::assertSentCount(1);
    }

    #[DataProvider('automaticLanguages')]
    public function test_null_and_auto_language_omit_provider_language(?string $language): void
    {
        $this->signIn();
        config(['services.groq.transcription_language' => $language]);
        Http::fake(['api.groq.com/*' => Http::response(['text' => 'invoice فاتورة'])]);
        $this->transcribe()->assertOk()->assertJsonPath('data.text', 'invoice فاتورة')
            ->assertJsonPath('data.needsReview', false)->assertJsonMissingPath('data.language');
        Http::assertSent(fn (ClientRequest $request): bool => ! collect($request->data())->contains('name', 'language'));
    }

    public static function automaticLanguages(): array
    {
        return [[null], ['auto']];
    }

    #[DataProvider('segmentDiagnostics')]
    public function test_deterministic_review_diagnostics_do_not_modify_text(mixed $segments, ?string $reason): void
    {
        $this->signIn();
        $text = 'أشرف ٠١٢٣٤٥ INV-998';
        Http::fake(['api.groq.com/*' => Http::response(['text' => $text, 'segments' => $segments])]);
        $response = $this->transcribe()->assertOk()->assertJsonPath('data.text', $text)
            ->assertJsonPath('data.needsReview', $reason !== null);
        if ($reason === null) {
            $response->assertJsonMissingPath('data.reviewReason');
        } else {
            $response->assertJsonPath('data.reviewReason', $reason);
        }
        Http::assertSentCount(1);
    }

    public static function segmentDiagnostics(): array
    {
        return [
            'missing' => [null, null],
            'empty' => [[], null],
            'missing metrics' => [[['text' => 'أشرف']], null],
            'invalid metrics' => [[null, ['avg_logprob' => 'unknown', 'no_speech_prob' => null, 'compression_ratio' => []]], null],
            'threshold boundaries' => [[['avg_logprob' => -1, 'no_speech_prob' => 0.6, 'compression_ratio' => 2.4]], null],
            'weak speech' => [[['avg_logprob' => -1.5]], 'low_log_probability'],
            'no speech with nonempty text' => [[['no_speech_prob' => 0.95]], 'no_speech'],
            'repetitive hallucination' => [[['compression_ratio' => 3.2]], 'high_compression_ratio'],
            'later suspect segment' => [[['avg_logprob' => -0.2], ['avg_logprob' => -2]], 'low_log_probability'],
        ];
    }

    public function test_text_truncation_is_explicitly_flagged_for_review(): void
    {
        $this->signIn();
        Http::fake(['api.groq.com/*' => Http::response(['text' => str_repeat('م', 2001)])]);
        $this->transcribe()->assertOk()->assertJsonPath('data.text', str_repeat('م', 2000))
            ->assertJsonPath('data.needsReview', true)->assertJsonPath('data.reviewReason', 'truncated');
    }

    public function test_empty_speech_remains_unprocessable(): void
    {
        $this->signIn();
        Http::fake(['api.groq.com/*' => Http::response(['text' => '   ', 'segments' => [['no_speech_prob' => 0.99]]])]);
        $this->transcribe()->assertUnprocessable()->assertJsonPath('message', 'No speech was detected in the recording.');
    }

    public function test_missing_key_does_not_call_provider(): void
    {
        $this->signIn();
        config(['services.groq.key' => null]);
        $this->transcribe()->assertStatus(503);
        Http::assertNothingSent();
    }

    #[DataProvider('providerFailures')]
    public function test_errors_never_expose_or_log_provider_text(int $upstream, int $expected): void
    {
        $this->signIn();
        Log::spy();
        Http::fake(['api.groq.com/*' => Http::response(['error' => ['message' => 'private-dictation test-groq-key']], $upstream)]);
        $this->transcribe()->assertStatus($expected)->assertDontSee('private-dictation')->assertDontSee('test-groq-key');
        if ($upstream !== 429) {
            Log::shouldHaveReceived('warning')->once()->with('Assistant transcription request failed', ['status' => $upstream]);
        } else {
            Log::shouldNotHaveReceived('warning');
        }
    }

    public static function providerFailures(): array
    {
        return [[400, 502], [401, 502], [403, 502], [429, 429], [500, 502]];
    }

    public function test_connection_timeout_is_safe(): void
    {
        $this->signIn();
        Http::fake(['api.groq.com/*' => Http::failedConnection('private-connection-details')]);
        $this->transcribe()->assertStatus(504)->assertDontSee('private-connection-details');
    }

    private function transcribe(): TestResponse
    {
        return $this->postJson('/api/v1/agent/transcribe', ['audio' => UploadedFile::fake()->create('recording.wav', 10, 'audio/wav')]);
    }

    private function signIn(): void
    {
        Permission::findOrCreate('use_ai_agent', 'web');
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo('use_ai_agent');
        $this->actingAs($user, 'sanctum');
    }
}
