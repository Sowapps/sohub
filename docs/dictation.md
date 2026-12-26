# Local dictation

A person speaks, the text appears in the editor at the caret, and the person sends it. Nothing is sent by itself.

- **Path.** The browser records 16 kHz sound, hands it to `/app/dictation`, and the application passes it to the `speech` service of the same installation. The recording is not written, kept or logged anywhere, and no outside service takes part. The service sits on an internal network without a way out.
- **Model.** Parakeet TDT 0.6B v3, NVIDIA, CC-BY-4.0, in the int8 build of the sherpa-onnx project. It covers 25 European languages, detects the language and writes the punctuation.
- **Measured on the Forge on 25 December 2026**, four shared cores, two threads: 0.6 s for 5 s of French speech, 2.2 s for 20 s, just under 1 GB of memory. The French sample came back without a mistake. This is one sample: accuracy on the operator's own voice stays to be observed.
- **Words while speaking.** The recording in progress is transcribed again about every second, and the last passage in the editor is replaced. It settles at a pause after six seconds, or after twenty. A word corrected meanwhile by the person is never overwritten. Measured with the real browser, voice and model: one to two seconds behind the voice, same final text as in one piece.
- **Choice.** `SOHUB_DICTATION_LIVE=0` in the private environment of the installation switches it off for everyone. Otherwise each person chooses in the settings, on all their devices.
- **On the phone.** An option of the [Android application](android.md) uses the same model on the phone itself.
- **Limits.** One recording is transcribed at a time. Longer speech leaves in parts of about 45 seconds, cut in a quiet instant.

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
