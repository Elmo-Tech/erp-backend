<?php

namespace Tests\Feature\Agent;

use App\Modules\Agent\Models\AgentActionLog;
use App\Modules\Agent\Models\PreparedAssistantAction;
use App\Modules\Agent\Services\AssistantActionService;
use App\Modules\Client\Models\Client;
use App\Modules\PersonalTasks\Models\PersonalTask;
use App\Modules\PersonalTasks\Models\PersonalTimeEntry;
use App\Modules\Project\Enums\ExecutionTaskStatus;
use App\Modules\Project\Models\Project;
use App\Modules\Project\Models\ProjectTask;
use App\Modules\Project\Models\ProjectTimeEntry;
use App\Modules\Project\Services\ProjectTaskAssigneeService;
use App\Modules\Settings\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AssistantActionServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_project_and_described_tasks_is_atomic_and_replay_is_idempotent(): void
    {
        $user = $this->actor();
        $client = Client::factory()->create();
        $action = app(AssistantActionService::class)->prepare($user, 'project.create', [
            'clientId' => $client->id, 'title' => 'Assistant project', 'budget' => 1200,
            'description' => 'Exact project description',
            'tasks' => [['title' => 'Implement UI', 'description' => 'Exact task description', 'estimatedHours' => 3, 'startDate' => '2027-01-01', 'dueDate' => '2027-01-02']],
        ], 'conversation-one');
        $this->assertDatabaseCount('projects', 0);
        $this->assertDatabaseCount('project_tasks', 0);
        $this->assertContains('Exact task description', array_column($action['fields'], 'value'));
        $this->assertContains('Exact project description', array_column($action['fields'], 'value'));
        $first = $this->executeAction($action['actionId'])->assertOk()->json('data.action');
        $second = $this->executeAction($action['actionId'])->assertOk()->json('data.action');
        $this->assertSame($first, $second);
        $this->assertDatabaseCount('projects', 1);
        $this->assertDatabaseCount('project_tasks', 1);
        $this->assertDatabaseHas('project_tasks', ['title' => 'Implement UI', 'description' => 'Exact task description', 'estimated_hours' => 3, 'start_date' => '2027-01-01 00:00:00']);
        $this->assertDatabaseCount('project_time_entries', 0);
        $this->assertSame(1, AgentActionLog::where('action', 'project.create')->where('status', 'executed')->count());
        $this->assertDatabaseCount('project_members', 0);
    }

    public function test_failure_in_task_creation_rolls_back_project_tasks_result_and_audit(): void
    {
        $user = $this->actor();
        $this->mock(ProjectTaskAssigneeService::class)->shouldReceive('sync')->once()->andThrow(new RuntimeException('Synthetic task failure'));
        $service = app(AssistantActionService::class);
        $action = $service->prepare($user, 'project.create', [
            'clientId' => Client::factory()->create()->id, 'title' => 'Must roll back', 'budget' => 0,
            'tasks' => [['title' => 'Fail task']],
        ], 'atomic');
        try {
            $service->execute($user, $action['actionId']);
            $this->fail('Expected synthetic failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic task failure', $exception->getMessage());
        }
        $this->assertDatabaseCount('projects', 0);
        $this->assertDatabaseCount('project_tasks', 0);
        $this->assertSame('prepared', PreparedAssistantAction::findOrFail($action['actionId'])->status);
        $this->assertSame(0, AgentActionLog::where('status', 'executed')->count());
    }

    public function test_controller_requires_boolean_confirmation_and_rejects_replacement_payload(): void
    {
        $user = $this->actor();
        $action = $this->taskAction($user);
        $url = '/api/v1/agent/prepared-actions/'.$action['actionId'].'/execute';
        $this->postJson($url, [])->assertUnprocessable();
        $this->postJson($url, ['confirm' => 'true'])->assertUnprocessable();
        $this->postJson($url, ['confirm' => true, 'payload' => ['title' => 'Tampered']])->assertUnprocessable();
        $this->assertDatabaseCount('project_tasks', 0);
    }

    public function test_foreign_actor_cannot_execute_or_cancel_an_action(): void
    {
        $owner = $this->actor();
        $action = $this->taskAction($owner);
        $this->actor();
        $this->executeAction($action['actionId'])->assertNotFound();
        $this->postJson('/api/v1/agent/prepared-actions/'.$action['actionId'].'/cancel')->assertNotFound();
        $this->assertDatabaseCount('project_tasks', 0);
    }

    public function test_expired_and_cancelled_actions_cannot_execute(): void
    {
        $user = $this->actor();
        $action = $this->taskAction($user);
        PreparedAssistantAction::findOrFail($action['actionId'])->update(['expires_at' => now()->subSecond()]);
        $this->executeAction($action['actionId'])->assertConflict();
        $this->assertSame('expired', PreparedAssistantAction::findOrFail($action['actionId'])->status);
        $action = $this->taskAction($user);
        $this->postJson('/api/v1/agent/prepared-actions/'.$action['actionId'].'/cancel')->assertOk()->assertJsonPath('data.action.status', 'cancelled');
        $this->executeAction($action['actionId'])->assertConflict();
        $this->assertDatabaseCount('project_tasks', 0);
    }

    public function test_changed_source_and_revoked_permission_block_execution_and_replay(): void
    {
        $user = $this->actor();
        $project = Project::factory()->create();
        $service = app(AssistantActionService::class);
        $action = $service->prepare($user, 'project.create_tasks', ['projectId' => $project->id, 'tasks' => [['title' => 'Exact title']]], 'stale');
        $project->update(['title' => 'Changed after preview']);
        $this->executeAction($action['actionId'])->assertConflict();
        $action = $service->prepare($user, 'project.create_tasks', ['projectId' => $project->id, 'tasks' => [['title' => 'Exact title']]], 'fresh');
        $this->executeAction($action['actionId'])->assertOk();
        $user->revokePermissionTo('manage_all_projects');
        $this->executeAction($action['actionId'])->assertForbidden();
        $this->assertDatabaseCount('project_tasks', 1);
    }

    public function test_estimate_does_not_start_timer_and_start_replays_never_stop_it(): void
    {
        $user = $this->actor();
        $task = $this->task();
        $service = app(AssistantActionService::class);
        $estimate = $service->prepare($user, 'task.set_estimate', ['taskId' => $task->id, 'estimatedHours' => 3], 'estimate');
        $this->executeAction($estimate['actionId'])->assertOk();
        $this->assertSame('3.00', $task->fresh()->estimated_hours);
        $this->assertDatabaseCount('project_time_entries', 0);
        $start = $service->prepare($user, 'timer.start', ['taskId' => $task->id], 'timer');
        $preview = implode(' ', array_column($start['fields'], 'value'));
        $this->assertStringContainsString('check you in', $preview);
        $this->assertStringContainsString('In Progress', $preview);
        $this->executeAction($start['actionId'])->assertOk();
        $this->executeAction($start['actionId'])->assertOk();
        $this->assertDatabaseCount('project_time_entries', 1);
        $this->assertNull(ProjectTimeEntry::firstOrFail()->end_time);
        $this->assertSame('3.00', $task->fresh()->estimated_hours);
        $this->assertSame(ExecutionTaskStatus::IN_PROGRESS, $task->fresh()->status);
        $this->assertDatabaseCount('attendances', 1);
        $alreadyRunning = $service->prepare($user, 'timer.start', ['taskId' => $task->id], 'already-running');
        $this->executeAction($alreadyRunning['actionId'])->assertOk();
        $this->assertDatabaseCount('project_time_entries', 1);
        $stop = $service->prepare($user, 'timer.stop', ['taskId' => $task->id], 'stop');
        $this->executeAction($stop['actionId'])->assertOk();
        $this->executeAction($stop['actionId'])->assertOk();
        $this->assertNotNull(ProjectTimeEntry::firstOrFail()->end_time);
        $alreadyStopped = $service->prepare($user, 'timer.stop', ['taskId' => $task->id], 'already-stopped');
        $this->executeAction($alreadyStopped['actionId'])->assertOk();
        $this->assertDatabaseCount('project_time_entries', 1);
    }

    public function test_other_running_timer_blocks_start_without_stopping_it(): void
    {
        $user = $this->actor();
        $task = $this->task();
        $other = $this->task();
        $entry = ProjectTimeEntry::create(['task_id' => $other->id, 'user_id' => $user->id, 'start_time' => now()]);
        try {
            app(AssistantActionService::class)->prepare($user, 'timer.start', ['taskId' => $task->id], 'conflict');
            $this->fail('Expected timer conflict.');
        } catch (HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertNull($entry->fresh()->end_time);
        $this->assertDatabaseCount('project_time_entries', 1);
    }

    public function test_new_project_with_tasks_never_invents_membership(): void
    {
        $user = $this->actor(['use_ai_agent', 'create_projects', 'view_clients']);
        $payload = ['clientId' => Client::factory()->create()->id, 'title' => 'Allowed project', 'budget' => 0];
        $service = app(AssistantActionService::class);
        $projectOnly = $service->prepare($user, 'project.create', $payload, 'project-only');
        $this->executeAction($projectOnly['actionId'])->assertOk();
        $this->assertDatabaseCount('project_members', 0);
        $this->expectException(HttpException::class);
        $service->prepare($user, 'project.create', [...$payload, 'tasks' => [['title' => 'Restricted task']]], 'restricted');
    }

    public function test_cancel_pending_is_scoped_to_actor_and_conversation(): void
    {
        $user = $this->actor();
        $one = $this->taskAction($user, 'one');
        $two = $this->taskAction($user, 'two');
        app(AssistantActionService::class)->cancelPending($user, 'one');
        $this->assertSame('cancelled', PreparedAssistantAction::findOrFail($one['actionId'])->status);
        $this->assertSame('prepared', PreparedAssistantAction::findOrFail($two['actionId'])->status);
    }

    public function test_personal_timer_started_after_preview_blocks_start_without_stopping_it(): void
    {
        $user = $this->actor();
        $task = $this->task();
        $action = app(AssistantActionService::class)->prepare($user, 'timer.start', ['taskId' => $task->id], 'timer-before-conflict');
        $personalTask = PersonalTask::create(['user_id' => $user->id, 'title' => 'Personal work', 'status' => 'to_do', 'priority' => 'medium']);
        $entry = PersonalTimeEntry::create(['personal_task_id' => $personalTask->id, 'user_id' => $user->id, 'start_time' => now()]);
        $this->executeAction($action['actionId'])->assertConflict();
        $this->assertNull($entry->fresh()->end_time);
        $this->assertDatabaseCount('project_time_entries', 0);
    }

    public function test_permission_revoked_before_first_execution_blocks_write(): void
    {
        $user = $this->actor();
        $action = $this->taskAction($user);
        $user->revokePermissionTo('manage_all_projects');
        $this->executeAction($action['actionId'])->assertForbidden();
        $this->assertDatabaseCount('project_tasks', 0);
    }

    public function test_membership_removal_makes_prepared_estimate_stale(): void
    {
        $user = $this->actor(['use_ai_agent', 'view_projects', 'view_tasks', 'manage_tasks', 'edit_tasks']);
        $task = $this->task();
        $task->project->members()->create(['user_id' => $user->id, 'role' => 'developer']);
        $action = app(AssistantActionService::class)->prepare($user, 'task.set_estimate', ['taskId' => $task->id, 'estimatedHours' => 2], 'membership');
        $task->project->members()->delete();
        $this->executeAction($action['actionId'])->assertNotFound();
        $this->assertNull($task->fresh()->estimated_hours);
    }

    public function test_estimate_requires_canonical_update_capability_not_timer_permission(): void
    {
        $user = $this->actor(['use_ai_agent', 'view_tasks', 'start_timer']);
        $task = $this->task();
        $task->project->members()->create(['user_id' => $user->id, 'role' => 'developer']);
        $task->update(['assignee_id' => $user->id]);
        $this->expectException(AuthorizationException::class);
        app(AssistantActionService::class)->prepare($user, 'task.set_estimate', ['taskId' => $task->id, 'estimatedHours' => 2], 'estimate-denied');
    }

    public function test_portal_identity_is_rejected_even_with_agent_permission(): void
    {
        $user = $this->actor(['use_ai_agent', 'access_client_portal', 'manage_all_projects']);
        $this->expectException(HttpException::class);
        app(AssistantActionService::class)->prepare($user, 'timer.start', ['taskId' => $this->task()->id], 'portal');
    }

    public function test_prepare_rejects_missing_budget_and_unsupported_task_assignment(): void
    {
        $user = $this->actor();
        $service = app(AssistantActionService::class);
        foreach ([
            ['clientId' => Client::factory()->create()->id, 'title' => 'No invented budget'],
            ['clientId' => Client::factory()->create()->id, 'title' => 'No invented member', 'budget' => 0, 'tasks' => [['title' => 'Task', 'assigneeId' => $user->id]]],
        ] as $payload) {
            try {
                $service->prepare($user, 'project.create', $payload, 'validation');
                $this->fail('Expected payload validation failure.');
            } catch (ValidationException) {
                $this->assertDatabaseCount('prepared_assistant_actions', 0);
            }
        }
    }

    public function test_project_deadline_is_revalidated_when_confirmation_crosses_midnight(): void
    {
        $this->travelTo(Carbon::parse('2026-11-30 23:58:00', config('app.timezone')));
        $user = $this->actor();
        $action = app(AssistantActionService::class)->prepare($user, 'project.create', [
            'clientId' => Client::factory()->create()->id, 'title' => 'Deadline boundary', 'budget' => 0,
            'deadline' => '2026-12-01',
        ], 'midnight');
        $this->travel(3)->minutes();
        $this->assertFalse(PreparedAssistantAction::findOrFail($action['actionId'])->expires_at->isPast());
        $this->executeAction($action['actionId'])->assertUnprocessable();
        $this->assertDatabaseCount('projects', 0);
        $this->assertSame('prepared', PreparedAssistantAction::findOrFail($action['actionId'])->status);
        $this->travelBack();
    }

    public function test_deactivated_actor_cannot_execute_or_replay_with_stale_user_instance(): void
    {
        $user = $this->actor();
        $pending = $this->taskAction($user, 'pending');
        $executed = $this->taskAction($user, 'executed');
        $service = app(AssistantActionService::class);
        $service->execute($user, $executed['actionId']);
        User::query()->whereKey($user->id)->update(['is_active' => false]);
        $this->assertTrue($user->is_active);
        foreach ([$pending, $executed] as $action) {
            try {
                $service->execute($user, $action['actionId']);
                $this->fail('Expected inactive account rejection.');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertDatabaseCount('project_tasks', 1);
    }

    private function actor(?array $permissions = null): User
    {
        $permissions ??= ['use_ai_agent', 'create_projects', 'manage_all_projects', 'view_clients', 'view_tasks', 'start_timer', 'stop_timer'];
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $user = User::factory()->create(['is_active' => true]);
        $user->givePermissionTo($permissions);
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    private function task(): ProjectTask
    {
        return ProjectTask::create(['project_id' => Project::factory()->create()->id, 'title' => 'Test task', 'status' => 'to_do']);
    }

    private function taskAction(User $user, string $conversation = 'test-conversation'): array
    {
        return app(AssistantActionService::class)->prepare($user, 'project.create_tasks', [
            'projectId' => Project::factory()->create()->id, 'tasks' => [['title' => 'Prepared task', 'description' => 'Details']],
        ], $conversation);
    }

    private function executeAction(string $id): TestResponse
    {
        return $this->postJson('/api/v1/agent/prepared-actions/'.$id.'/execute', ['confirm' => true]);
    }
}
