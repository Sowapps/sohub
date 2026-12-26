# Android application

The application shows the same pages as the browser, full screen, with the browser engine of the phone. The person keeps their sign-in and their notifications. No store: one signed file.

- **First screen.** The sign alone. When the start lasts, a thin line counts what is loaded. See `web/launch.js`.
- **Sharing.** Another application shares a text or pictures. They wait on the phone until the person chooses a conversation, then join its draft. See `web/share.js`.
- **Speech on the phone.** An option in the settings, only inside the application. The model of the [dictation](dictation.md), 670 MB, is downloaded once on Wi-Fi from its public source and its digests are checked. `SpeechService` then answers the page on the loopback address, to the exact origin of the site. Every exchange is encrypted with a secret that the application gave to the page, so another application listening there only sees noise. The sound is not written or kept. When the phone does not answer, the server takes over, and the setting says so.
- **Notifications.** They come from the site, as in the browser. Once the address is verified, they show the name of the application.

The choice belongs to one secret. A page can only be told who opened it by the browser, and this could be imitated: if another secret ever takes the place of the first one, the phone is no longer used until the person agrees again in the settings.

## Address verification

Android hides the address bar only if the site publishes the certificate of the application at `/.well-known/assetlinks.json`, without a sign-in. The application serves this file from `SOHUB_ANDROID_CERT`. The development host now makes only this exact path readable without signing in. Check GET and HEAD with and without a query string. Only the public association may be returned. Check the actual address bar after opening the signed application on Android, once back on the application origin. A successful JSON request alone cannot establish what the phone displays.

## Commands

On the development host the build reads the original signing material directly from the managed project secret directory. Never generate a replacement, copy secrets to a checkout or commit private data. A missing file requires the infrastructure owner to restore the original pair. Verify an update against a previously distributed APK, the application identifier, the signing certificate and the public site association before distributing it.

For an independent installation, set `SOHUB_ANDROID_STORE` to an external private directory. Only a new installation without an existing key may use `scripts/dev/android.sh key` once. `build` signs and verifies the APK. `print` displays the public certificate fingerprint. Keep the original key available for every update.


## Checks of a distributed file and of a real phone

`scripts/dev/android-check.py` uses `adb`, `apksigner` and `aapt2` from an existing SDK, found through `SOHUB_ANDROID_TOOLS` or `ANDROID_HOME`. It installs nothing. It prints no device serial, screen structure or screen text. It takes no picture and writes no dump. Exit status: 0 passed, 1 failed, 2 could not run, 3 inconclusive.

```sh
# The file to distribute, or downloaded from where people get it. No phone needed.
python3 scripts/dev/android-check.py apk sohub.apk --version v1.2.0-r4 --cert "$FINGERPRINT" \
    --previous sohub-previous.apk --origin https://sohub.example
# The public association alone.
python3 scripts/dev/android-check.py assetlinks https://sohub.example --cert "$FINGERPRINT"
# A phone chosen by the operator in "adb devices", with USB debugging accepted.
python3 scripts/dev/android-check.py ready --serial "$SERIAL" --apk sohub.apk   # read only
python3 scripts/dev/android-check.py open --serial "$SERIAL"                    # brings the application to the front
python3 scripts/dev/android-check.py observe --serial "$SERIAL"                 # once the page is shown
```

- Take the fingerprint from `scripts/dev/android.sh print` or from the record of the installation, not from the file under test. A first release has no previous file: omit `--previous`.
- `assetlinks` sends anonymous GET and HEAD requests, with and without a query string. It accepts only the exact association, without redirect or a request cookie, and checks that one neighbouring path does not answer 200. A gateway response cookie is reported and discarded. Each probe starts anonymously.
- `ready` reports the installed version, the notification permission and the link verification of Android. With `--apk`, it proves that the installed file is the same byte for byte. Link verification is not the check that the browser does to hide its address bar.
- `observe` has two useful answers. `URL BAR VISIBLE` is a failure. `INCONCLUSIVE` proves nothing: the bar may be scrolled away, the browser unsupported or its structure unreadable. Only a person looking at the phone can accept the absence of the bar. It reads the whole screen structure in memory, so run it on a test account. Reading the structure can briefly interrupt other accessibility services.

## Acceptance on a real phone

Use a test account and invented content only. Note the date, the phone model, the Android and browser versions, the APK version and pass or fail for each line. Keep no screenshot, recording, identifier or dump. Run `ready --apk` first, then repeat every line for each distributed version.

| Case | Action | Expected |
| --- | --- | --- |
| Address | Force stop the application, open it, scroll the page down then up. Run `observe` | No address bar seen by the person, and `observe` does not report one |
| Update | Sign in on the previous file, install the new one over it | The installation is accepted and the sign-in remains |
| Share a text | From another application, share `sohub-qa-share` to SoHub, choose the test conversation | The text joins the draft once and is not sent |
| Share pictures | Share one, then two invented pictures | Each appears once in the draft of the chosen conversation |
| Share cold and signed out | Repeat with the application stopped, then signed out | The content waits and is offered after sign-in |
| Notification | Allow notifications, close the application, send a message to the test account | One notification under the name SoHub. A touch opens that conversation |
| Notification refused | Withdraw the permission, send again | No notification, and the settings say the true state |
| Speech download | Enable speech on the phone on Wi-Fi | The download completes and the setting says that the phone is used |
| Speech offline engine | Dictate a known invented sentence, keeping the site reachable | The text arrives in the draft and the setting still says the phone |
| Speech fallback | Disable speech on the phone, then dictate again | The server answers and the setting says so |

## What only the operator can prove

This host has no phone and no emulator. Offline tests (`python3 tests/android-check.py`) use fixtures: they do not show that the commands of a real phone give those formats. A real phone is needed for the start, the address bar, sharing, notifications, the speed and download of speech and the update. SIW is needed for every case that signs in, including signed-out sharing, the test account and its messages. No check here signs in or proves that SIW works.
