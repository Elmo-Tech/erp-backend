<?php

namespace App\Modules\Agent\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Agent\Services\AssistantSpeechService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

class AssistantSpeechController extends Controller
{
    public function __invoke(Request $request, AssistantSpeechService $speech): Response
    {
        $validator = Validator::make($request->all(), [
            'text' => ['required', 'string', 'max:200'],
        ]);
        $validator->after(function ($validator) use ($request): void {
            if (array_diff(array_keys($request->all()), ['text']) !== []) {
                $validator->errors()->add('request', 'Only the text field is accepted.');
            }
        });
        $validated = $validator->validate();

        return $speech->synthesize($validated['text']);
    }
}
