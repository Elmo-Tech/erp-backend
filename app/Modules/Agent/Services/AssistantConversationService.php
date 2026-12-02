<?php

namespace App\Modules\Agent\Services;

use App\Modules\Agent\Models\AssistantConversation;
use App\Modules\Agent\Models\PreparedAssistantAction;
use App\Modules\Settings\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AssistantConversationService
{
    public function __construct(private readonly AssistantActionService $actions) {}

    public function save(User $user, string $id, array $data): AssistantConversation
    {
        return DB::transaction(function () use ($user, $id, $data): AssistantConversation {
            // Serialize saves by actor; guarded insertion also protects UUID collisions across actors.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $messages = array_map(static fn (array $message): array => [
                'role' => $message['role'],
                'content' => $message['content'],
                ...(isset($message['actionIds']) ? ['actionIds' => array_values(array_unique($message['actionIds']))] : []),
            ], $data['messages']);
            foreach ($messages as $index => $message) {
                $ids = $message['actionIds'] ?? [];
                if ($ids === []) {
                    continue;
                }
                if ($message['role'] !== 'assistant' || PreparedAssistantAction::query()
                    ->where('user_id', $user->id)->where('conversation_id', $id)->whereIn('id', $ids)->count() !== count($ids)) {
                    throw ValidationException::withMessages(["messages.$index.actionIds" => 'Invalid action references.']);
                }
            }
            AssistantConversation::query()->insertOrIgnore([
                'id' => $id, 'user_id' => $user->id, 'title' => $data['title'],
                'messages' => json_encode($messages, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $conversation = AssistantConversation::query()->where('user_id', $user->id)->whereKey($id)->lockForUpdate()->firstOrFail();
            $conversation->update(['title' => $data['title'], 'messages' => $messages]);

            return $conversation;
        });
    }

    public function messages(User $user, AssistantConversation $conversation): array
    {
        $user = User::query()->findOrFail($user->id);
        $messages = $conversation->messages ?? [];
        // Only explicit references are trusted, never legacy client snapshots.
        $referenced = collect($messages)->filter(fn (array $message): bool => ($message['role'] ?? null) === 'assistant')
            ->flatMap(fn (array $message): array => $message['actionIds'] ?? [])->unique()->values()->all();
        $actions = PreparedAssistantAction::query()->where('user_id', $user->id)
            ->where('conversation_id', $conversation->id)->whereIn('id', $referenced)->get()->keyBy('id');
        $hydrate = function (PreparedAssistantAction $action) use ($user): ?array {
            try {
                return $this->actions->historyDto($user, $action);
            } catch (AuthorizationException|ModelNotFoundException $exception) {
                return null;
            } catch (HttpException $exception) {
                if (! in_array($exception->getStatusCode(), [403, 404], true)) {
                    throw $exception;
                }

                return null;
            }
        };
        $result = [];
        foreach ($messages as $message) {
            $item = ['role' => $message['role'], 'content' => $message['content']];
            if ($message['role'] === 'assistant') {
                $ids = array_values(array_unique($message['actionIds'] ?? []));
                $item['actionIds'] = [];
                $item['actions'] = [];
                foreach ($ids as $id) {
                    $card = isset($actions[$id]) ? $hydrate($actions[$id]) : null;
                    if ($card !== null) {
                        $item['actionIds'][] = $id;
                        $item['actions'][] = $card;
                    }
                }
            }
            $result[] = $item;
        }
        // Old clients stripped cards. Recover bounded, separate receipts, never guess message ownership.
        $orphans = PreparedAssistantAction::query()->where('user_id', $user->id)
            ->where('conversation_id', $conversation->id)->whereIn('status', ['executed', 'cancelled'])
            ->whereNotIn('id', $referenced)->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get()->reverse();
        foreach ($orphans as $action) {
            $card = $hydrate($action);
            if ($card !== null) {
                $result[] = [
                    'role' => 'assistant', 'content' => 'Recovered action receipt (read-only history).',
                    'actionIds' => [$action->id], 'actions' => [$card], 'receiptOnly' => true,
                ];
            }
        }

        return $result;
    }
}
