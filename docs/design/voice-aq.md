# Active microphone

[Try the voice control](voice-aq.html) · [Interface guide](guide.md) · [Visual system](system.md)

The operator requested a wider active microphone in AQ. One control represents opening, real capture, finishing and return to idle. The workshop uses simulated audio and no permissions.

## Design

- Keep the 44 px microphone at rest. Opening the microphone leaves it pale. Wait for the first audio frame before showing the record color, starting the elapsed time and showing the meter.
- During recording, put the tools above the text. Keep the text at full mobile width, including after focus changes. On a wider screen keep Send beside the text. Reserve space for the stop button ahead of shortcut labels, which may scroll. Keep attachment and interruption controls reachable.
- Widen the microphone to a 44 px high red pill with white stop square, tabular elapsed minutes and seconds and a small level meter. The whole pill stops recording. Give it a translated accessible name, without announcing every elapsed second. Keep focus on the same button on keyboard activation of Stop. Use a short expansion. Under reduced motion skip the expansion animation and communicate level by contrast.
- While final words are being written, replace the level meter with a progress indication, preserve the elapsed time and disable sending. On completion return to idle and keep the text editable. Only an explicit send publishes words.

## Acceptance

| Case | Expected | Failure to prevent |
| --- | --- | --- |
| Tap on a narrow phone, then speak and pause | The pill widens and elapsed time continues. Only the meter follows loudness. | No horizontal overflow or narrowing of the text field. No red while permission is pending. |
| Stop at the end of a word | One stop action. The last words reach the current draft. | A tap during completion cannot start a second recorder or submit the message. |
| Leave the conversation, deny access or hide the app | Release the mic, return to idle and keep completed words in their own draft. | No microphone on a different conversation, no insertion into another draft. |
| Use a device recognizer or the installation recognizer | Same controls, including when the device falls back to the installation. | No correction of existing typed words and no deletion based on the language of a phrase. |
