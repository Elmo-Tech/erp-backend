<?php

namespace App\Modules\Agent\Controllers;

use App\Helpers\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Agent\Models\AssistantConversation;
use App\Modules\Agent\Services\AssistantConversationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AssistantConversationController extends Controller
{
    public function __construct(private readonly AssistantConversationService $conversations) {}

    /** Lists the authenticated user's own conversations, newest first. */
    public function index(Request $request): JsonResponse
    {
        $items = AssistantConversation::query()
            ->where('user_id', $request->user()->id)
            ->orderByDesc('updated_at')
            ->limit(100)
            ->get(['id', 'title', 'updated_at'])
            ->map(fn (AssistantConversation $c) => [
                'id' => $c->id,
                'title' => $c->title,
                'updatedAt' => $c->updated_at?->toIso8601String(),
            ])
            ->values();

        return ApiResponse::success(['conversations' => $items]);
    }

    public function show(Request $request, string $conversationId): JsonResponse
    {
        $conversation = $this->ownedOrFail($request, $conversationId);

        return ApiResponse::success([
            'conversation' => [
                'id' => $conversation->id,
                'title' => $conversation->title,
                'messages' => $this->conversations->messages($request->user(), $conversation),
            ],
        ]);
    }

    /** Creates or replaces the transcript for a conversation owned by the current user. */
    public function upsert(Request $request, string $conversationId): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'messages' => ['required', 'array', 'max:200'],
            'messages.*' => ['required', 'array:role,content,actionIds,actions'],
            'messages.*.role' => ['required', 'string', Rule::in(['user', 'assistant'])],
            'messages.*.content' => ['required', 'string', 'max:12000'],
            // Legacy snapshots are accepted for compatibility, but never persisted or trusted.
            'messages.*.actions' => ['nullable', 'array', 'max:10'],
            'messages.*.actionIds' => ['sometimes', 'array', 'list', 'max:10'],
            'messages.*.actionIds.*' => ['required', 'string', 'uuid'],
        ]);

        $conversation = $this->conversations->save($request->user(), $conversationId, $validated);

        return ApiResponse::success(['conversation' => ['id' => $conversation->id, 'title' => $conversation->title]]);
    }

    public function destroy(Request $request, string $conversationId): JsonResponse
    {
        $this->ownedOrFail($request, $conversationId)->delete();

        return ApiResponse::success(['deleted' => true]);
    }

    private function ownedOrFail(Request $request, string $conversationId): AssistantConversation
    {
        return AssistantConversation::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($conversationId);
    }
}
