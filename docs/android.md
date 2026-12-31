<!-- @author Florent HAZARD <f.hazard@sowapps.com> -->
# Android application

## Launch on the development candidate

Android Browser Helper 2.8.0 queries HTTP handlers and Custom Tabs services. The recovery screen queries HTTPS separately. Declare all three queries. Use the local mark until handoff, avoiding any dependency on exchanging a second splash file with the provider. The helper keeps its browser selection, origin checks and notification delegation. A plain home launch can retry a failed connection once before intent preparation. A failed selection, interrupted share, failed navigation or early return goes to the corresponding recovery explanation. Never retry a share after an uncertain handoff. Keep the reason after recreation.

The r17 recovery screen on a phone identified a synchronous launch exception. In Android Browser Helper 2.8.0, `LauncherActivity.launchTwa` updates the site settings shortcut after `TwaLauncher.launch` returns. Both enabling and disabling the shortcut involve changing the state of `ManageDataLauncherActivity`. The library manifest omits that component. SoHub now declares it disabled and private, with the public home URL for site settings. The helper can enable it for compatible browsers.

An exception after the inner launcher returns leaves the pending connection, scheduled retry or recovery in place. The normal timeout still applies. An earlier exception still leads to recovery. The host test reproduces a refusal for an undeclared component. Only a device run can establish the actual cause on the phone and verify full-screen launch, Back and subsequent resume.

The application shows the same pages as the browser, full screen, with the browser engine of the phone. The person keeps their sign-in and their notifications. No store: one signed file.

- **First screen.** The sign alone. When the start lasts, a thin line counts what is loaded. See `web/launch.js`.
- **Sharing.** Another application can share text, pictures or documents. Choose a conversation from the list to prepare a draft. Inspect its attachments before sending. Cancel in the list to discard a pending share.

The [launch filters](../android/app/src/main/AndroidManifest.xml) accept `SEND` and `SEND_MULTIPLE`, including mixed MIME types. The [TWA resource](../android/app/build.gradle) and [web manifest](../web/manifest.webmanifest) map streams to repeated multipart `files` fields. A Markdown or source file remains a file even with a text MIME type. Plain shared text, title and URL are draft text. Browser Helper keeps its URI checks. The provider determines which readable streams, names and types reach the site.

Open the application and sign in before sharing so the browser has a controlling [worker](../web/worker.js) and an owner. The [chooser](../web/share.js) requires Cache Storage and Web Locks. One pending share replaces the previous one. It expires after one hour. Reload before selection to resume. A missing capability or full draft leaves the choice pending. Up to four items including existing attachments fit in a draft, each up to 8 MiB. JPEG, PNG and WebP use the usual image checks. Other files use document checks. A document needs a writable conversation with `send.device.v1`.

A share requires a live session check before staging. Once selected, the pending offer is pinned to one conversation until the encrypted draft is saved. If interrupted, select the same conversation again. A restored import ID prevents applying the same offer twice. Expiry or a storage failure may require sharing again from the source. Never assume that the site received every stream or that a draft reached the recipient. Reinstall the updated package for the new native filters and verify the site worker separately.
- **Speech on the phone.** An option in the settings, only inside the application. The model of the [dictation](dictation.md), 670 MB, is downloaded once on Wi-Fi from its public source and its digests are checked. `SpeechService` then answers the page on the loopback address, to the exact origin of the site. Every exchange is encrypted with a secret that the application gave to the page, so another application listening there only sees noise. The sound is not written or kept. When the phone does not answer, the server takes over, and the setting says so.
- **Notifications.** They come from the site, as in the browser. Once the address is verified, they show the name of the application.

The choice belongs to one secret. A page can only be told who opened it by the browser, and this could be imitated: if another secret ever takes the place of the first one, the phone is no longer used until the person agrees again in the settings.

## Launch and recovery

The r4 launcher finished immediately after Android accepted the browser intent. The helper also threw a runtime exception on its main thread if the browser supplied a quality failure with a reason. Either path can end a launch. A report of an immediate return to the home screen cannot identify the cause on that phone.

The [recovery design](design/android-au.md) keeps the browser handoff under observation. A missing provider, rejected launch or ten seconds without a handoff opens recovery. After handoff the launcher waits for navigation or up to 2.5 seconds. A failed navigation, a browser quality error during this interval or a launcher still visible at the end of the interval offers the same recovery. A finished navigation dismisses the launcher only while it is paused. A callback before the first pause or after a quick return leaves the timer running. If Android recreates the launcher during observation, only the remaining time carries over. The launcher never resends an accepted share. An expired or missing handoff timestamp ends observation. Providers without navigation callbacks leave an ambiguity between an immediate failure and a very quick Back. A later exit needs device evidence.

The host test in `tests/android-launch.py` reproduces the callback ordering with a simulated foreground state and checks the time remaining across recreation. A device run must still verify the actual order of pause, resume, saved state and browser callbacks. A provider finishing navigation while the launcher is paused can still return later.

Recovery opens the configured home page only after a tap, in a browser other than SoHub. Shared items, deep links, the phone fragment and the speech binding are omitted. Return to the source to share again. If no browser can open the address, the person can open Android settings. An optional local speech listener starts off the activity thread.

## Launch timing and caching

A cold start has successive screens: the launch screen of Android, the local sign of `LaunchActivity`, the browser window until its first paint, then the cover of `web/launch.js` until the first list. The launcher gives the browser no splash picture, so its window can be blank while the page and its styles arrive. Only measures on a phone can say which step is long.

- **Android.** `adb logcat -v time -s SoHubLaunch:I` shows `timing <step> activity=<ms> process=<ms>` for `create`, `sign`, `connecting`, `preparing`, `handoff`, `covered` and `navigation-finished`. A small `process` value at `create` means a cold start. Some browsers report no navigation. These lines hold no address and no content.
- **Page.** With remote debugging, `performance.getEntriesByName('sohub-launch')[0].detail` gives the response, server preparation, cover, first paint and ready times, what made the page ready, and how many scripts and styles were downloaded. It exists only for a first screen of the installed application.

Scripts and styles are named with the release and kept by the browser. A second launch of the same release downloads none, unless the browser emptied its cache. The page itself is private and never kept: every launch asks for it, and there is no offline page. A file asked for another release is refused with 409. If a script fails to load and the server confirms another release, the page reloads once. A change to a web file therefore needs a new release identifier.

## Product and source versions

The Android build takes the common product version from `src/Http/Web.php`. Android also needs an increasing installation code. The build uses the commit count of the complete history. Always compare this code and the signing certificate with the previous distributed APK.

Run `python3 -IB scripts/dev/version-manifest.py [REVISION]` in a full Git checkout for a JSON record of the committed tree. The default is HEAD. Use `--history` for the final tree of each earlier contiguous product version along the first-parent history. The script refuses an unknown version at the selected revision or a shallow history. Run `python3 -IB tests/version-manifest.py` for version-only, shared-file, removal, mode, revert and invalid-version checks.

The web component covers `web/` and its HTTP entry point. The server covers PHP sources, migrations, public files, Docker inputs and service scripts. The connector covers the link and protocol sources plus the link launcher and remote scripts. The server and connector share the Composer inputs. Android covers its project and build script. See `SOURCES` and `belongs` in the script for the precise boundaries.

Each fingerprint hashes sorted paths, modes and Git object identifiers with SHA-256. For the HTTP entry point the content digest replaces its object identifier after removing just the product version value. Version-only edits keep the previous fingerprint. `lastChange` records the commit and product label when the source last changed. `changedSincePrevious` compares the two snapshots, so it remains false after a reverted change. The Android reference package is r4 (414), whose build script changed while the product still displayed r3. `androidBaseline` reports that distinction when this history is present. Source fingerprints cannot establish whether a file was built, installed or deployed.

## Address verification

Android hides the address bar only if the site publishes the certificate of the application at `/.well-known/assetlinks.json`, without a sign-in. The [application adapter](../src/Http/AndroidAssociation.php) accepts GET and HEAD only. It normalizes the public SHA-256 fingerprint in `SOHUB_ANDROID_CERT` and returns 404 if the pin is missing or invalid. Query parameters never affect the result. On the development host the [Forge gateway](../scripts/dev/README.md#gateway-availability) serves the same association from the pinned public certificate during application replacement as well. Only this exact path is public there. Check GET and HEAD with and without a query string. Only the public association may be returned. Check the actual address bar after opening the signed application on Android, once back on the application origin. A successful JSON request alone cannot establish what the phone displays.

## Offering a download

Keep the common version, signed build and [packaged delivery checks](governance/changes.md#26-december-2026--au--common-version-and-remote-controls) even when no mobile download is offered. Apply the [intervention decision](guides/functional.md#when-to-involve-the-user) before sending a link, card or update notice.

Compare the verified package with the relevant earlier APK. Identify the benefit of installing it on the phone. Send a download through an authorized route only for a useful native change or a specific request for the package. A higher version, a new digest, a build script edit or a web or server update alone gives no such reason. If the benefit is uncertain and nobody requested the APK, leave out the offer.

Describe only what changed in the APK and any required server version or deployment. For a requested rebuild with unchanged native behavior, say so. Keep service release notes separate. Follow the [remote evidence rule](guides/functional.md#evidence-for-remote-actions) through delivery. A posted card cannot establish download or installation.

## Commands

On the development host the build reads the original signing material directly from the managed project secret directory. Never generate a replacement, copy secrets to a checkout or commit private data. A missing file requires the infrastructure owner to restore the original pair. Verify an update against a previously distributed APK, the application identifier, the signing certificate and the public site association before distributing it.

For an independent installation, set `SOHUB_ANDROID_STORE` to an external private directory. Only a new installation without an existing key may use `scripts/dev/android.sh key` once. `build` signs and verifies the APK. `print` displays the public certificate fingerprint. Keep the original key available for every update.


## Checks of a distributed file and of a real phone

`scripts/dev/android-check.py` uses `adb`, `apksigner` and `aapt2` from an existing SDK, found through `SOHUB_ANDROID_TOOLS` or `ANDROID_HOME`. It installs nothing. It prints no device serial, screen structure or screen text. It takes no picture and writes no dump. Exit status: 0 passed, 1 failed, 2 could not run, 3 inconclusive.

```sh
# The file to distribute, or downloaded from where people get it. No phone needed.
python3 scripts/dev/android-check.py apk sohub.apk --version v1.2.0-r13 --cert "$FINGERPRINT" \
    --previous sohub-previous.apk --origin https://sohub.example
# The public association alone.
python3 scripts/dev/android-check.py assetlinks https://sohub.example --cert "$FINGERPRINT"
# A phone chosen by the operator in "adb devices", with USB debugging accepted.
python3 scripts/dev/android-check.py ready --serial "$SERIAL" --apk sohub.apk --origin https://sohub.example
python3 scripts/dev/android-check.py open --serial "$SERIAL"                    # brings the application to the front
python3 scripts/dev/android-check.py observe --serial "$SERIAL" --origin https://sohub.example
python3 scripts/dev/android-check.py diagnose --serial "$SERIAL"                # after an interrupted launch
```

- Take the fingerprint from `scripts/dev/android.sh print` or from the record of the installation, not from the file under test. A first release has no previous file: omit `--previous`.
- `assetlinks` sends anonymous GET and HEAD requests, with and without a query string. It accepts only the exact association, without redirect or a request cookie, and checks that one neighbouring path does not answer 200. A gateway response cookie is reported and discarded. Each probe starts anonymously.
- `ready` reports the installed version, the notification permission and the link verification of Android. With `--apk`, it proves that the installed file is the same byte for byte. Link verification is not the check that the browser does to hide its address bar.
- On Android 12 and later, `ready --origin` compares the expected HTTPS host against the installed app links. A different host fails the check. Missing domain evidence is inconclusive. The public association alone cannot establish which domain the installed package uses.
- `diagnose` reports a recognized process exit category if available, the last sampled launch milestones starting with creation and up to five recent fixed launcher indicators. It reads the package exit history and a filtered log in memory. Exit history may belong to a prior version, indicators may be stale and other processes can use a log tag. The result is always inconclusive. Keep no raw device log.
- `observe` has two useful answers. `URL BAR VISIBLE` is a failure. `INCONCLUSIVE` proves nothing: the bar may be scrolled away, the browser unsupported or its structure unreadable. Only a person looking at the phone can accept the absence of the bar. It reads the whole screen structure in memory, so run it on a test account. Reading the structure can briefly interrupt other accessibility services.

## Investigating an address bar

Compare a signed-in cold start from the icon with a tap on a message notification. The launcher requests the configured HTTPS home using Browser Helper. The notification worker requests a same-origin window with the conversation in the fragment. Quota alerts request the settings page. The browser may handle these clicks without a new launcher trace. An Android introduction and matching web and APK versions establish neither browser verification nor full-screen presentation.

On the test account, `observe --origin` also compares a complete URL in the visible browser address field in memory. It reports only a match, a different origin or an indeterminate result. Omit the option to skip reading the address text. If the origin differs, check whether the account sign-in page is showing. An expired login can take the person there temporarily. Repeat after returning to the signed-in home. Keep the account origin outside the trusted list. A bar on the expected home still requires a provider and device check. Compare the same launch on the selected browser and another supported test browser. Record the route and verdict only.

The explicit recovery button opens a normal browser where an address bar is expected. Android can list several exported activities for one browser. Count each eligible package once when choosing the recovery browser or reporting the default browser for external message links. This choice is independent of Browser Helper's full-screen provider selection.

## Acceptance on a real phone

Use a test account and invented content only. Note the date, the phone model, the Android and browser versions, the APK version and pass or fail for each line. Keep no screenshot, recording, identifier or dump. Run `ready --apk` first, then repeat every line for each distributed version.

| Case | Action | Expected |
| --- | --- | --- |
| Address | Force stop the application, open it, scroll the page down then up. Run `observe` | No address bar seen by the person, and `observe` does not report one |
| Warm launch | Return to the home screen while SoHub is open, then tap the icon again | The same site is available and the application stays open |
| Account return | Open signed out, complete sign-in and return to Messages | Check the bar separately on the account site and the signed-in home. The home opens full screen |
| Notification return | Tap a message notification with the application closed, then a quota notification | The intended conversation, then quota settings, open on the configured host. Check the bar on each |
| Keyboard | Select text in a draft and touch an image thumbnail on the keyboard | One image joins the draft, with the caption and selection preserved. Check the address bar again after dismissing the keyboard |
| External browser | On a phone with a default browser, open a public message link with the browser action and return | The chosen browser handles the link or the site requests a new tab. Returning keeps the original conversation |
| Browser return | Wait for a loaded page, use Back, open SoHub again | Back opens no second window. The next launch can reach the site |
| Unavailable browser | Use a test profile without a full-screen provider | A regular browser can open the home page by explicit choice. With no browser, Android settings remain reachable |
| Failed handoff | Interrupt opening before the page loads. Repeat with a share | Recovery stays visible after an early return. The alternate route neither loops nor repeats the share |
| Update | Sign in on the previous file, install the new one over it | The installation is accepted and the sign-in remains |
| Share a text | From another application, share `sohub-qa-share` to SoHub, choose the test conversation | The text joins the draft once and is not sent |
| Share pictures | Share one, then two invented pictures | Each appears once in the draft of the chosen conversation |
| Share documents | Share a Markdown file, then a source file and a PDF together. Try a cold launch after setup and an open conversation. | SoHub appears with its icon. Choose one conversation. Names, file bytes and existing draft text survive. Nothing is sent until Send. |
| Cancel and resume | Reload before choosing. Cancel. Repeat and interrupt the browser after selection. Try sharing the same file again. | Cancellation keeps the old draft. Reopening never inserts a pending share automatically. A byte-identical document with the same name already in the draft is refused. |
| Refusal | Try an expired URI, five files, an oversized file, another user, or a destination whose access was removed. | Never send or select another conversation automatically. No other user sees the pending content. Inspect which inputs the browser actually delivered. |
| Share cold and signed out | Repeat after setup with the application stopped, then signed out or offline | A signed-in view must pass a live session check before local intake. An unverified share stays in the source application. Sign in and share again. |
| Notification | Allow notifications, close the application, send a message to the test account | The title is the exact session name, including the client suffix. The body describes the event without quoting the message. A touch opens that conversation |
| Priority | Send a silent note, a regular message and a question awaiting a reply | The note stays silent. The regular notification has normal priority. Keep one tag per conversation. A local permission takes priority over a pending question, which returns silently when the permission clears |
| Visible inbox | Keep another conversation visible when a message arrives | The last five available rows are prepared without marking them opened. Opening the conversation confirms the visible messages |
| Notification refused | Withdraw the permission, send again | No notification, and the settings say the true state |
| Speech download | Enable speech on the phone on Wi-Fi | The download completes and the setting says that the phone is used |
| Speech offline engine | Dictate a known invented sentence, keeping the site reachable | The text arrives in the draft and the setting still says the phone |
| Speech fallback | Disable speech on the phone, then dictate again | The server answers and the setting says so |

## Device evidence

`node tests/browser-handoff.cjs` checks the cold introduction, retained notification fragments, user gesture and browser fallback. `node tests/access/worker.cjs` checks same-origin notification targets. The browser suites `android-transfer` and `links` exercise keyboard editing and the browser choice in Chromium. The JVM test covers one browser with duplicate activities and multiple browsers with and without a preferred package. These exercises cannot identify the cause of an observed address bar on a specific phone.

After an Android build, run `python3 -IB tests/android-launch.py` with `SOHUB_ANDROID_TOOLS` set. It uses the two cached browser libraries and the build JDK. The real shortcut method runs against a simulated package manager that rejects missing activities, then uses the declarations from the application manifest. The test covers both component state changes, the exception boundary across retries, a double tap on browser recovery and fallback to settings. An immediate handler also exercises the default helper exception, replacement callback, early return, successful completion, errors and late notifications. This host JVM test exercises no real Android lifecycle or browser.

A development host may have neither a connected phone nor an emulator. Offline tests (`python3 tests/android-check.py`) use fixtures: they do not show that the commands of a real phone give those formats. A real phone is needed for the start, the address bar, sharing, notifications, the speed and download of speech and the update. The infrastructure owner provisions test resources. The device checks do not sign in or read private messages.

## Sending with the screen off

The trusted web activity uses the browser profile that submitted the message. The Android package never receives browser credentials. With a controlling service worker, the page persists the encrypted message and prepared pictures before handing over the contact and view identifiers. Another writer cannot send ahead of the oldest sealed item. A local storage failure keeps the dependent sends in the foreground.

The service worker extends the message event while it sends. Where available, it also requests one-shot Background Sync before work begins. Each wake takes a per-contact lock, requests the view's outbox key, checks the original receipt and resumes an interrupted image by its committed byte offset. The API checks the current rights on each request. A changed account cannot decrypt or forward this queue. Only a matching receipt retires the item. The original intent and its 15-minute deadline survive every retry.

This is best effort. Before the local save finishes, keep the page open. Without a controlling worker, the page handles the transfer. Without a browser wakeup, reopening the chat resumes pending work. Android can suspend the browser, restrict background data or stop work altogether. A force stop, expired access or loss of the device profile is outside the delivery guarantee.

Run the service worker case in the phone suite and the Android transfer case in the browser suite. The first closes the Chromium page during an upload and loses the receipt. The second exercises the composer with an emulated Android profile and a simulated controller. For a physical check, send a large picture and a text, lock the phone after local preparation and check arrival from another device **before** unlocking. Repeat across network loss and confirm one copy in order on return.
