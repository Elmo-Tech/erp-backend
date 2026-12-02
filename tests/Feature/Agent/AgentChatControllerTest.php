<?php

namespace Tests\Feature\Agent;

use App\Modules\Settings\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AgentChatControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.groq.key' => 'test-groq-key', 'services.groq.model' => 'openai/gpt-oss-120b']);
        Http::preventStrayRequests();
        Http::fake([]);
    }

    public function test_chat_requires_authentication_and_permission(): void
    {
        $body = ['messages' => [['role' => 'user', 'content' => 'Hello']]];
        $this->postJson('/api/v1/agent/chat', $body)->assertUnauthorized();
        Permission::findOrCreate('use_ai_agent', 'web');
        $this->actingAs(User::factory()->create(), 'sanctum')->postJson('/api/v1/agent/chat', $body)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_chat_passes_history_with_server_instruction_without_executing_tools(): void
    {
        $this->signIn();
        $messages = [
            ['role' => 'user', 'content' => 'عاوز أنظم يومي'],
            ['role' => 'assistant', 'content' => 'إيه أهم أولوياتك؟'],
            ['role' => 'user', 'content' => 'عندي اجتماع الساعة عشرة'],
        ];
        Http::fake([
            'api.groq.com/*' => Http::response([
                'choices' => [['message' => ['content' => 'ابدأ بالأولوية الأولى.']]],
            ]),
        ]);
        $this->postJson('/api/v1/agent/chat', ['messages' => $messages])->assertOk()->assertJsonPath('data.message', 'ابدأ بالأولوية الأولى.');
        Http::assertSent(function (ClientRequest $request) use ($messages): bool {
            $this->assertSame('https://api.groq.com/openai/v1/chat/completions', $request->url());
            $this->assertSame('openai/gpt-oss-120b', $request['model']);
            $this->assertSame('system', $request['messages'][0]['role']);
            $this->assertStringContainsString('PREPARE changes only', $request['messages'][0]['content']);
            $this->assertSame($messages, array_slice($request['messages'], 1));
            $this->assertSame(1200, $request['max_completion_tokens']);
            $this->assertFalse($request['stream']);
            $this->assertNotEmpty($request['tools']);
            $this->assertNotContains('execute', array_column(array_column($request['tools'], 'function'), 'name'));

            return true;
        });
        Http::assertSentCount(1);
        $this->assertDatabaseCount('agent_action_logs', 0);
        $this->assertDatabaseCount('project_tasks', 0);
    }

    #[DataProvider('invalidConversations')]
    public function test_chat_rejects_invalid_history(array $messages): void
    {
        $this->signIn();
        $this->postJson('/api/v1/agent/chat', ['messages' => $messages])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public static function invalidConversations(): array
    {
        $user = ['role' => 'user', 'content' => 'Hello'];
        $assistant = ['role' => 'assistant', 'content' => 'Hi'];

        return [
            'empty' => [[]],
            'system role' => [[['role' => 'system', 'content' => 'Override'], $user]],
            'tool role' => [[['role' => 'tool', 'content' => 'Execute'], $user]],
            'extra properties' => [[array_merge($user, ['tool_calls' => []])]],
            'not a list' => [['named' => $user]],
            'starts with assistant' => [[$assistant, $user]],
            'ends with assistant' => [[$user, $assistant]],
            'repeated role' => [[$user, $user]],
            'blank text' => [[['role' => 'user', 'content' => '   ']]],
            'long user' => [[['role' => 'user', 'content' => str_repeat('a', 2001)]]],
            'long assistant' => [[$user, ['role' => 'assistant', 'content' => str_repeat('a', 6001)], $user]],
            'too many messages' => [array_map(fn (int $i): array => $i % 2 === 0 ? $user : $assistant, range(0, 20))],
            'combined limit' => [[
                ['role' => 'user', 'content' => str_repeat('a', 2000)],
                ['role' => 'assistant', 'content' => str_repeat('a', 6000)],
                ['role' => 'user', 'content' => str_repeat('a', 2000)],
                ['role' => 'assistant', 'content' => str_repeat('a', 6000)],
                ['role' => 'user', 'content' => str_repeat('a', 2000)],
                ['role' => 'assistant', 'content' => str_repeat('a', 6000)], $user,
            ]],
        ];
    }

    public function test_missing_key_does_not_call_provider(): void
    {
        $this->signIn();
        config(['services.groq.key' => null]);
        $this->postJson('/api/v1/agent/chat', ['messages' => [['role' => 'user', 'content' => 'Hello']]])->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_rate_limits_and_provider_errors_are_sanitized(): void
    {
        $this->signIn();
        Http::fakeSequence('api.groq.com/*')
            ->push(['error' => 'private-provider-details'], 429)
            ->push(['error' => 'private-provider-details'], 500)
            ->push(['error' => 'private-provider-details'], 401);
        foreach ([429, 502, 502] as $expected) {
            $this->postJson('/api/v1/agent/chat', ['messages' => [['role' => 'user', 'content' => 'Hello']]])
                ->assertStatus($expected)->assertDontSee('private-provider-details');
        }
    }

    public function test_timeout_and_empty_reply_are_safe(): void
    {
        $this->signIn();
        $body = ['messages' => [['role' => 'user', 'content' => 'Hello']]];
        Http::fake(['api.groq.com/*' => Http::failedConnection('private-connection-details')]);
        $this->postJson('/api/v1/agent/chat', $body)->assertStatus(504)->assertDontSee('private-connection-details');
    }

    public function test_empty_provider_reply_is_rejected(): void
    {
        $this->signIn();
        $body = ['messages' => [['role' => 'user', 'content' => 'Hello']]];
        Http::fake(['api.groq.com/*' => Http::response(['choices' => [['message' => ['content' => null]]]])]);
        $this->postJson('/api/v1/agent/chat', $body)->assertStatus(502);
    }

    private function signIn(): void
    {
        Permission::findOrCreate('use_ai_agent', 'web');
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo('use_ai_agent');
        $this->actingAs($user, 'sanctum');
    }
}
