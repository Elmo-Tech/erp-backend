# Assistant voice chat

Voice Chat is a turn-based audio session with best-effort automatic interruption (barge-in), not a full-duplex realtime API. It shares the existing assistant transcript, authorization checks, lookup tools and approval cards. Dictation remains a separate feature that only fills the composer.

## Provider setup

Use the existing Groq key. Allow `whisper-large-v3-turbo` and `canopylabs/orpheus-arabic-saudi` in the organization settings. The organization administrator must personally review and accept the Orpheus model terms in the [Groq playground](https://console.groq.com/playground?model=canopylabs%2Forpheus-arabic-saudi); the application never accepts terms or changes billing automatically.

The default speech voice is `fahad`. Server configuration uses `GROQ_SPEECH_MODEL` and `GROQ_SPEECH_VOICE`; clients cannot override either. Arabic output uses the Saudi Arabic model, not an Egyptian-specific voice. Provider availability, quotas and pricing depend on the account. See [Groq Orpheus documentation](https://console.groq.com/docs/text-to-speech/orpheus).

## Session behavior

- Select **Voice Chat** with an empty composer. A short spoken greeting verifies playback before listening starts.
- Speak normally. After at least 300 ms of detected voice followed by approximately 1.1 seconds of silence, the utterance is submitted automatically. **Finish speaking** submits a detected utterance sooner.
- The microphone tracks stop while transcription and chat run. During reply playback, compatible browsers open an echo-cancelled microphone monitor. Sustained speech of approximately 240 ms interrupts playback, cancels the remaining old speech, and promotes the same capture with approximately 320 ms of pre-roll so the opening words are not lost.
- Automatic interruption requires AudioWorklet and an enabled echo-cancellation track setting. A local PCM worklet compares the microphone against the assistant audio reference; short noise and correlated echo do not trigger interruption. Physical echo suppression is best-effort, not guaranteed. Headphones help. When these capabilities are unavailable, the UI advertises manual interruption instead.
- **Mute** discards the current capture and cancels pending work. **Resume** starts a fresh capture. **Interrupt** stops playback and returns to listening. **End** releases the microphone, requests, playback and audio context.
- Prepared actions pause listening for card review. Spoken confirmation never executes an action. Confirmation must use the existing card button.
- Minimizing the assistant, hiding the page/tab, signing out or switching users ends the session. A page/popup transition only preserves the session if the assistant remains visible.

## Limits and privacy

Sessions end after five minutes. Silence without a detected utterance pauses the microphone after 15 seconds. A clip is bounded to 20 seconds and 8 MiB. The application handles audio in memory and does not persist raw recordings or generated speech. Recordings and reply text are sent to Groq for processing; provider data-handling is separate from the application's storage behavior. Text history follows the existing conversation-history behavior.

Groq accepts at most 200 Unicode characters per speech request. The client cleans Markdown and URLs and speaks at most four chunks / 800 characters per reply, preferring word boundaries. The complete response remains visible as text. Speech uses a separate rate-limited endpoint and does not overwrite the text-chat usage snapshot.

## Transcription accuracy and review

Transcription uses `verbose_json`, temperature zero, Arabic (`GROQ_TRANSCRIPTION_LANGUAGE=ar`) and a short project/task/timer vocabulary. Set the language to `auto` or unset it explicitly when automatic multilingual detection is needed. `GROQ_TRANSCRIPTION_MODEL` remains configurable. Groq recommends `whisper-large-v3` for error-sensitive multilingual transcription; enable it in the organization allowlist before selecting it. Until access is verified, the existing Turbo model remains the default.

The application never rewrites recognized names or numbers with another model. Whisper segment diagnostics flag low average log probability, high no-speech probability or repetitive/compressed output for review; these are heuristics, not confidence percentages or a guarantee that all other text is correct. Truncated output also requires review. Voice Chat ends the session and places flagged text in the composer without sending it; the employee can edit it before submitting. Ordinary dictation always remains draft-only. A physical microphone/accent sample is needed to assess personal recognition accuracy.

## API

`POST /api/v1/agent/speech` accepts only `{ "text": "..." }`, requires an authenticated user with `use_ai_agent`, and is throttled to 20 requests per minute. Successful responses are private, non-cacheable WAV audio. Provider authentication, terms, rate-limit and connection errors become safe JSON messages. The client decodes JSON errors even though successful responses are binary.

Microphone access requires HTTPS or localhost, the site's microphone permission, operating-system permission and the same-origin `Permissions-Policy` allowance. Never expose the Groq key to the browser.
