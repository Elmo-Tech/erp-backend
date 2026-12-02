<?php

namespace App\Modules\Agent\Services;

use App\Modules\Client\Models\Client;
use App\Modules\Finance\Models\FinanceInvoice;
use App\Modules\PersonalTasks\Models\PersonalTimeEntry;
use App\Modules\Project\Models\Project;
use App\Modules\Project\Models\ProjectTask;
use App\Modules\Project\Models\ProjectTimeEntry;
use App\Modules\Settings\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AssistantToolService
{
    public function __construct(
        private readonly AssistantActionService $actions,
        private readonly AssistantClientSearchService $clientSearch,
    ) {}

    /** @return list<array<string,mixed>> */
    public function definitions(): array
    {
        $string = ['type' => 'string'];
        $id = ['type' => 'integer', 'minimum' => 1];
        $task = $this->object([
            'title' => ['type' => 'string', 'maxLength' => 255],
            'description' => ['type' => ['string', 'null'], 'maxLength' => 5000],
            'estimatedHours' => ['type' => ['number', 'null'], 'minimum' => 0, 'maximum' => 9999.99],
            'startDate' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD calendar date.'],
            'dueDate' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD calendar date.'],
        ], ['title']);
        $tasks = ['type' => 'array', 'items' => $task, 'minItems' => 1, 'maxItems' => 10];
        // A new project may legitimately have no tasks, so its array must accept an empty list.
        $optionalTasks = ['type' => 'array', 'items' => $task, 'minItems' => 0, 'maxItems' => 10];

        return [
            $this->tool('search_clients', 'Search authorized customers by name or explicit record ID. Arabic spelling is normalized. Fuzzy suggestions are NOT resolved matches, even a single suggestion. Ask the employee to choose in a new message; never re-search a suggestion to auto-select it. Multiple matches also require selection.', $this->object(['query' => $string], ['query'])),
            $this->tool('search_projects', 'Search authorized projects by title or explicit record ID. Repeat lookups in this turn before preparing an action.', $this->object(['query' => $string], ['query'])),
            $this->tool('search_tasks', 'Search authorized project execution tasks by title or explicit record ID. Include projectId when known. Multiple matches require user selection.', $this->object(['query' => $string, 'projectId' => ['type' => ['integer', 'null'], 'minimum' => 1, 'description' => 'Optional project filter. Omit or use null when the project is unknown.']], ['query'])),
            $this->tool('list_project_members', 'Read only minimal members of an authorized project. This does not assign users or create membership.', $this->object(['projectId' => $id], ['projectId'])),
            $this->tool('current_timer', 'Read the current employee\'s running project timer. This never starts or stops a timer.', $this->object([])),
            $this->tool('search_invoices', 'Read-only: list invoices the employee is authorized to view, optionally filtered by invoice number text, status, or a single customer ID. Returns minimal fields only. Never modifies invoices.', $this->object([
                'query' => ['type' => ['string', 'null'], 'maxLength' => 120, 'description' => 'Invoice number text. Omit or null to list recent invoices.'],
                'status' => ['type' => ['string', 'null'], 'maxLength' => 32, 'description' => 'Optional invoice status such as draft, sent, paid, overdue.'],
                'clientId' => ['type' => ['integer', 'null'], 'minimum' => 1, 'description' => 'Optional customer ID supplied by the user or resolved this turn.'],
            ])),
            $this->tool('get_invoice', 'Read-only: details of one invoice by explicit invoice ID the employee is authorized to view. Returns totals, status, dates and client/project names. Never modifies invoices.', $this->object(['invoiceId' => $id], ['invoiceId'])),
            $this->tool('prepare_project', 'Prepare a new project and optional tasks for explicit UI confirmation. Does NOT create anything. Customer and budget are required; ask for missing details, never assume zero budget.', $this->object([
                'clientId' => $id,
                'title' => ['type' => 'string', 'maxLength' => 255],
                'description' => ['type' => ['string', 'null'], 'maxLength' => 10000],
                'budget' => ['type' => 'number', 'minimum' => 0],
                'deadline' => ['type' => ['string', 'null'], 'description' => 'YYYY-MM-DD; must be after today.'],
                'tasks' => $optionalTasks,
            ], ['clientId', 'title', 'budget'])),
            $this->tool('prepare_tasks', 'Prepare unassigned tasks in an existing authorized project. Does NOT create tasks. Preserve requested description, estimate and start/due dates.', $this->object(['projectId' => $id, 'tasks' => $tasks], ['projectId', 'tasks'])),
            $this->tool('prepare_estimate', 'Prepare a change to estimated task duration in hours, NOT a running timer. For example assign 3 hours means estimatedHours=3.', $this->object(['taskId' => $id, 'estimatedHours' => ['type' => 'number', 'minimum' => 0, 'maximum' => 9999.99]], ['taskId', 'estimatedHours'])),
            $this->tool('prepare_start_timer', 'Prepare explicit start of the employee\'s actual timer, NOT an estimate and never a toggle. Does NOT start it until UI confirmation.', $this->object(['taskId' => $id], ['taskId'])),
            $this->tool('prepare_stop_timer', 'Prepare explicit stop of the employee\'s actual timer, NOT an estimate and never a toggle. Does NOT stop it until UI confirmation.', $this->object(['taskId' => $id], ['taskId'])),
        ];
    }

    /** @param array<string,mixed> $arguments
     * @param  array<string,mixed>  $state
     * @return array<string,mixed>
     */
    public function handle(User $user, string $name, array $arguments, string $conversationId, array &$state): array
    {
        try {
            abort_if($user->can('access_client_portal'), 403);
            $this->validateArguments($name, $arguments);

            return match ($name) {
                'search_clients' => $this->clients($user, $arguments['query'], $state),
                'search_projects' => $this->projects($user, $arguments['query'], $state),
                'search_tasks' => $this->tasks($user, $arguments, $state),
                'list_project_members' => $this->members($user, (int) $arguments['projectId'], $state),
                'current_timer' => $this->timer($user, $state),
                'search_invoices' => $this->invoices($user, $arguments),
                'get_invoice' => $this->invoice($user, (int) $arguments['invoiceId']),
                default => $this->prepare($user, $name, $arguments, $conversationId, $state),
            };
        } catch (ValidationException $exception) {
            return ['error' => ['code' => 'validation', 'message' => 'The tool arguments are invalid or required information is missing. Ask the user; do not guess.', 'fields' => $exception->errors()]];
        } catch (AuthorizationException|ModelNotFoundException) {
            return ['error' => ['code' => 'not_available', 'message' => 'The requested record or operation is not available to this employee. Do not disclose or guess other records.']];
        } catch (HttpException $exception) {
            if (in_array($exception->getStatusCode(), [409, 422], true)) {
                return ['error' => ['code' => 'conflict', 'message' => 'This action conflicts with the current record or timer state. Ask the employee to resolve the conflict explicitly; do not silently switch timers or retry with different records.']];
            }

            return ['error' => ['code' => 'not_available', 'message' => 'The requested record or operation is not available to this employee. Do not disclose or guess other records.']];
        }
    }

    /** @param array<string,mixed> $arguments */
    private function validateArguments(string $name, array $arguments): void
    {
        $taskRules = [
            'tasks' => ['required', 'array', 'list', 'min:1', 'max:10'],
            'tasks.*' => ['required', 'array:title,description,estimatedHours,startDate,dueDate'],
            'tasks.*.title' => ['required', 'string', 'max:255'],
            'tasks.*.description' => ['nullable', 'string', 'max:5000'],
            'tasks.*.estimatedHours' => ['nullable', 'numeric', 'min:0', 'max:9999.99'],
            'tasks.*.startDate' => ['nullable', 'date_format:Y-m-d'],
            'tasks.*.dueDate' => ['nullable', 'date_format:Y-m-d'],
        ];
        $rules = match ($name) {
            'search_clients', 'search_projects' => ['query' => ['required', 'string', 'max:120']],
            'search_tasks' => ['query' => ['required', 'string', 'max:120'], 'projectId' => ['sometimes', 'nullable', 'integer', 'min:1']],
            'list_project_members' => ['projectId' => ['required', 'integer', 'min:1']],
            'current_timer' => [],
            'search_invoices' => [
                'query' => ['nullable', 'string', 'max:120'],
                'status' => ['nullable', 'string', 'max:32'],
                'clientId' => ['nullable', 'integer', 'min:1'],
            ],
            'get_invoice' => ['invoiceId' => ['required', 'integer', 'min:1']],
            'prepare_project' => array_merge([
                'clientId' => ['required', 'integer', 'min:1'],
                'title' => ['required', 'string', 'max:255'],
                'description' => ['nullable', 'string', 'max:10000'],
                'budget' => ['required', 'numeric', 'min:0'],
                'deadline' => ['nullable', 'date_format:Y-m-d', 'after:today'],
            ], array_key_exists('tasks', $arguments)
                // A new project may be prepared without tasks, so an empty list stays valid here.
                ? array_merge($taskRules, ['tasks' => ['present', 'array', 'list', 'max:10']])
                : []),
            'prepare_tasks' => array_merge(['projectId' => ['required', 'integer', 'min:1']], $taskRules),
            'prepare_estimate' => ['taskId' => ['required', 'integer', 'min:1'], 'estimatedHours' => ['required', 'numeric', 'min:0', 'max:9999.99']],
            'prepare_start_timer', 'prepare_stop_timer' => ['taskId' => ['required', 'integer', 'min:1']],
            default => throw ValidationException::withMessages(['tool' => ['Unsupported tool.']]),
        };
        $allowed = array_filter(array_keys($rules), fn (string $key): bool => ! str_contains($key, '.'));
        if (array_diff(array_keys($arguments), $allowed)) {
            throw ValidationException::withMessages(['arguments' => ['Unexpected fields are not allowed.']]);
        }
        Validator::make($arguments, $rules)->validate();
    }

    /** @param array<string,mixed> $state */
    private function clients(User $user, string $query, array &$state): array
    {
        Gate::forUser($user)->authorize('viewAny', Client::class);
        if ($id = $this->queryId($query, $state)) {
            $matches = Client::query()->whereKey($id)->get(['id', 'display_name', 'company_name'])
                ->filter(fn (Client $client): bool => Gate::forUser($user)->allows('view', $client))
                ->map(fn (Client $client): array => ['clientId' => $client->id, 'name' => $client->display_name ?: $client->company_name])->values()->all();
        } else {
            $result = $this->clientSearch->search($user, $query);
            $matches = $result['matches'];
            if ($matches === [] && $result['suggestions'] !== []) {
                $ids = array_column($result['suggestions'], 'clientId');
                $state['clientSuggestions'] = array_values(array_unique(array_merge($state['clientSuggestions'] ?? [], $ids)));
                $state['clients'] = array_values(array_diff($state['clients'] ?? [], $ids));

                return [
                    'matches' => [],
                    'suggestions' => array_slice($result['suggestions'], 0, 5),
                    'hasMore' => count($result['suggestions']) > 5,
                    'requiresSelection' => true,
                    'matchType' => 'suggestion',
                    'instruction' => 'No matching customer was found. These are approximate suggestions only. Show names and IDs and ask the employee to choose in a NEW message. Do not select even a single suggestion or re-search its name to prepare an action in this turn.',
                ];
            }
        }
        // A model re-searching a suggested name/ID is not a human selection.
        if (array_intersect(array_column($matches, 'clientId'), $state['clientSuggestions'] ?? []) !== []) {
            return [
                'matches' => array_slice($matches, 0, 10),
                'hasMore' => count($matches) > 10,
                'requiresSelection' => true,
                'instruction' => 'This customer was an approximate suggestion in this turn. The employee must select it in a new message before preparation.',
            ];
        }

        return $this->lookupResult($matches, 'clients', 'clientId', $state);
    }

    /** @param array<string,mixed> $state */
    private function projects(User $user, string $query, array &$state): array
    {
        Gate::forUser($user)->authorize('viewAny', Project::class);
        $builder = $this->visibleProjects($user);
        if ($id = $this->queryId($query, $state)) {
            $builder->whereKey($id);
        } else {
            $builder->where('title', 'like', '%'.$query.'%');
        }
        $matches = $builder->orderBy('id')->limit(11)->get(['id', 'title', 'client_id'])
            ->filter(fn (Project $project): bool => Gate::forUser($user)->allows('view', $project))
            ->map(fn (Project $project): array => ['projectId' => $project->id, 'title' => $project->title])->values()->all();

        return $this->lookupResult($matches, 'projects', 'projectId', $state);
    }

    /** @param array<string,mixed> $arguments
     * @param  array<string,mixed>  $state
     */
    private function tasks(User $user, array $arguments, array &$state): array
    {
        Gate::forUser($user)->authorize('viewAny', Project::class);
        abort_unless($user->can('view_tasks'), 403);
        $builder = ProjectTask::query()->visibleTo($user)->whereIn('project_id', $this->visibleProjects($user)->select('projects.id'))->with('project');
        if (isset($arguments['projectId'])) {
            $project = $this->visibleProjects($user)->findOrFail($arguments['projectId']);
            Gate::forUser($user)->authorize('view', $project);
            $builder->where('project_id', $project->id);
        }
        if ($id = $this->queryId($arguments['query'], $state)) {
            $builder->whereKey($id);
        } else {
            $builder->where('title', 'like', '%'.$arguments['query'].'%');
        }
        $matches = $builder->orderBy('id')->limit(11)->get()
            ->filter(fn (ProjectTask $task): bool => $task->project && Gate::forUser($user)->allows('view', $task->project) && Gate::forUser($user)->allows('view', $task))
            ->map(fn (ProjectTask $task): array => ['taskId' => $task->id, 'title' => $task->title, 'projectId' => $task->project_id, 'projectTitle' => $task->project->title, 'estimatedHours' => $task->estimated_hours])->values()->all();

        return $this->lookupResult($matches, 'tasks', 'taskId', $state);
    }

    /** @param array<string,mixed> $state */
    private function members(User $user, int $projectId, array &$state): array
    {
        Gate::forUser($user)->authorize('viewAny', Project::class);
        $project = $this->visibleProjects($user)->findOrFail($projectId);
        Gate::forUser($user)->authorize('view', $project);
        $members = $project->members()->with('user:id,name')->orderBy('id')->limit(21)->get()
            ->filter(fn ($member): bool => $member->user !== null)
            ->map(fn ($member): array => ['userId' => $member->user_id, 'name' => $member->user->name])->values()->all();
        $state['members'][$projectId] = array_column(array_slice($members, 0, 20), 'userId');
        $state['projects'][] = $project->id;

        return ['projectId' => $project->id, 'members' => array_slice($members, 0, 20), 'hasMore' => count($members) > 20];
    }

    /** @param array<string,mixed> $state */
    private function timer(User $user, array &$state): array
    {
        abort_unless($user->canAny(['start_timer', 'stop_timer', 'manage_time_entries', 'log_time']), 403);
        $personalTimerRunning = PersonalTimeEntry::query()->where('user_id', $user->id)->whereNull('end_time')->exists();
        $entry = ProjectTimeEntry::query()->where('user_id', $user->id)->whereNull('end_time')->with('task.project')->first();
        if (! $entry) {
            return ['timer' => null, 'personalTimerRunning' => $personalTimerRunning];
        }
        abort_unless($entry->task?->project && ProjectTask::query()->visibleTo($user)->whereKey($entry->task_id)->exists() && Gate::forUser($user)->allows('view', $entry->task->project) && Gate::forUser($user)->allows('view', $entry->task), 403);
        $state['tasks'][] = $entry->task_id;

        return ['timer' => ['taskId' => $entry->task_id, 'title' => $entry->task->title, 'startedAt' => $entry->start_time->toIso8601String()], 'personalTimerRunning' => $personalTimerRunning];
    }

    /** @param array<string,mixed> $arguments */
    private function invoices(User $user, array $arguments): array
    {
        Gate::forUser($user)->authorize('viewAny', FinanceInvoice::class);
        $builder = FinanceInvoice::query()->with(['client', 'project'])->orderByDesc('issue_date')->orderByDesc('id');
        if (! empty($arguments['query'])) {
            $builder->where('invoice_number', 'like', '%'.$arguments['query'].'%');
        }
        if (! empty($arguments['status'])) {
            $builder->where('status', $arguments['status']);
        }
        if (! empty($arguments['clientId'])) {
            $builder->where('client_id', (int) $arguments['clientId']);
        }
        // Authorize each row against its client/project scope; limit fetched rows to keep context bounded.
        $rows = $builder->limit(21)->get()
            ->filter(fn (FinanceInvoice $invoice): bool => Gate::forUser($user)->allows('view', $invoice))
            ->values();

        return [
            'invoices' => $rows->take(20)->map(fn (FinanceInvoice $invoice): array => $this->invoiceSummary($invoice))->all(),
            'hasMore' => $rows->count() > 20,
        ];
    }

    private function invoice(User $user, int $invoiceId): array
    {
        $invoice = FinanceInvoice::query()->with(['client', 'project'])->findOrFail($invoiceId);
        Gate::forUser($user)->authorize('view', $invoice);

        return ['invoice' => $this->invoiceSummary($invoice)];
    }

    /** Minimal, non-sensitive invoice fields. Internal notes and payment details are intentionally excluded. */
    private function invoiceSummary(FinanceInvoice $invoice): array
    {
        return [
            'invoiceId' => $invoice->id,
            'invoiceNumber' => $invoice->invoice_number,
            'status' => $invoice->status,
            'clientName' => $invoice->client?->display_name ?: $invoice->client?->company_name,
            'projectTitle' => $invoice->project?->title,
            'issueDate' => $invoice->issue_date?->toDateString(),
            'dueDate' => $invoice->due_date?->toDateString(),
            'subtotal' => (string) $invoice->subtotal,
            'taxAmount' => (string) $invoice->tax_amount,
            'discountAmount' => (string) $invoice->discount_amount,
            'totalAmount' => (string) $invoice->total_amount,
        ];
    }

    /** @param array<string,mixed> $arguments
     * @param  array<string,mixed>  $state
     */
    private function prepare(User $user, string $name, array $arguments, string $conversationId, array &$state): array
    {
        $type = match ($name) {
            'prepare_project' => 'project.create',
            'prepare_tasks' => 'project.create_tasks',
            'prepare_estimate' => 'task.set_estimate',
            'prepare_start_timer' => 'timer.start',
            'prepare_stop_timer' => 'timer.stop',
            default => throw ValidationException::withMessages(['tool' => ['Unsupported tool.']]),
        };
        if (isset($arguments['clientId']) && in_array((int) $arguments['clientId'], $state['clientSuggestions'] ?? [], true)) {
            throw ValidationException::withMessages(['clientId' => ['Approximate customer suggestions require a new employee message selecting the customer before preparation. Re-searching a suggestion is not approval.']]);
        }
        foreach (['clientId' => 'clients', 'projectId' => 'projects', 'taskId' => 'tasks'] as $field => $lookup) {
            if (isset($arguments[$field]) && ! in_array((int) $arguments[$field], $state[$lookup] ?? [], true)) {
                throw ValidationException::withMessages([$field => ['Resolve this record with an authorized, unambiguous lookup in this turn before preparing. Ask the user to select an explicit record ID when several matches exist.']]);
            }
        }
        $prepared = $this->actions->prepare($user, $type, $arguments, $conversationId);
        $state['actions'][] = $prepared;

        return ['action' => $prepared, 'executed' => false, 'nextStep' => 'Ask the employee to click the confirmation card. Chat text is never approval.'];
    }

    private function visibleProjects(User $user): Builder
    {
        $query = Project::query();
        if (! $user->canAny(['view_all_projects', 'manage_all_projects'])) {
            $query->whereHas('members', fn (Builder $members) => $members->where('user_id', $user->id));
        }

        return $query;
    }

    /** @param array<string,mixed> $state */
    private function queryId(string $query, array $state): ?int
    {
        if (preg_match('/^#?(\d+)$/', trim($query), $match)) {
            if (! preg_match('/(?<!\d)'.preg_quote($match[1], '/').'(?!\d)/u', $state['userText'] ?? '')) {
                throw ValidationException::withMessages(['query' => ['An explicit record ID lookup must use an ID supplied by the user in this turn. Otherwise search by name.']]);
            }

            return (int) $match[1];
        }

        return null;
    }

    /** @param list<array<string,mixed>> $matches
     * @param  array<string,mixed>  $state
     */
    private function lookupResult(array $matches, string $bucket, string $key, array &$state): array
    {
        if (count($matches) === 1) {
            $state[$bucket][] = (int) $matches[0][$key];
        }

        return ['matches' => array_slice($matches, 0, 10), 'hasMore' => count($matches) > 10, 'requiresSelection' => count($matches) > 1, 'instruction' => count($matches) > 1 ? 'Ask the user to select a record ID. Do not automatically choose a match.' : null];
    }

    /** @param array<string,mixed> $properties
     * @param  list<string>  $required
     */
    private function object(array $properties, array $required = []): array
    {
        return ['type' => 'object', 'properties' => (object) $properties, 'required' => $required, 'additionalProperties' => false];
    }

    private function tool(string $name, string $description, array $parameters): array
    {
        return ['type' => 'function', 'function' => ['name' => $name, 'description' => $description, 'parameters' => $parameters]];
    }
}
