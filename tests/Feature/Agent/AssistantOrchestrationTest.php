<?php

namespace Tests\Feature\Agent;

use App\Enums\ProjectRole;
use App\Modules\Agent\Models\PreparedAssistantAction;
use App\Modules\Agent\Services\AssistantActionService;
use App\Modules\Agent\Services\AssistantToolService;
use App\Modules\Client\Models\Client;
use App\Modules\PersonalTasks\Models\PersonalTask;
use App\Modules\Project\Models\Project;
use App\Modules\Settings\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AssistantOrchestrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.groq.key' => 'synthetic-key', 'services.groq.model' => 'openai/gpt-oss-120b']);
        Http::preventStrayRequests();
        Http::fake([]);
    }

    public function test_authorized_customer_lookup_prepares_project_and_tasks_without_executing(): void
    {
        $this->actor();
        $client = Client::factory()->create(['display_name' => 'Acme Unique']);
        $conversation = (string) Str::uuid();
        $payload = ['clientId' => $client->id, 'title' => 'New website', 'description' => 'A complete website', 'budget' => 2500, 'tasks' => [
            ['title' => 'Design', 'description' => 'Design the landing page', 'estimatedHours' => 3, 'startDate' => now()->addDay()->toDateString(), 'dueDate' => now()->addDays(3)->toDateString()],
        ]];
        Http::fakeSequence('api.groq.com/*')
            ->push($this->toolCall('search_clients', ['query' => 'Acme Unique']))
            ->push($this->toolCall('prepare_project', $payload));

        $response = $this->chat('Create a project for Acme Unique, budget 2500, design task estimated 3 hours.', $conversation)
            ->assertOk()->assertJsonPath('data.conversationId', $conversation)
            ->assertJsonPath('data.actions.0.type', 'project.create')
            ->assertJsonPath('data.actions.0.status', 'prepared');
        $action = PreparedAssistantAction::findOrFail($response->json('data.actions.0.actionId'));
        $this->assertSame('Design the landing page', $action->payload['tasks'][0]['description']);
        $this->assertEquals(3, $action->payload['tasks'][0]['estimatedHours']);
        $this->assertDatabaseCount('projects', 0);
        $this->assertDatabaseCount('project_tasks', 0);
        $this->assertDatabaseCount('project_time_entries', 0);
        Http::assertSentCount(2);
        Http::assertSent(function (ClientRequest $request): bool {
            $messages = $request['messages'];
            $toolMessages = array_values(array_filter($messages, fn (array $message): bool => $message['role'] === 'tool'));
            if ($toolMessages === []) {
                return false;
            }
            $result = json_decode($toolMessages[0]['content'], true);
            $this->assertFalse($result['requiresSelection']);
            $this->assertArrayNotHasKey('primaryEmail', $result['matches'][0]);

            return true;
        });
    }

    public function test_existing_project_lookup_prepares_tasks_and_preserves_requested_fields(): void
    {
        $this->actor();
        $project = Project::factory()->create(['title' => 'Known Project']);
        Http::fakeSequence('api.groq.com/*')
            ->push($this->toolCall('search_projects', ['query' => 'Known Project']))
            ->push($this->toolCall('prepare_tasks', ['projectId' => $project->id, 'tasks' => [['title' => 'Review', 'description' => 'Review the implementation', 'estimatedHours' => 2.5, 'startDate' => '2027-01-01', 'dueDate' => '2027-01-02']]]));
        $response = $this->chat('Add a review task in Known Project, estimated 2.5 hours, description Review the implementation.')
            ->assertOk()->assertJsonPath('data.actions.0.type', 'project.create_tasks');
        $action = PreparedAssistantAction::findOrFail($response->json('data.actions.0.actionId'));
        $this->assertSame('2027-01-01', $action->payload['tasks'][0]['startDate']);
        $this->assertSame('2027-01-02', $action->payload['tasks'][0]['dueDate']);
        $this->assertDatabaseCount('project_tasks', 0);
    }

    public function test_estimate_and_timer_are_distinct_preparations_and_never_run_in_chat(): void
    {
        $this->actor();
        $project = Project::factory()->create();
        $task = $project->executionTasks()->create(['title' => 'Unique Task', 'status' => 'to_do', 'estimated_hours' => 1]);
        foreach (['prepare_estimate' => 'task.set_estimate', 'prepare_start_timer' => 'timer.start', 'prepare_stop_timer' => 'timer.stop'] as $tool => $type) {
            $arguments = ['taskId' => $task->id];
            if ($tool === 'prepare_estimate') {
                $arguments['estimatedHours'] = 3;
            }
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fakeSequence('api.groq.com/*')->push($this->toolCall('search_tasks', ['query' => 'Unique Task']))->push($this->toolCall($tool, $arguments));
            $this->chat('Handle Unique Task')->assertOk()->assertJsonPath('data.actions.0.type', $type);
        }
        $this->assertEquals(1, $task->fresh()->estimated_hours);
        $this->assertDatabaseCount('project_time_entries', 0);
        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_duplicate_names_require_selection_and_cannot_prepare_the_first_match(): void
    {
        $this->actor();
        $first = Client::factory()->create(['display_name' => 'Duplicate']);
        Client::factory()->create(['display_name' => 'Duplicate']);
        Http::fakeSequence('api.groq.com/*')
            ->push($this->toolCall('search_clients', ['query' => 'Duplicate']))
            ->push($this->toolCall('prepare_project', ['clientId' => $first->id, 'title' => 'Unsafe guess', 'budget' => 100]))
            ->push($this->answer('Which customer ID should I use?'));
        $this->chat('Create a project for Duplicate, budget 100.')->assertOk()->assertJsonPath('data.actions', [])->assertJsonPath('data.message', 'Which customer ID should I use?');
        Http::assertSent(function (ClientRequest $request): bool {
            $toolMessages = array_values(array_filter($request['messages'], fn (array $message): bool => $message['role'] === 'tool'));

            return count($toolMessages) > 0 && (json_decode($toolMessages[0]['content'], true)['requiresSelection'] ?? false);
        });
        $this->assertDatabaseCount('prepared_assistant_actions', 0);
    }

    public function test_explicit_user_selection_can_be_resolved_by_id(): void
    {
        $this->actor();
        $client = Client::factory()->create(['display_name' => 'Duplicate']);
        Client::factory()->create(['display_name' => 'Duplicate']);
        Http::fakeSequence('api.groq.com/*')
            ->push($this->toolCall('search_clients', ['query' => '#'.$client->id]))
            ->push($this->toolCall('prepare_project', ['clientId' => $client->id, 'title' => 'Selected project', 'budget' => 100]));
        $this->chat('Use customer #'.$client->id.', project Selected project, budget 100')->assertOk()->assertJsonPath('data.actions.0.type', 'project.create');
    }

    public function test_missing_budget_and_invented_ids_never_prepare_an_action(): void
    {
        $this->actor();
        $client = Client::factory()->create(['display_name' => 'Known Client']);
        Http::fakeSequence('api.groq.com/*')
            ->push($this->toolCall('prepare_project', ['clientId' => $client->id, 'title' => 'No budget']))
            ->push($this->toolCall('prepare_project', ['clientId' => $client->id, 'title' => 'Invented source', 'budget' => 100]))
            ->push($this->answer('Please select the customer and provide the budget.'));
        $this->chat('Create a project')->assertOk()->assertJsonPath('data.actions', []);
        $this->assertDatabaseCount('prepared_assistant_actions', 0);
        $this->assertDatabaseCount('projects', 0);
    }

    public function test_customer_lookup_requires_customer_permission_without_leaking_data(): void
    {
        $this->actor(['use_ai_agent']);
        Client::factory()->create(['display_name' => 'Hidden Customer']);
        Http::fakeSequence('api.groq.com/*')->push($this->toolCall('search_clients', ['query' => 'Hidden']))->push($this->answer('You do not have access.'));
        $this->chat('Find the customer')->assertOk()->assertJsonPath('data.actions', []);
        Http::assertSent(function (ClientRequest $request): bool {
            $last = $request['messages'][array_key_last($request['messages'])];

            return $last['role'] === 'tool' && str_contains($last['content'], 'not_available') && ! str_contains($last['content'], 'Hidden Customer');
        });
    }

    public function test_project_and_task_lookups_apply_membership_and_task_assignment_boundaries(): void
    {
        $user = $this->actor(['use_ai_agent', 'view_projects', 'view_tasks']);
        $foreign = Project::factory()->create(['title' => 'Foreign secret']);
        $own = Project::factory()->create(['title' => 'Own project']);
        $own->members()->create(['user_id' => $user->id, 'role' => ProjectRole::DEVELOPER->value]);
        $own->executionTasks()->create(['title' => 'Unassigned secret', 'status' => 'to_do']);
        $own->executionTasks()->create(['title' => 'Assigned visible', 'status' => 'to_do', 'assignee_id' => $user->id]);
        $foreign->executionTasks()->create(['title' => 'Foreign task secret', 'status' => 'to_do']);
        Http::fakeSequence('api.groq.com/*')
            ->push($this->toolCall('search_projects', ['query' => 'secret']))
            ->push($this->toolCall('search_tasks', ['query' => 'secret', 'projectId' => null]))
            ->push($this->toolCall('search_tasks', ['query' => 'Assigned visible', 'projectId' => null]))
            ->push($this->answer('Found your assigned task.'));
        $this->chat('Find tasks')->assertOk();
        Http::assertSent(function (ClientRequest $request): bool {
            $tools = array_values(array_filter($request['messages'], fn (array $message): bool => $message['role'] === 'tool'));
            if (count($tools) !== 3) {
                return false;
            }
            $this->assertSame([], json_decode($tools[0]['content'], true)['matches']);
            $this->assertSame([], json_decode($tools[1]['content'], true)['matches']);
            $this->assertSame('Assigned visible', json_decode($tools[2]['content'], true)['matches'][0]['title']);

            return true;
        });
    }

    public function test_closed_tool_inputs_and_invalid_json_are_returned_as_safe_tool_errors(): void
    {
        $this->actor();
        $badJson = $this->toolCall('search_projects', []);
        $badJson['choices'][0]['message']['tool_calls'][0]['function']['arguments'] = '{bad json';
        Http::fakeSequence('api.groq.com/*')
            ->push($badJson)
            ->push($this->toolCall('search_projects', ['query' => 'Example', 'tenantId' => 99]))
            ->push($this->toolCall('execute_action', ['actionId' => 'not-allowed']))
            ->push($this->answer('Please clarify the request.'));
        $this->chat('Try an action')->assertOk()->assertJsonPath('data.actions', []);
        Http::assertSentCount(4);
        $this->assertDatabaseCount('prepared_assistant_actions', 0);
    }

    public function test_tool_loop_is_bounded_and_does_not_expose_a_model_success_claim(): void
    {
        $this->actor();
        $sequence = Http::fakeSequence('api.groq.com/*');
        for ($index = 0; $index < 4; $index++) {
            $sequence->push($this->toolCall('search_projects', ['query' => 'Absent'], 'call_'.$index));
        }
        $this->chat('Find Absent')->assertOk()->assertJsonPath('data.actions', []);
        Http::assertSentCount(4);
        $this->assertDatabaseCount('projects', 0);
    }

    public function test_new_turn_cancels_prior_card_even_when_message_says_yes(): void
    {
        $user = $this->actor();
        $project = Project::factory()->create();
        $conversation = (string) Str::uuid();
        $prepared = app(AssistantActionService::class)->prepare($user, 'project.create_tasks', ['projectId' => $project->id, 'tasks' => [['title' => 'Old preview']]], $conversation);
        Http::fake(['api.groq.com/*' => Http::response($this->answer('Use a new confirmation card.'))]);
        $this->chat('Yes, execute it', $conversation)->assertOk()->assertJsonPath('data.actions', []);
        $this->assertSame('cancelled', PreparedAssistantAction::findOrFail($prepared['actionId'])->status);
        $this->assertDatabaseCount('project_tasks', 0);
    }

    public function test_prepared_cards_are_returned_without_a_followup_provider_call(): void
    {
        $this->actor();
        $project = Project::factory()->create(['title' => 'No hidden preview']);
        Http::fakeSequence('api.groq.com/*')
            ->push($this->toolCall('search_projects', ['query' => 'No hidden preview']))
            ->push($this->toolCall('prepare_tasks', ['projectId' => $project->id, 'tasks' => [['title' => 'Prepared only']]]))
            ->push(['error' => 'This third request must not be sent'], 500);
        $this->chat('Add a task in No hidden preview')->assertOk()->assertJsonPath('data.actions.0.status', 'prepared');
        Http::assertSentCount(2);
        $this->assertDatabaseCount('project_tasks', 0);
    }

    public function test_conversation_ids_are_generated_or_validated_and_system_context_is_server_owned(): void
    {
        $user = $this->actor();
        Http::fakeSequence('api.groq.com/*')->push($this->answer('Hello'));
        $response = $this->chat('Hello')->assertOk()->assertJsonPath('data.actions', []);
        $this->assertTrue(Str::isUuid($response->json('data.conversationId')));
        $this->chat('Hello', 'not-a-uuid')->assertUnprocessable();
        Http::assertSent(function (ClientRequest $request) use ($user): bool {
            $system = $request['messages'][0]['content'];
            $this->assertStringContainsString(now()->toDateString(), $system);
            $this->assertStringContainsString(config('app.timezone'), $system);
            $this->assertStringContainsString((string) $user->id, $system);
            $this->assertNotEmpty($request['tools']);

            return true;
        });
    }

    public function test_current_timer_exposes_only_a_personal_conflict_flag_without_personal_task_content(): void
    {
        $user = $this->actor();
        $personal = PersonalTask::create(['user_id' => $user->id, 'title' => 'Private personal content', 'status' => 'to_do']);
        $personal->timeEntries()->create(['user_id' => $user->id, 'start_time' => now(), 'is_manual' => false]);
        Http::fakeSequence('api.groq.com/*')->push($this->toolCall('current_timer', []))->push($this->answer('Stop your personal timer in its normal screen first.'));
        $this->chat('Open time for my project task')->assertOk()->assertJsonPath('data.actions', []);
        Http::assertSent(function (ClientRequest $request): bool {
            $last = $request['messages'][array_key_last($request['messages'])];
            if ($last['role'] !== 'tool') {
                return false;
            }
            $result = json_decode($last['content'], true);
            $this->assertTrue($result['personalTimerRunning']);
            $this->assertNull($result['timer']);
            $this->assertStringNotContainsString('Private personal content', $last['content']);

            return true;
        });
        $this->assertNull($personal->timeEntries()->first()->end_time);
    }

    public function test_optional_task_project_filter_accepts_null_without_relaxing_required_ids(): void
    {
        $definitions = collect(json_decode(json_encode(app(AssistantToolService::class)->definitions()), true))->keyBy('function.name');
        $lookup = $definitions['search_tasks']['function']['parameters'];
        $this->assertSame(['integer', 'null'], $lookup['properties']['projectId']['type']);
        $this->assertSame(1, $lookup['properties']['projectId']['minimum']);
        $this->assertSame(['query'], $lookup['required']);
        $this->assertSame('integer', $definitions['prepare_tasks']['function']['parameters']['properties']['projectId']['type']);

        $user = $this->actor();
        $service = app(AssistantToolService::class);
        $first = Project::factory()->create();
        $second = Project::factory()->create();
        $firstTask = $first->executionTasks()->create(['title' => 'Shared Lookup task', 'status' => 'to_do']);
        $secondTask = $second->executionTasks()->create(['title' => 'Shared Lookup task', 'status' => 'to_do']);
        $state = [];
        $omitted = $service->handle($user, 'search_tasks', ['query' => 'Shared Lookup'], (string) Str::uuid(), $state);
        $state = [];
        $explicitNull = $service->handle($user, 'search_tasks', ['query' => 'Shared Lookup', 'projectId' => null], (string) Str::uuid(), $state);
        $this->assertSame($omitted, $explicitNull);
        $this->assertSame([$firstTask->id, $secondTask->id], array_column($explicitNull['matches'], 'taskId'));
        $state = [];
        $scoped = $service->handle($user, 'search_tasks', ['query' => 'Shared Lookup', 'projectId' => $first->id], (string) Str::uuid(), $state);
        $this->assertSame([$firstTask->id], array_column($scoped['matches'], 'taskId'));
    }

    public function test_null_task_filter_preserves_permissions_and_invalid_ids_are_not_ignored(): void
    {
        $service = app(AssistantToolService::class);
        $user = $this->actor(['use_ai_agent']);
        $state = [];
        $denied = $service->handle($user, 'search_tasks', ['query' => 'Private task', 'projectId' => null], (string) Str::uuid(), $state);
        $this->assertSame('not_available', $denied['error']['code']);
        $this->assertArrayNotHasKey('matches', $denied);

        $user = $this->actor();
        foreach ([0, -1, 'invalid', []] as $projectId) {
            $state = [];
            $result = $service->handle($user, 'search_tasks', ['query' => 'Task', 'projectId' => $projectId], (string) Str::uuid(), $state);
            $this->assertSame('validation', $result['error']['code']);
        }
        $state = [];
        $missing = $service->handle($user, 'search_tasks', ['query' => 'Task', 'projectId' => 999999], (string) Str::uuid(), $state);
        $this->assertSame('not_available', $missing['error']['code']);
        $state = [];
        $required = $service->handle($user, 'prepare_tasks', ['projectId' => null, 'tasks' => [['title' => 'Task']]], (string) Str::uuid(), $state);
        $this->assertSame('validation', $required['error']['code']);
        $this->assertArrayHasKey('projectId', $required['error']['fields']);
        $this->assertDatabaseCount('prepared_assistant_actions', 0);
    }

    public function test_chat_handles_a_null_task_project_filter_and_continues_without_executing(): void
    {
        $this->actor();
        $project = Project::factory()->create();
        $task = $project->executionTasks()->create(['title' => 'Voice lookup regression', 'status' => 'to_do']);
        Http::fakeSequence('api.groq.com/*')
            ->push($this->toolCall('search_tasks', ['query' => 'Voice lookup regression', 'projectId' => null]))
            ->push($this->answer('Found the task. Review it before making changes.'));
        $this->chat('Find Voice lookup regression')
            ->assertOk()->assertJsonPath('data.actions', [])
            ->assertJsonPath('data.message', 'Found the task. Review it before making changes.');
        Http::assertSent(function (ClientRequest $request) use ($task): bool {
            $last = $request['messages'][array_key_last($request['messages'])];

            return $last['role'] === 'tool'
                && (json_decode($last['content'], true)['matches'][0]['taskId'] ?? null) === $task->id;
        });
        Http::assertSentCount(2);
        $this->assertDatabaseCount('prepared_assistant_actions', 0);
        $this->assertDatabaseCount('project_time_entries', 0);
    }

    private function actor(?array $permissions = null): User
    {
        $permissions ??= ['use_ai_agent', 'view_clients', 'view_projects', 'view_tasks', 'create_projects', 'create_tasks', 'manage_all_projects', 'start_timer', 'stop_timer'];
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo($permissions);
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    private function chat(string $content, ?string $conversationId = null)
    {
        return $this->postJson('/api/v1/agent/chat', array_filter(['conversationId' => $conversationId, 'messages' => [['role' => 'user', 'content' => $content]]], fn ($value): bool => $value !== null));
    }

    private function toolCall(string $name, array $arguments, string $id = 'call_test'): array
    {
        return ['choices' => [['message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode($arguments)]]]]]]];
    }

    private function answer(string $content): array
    {
        return ['choices' => [['message' => ['role' => 'assistant', 'content' => $content]]]];
    }
}
