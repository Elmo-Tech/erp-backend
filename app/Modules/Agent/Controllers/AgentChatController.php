<?php

namespace App\Modules\Agent\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Agent\Services\AgentChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AgentChatController extends Controller
{
    public function __invoke(Request $request, AgentChatService $chat): JsonResponse
    {
        $validated = $request->validate([
            'conversationId' => ['nullable', 'uuid'],
            'messages' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'messages.*' => ['required', 'array:role,content'],
            'messages.*.role' => ['required', 'string', Rule::in(['user', 'assistant'])],
            'messages.*.content' => ['required', 'string', 'max:6000'],
        ]);

        $messages = $validated['messages'];
        if ($messages[0]['role'] !== 'user' || $messages[array_key_last($messages)]['role'] !== 'user') {
            throw ValidationException::withMessages([
                'messages' => ['The conversation must start and end with a user message.'],
            ]);
        }

        $characters = 0;
        foreach ($messages as $index => $message) {
            $length = mb_strlen($message['content']);
            $characters += $length;
            if (trim($message['content']) === '' || ($message['role'] === 'user' && $length > 2000)) {
                throw ValidationException::withMessages([
                    "messages.$index.content" => ['User messages must contain between 1 and 2000 characters of text.'],
                ]);
            }
            if ($index > 0 && $message['role'] === $messages[$index - 1]['role']) {
                throw ValidationException::withMessages([
                    'messages' => ['Messages must alternate between user and assistant.'],
                ]);
            }
        }

        if ($characters > 20000) {
            throw ValidationException::withMessages([
                'messages' => ['The conversation is too long. Please start a new conversation.'],
            ]);
        }

        return $chat->reply($request->user(), $messages, $validated['conversationId'] ?? (string) Str::uuid());
    }
}
