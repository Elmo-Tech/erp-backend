<?php

namespace App\Modules\Agent\Services;

use App\Modules\Agent\Models\AgentActionLog;
use App\Modules\Agent\Models\PreparedAssistantAction;
use App\Modules\Attendance\Models\Attendance;
use App\Modules\Client\Models\Client;
use App\Modules\HR\Models\EmployeeProfile;
use App\Modules\HR\Services\AttendanceService;
use App\Modules\PersonalTasks\Models\PersonalTimeEntry;
use App\Modules\Project\Actions\CreateDirectProjectAction;
use App\Modules\Project\Actions\ProjectHistoryAction;
use App\Modules\Project\Actions\ToggleTaskTimerAction;
use App\Modules\Project\Enums\ExecutionTaskStatus;
use App\Modules\Project\Models\Project;
use App\Modules\Project\Models\ProjectTask;
use App\Modules\Project\Models\ProjectTimeEntry;
use App\Modules\Project\Services\ProjectTaskAssigneeService;
use App\Modules\Project\Services\ProjectTaskRelationshipValidator;
use App\Modules\Project\Services\ProjectWorkflowService;
use App\Modules\Settings\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class AssistantActionService
{
    public function __construct(
        private readonly CreateDirectProjectAction $createProject,
        private readonly ProjectWorkflowService $workflows,
        private readonly ProjectTaskAssigneeService $assignees,
        private readonly ProjectTaskRelationshipValidator $relationships,
        private readonly ProjectHistoryAction $history,
        private readonly AttendanceService $attendance,
        private readonly ToggleTaskTimerAction $timers,
    ) {}

    public function prepare(User $user, string $type, array $payload, string $conversationId): array
    {
        $this->guard($user);
        Validator::make(['conversationId' => $conversationId], ['conversationId' => ['required', 'string', 'max:100']])->validate();
        $payload = $this->normalize($type, $payload);

        return DB::transaction(function () use ($user, $type, $payload, $conversationId): array {
            $actor = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->guard($actor);
            $context = $this->inspect($actor, $type, $payload);
            $action = PreparedAssistantAction::create([
                'user_id' => $actor->id,
                'conversation_id' => $conversationId,
                'type' => $type,
                'status' => 'prepared',
                'payload' => $payload,
                'source_fingerprint' => $context['fingerprint'],
                'summary' => $context['summary'],
                'fields' => $context['fields'],
                'expires_at' => now()->addMinutes(10),
            ]);
            $this->audit($action, 'prepared');

            return $this->dto($action);
        });
    }

    public function execute(User $user, string $actionId): array
    {
        $this->guard($user);
        $result = DB::transaction(function () use ($user, $actionId): array {
            // Serialize assistant timer operations even when no active timer row exists yet.
            $actor = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->guard($actor);
            $action = $this->owned($actor, $actionId, true);
            if ($action->status === 'executed') {
                $this->inspect($actor, $action->type, $action->payload, true);
                $this->authorizeResult($actor, $action);

                return $this->dto($action);
            }
            abort_if($action->status !== 'prepared', 409, 'This action is no longer available for execution.');
            if ($action->expires_at->isPast()) {
                $action->update(['status' => 'expired']);
                $this->audit($action, 'expired');

                return ['expired' => true];
            }
            // Relative business rules (for example deadline after today) must still hold at confirmation time.
            $payload = $this->normalize($action->type, $action->payload);
            $context = $this->inspect($actor, $action->type, $payload);
            abort_unless(hash_equals($action->source_fingerprint, $context['fingerprint']), 409, 'The records changed after this preview. Please request a new preview.');
            $result = $this->perform($actor, $action->type, $payload, $context);
            $action->update(['status' => 'executed', 'executed_at' => now(), 'result' => $result]);
            $this->audit($action, 'executed');

            return $this->dto($action);
        });
        abort_if(isset($result['expired']), 409, 'This preview expired. Please request a new preview.');

        return $result;
    }

    public function cancel(User $user, string $actionId): array
    {
        $this->guard($user);

        return DB::transaction(function () use ($user, $actionId): array {
            $actor = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->guard($actor);
            $action = $this->owned($actor, $actionId, true);
            if ($action->status === 'executed') {
                $this->inspect($actor, $action->type, $action->payload, true);
                $this->authorizeResult($actor, $action);
            }
            if ($action->status === 'prepared') {
                $action->update(['status' => $action->expires_at->isPast() ? 'expired' : 'cancelled']);
                $this->audit($action, $action->status);
            }

            return $this->dto($action);
        });
    }

    public function cancelPending(User $user, string $conversationId): void
    {
        $this->guard($user);
        DB::transaction(function () use ($user, $conversationId): void {
            $actor = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->guard($actor);
            PreparedAssistantAction::query()->where('user_id', $actor->id)
                ->where('conversation_id', $conversationId)->where('status', 'prepared')->lockForUpdate()->get()
                ->each(function (PreparedAssistantAction $action): void {
                    $action->update(['status' => 'cancelled']);
                    $this->audit($action, 'cancelled');
                });
        });
    }

    public function listPrepared(User $user, string $conversationId): array
    {
        $user = User::query()->findOrFail($user->id);
        $this->guard($user);

        return PreparedAssistantAction::query()->where('user_id', $user->id)
            ->where('conversation_id', $conversationId)->where('status', 'prepared')
            ->where('expires_at', '>', now())->orderBy('created_at')->get()
            ->filter(function (PreparedAssistantAction $action) use ($user): bool {
                try {
                    $this->inspect($user, $action->type, $action->payload, true);

                    return true;
                } catch (AuthorizationException|ModelNotFoundException $exception) {
                    return false;
                }
            })->map(fn (PreparedAssistantAction $action): array => $this->dto($action))->values()->all();
    }

    /** Serialize a history card without changing action or business state. */
    public function historyDto(User $user, PreparedAssistantAction $action): array
    {
        $this->guard($user);
        abort_unless((string) $action->user_id === (string) $user->id, 404);
        $this->inspect($user, $action->type, $action->payload, true);
        $this->authorizeResult($user, $action);

        return [...$this->dto($action), 'readOnly' => true];
    }

    private function guard(User $user): void
    {
        abort_unless($user->is_active, 403, 'Your account is inactive.');
        abort_if($user->can('access_client_portal'), 403, 'The internal assistant is not available in the client portal.');
        abort_unless($user->can('use_ai_agent'), 403, 'Unauthorized');
    }

    private function owned(User $user, string $id, bool $lock = false): PreparedAssistantAction
    {
        $query = PreparedAssistantAction::query()->where('user_id', $user->id)->whereKey($id);

        return ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
    }

    private function normalize(string $type, array $payload): array
    {
        $taskRules = [
            'payload.tasks' => ['sometimes', 'array', 'list', 'max:10'],
            'payload.tasks.*' => ['array:title,description,estimatedHours,startDate,dueDate'],
            'payload.tasks.*.title' => ['required', 'string', 'max:255'],
            'payload.tasks.*.description' => ['nullable', 'string', 'max:5000'],
            'payload.tasks.*.estimatedHours' => ['nullable', 'numeric', 'min:0', 'max:9999.99', 'decimal:0,2'],
            'payload.tasks.*.startDate' => ['nullable', 'date_format:Y-m-d'],
            'payload.tasks.*.dueDate' => ['nullable', 'date_format:Y-m-d'],
        ];
        $rules = match ($type) {
            'project.create' => [
                'payload' => ['required', 'array:clientId,title,description,budget,deadline,tasks'],
                'payload.clientId' => ['required', 'integer'],
                'payload.title' => ['required', 'string', 'max:255'],
                'payload.description' => ['nullable', 'string', 'max:10000'],
                'payload.budget' => ['required', 'numeric', 'min:0', 'max:9999999999.99', 'decimal:0,2'],
                'payload.deadline' => ['nullable', 'date_format:Y-m-d', 'after:today'],
                ...$taskRules,
            ],
            'project.create_tasks' => [
                'payload' => ['required', 'array:projectId,tasks'],
                'payload.projectId' => ['required', 'integer'],
                ...$taskRules,
                'payload.tasks' => ['required', 'array', 'list', 'min:1', 'max:10'],
            ],
            'task.set_estimate' => [
                'payload' => ['required', 'array:taskId,estimatedHours'],
                'payload.taskId' => ['required', 'integer'],
                'payload.estimatedHours' => ['required', 'numeric', 'min:0', 'max:9999.99', 'decimal:0,2'],
            ],
            'timer.start', 'timer.stop' => [
                'payload' => ['required', 'array:taskId'],
                'payload.taskId' => ['required', 'integer'],
            ],
            default => abort(422, 'Unsupported assistant action.'),
        };
        $data = Validator::make(['payload' => $payload], $rules)->validate()['payload'];
        foreach (['clientId', 'projectId', 'taskId'] as $key) {
            if (isset($data[$key])) {
                $data[$key] = (int) $data[$key];
            }
        }
        if (isset($data['budget'])) {
            $data['budget'] = number_format((float) $data['budget'], 2, '.', '');
        }
        if (isset($data['estimatedHours'])) {
            $data['estimatedHours'] = number_format((float) $data['estimatedHours'], 2, '.', '');
        }
        if (in_array($type, ['project.create', 'project.create_tasks'], true)) {
            $data['tasks'] = array_map(function (array $task): array {
                abort_if(isset($task['startDate'], $task['dueDate']) && $task['dueDate'] < $task['startDate'], 422, 'A task due date cannot be before its start date.');

                return [
                    'title' => trim($task['title']),
                    'description' => $task['description'] ?? null,
                    'estimatedHours' => isset($task['estimatedHours']) ? number_format((float) $task['estimatedHours'], 2, '.', '') : null,
                    'startDate' => $task['startDate'] ?? null,
                    'dueDate' => $task['dueDate'] ?? null,
                ];
            }, $data['tasks'] ?? []);
        }

        return $data;
    }

    private function inspect(User $user, string $type, array $payload, bool $authorizationOnly = false): array
    {
        $gate = Gate::forUser($user);
        $context = ['fields' => [], 'state' => []];
        $field = function (string $label, mixed $value) use (&$context): void {
            $context['fields'][] = ['label' => $label, 'value' => $value === null || $value === '' ? 'Not provided' : (string) $value];
        };
        if ($type === 'project.create') {
            $gate->authorize('create', Project::class);
            $client = Client::query()->lockForUpdate()->findOrFail($payload['clientId']);
            $gate->authorize('view', $client);
            if ($payload['tasks'] !== []) {
                abort_unless($user->can('manage_all_projects'), 403, 'Creating tasks in a new project requires manage_all_projects. No project memberships will be added automatically.');
                $gate->authorize('create', [ProjectTask::class, new Project(['client_id' => $client->id])]);
            }
            $context['client'] = $client;
            $context['state']['client'] = $client->getAttributes();
            $context['summary'] = 'Create project and '.count($payload['tasks']).' task(s)';
            $field('Client', $client->display_name ?: $client->company_name);
            $field('Project', $payload['title']);
            $field('Project description', $payload['description'] ?? null);
            $field('Budget', $payload['budget']);
            $field('Project deadline', $payload['deadline'] ?? null);
            $field('Project status', 'draft');
            $field('Project membership', 'No members will be added automatically');
        } else {
            if ($type === 'project.create_tasks') {
                $project = Project::query()->lockForUpdate()->findOrFail($payload['projectId']);
            } else {
                $task = ProjectTask::query()->visibleTo($user)->lockForUpdate()->findOrFail($payload['taskId']);
                $project = Project::query()->lockForUpdate()->findOrFail($task->project_id);
                $gate->authorize('view', $task);
                $context['task'] = $task;
                $context['state']['task'] = $task->getAttributes();
                $context['state']['assignees'] = $task->assignees()->orderBy('users.id')->pluck('users.id')->all();
                $field('Task', $task->title);
            }
            $gate->authorize('view', $project);
            $context['project'] = $project;
            $context['state']['project'] = $project->getAttributes();
            $context['state']['members'] = $project->members()->orderBy('id')->get()->map(fn ($member): array => $member->getAttributes())->all();
            $context['state']['workflow'] = $project->workflowStages()->orderBy('id')->get()->map(fn ($stage): array => $stage->getAttributes())->all();
            $field('Project', $project->title);
            if ($type === 'project.create_tasks') {
                $gate->authorize('create', [ProjectTask::class, $project]);
                foreach ($payload['tasks'] as $taskPayload) {
                    $this->relationships->validateDirectTaskCreation($user, $project, $taskPayload);
                }
                $context['summary'] = 'Create '.count($payload['tasks']).' task(s) in '.$project->title;
            } elseif ($type === 'task.set_estimate') {
                $gate->authorize('update', $task);
                $context['summary'] = 'Set estimated hours for '.$task->title;
                $field('Estimated hours', $payload['estimatedHours']);
                $field('Actual timer', 'Unchanged; no timer will be started or stopped');
            } else {
                $gate->authorize('execute', $task);
                $permission = $type === 'timer.start' ? 'start_timer' : 'stop_timer';
                abort_unless($user->can($permission) || $user->can('manage_time_entries'), 403, 'Unauthorized');
                $context['active'] = ProjectTimeEntry::query()->where('user_id', $user->id)->whereNull('end_time')->orderBy('id')->get();
                $personal = PersonalTimeEntry::query()->where('user_id', $user->id)->whereNull('end_time')->orderBy('id')->get();
                $context['state']['activeTimers'] = $context['active']->map(fn ($entry): array => $entry->getAttributes())->all();
                $context['state']['personalTimers'] = $personal->map(fn ($entry): array => $entry->getAttributes())->all();
                $context['state']['today'] = now()->toDateString();
                $context['state']['attendance'] = Attendance::query()->where('user_id', $user->id)->whereDate('date', now()->toDateString())->get()->map(fn ($entry): array => $entry->getAttributes())->all();
                $profile = EmployeeProfile::query()->with('shift')->where('user_id', $user->id)->first();
                $context['state']['employeeProfile'] = $profile?->getAttributes();
                $context['state']['shift'] = $profile?->shift?->getAttributes();
                $running = $context['active']->where('task_id', $task->id);
                if ($type === 'timer.start' && ! $authorizationOnly) {
                    abort_if($context['active']->where('task_id', '!=', $task->id)->isNotEmpty() || $personal->isNotEmpty(), 409, 'Another timer is running. Stop it explicitly before starting this task.');
                    abort_if($running->isEmpty() && in_array($task->status, [ExecutionTaskStatus::DONE, ExecutionTaskStatus::CANCELLED], true), 422, 'A completed or cancelled task cannot be started.');
                }
                $context['summary'] = ($type === 'timer.start' ? 'Start' : 'Stop').' your timer for '.$task->title;
                $field('Timer owner', $user->name);
                $field('Estimated hours', 'Unchanged');
                if ($type === 'timer.start') {
                    $field('Timer effect', $running->isNotEmpty() ? 'Already running; leave the existing timer running' : 'Create a running timer for you');
                    $field('Attendance', $running->isNotEmpty() || $context['state']['attendance'] !== [] ? 'Unchanged' : 'Automatically check you in for today using your shift rules (may record lateness)');
                    $moves = $running->isEmpty() && in_array($task->status, [ExecutionTaskStatus::TO_DO, ExecutionTaskStatus::BACKLOG, ExecutionTaskStatus::ON_HOLD], true);
                    $field('Task workflow', $moves ? 'Move task to In Progress; initialize default project stages if missing' : 'Unchanged');
                } else {
                    $field('Timer effect', $running->isEmpty() ? 'Already stopped; do not start a timer' : 'Stop your running entries and save actual elapsed minutes');
                    $field('Attendance and task status', 'Unchanged');
                }
            }
        }
        foreach ($payload['tasks'] ?? [] as $index => $task) {
            $prefix = 'Task '.($index + 1).' ';
            $field($prefix.'title', $task['title']);
            $field($prefix.'description', $task['description']);
            $field($prefix.'estimated hours', $task['estimatedHours']);
            $field($prefix.'start date', $task['startDate']);
            $field($prefix.'due date', $task['dueDate']);
            $field($prefix.'assignee', 'Unassigned');
        }
        if (($payload['tasks'] ?? []) !== []) {
            $field('Task workflow', 'Ready / to_do; initialize default project stages if missing');
        }
        $context['fingerprint'] = hash('sha256', json_encode($context['state'], JSON_THROW_ON_ERROR));

        return $context;
    }

    private function perform(User $user, string $type, array $payload, array $context): array
    {
        if ($type === 'project.create' || $type === 'project.create_tasks') {
            $project = $type === 'project.create' ? $this->createProject->execute($payload, $user) : $context['project'];
            $tasks = [];
            foreach ($payload['tasks'] as $data) {
                $stage = $this->workflows->stageForStatus($project, ExecutionTaskStatus::TO_DO);
                $task = $project->executionTasks()->create([
                    'title' => $data['title'], 'description' => $data['description'],
                    'estimated_hours' => $data['estimatedHours'], 'start_date' => $data['startDate'],
                    'due_date' => $data['dueDate'], 'status' => $stage->status,
                    'workflow_stage_id' => $stage->id, 'priority' => 'medium',
                ]);
                $this->assignees->sync($task, $project, []);
                $this->history->recordChange($project, 'task_created', '', $task->title, 'Task created and assigned to Unassigned');
                $tasks[] = ['taskId' => $task->id, 'title' => $task->title];
            }
            $links = [];
            if (Gate::forUser($user)->allows('view', $project)) {
                $links[] = ['label' => $project->title, 'href' => '/dashboard/projects/'.$project->id];
                foreach ($tasks as $task) {
                    if (Gate::forUser($user)->allows('view', ProjectTask::query()->findOrFail($task['taskId']))) {
                        $links[] = ['label' => $task['title'], 'href' => '/dashboard/projects/'.$project->id.'?taskId='.$task['taskId']];
                    }
                }
            }

            return ['message' => ($type === 'project.create' ? 'Project created. ' : '').count($tasks).' task(s) created.', 'projectId' => $project->id, 'tasks' => $tasks, 'links' => $links];
        }
        $task = $context['task'];
        if ($type === 'task.set_estimate') {
            $task->update(['estimated_hours' => $payload['estimatedHours']]);
            $message = 'Estimated hours updated. Actual timer is unchanged.';
        } elseif ($type === 'timer.start') {
            $entry = $context['active']->where('task_id', $task->id)->first();
            if ($entry === null) {
                $this->attendance->checkInForToday($user);
                if (in_array($task->status, [ExecutionTaskStatus::TO_DO, ExecutionTaskStatus::BACKLOG, ExecutionTaskStatus::ON_HOLD], true)) {
                    $this->workflows->moveTaskToStatus($task, ExecutionTaskStatus::IN_PROGRESS);
                }
                $entry = ProjectTimeEntry::create(['task_id' => $task->id, 'user_id' => $user->id, 'start_time' => now(), 'is_manual' => false]);
            }
            $message = 'Your timer is running.';
        } else {
            foreach ($context['active']->where('task_id', $task->id) as $active) {
                $this->timers->stop($active);
            }
            $message = 'Your timer is stopped.';
        }

        return ['message' => $message, 'projectId' => $task->project_id, 'taskId' => $task->id, 'links' => [
            ['label' => $task->title, 'href' => '/dashboard/projects/'.$task->project_id.'?taskId='.$task->id],
        ]];
    }

    private function authorizeResult(User $user, PreparedAssistantAction $action): void
    {
        if (! empty($action->result['links']) && isset($action->result['projectId'])) {
            Gate::forUser($user)->authorize('view', Project::query()->findOrFail($action->result['projectId']));
            foreach ($action->result['tasks'] ?? [] as $task) {
                $hasTaskLink = collect($action->result['links'])->contains(fn (array $link): bool => str_contains($link['href'], '?taskId='.$task['taskId']));
                if ($hasTaskLink) {
                    Gate::forUser($user)->authorize('view', ProjectTask::query()->visibleTo($user)->findOrFail($task['taskId']));
                }
            }
        }
    }

    private function audit(PreparedAssistantAction $action, string $status): void
    {
        AgentActionLog::create([
            'user_id' => $action->user_id, 'action' => $action->type, 'status' => $status,
            'payload' => ['actionId' => $action->id, 'conversationId' => $action->conversation_id, 'payload' => $action->payload],
            'preview' => ['summary' => $action->summary, 'fields' => $action->fields],
            'result' => $action->result, 'executed_at' => $action->executed_at,
        ]);
    }

    private function dto(PreparedAssistantAction $action): array
    {
        return array_filter([
            'actionId' => $action->id, 'type' => $action->type, 'status' => $action->status,
            'summary' => $action->summary, 'fields' => $action->fields,
            'expiresAt' => $action->expires_at->toIso8601String(), 'result' => $action->result,
        ], fn ($value): bool => $value !== null);
    }
}
