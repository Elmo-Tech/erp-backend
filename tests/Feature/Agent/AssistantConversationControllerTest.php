<?php

namespace Tests\Feature\Agent;

use App\Modules\Agent\Models\AgentActionLog;
use App\Modules\Agent\Models\AssistantConversation;
use App\Modules\Agent\Models\PreparedAssistantAction;
use App\Modules\Agent\Services\AssistantActionService;
use App\Modules\Project\Models\Project;
use App\Modules\Settings\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AssistantConversationControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_saved_references_hydrate_executed_and_cancelled_cards_without_repeat_writes(): void
    {
        $user = $this->actor();
        $id = (string) Str::uuid();
        $this->putJson($this->url($id), $this->transcript())->assertOk();
        $executed = $this->prepare($user, $id);
        $cancelled = $this->prepare($user, $id);
        $this->putJson($this->url($id), $this->transcript([$executed['actionId'], $cancelled['actionId']]))->assertOk();
        $service = app(AssistantActionService::class);
        $executed = $service->execute($user, $executed['actionId']);
        $cancelled = $service->cancel($user, $cancelled['actionId']);
        $stored = AssistantConversation::findOrFail($id)->messages;
        $this->assertArrayNotHasKey('actions', $stored[0]);
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        for ($i = 0; $i < 2; $i++) {
            $response = $this->getJson($this->url($id))->assertOk();
            $this->assertSame([
                [...$executed, 'readOnly' => true], [...$cancelled, 'readOnly' => true],
            ], $response->json('data.conversation.messages.0.actions'));
            $this->assertNotEmpty($response->json('data.conversation.messages.0.actions.0.result.links'));
        }
        $this->assertSame([], $writes);
        $this->assertDatabaseCount('project_tasks', 1);
        $this->assertSame(1, AgentActionLog::where('status', 'executed')->count());
    }

    public function test_expired_pending_is_readonly_and_read_does_not_change_status(): void
    {
        $user = $this->actor();
        $id = (string) Str::uuid();
        $action = $this->prepare($user, $id);
        PreparedAssistantAction::findOrFail($action['actionId'])->update(['expires_at' => now()->subMinute()]);
        $this->putJson($this->url($id), $this->transcript([$action['actionId']]))->assertOk();
        $this->getJson($this->url($id))->assertOk()
            ->assertJsonPath('data.conversation.messages.0.actions.0.status', 'prepared')
            ->assertJsonPath('data.conversation.messages.0.actions.0.readOnly', true);
        $this->assertDatabaseHas('prepared_assistant_actions', ['id' => $action['actionId'], 'status' => 'prepared']);
        $this->assertDatabaseCount('agent_action_logs', 1);
    }

    public function test_forged_snapshots_are_ignored_and_canonical_database_result_wins(): void
    {
        $user = $this->actor();
        $id = (string) Str::uuid();
        $action = $this->prepare($user, $id);
        $data = $this->transcript([$action['actionId']]);
        $data['messages'][0]['actions'] = [[...$action, 'status' => 'executed', 'result' => ['message' => 'FORGED', 'links' => [['href' => '/evil']]]]];
        $this->putJson($this->url($id), $data)->assertOk();
        $this->getJson($this->url($id))->assertOk()
            ->assertJsonPath('data.conversation.messages.0.actions.0.status', 'prepared')
            ->assertJsonMissing(['message' => 'FORGED']);
        $canonical = app(AssistantActionService::class)->execute($user, $action['actionId']);
        // Also sanitize snapshots already stored by the legacy controller.
        $conversation = AssistantConversation::findOrFail($id);
        $conversation->update(['messages' => $data['messages']]);
        $this->getJson($this->url($id))->assertOk()
            ->assertJsonPath('data.conversation.messages.0.actions.0.result', $canonical['result']);
    }

    public function test_unknown_foreign_cross_conversation_and_user_role_references_are_rejected(): void
    {
        $owner = $this->actor();
        $id = (string) Str::uuid();
        $owned = $this->prepare($owner, $id);
        $cross = $this->prepare($owner, (string) Str::uuid());
        $foreign = $this->prepare($this->actor(), $id);
        $this->actingAs($owner, 'sanctum');
        foreach ([(string) Str::uuid(), $cross['actionId'], $foreign['actionId'], 'not-a-uuid'] as $ref) {
            $this->putJson($this->url($id), $this->transcript([$ref]))->assertUnprocessable();
        }
        $data = $this->transcript([$owned['actionId']]);
        $data['messages'][0]['role'] = 'user';
        $this->putJson($this->url($id), $data)->assertUnprocessable();
        $this->assertDatabaseCount('assistant_conversations', 0);
    }

    public function test_legacy_text_recovers_only_completed_own_orphans_without_duplicates(): void
    {
        $owner = $this->actor();
        $id = (string) Str::uuid();
        $service = app(AssistantActionService::class);
        $done = $this->prepare($owner, $id);
        $cancelled = $this->prepare($owner, $id);
        $this->prepare($owner, $id);
        $service->execute($owner, $done['actionId']);
        $service->cancel($owner, $cancelled['actionId']);
        $service->execute($owner, $this->prepare($owner, (string) Str::uuid())['actionId']);
        $other = $this->actor();
        $service->execute($other, $this->prepare($other, $id)['actionId']);
        $this->actingAs($owner, 'sanctum');
        $this->putJson($this->url($id), $this->transcript())->assertOk();
        $messages = $this->getJson($this->url($id))->assertOk()->json('data.conversation.messages');
        $this->assertCount(3, $messages);
        $this->assertStringContainsString('Recovered action receipt', $messages[1]['content']);
        $this->assertEqualsCanonicalizing([$done['actionId'], $cancelled['actionId']], array_merge($messages[1]['actionIds'], $messages[2]['actionIds']));
        // A caller may explicitly adopt references, but cannot persist projection metadata.
        $this->putJson($this->url($id), ['title' => 'History', 'messages' => $messages])->assertUnprocessable();
        $messages = array_map(function (array $message): array {
            unset($message['receiptOnly']);

            return $message;
        }, $messages);
        $this->putJson($this->url($id), ['title' => 'History', 'messages' => $messages])->assertOk();
        $this->getJson($this->url($id))->assertOk()->assertJsonCount(3, 'data.conversation.messages');
        $this->assertArrayNotHasKey('actions', AssistantConversation::findOrFail($id)->messages[1]);
    }

    public function test_revoked_permissions_hide_referenced_and_orphan_sensitive_cards(): void
    {
        $user = $this->actor();
        $id = (string) Str::uuid();
        $service = app(AssistantActionService::class);
        $ref = $this->prepare($user, $id);
        $orphan = $this->prepare($user, $id);
        $service->execute($user, $ref['actionId']);
        $service->cancel($user, $orphan['actionId']);
        $this->putJson($this->url($id), $this->transcript([$ref['actionId']]))->assertOk();
        $user->revokePermissionTo('manage_all_projects');
        $this->getJson($this->url($id))->assertOk()
            ->assertJsonCount(1, 'data.conversation.messages')
            ->assertJsonPath('data.conversation.messages.0.actions', [])
            ->assertJsonMissing(['title' => 'Sensitive task']);
        $this->assertDatabaseCount('project_tasks', 1);
    }

    public function test_owner_isolation_metadata_and_route_throttle_are_unchanged(): void
    {
        $owner = $this->actor();
        $id = (string) Str::uuid();
        $this->putJson($this->url($id), $this->transcript())->assertOk()->assertJsonPath('data.conversation.id', $id);
        $before = AssistantConversation::findOrFail($id)->getAttributes();
        $this->getJson('/api/v1/agent/conversations')->assertOk()->assertJsonStructure(['data' => ['conversations' => [['id', 'title', 'updatedAt']]]]);
        $this->getJson($this->url($id))->assertOk();
        $this->assertSame($before, AssistantConversation::findOrFail($id)->getAttributes());
        $this->actor();
        $this->getJson($this->url($id))->assertNotFound();
        $this->putJson($this->url($id), $this->transcript())->assertNotFound();
        $this->deleteJson($this->url($id))->assertNotFound();
        $this->assertSame($owner->id, AssistantConversation::findOrFail($id)->user_id);
        $this->assertContains('throttle:30,1', Route::getRoutes()->getByName('agent.conversations.upsert')->gatherMiddleware());
        $this->assertContains('throttle:20,1', Route::getRoutes()->getByName('agent.prepared.execute')->gatherMiddleware());
    }

    public function test_legacy_snapshots_without_references_cannot_invent_a_completed_receipt(): void
    {
        $user = $this->actor();
        $id = (string) Str::uuid();
        $action = $this->prepare($user, $id);
        $data = $this->transcript();
        $data['messages'][0]['actions'] = [[...$action, 'status' => 'executed', 'result' => ['message' => 'FORGED']]];
        $this->putJson($this->url($id), $data)->assertOk();
        $this->getJson($this->url($id))->assertOk()
            ->assertJsonCount(1, 'data.conversation.messages')
            ->assertJsonPath('data.conversation.messages.0.actions', []);
        $this->assertDatabaseCount('project_tasks', 0);
    }

    public function test_result_visibility_is_rechecked_even_when_source_remains_accessible(): void
    {
        $user = $this->actor();
        $id = (string) Str::uuid();
        $action = $this->prepare($user, $id);
        $executed = app(AssistantActionService::class)->execute($user, $action['actionId']);
        $this->putJson($this->url($id), $this->transcript([$action['actionId']]))->assertOk();
        // Losing the referenced result record must hide its saved fields and links too.
        DB::table('project_tasks')->where('id', $executed['result']['tasks'][0]['taskId'])->delete();
        $this->getJson($this->url($id))->assertOk()
            ->assertJsonPath('data.conversation.messages.0.actions', [])
            ->assertJsonMissing(['value' => 'Exact persisted description']);
    }

    public function test_two_hundred_saved_messages_and_fifty_projection_receipts_round_trip_without_loss_or_get_writes(): void
    {
        $user = $this->actor();
        $id = (string) Str::uuid();
        $action = PreparedAssistantAction::findOrFail($this->prepare($user, $id)['actionId']);
        $action->update(['status' => 'cancelled']);
        for ($i = 0; $i < 55; $i++) {
            $action->replicate()->save();
        }
        $actual = array_map(static fn (int $index): array => [
            'role' => $index % 2 === 0 ? 'user' : 'assistant', 'content' => 'Actual message '.$index,
        ], range(1, 200));
        $this->putJson($this->url($id), ['title' => 'History', 'messages' => $actual])->assertOk();
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        $read = function () use ($id, $actual): array {
            $messages = $this->getJson($this->url($id))->assertOk()->assertJsonCount(250, 'data.conversation.messages')->json('data.conversation.messages');
            $receipts = array_values(array_filter($messages, static fn (array $message): bool => ($message['receiptOnly'] ?? false) === true));
            $this->assertCount(50, $receipts);
            $this->assertCount(50, array_unique(array_column(array_merge(...array_column($receipts, 'actions')), 'actionId')));
            $saved = array_values(array_filter($messages, static fn (array $message): bool => ! ($message['receiptOnly'] ?? false)));
            $this->assertSame($actual, array_map(static fn (array $message): array => [
                'role' => $message['role'], 'content' => $message['content'],
            ], $saved));

            return $saved;
        };
        $saved = $read();
        $this->assertSame([], $writes);
        $this->putJson($this->url($id), ['title' => 'History', 'messages' => $saved])->assertOk();
        $this->assertCount(200, AssistantConversation::findOrFail($id)->messages);
        $writes = [];
        $read();
        $this->assertSame([], $writes);
    }

    private function actor(): User
    {
        $permissions = ['use_ai_agent', 'manage_all_projects', 'view_tasks'];
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo($permissions);
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    private function prepare(User $user, string $conversation): array
    {
        return app(AssistantActionService::class)->prepare($user, 'project.create_tasks', [
            'projectId' => Project::factory()->create()->id,
            'tasks' => [['title' => 'Sensitive task', 'description' => 'Exact persisted description']],
        ], $conversation);
    }

    private function transcript(array $ids = []): array
    {
        return ['title' => 'History', 'messages' => [[
            'role' => 'assistant', 'content' => 'Saved text', ...($ids !== [] ? ['actionIds' => $ids] : []),
        ]]];
    }

    private function url(string $id): string
    {
        return '/api/v1/agent/conversations/'.$id;
    }
}
