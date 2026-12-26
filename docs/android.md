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


## Not proven here

This host has no phone and no emulator. The build, the signature, the static checks and the page side are tested. The start, the speed of speech and the download on a real phone are observed by the operator.
