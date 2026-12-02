<?php

namespace Tests\Feature\Agent;

use App\Modules\Agent\Services\AssistantToolService;
use App\Modules\Client\Models\Client;
use App\Modules\Settings\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AssistantClientSearchTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('equivalentNames')]
    public function test_normalized_search_finds_variants_without_changing_stored_names(string $stored, string $query): void
    {
        $user = $this->actor();
        $client = $this->client($stored);
        $state = [];
        $result = $this->search($user, $query, $state);
        $this->assertSame([['clientId' => $client->id, 'name' => $stored]], $result['matches']);
        $this->assertFalse($result['requiresSelection']);
        $this->assertSame([$client->id], $state['clients']);
        $this->assertSame($stored, $client->fresh()->display_name);
        $this->assertDatabaseCount('prepared_assistant_actions', 0);
    }

    public static function equivalentNames(): array
    {
        return [
            ['اشرف جدا', 'أشرف'], ['أحمد النجار', 'احمد'], ['إبراهيم', 'ابراهيم'],
            ['آمال', 'امال'], ['ٱحمد', 'أحمد'], ['مُحَمَّد', 'محمد'],
            ['محـمـود', 'محمود'], ['عبد    الرحمن', 'عبد الرحمن'],
            ['شركة النور', "شركة\u{00A0}النور"], ['Acme', 'ACME'],
        ];
    }

    public function test_normalized_aliases_and_ambiguity_are_preserved(): void
    {
        $user = $this->actor();
        $first = $this->client('أحمد');
        $second = $this->client('احمد');
        $state = [];
        $result = $this->search($user, 'إحمد', $state);
        $this->assertSame([$first->id, $second->id], array_column($result['matches'], 'clientId'));
        $this->assertTrue($result['requiresSelection']);
        $this->assertEmpty($state['clients'] ?? []);

        $alias = $this->client('Different label', ['company_name' => 'شركة أشرف', 'legal_name' => 'مؤسسة إبراهيم']);
        foreach (['شركة اشرف', 'مؤسسة ابراهيم'] as $query) {
            $state = [];
            $this->assertSame($alias->id, $this->search($user, $query, $state)['matches'][0]['clientId']);
        }
    }

    public function test_fuzzy_suggestion_is_not_a_resolved_match_even_when_unique(): void
    {
        $user = $this->actor();
        $client = $this->client('فاطمة أحمد');
        $state = [];
        $result = $this->search($user, 'فاطمه', $state);
        $this->assertSame([], $result['matches']);
        $this->assertSame([['clientId' => $client->id, 'name' => 'فاطمة أحمد']], $result['suggestions']);
        $this->assertSame('suggestion', $result['matchType']);
        $this->assertTrue($result['requiresSelection']);
        $this->assertEmpty($state['clients']);

        // A second model lookup is not the employee choosing the suggestion.
        $again = $this->search($user, 'فاطمة أحمد', $state);
        $this->assertTrue($again['requiresSelection']);
        $this->assertEmpty($state['clients']);
        $state['userText'] = 'Budget '.$client->id;
        $this->assertTrue($this->search($user, '#'.$client->id, $state)['requiresSelection']);
        $blocked = app(AssistantToolService::class)->handle($user, 'prepare_project', ['clientId' => $client->id, 'title' => 'Blocked', 'budget' => 100], (string) Str::uuid(), $state);
        $this->assertSame('validation', $blocked['error']['code']);
        $this->assertArrayHasKey('clientId', $blocked['error']['fields']);
        $this->assertDatabaseCount('prepared_assistant_actions', 0);
        $this->assertDatabaseCount('projects', 0);

        // A new employee turn with an explicit ID can resolve it normally.
        $nextTurn = ['userText' => 'Choose customer #'.$client->id];
        $selected = $this->search($user, '#'.$client->id, $nextTurn);
        $this->assertFalse($selected['requiresSelection']);
        $prepared = app(AssistantToolService::class)->handle($user, 'prepare_project', ['clientId' => $client->id, 'title' => 'Approved preview', 'budget' => 100], (string) Str::uuid(), $nextTurn);
        $this->assertSame('prepared', $prepared['action']['status']);
        $this->assertDatabaseCount('projects', 0);
    }

    public function test_real_matches_take_priority_over_suggestions_and_results_are_bounded(): void
    {
        $user = $this->actor();
        for ($i = 0; $i < 7; $i++) {
            $this->client('فاطمة '.$i);
        }
        $state = [];
        $suggestions = $this->search($user, 'فاطمه', $state);
        $this->assertCount(5, $suggestions['suggestions']);
        $this->assertTrue($suggestions['hasMore']);
        $exact = $this->client('فاطمه');
        $state = [];
        $result = $this->search($user, 'فاطمه', $state);
        $this->assertSame([$exact->id], array_column($result['matches'], 'clientId'));
        $this->assertArrayNotHasKey('suggestions', $result);
        for ($i = 0; $i < 12; $i++) {
            $this->client('أحمد '.$i);
        }
        $state = [];
        $result = $this->search($user, 'احمد', $state);
        $this->assertCount(10, $result['matches']);
        $this->assertTrue($result['hasMore']);
        $this->assertTrue($result['requiresSelection']);
        $this->assertEmpty($state['clients'] ?? []);
    }

    public function test_search_does_not_stop_at_the_first_batch_or_expose_policy_denied_records(): void
    {
        $user = $this->actor();
        $hidden = Client::factory()->count(201)->create(['display_name' => 'أشرف', 'company_name' => null, 'legal_name' => null]);
        $allowed = $this->client('اشرف الأخير');
        Gate::before(fn (User $actor, string $ability, array $arguments) => $ability === 'view' && ($arguments[0] ?? null) instanceof Client && $arguments[0]->id !== $allowed->id ? false : null);
        $state = [];
        $result = $this->search($user, 'أشرف', $state);
        $this->assertSame([$allowed->id], array_column($result['matches'], 'clientId'));
        $this->assertFalse($result['hasMore']);
        $state = [];
        $suggestions = $this->search($user, 'أشرف الاخار', $state);
        $this->assertSame([$allowed->id], array_column($suggestions['suggestions'] ?? [], 'clientId'));
        $this->assertNotContains($hidden->first()->id, array_column($suggestions['suggestions'] ?? [], 'clientId'));
    }

    public function test_empty_normalized_queries_wildcards_deleted_records_and_permission_denials_are_safe(): void
    {
        $user = $this->actor();
        $this->client('أحمد');
        $deleted = $this->client('أشرف');
        $deleted->delete();
        foreach (['َـ  ', '%', '_', 'أشرف', 'زظ'] as $query) {
            $state = [];
            $result = $this->search($user, $query, $state);
            $this->assertEmpty($result['matches']);
            $this->assertEmpty($result['suggestions'] ?? []);
        }
        $denied = $this->actor(['use_ai_agent']);
        $state = [];
        $result = $this->search($denied, 'أحمد', $state);
        $this->assertSame('not_available', $result['error']['code']);
        $this->assertArrayNotHasKey('matches', $result);
    }

    public function test_chat_cannot_bypass_suggestion_selection_but_a_new_human_turn_can_prepare(): void
    {
        $user = $this->actor();
        $this->actingAs($user, 'sanctum');
        $client = $this->client('فاطمة أحمد');
        config(['services.groq.key' => 'test-key']);
        Http::preventStrayRequests();
        Http::fake([]);
        $tool = fn (string $name, array $arguments): array => ['choices' => [['message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'call_client', 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode($arguments)]]]]]]];
        $payload = ['clientId' => $client->id, 'title' => 'Preview only', 'budget' => 100];
        Http::fakeSequence('api.groq.com/*')
            ->push($tool('search_clients', ['query' => 'فاطمه']))
            ->push($tool('search_clients', ['query' => 'فاطمة أحمد']))
            ->push($tool('prepare_project', $payload))
            ->push(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Did you mean this customer? Please select its ID.']]]])
            ->push($tool('search_clients', ['query' => '#'.$client->id]))
            ->push($tool('prepare_project', $payload));
        $conversation = (string) Str::uuid();
        $this->postJson('/api/v1/agent/chat', ['conversationId' => $conversation, 'messages' => [['role' => 'user', 'content' => 'Create a project for فاطمه, budget 100']]])
            ->assertOk()->assertJsonPath('data.actions', []);
        $this->assertDatabaseCount('prepared_assistant_actions', 0);
        $this->postJson('/api/v1/agent/chat', ['conversationId' => $conversation, 'messages' => [['role' => 'user', 'content' => 'Choose customer #'.$client->id.', title Preview only, budget 100']]])
            ->assertOk()->assertJsonPath('data.actions.0.status', 'prepared');
        Http::assertSentCount(6);
        $this->assertDatabaseCount('prepared_assistant_actions', 1);
        $this->assertDatabaseCount('projects', 0);
    }

    private function actor(array $permissions = ['use_ai_agent', 'view_clients', 'create_projects']): User
    {
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo($permissions);

        return $user;
    }

    private function client(string $name, array $attributes = []): Client
    {
        return Client::factory()->create(array_merge(['display_name' => $name, 'company_name' => null, 'legal_name' => null], $attributes));
    }

    private function search(User $user, string $query, array &$state): array
    {
        return app(AssistantToolService::class)->handle($user, 'search_clients', ['query' => $query], (string) Str::uuid(), $state);
    }
}
