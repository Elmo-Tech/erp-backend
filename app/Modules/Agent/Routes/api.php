<?php

use App\Modules\Agent\Controllers\AgentActionController;
use App\Modules\Agent\Controllers\AgentChatController;
use App\Modules\Agent\Controllers\AssistantActionController;
use App\Modules\Agent\Controllers\AssistantConversationController;
use App\Modules\Agent\Controllers\AssistantSpeechController;
use App\Modules\Agent\Controllers\AssistantTranscriptionController;
use App\Modules\Agent\Controllers\AssistantUsageController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/agent')
    ->middleware(['auth:sanctum', 'locale', 'permission:use_ai_agent'])
    ->group(function () {
        Route::post('chat', AgentChatController::class)->middleware('throttle:10,1')->name('agent.chat');
        Route::get('usage', AssistantUsageController::class)->middleware('throttle:60,1')->name('agent.usage');
        Route::post('transcribe', AssistantTranscriptionController::class)->middleware('throttle:20,1')->name('agent.transcribe');
        Route::post('speech', AssistantSpeechController::class)->middleware('throttle:20,1')->name('agent.speech');
        Route::post('prepared-actions/{actionId}/execute', [AssistantActionController::class, 'execute'])->middleware('throttle:20,1')->name('agent.prepared.execute');
        Route::post('prepared-actions/{actionId}/cancel', [AssistantActionController::class, 'cancel'])->middleware('throttle:20,1')->name('agent.prepared.cancel');
        Route::get('conversations', [AssistantConversationController::class, 'index'])->name('agent.conversations.index');
        Route::get('conversations/{conversationId}', [AssistantConversationController::class, 'show'])->whereUuid('conversationId')->name('agent.conversations.show');
        Route::put('conversations/{conversationId}', [AssistantConversationController::class, 'upsert'])->whereUuid('conversationId')->middleware('throttle:30,1')->name('agent.conversations.upsert');
        Route::delete('conversations/{conversationId}', [AssistantConversationController::class, 'destroy'])->whereUuid('conversationId')->name('agent.conversations.destroy');
        Route::post('parse', [AgentActionController::class, 'parse'])->name('agent.parse');
        Route::post('actions/preview', [AgentActionController::class, 'preview'])->name('agent.actions.preview');
        Route::post('actions/execute', [AgentActionController::class, 'execute'])->name('agent.actions.execute');
        Route::get('actions/logs', [AgentActionController::class, 'logs'])->name('agent.actions.logs');
    });
