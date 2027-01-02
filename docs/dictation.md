# Local dictation

## Local project suggestions

The composer can offer a spelling after recognition. It compares a newly dictated passage with the project and contact names already present for the active authorized conversation. Only the person can apply a suggestion. The resulting replacement can be undone while the draft is unchanged. Editing, sending or switching conversations invalidates the offer. This does not alter the existing recognizer spelling conventions below. It does not send names to the recognizer. Test [matching](../tests/dictation-edits.cjs) separately from [user interaction](../tests/access/dictate.cjs).

## Live dictation and French endings · r5 study

The operator asked to compare two views and investigate unexpected words after a French utterance. This is a study. The [compact view](design/voice-r5.html#discrete) keeps the conversation visible for replies. The [full-screen view](design/voice-r5.html#full) gives the draft more room for long passages but hides the question. Prefer compact by default and expand on request. Switching views should keep a single take, its draft and its insertion position. The demonstration uses the [SH mark](../web/icon.svg), Boréal colors and a scripted French reply. Stop, resume, correct the draft, replay and compare both themes. Reduced motion keeps a static mark. No microphone, recognition, persistence or message delivery occurs. The animated level is illustrative.

### Path to inspect

1. In [the editor](../web/dictation.js), `look` checks installation availability. `start` saves the selection. `capture` requests one microphone stream with automatic gain and without browser echo cancellation or noise suppression. Actual device settings may differ. The temporary processor and [worklet](../web/recorder.js) feed the same take.
2. `speak` checks every 250 ms between serial passes. It requires 0.8 s of material and 0.9 s of fresh input before considering a preview. It checks cuts and settled phrases, prepares PCM with `dictationAudio`, skips an identical window and ignores late segment results. This is repeated recognition of windows. The composer calls `ask` on the selected phone first, with installation fallback via POST `/app/dictation` in [the HTTP adapter](../src/Http/Dictation.php). The separate live endpoint does not supply these previews.
3. `finish` stops capture. A remaining take longer than a quarter second can enter `hand` for final recognition. `insert` reconciles text with manual edits. Compare the last provisional text, the final result and the draft separately. `names` normalizes known project names and contains no English ending rule.

### Checks and priorities

On the r5 study branch the following seven synthetic checks passed without a microphone or service. They exercise microphone batches, edit preservation, quiet edges, sustained hiss, louder noise and a generated ending with and without reflections.

```sh
python3 -IB tests/test_speech.py Speech.test_isolated_ending Speech.test_silence Speech.test_quiet_end_and_internal_pause Speech.test_sustained_hiss Speech.test_quiet_speech_and_louder_noise Speech.test_dictation_edits Speech.test_microphone_batches
```

| Priority | Risk and observation | Next discriminating check |
| --- | --- | --- |
| High | An invented “Thank you” changes the message. The earlier [model comparison](#ending-comparison-in-the-r37-candidate) did not reproduce insertion. It did lose real words under reflections. A resonant tail with automatic gain may extend an apparent speech boundary. | Keep one French reference fixed. Cross dry and reflected endings with absent and genuinely spoken English words. Compare partial and final windows on each decoder using the existing offline tail probe when available. Count both insertion and omission. |
| High | Silence can dilute quiet speech. Digital silence and sustained soft hiss are handled, while irregular room sound may survive preparation. | Vary the trailing pause independently of reflections. Compare the sample count before and after preparation, the last cut, and whether a request was made. Include a quiet final syllable as a counterexample. |
| Medium | An unexpected ending could first appear during a final pass, provider change or editor merge. The fixture checks preparation only. | Compare the same synthetic windows before and after Stop, with and without a delayed preview. Record provider, segment, timing and word differences on synthetic material only. Check reversal and manual edits. |

No original recording or decoder trace establishes the cause. The current run did not exercise a model or a handset. Keep the ending editable. A phrase blacklist could erase a real bilingual ending.

The [composer](design/voice-r37.html) records the caret or selected range when the microphone starts. Moving the caret later does not retarget the first words. Editing the selection before recognition keeps the edit. The next words follow it. Starting and cancelling an empty take leaves the selection intact.

**Undo dictation** stops a live take, cancels pending recognition and restores the previous draft. Manual edits within provisional words survive clearing. After a take, **Undo** and **Redo** alternate between two local snapshots until another edit. Sending discards these snapshots. Encrypted draft recovery keeps only the origin of each UTF-16 position alongside the existing text. Audio never enters the draft.

Phone and web text messages can carry the optional field `content.dictation`. Its values are `dictated` for spoken words and `mixed` for a combination of spoken and typed content. Replacing every spoken word removes the hint. The terminal shows the origin outside the message. Channel events carry it in metadata. Use it as a clue when reading possible transcription mistakes. It provides no authority and leaves the submitted text unchanged.

Run `python3 -IB tests/speech-model.py --tail` with the local model to compare the French reference with and without a synthetic spoken “Thank you”. Each version runs dry and with fixed decaying reflections, before and after browser preparation. Inspect every `matches` result. A mismatch is an observation about recognition. No text rule can decide whether those words were spoken. Keep the actual ending available to the writer.

After service discovery, tapping the microphone starts permission and worklet loading together.
When the browser provides a temporary Web Audio processor, it collects 1,024-sample batches
as soon as the microphone opens. The normal processor takes over on the same stream.
After five seconds waiting for the module, capture stops and the available audio is finalized.

While listening, **Erase dictation** removes words from this recording and keeps the microphone
open. The editor remembers which positions were typed or changed by hand. Pending previews,
queued passages and the partial audio batch are discarded. The reply and attachments stay in place.
Short voice comments use the same capture and recognition with a twenty-second limit. Their
caller decides where to apply the result and cancels recognition when the form closes.
The [startup fixture](../tests/access/dictation-start.cjs) holds back the worklet, delivers a
late answer after erasure and checks that a comment cannot replace the message draft.

A person speaks, the text appears in the editor at the caret, and the person sends it. Nothing is sent by itself.

**Send now** appears as a double arrow in the usual send button when the draft contains text during dictation.
It queues exactly the visible text, including corrections. The microphone closes immediately and a new draft can
start while delivery is pending. Words still being recognized are discarded. To keep the last syllable, tap the
microphone instead and wait for the text to finish before sending. If the editor refuses the message, for example
because it is too long, the recording and draft remain available.

- **Path.** The browser records 16 kHz sound, hands it to `/app/dictation`, and the application passes it to the `speech` service of the same installation. The recording is not written, kept or logged anywhere, and no outside service takes part. The service sits on an internal network without a way out.
- **Model.** Parakeet TDT 0.6B v3, NVIDIA, CC-BY-4.0, in the int8 build of the sherpa-onnx project. It covers 25 European languages, detects the language and writes the punctuation.
- **Measured on the Forge on 25 December 2026**, four shared cores, two threads: 0.6 s for 5 s of French speech, 2.2 s for 20 s, just under 1 GB of memory. The French sample came back without a mistake. This is one sample: accuracy on the operator's own voice stays to be observed.
- **Words while speaking.** The last passage is transcribed again as speech arrives, at most about once a second. After six seconds, prefer a half-second pause. A shorter breath of 200 ms can suffice when no longer pause is available. At fifteen seconds the browser looks for the quietest remaining 100 ms. Continuous speech can still cross that boundary.
- **Choice.** `SOHUB_DICTATION_LIVE=0` in the private environment of the installation switches it off for everyone. Otherwise each person chooses in the settings, on all their devices.
- **On the phone.** An option of the [Android application](android.md) uses the same model on the phone itself.
- **Limits.** One recording is transcribed at a time. With live recognition off, speech leaves in parts of about 45 seconds.

## Service access

The installation creates an internal `sohub_dictation` network for the application and the optional
speech service. Start the application stack before starting or replacing speech. When upgrading from
the shared private network, deploy both Compose changes, rebuild speech and run its start command.
Verify that only these two services are on the network and that the application gets HTTP 204 from
`/ready`. The speech container can also check readiness on its own loopback interface.

For transcription the service compares the connection's peer address with the single IPv4 address
of `sohub` on this network. Missing or ambiguous resolution and other callers receive HTTP 403 before
the audio is read. Forwarded headers have no authority. The boundary depends on trusted Docker network
membership and name resolution. Administrators controlling the engine can change both.

The application still requires an authenticated web identity, matching view, permission to send,
admission within the request budget and bounded PCM16 input. A browser with that authority can supply
prerecorded audio. Neither the PCM bytes nor access to the browser's microphone establish who spoke
or when the recording was made.

## Long recordings

The audio worklet accepts changes in block size, including a block straddling a 1024-sample batch.
The browser converts each batch to PCM16 once and keeps the remaining samples across a cut.
A cut preserves the samples behind the last visible preview in the same passage. Previews and final
requests run in order even if an earlier recognition is slow. A matching preview can finish after
the microphone stops without another pass. While waiting for the last syllable, the microphone may
append silent frames. Compare the prepared PCM16 samples in this passage, including both margins,
before running the model again. Identical audio can reuse a successful or pending preview. Corrected
text, failed recognition and new speech follow the normal finalization path. A new passage, stop or
send releases the comparison buffer. Sending cancels pending browser requests to the installation and skips queued work and
retries. A phone request or model computation already underway may finish. Its late answer cannot edit the
next draft or trigger a fallback.

The browser `dictate` fixture feeds accelerated samples for 30, 60, 90, 120 and 180 seconds. A marker
per spoken second checks order and loss under delayed recognition. Other cases cover consecutive sends,
late answers, repeated phrases corrected manually, a short breath and nine passages with longer pauses.
These simulated responses cannot establish recognition accuracy or phone latency.

For a separate model measurement use `python3 -IB tests/speech-model.py` with FFmpeg's flite filter,
Node, the local speech image and the installed model. Add `--prepare` to check synthesis alone.
An isolated container without networking receives eighteen ten-second passages in memory. Three English
sentences rotate through each passage. The editor removes silent edges. Cumulative word edits ignore
case and punctuation. Timing covers model inference after loading. Fixed passages omit live previews,
microphone capture, mobile transport and the operator's own voice.

For an end-to-end editor measurement, set `PW` to the installed Playwright module and use the same
Chromium installation as the browser tests. Run each profile separately.

| Option for `python3 -IB tests/speech-model.py` | Input and comparison |
| --- | --- |
| `--live` | Three synthesized English sentences every ten seconds. Compare words with the known script. |
| `--live-fr` | The model bundle's `test_wavs/fr.wav` every five seconds. Compare with the isolated decoder output. This detects drift across cuts, not word accuracy. |

Both runs feed 30 then 90 seconds to the real [editor](../web/dictation.js) in Chromium. A local
pipe replaces the HTTP hop. The [fixture](../tests/speech-live.cjs) sends silent frames during
the last syllable margin. Read `calls` as all recognitions, `afterStop` as new calls after the tap,
`decoded` as total audio seconds submitted including overlapping previews, and `stopMs` as time
to exit dictation. That time includes the 350 ms margin. Sending the visible draft bypasses it.
`unchanged` compares the visible draft at the tap with the final text. No microphone or operator
recording is used. Raw audio and transcripts stay in memory.

## Commands

| Command | Purpose |
| --- | --- |
| `bash scripts/dev/speech.sh fetch` | Download the public model once and check its digest |
| `bash scripts/dev/speech.sh build` | Build the service image |
| `bash scripts/dev/speech.sh start` | Start it beside the application, without touching a message |
| `bash scripts/dev/speech.sh status` and `stop` | State and stop. Without the service, the button does not show |

## Project names in the draft

The web editor applies the same spelling pass to provisional and final recognition from both sources.
It recognises the names SoHub (including “so hub”), Sowapps, Codex, Claude and Omniscenda.
It leaves manual input alone and skips names embedded in an identifier or domain. This is a conservative
spelling aid. It cannot infer arbitrary names from a different word. Test with the mobile dictation and phone suites.

## Quiet endings and mixed languages

The operator reported an unexpected English sentence after a French question. There is no recording to replay.
The phone and installation both check the average sound level over a whole passage. A long pause at either end
can dilute a quiet voice below that threshold. Neither recognizer checks the user's intended language.

Before live or final recognition on either provider, the editor skips digital silence at the two edges. In
signed 16-bit audio a sample with absolute value above 8 stops that scan. The editor keeps up to 350 ms
of margin on either side and preserves digital pauses inside the passage. A fully silent passage makes no
request.

A second pass looks for at least one second of faint, sustained hiss. Every 20 ms frame must have an RMS
below 49 and a peak no higher than 96. Sign changes between adjacent samples must number at least a third
of the samples in each frame. The last frame includes any remainder. The RMS limit is just below both providers'
whole-clip threshold. The peak and sign checks protect isolated sounds and low-pitched speech. A qualifying
run alone makes no request. Beside speech, up to 350 ms remain at each boundary, including both sides of
a noisy pause between phrases. Only the audio sent for recognition changes. The editor retains the original
samples for cuts and corrections. No language detection or text filter decides which words to keep.

This narrow test can miss louder or irregular noise. A sustained, unusually faint high-frequency sound can
also resemble hiss. A decoder can still substitute words or add an unexpected sentence.

Run `python3 -IB tests/speech-model.py --pauses` with the local image, model bundle, FFmpeg and Node.
The benchmark runs the isolated model on the French and English bundle fixtures. It compares raw and
prepared variants against the two isolated outputs, ignoring case and punctuation. It counts substitutions,
additions and omissions separately and fails on any word difference after preparation. The hiss is uniform
PCM16 noise from −32 to 32 with a fixed seed. No speech or transcript is saved.

| Input to the installed int8 model | Raw observation | After preparation |
| --- | --- | --- |
| Eight seconds of silence or hiss | No words | No request |
| French, eight seconds of hiss | All 22 words | All 22 words |
| Same French at 1/50 amplitude, same tail | All 22 words missing | All 22 words |
| French twice with 250 ms or five seconds of hiss | All 44 words | All 44 words |
| French then English with 250 ms of hiss | All 39 words | All 39 words |
| French then English with five seconds of hiss | All 17 English words missing | All 39 words |

This local comparison reproduced omissions. It produced no substitutions or extra words in either run.
It measures stability against isolated recognition. Accuracy on a person's own voice and the Android
model still need separate checks.

Run `python3 -IB tests/test_speech.py` with Node available. The test uses synthetic samples in memory.
A one-second quiet tone above the recognizers' .0015 RMS threshold falls below it with four silent seconds
on each side and clears it again after preparation. This demonstrates the level effect, not speech accuracy.
The browser `dictate` fixture checks a saved draft, silent input and a French and English response.
The `phone` fixture covers the Android adapter and fallback. Both simulate model responses.

For an optional local model comparison, `probe(transcribe)` in the same Python test uses FFmpeg's flite
filter to synthesize an English sentence. Supply a trusted local callable accepting mono 16 kHz PCM16
bytes and returning text. Compare the output before and after preparation with eight seconds of added
silence. This optional probe needs no real voice data or saved recordings.

During AR the local Parakeet TDT 0.6B v3 int8 model returned no words for four seconds of silence.
The synthetic phrase was unchanged with eight added seconds, with and without preparation. French and
English samples from the model bundle were also evaluated separately and together with a half-second
pause between them and eight seconds of trailing silence. The comparisons preserved the words, with
some changes in initial capitalization and punctuation. The extra English sentence was not reproduced.

## Ending comparison in the r37 candidate

Run `python3 -IB tests/speech-model.py --tail` in the same offline setup as the pause test. The test pairs a public French sample with either silence or a synthetic spoken “Thank you”, then adds the same decaying reflections to each. It compares the model on the original samples and the actual editor preparation. Nothing from a user's microphone is used.

On the local Parakeet TDT 0.6B v3 int8 image, none of the four unspoken endings acquired those words. Both dry recordings with a spoken ending retained it. With reflections, the model omitted the spoken ending in both paths. This synthetic case cannot establish the cause of the reported insertion. It demonstrates that removal by phrase would lose valid speech. Keep the text editable and preserve the original until the take is resolved. Compare additional authorized recordings and endpoint detection separately before changing recognition policy.

## Speaking into a field

The [field control](design/micro-r14.html) uses the same short capture
as reaction comments. Each take lasts up to 20 seconds. The configured
recognizer receives audio only. Live previews follow the existing setting.
Each preview replaces just this take. Editing, closing a form, navigating
away or disabling a field invalidates the take. Navigation cancels the recording
before a fast return can reuse the same field. The [form scenario](../tests/access/forms-r27.cjs)
checks the stop control, manual corrections and late words. The input event follows the
ordinary validation and draft path. A microphone never submits an answer.

Register a known non-secret free-text control with `voiceFields.wrap`.
Keep typed addresses, credentials, pairing challenges, other structured
values and read-only outputs outside that list. The server still requires permission to send. A fresh device may lack it.
The separate account
origin does not inherit authenticated SoHub speech access.
