// @author Florent HAZARD <f.hazard@sowapps.com>
package com.sowapps.sohub;

import android.content.ComponentName;
import android.content.Intent;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.os.SystemClock;
import android.util.Log;
import androidx.browser.customtabs.CustomTabsCallback;
import androidx.browser.customtabs.CustomTabsSession;
import androidx.browser.trusted.TrustedWebActivityIntentBuilder;
import com.google.androidbrowserhelper.trusted.LauncherActivity;
import com.google.androidbrowserhelper.trusted.SessionStore;
import com.google.androidbrowserhelper.trusted.SharedPreferencesTokenStore;
import com.google.androidbrowserhelper.trusted.TwaLauncher;
import com.google.androidbrowserhelper.trusted.splashscreens.SplashScreenStrategy;
import java.util.Locale;

/** Opens the site in the browser engine of the phone, full screen. The person keeps their sign-in and notifications. */
public final class LaunchActivity extends LauncherActivity {
    // The browser binds this service for as long as the page is on screen, so that speech keeps running beside it.
    private static final String KEEP_ALIVE = "android.support.customtabs.extra.KEEP_ALIVE";
    private static final String PHASE = "sohub.launch";
    private static final String STARTED_AT = "sohub.startedAt";
    private static final String REASON = "sohub.reason";
    private String reason;
    private final LaunchState state = new LaunchState();
    private final Handler timer = new Handler(Looper.getMainLooper());
    private long startedAt = -1;
    private long createdAt;
    private TwaLauncher pending;

    /** Fixed step names and durations only. "process" tells a cold start from a launch in a running process. */
    private void mark(String step) {
        long now = SystemClock.elapsedRealtime();
        Log.i("SoHubLaunch", "timing " + step + " activity=" + (now - createdAt)
                + " process=" + (now - android.os.Process.getStartElapsedRealtime()));
    }

    @Override
    protected boolean shouldLaunchImmediately() {
        return false; // Restore the outcome first. Never send a share twice on recreation.
    }

    @Override
    protected void onCreate(Bundle saved) {
        createdAt = SystemClock.elapsedRealtime();
        mark("create");
        super.onCreate(saved);
        if (isFinishing()) return; // A duplicate launcher, or a redirect to the application task.
        String previous = saved == null ? null : saved.getString(PHASE);
        if (LaunchState.Phase.RECOVERY.name().equals(previous)) {
            recover(saved.getString(REASON, "restored"));
        } else if (LaunchState.Phase.STARTED.name().equals(previous)) {
            // Resume only the observation. The browser already received the original intent.
            observe(saved.getLong(STARTED_AT, -1));
        } else if (LaunchState.uncertainShare(previous, Intent.ACTION_SEND.equals(getIntent().getAction())
                || Intent.ACTION_SEND_MULTIPLE.equals(getIntent().getAction()))) {
            recover("share-interrupted");
        } else if (previous != null && !LaunchState.Phase.WAITING.name().equals(previous)) {
            finish();
        } else {
            // Draw the mark locally. Browser startup must not wait for a bitmap transfer.
            android.widget.ImageView sign = new android.widget.ImageView(this);
            sign.setImageResource(R.drawable.sign);
            sign.setScaleType(android.widget.ImageView.ScaleType.CENTER_INSIDE);
            setContentView(sign);
            sign.post(() -> mark("sign"));
            timer.postDelayed(() -> recover("timeout"), 10_000);
            open();
        }
    }

    private void open() {
        if (isFinishing() || isDestroyed() || state.phase() != LaunchState.Phase.WAITING) return;
        if (!state.request(this::launchTwa)) recover("launch-refused");
    }

    @Override
    protected TwaLauncher createTwaLauncher() {
        // Keep the helper's provider selection, task identity and notification delegation.
        return pending = new TwaLauncher(this, getMetadata().launchingBrowser, SessionStore.makeSessionId(getTaskId()),
                new SharedPreferencesTokenStore(this), getMetadata().launchingBrowserToken) {
            @Override
            public void launch(TrustedWebActivityIntentBuilder builder, CustomTabsCallback callback,
                    SplashScreenStrategy splash, Runnable finishImmediately, FallbackStrategy fallback) {
                // Observe the two helper milestones without transferring a splash or any shared URI.
                SplashScreenStrategy progress = new SplashScreenStrategy() {
                    public void onTwaLaunchInitiated(String provider, TrustedWebActivityIntentBuilder intent) {
                        state.connecting();
                        mark("connecting");
                    }

                    public void configureTwaBuilder(TrustedWebActivityIntentBuilder intent,
                            CustomTabsSession session, Runnable ready) {
                        state.preparing();
                        mark("preparing");
                        ready.run();
                    }
                };
                super.launch(builder, callback, progress, LaunchActivity.this::started, fallback);
                state.launcherReturned();
            }
        };
    }

    private void started() {
        mark("handoff");
        observe(SystemClock.elapsedRealtime());
    }

    private void observe(long at) {
        if (state.phase() != LaunchState.Phase.WAITING) return;
        timer.removeCallbacksAndMessages(null);
        long remaining = LaunchState.observationLeft(at, SystemClock.elapsedRealtime());
        if (remaining == 0) {
            state.close();
            finish();
            return;
        }
        startedAt = at;
        state.started();
        // Some providers never report navigation. Release the launcher after a short observation.
        timer.postDelayed(() -> {
            if (state.returnedEarly()) recover("early-return");
            else complete();
        }, remaining);
    }

    private void complete() {
        if (state.completed()) finish();
    }

    @Override
    protected void onResume() {
        super.onResume();
        state.visibilityChanged(true);
    }

    @Override
    protected void onPause() {
        mark("covered");
        state.visibilityChanged(false);
        super.onPause();
    }

    @Override
    protected TwaLauncher.FallbackStrategy getFallbackStrategy() {
        // Do not pass an unverified browser a dictation fragment or a share.
        return (context, builder, provider, callback) -> {
            boolean home = Intent.ACTION_MAIN.equals(getIntent().getAction()) && getIntent().getData() == null;
            if (state.retryConnection(home)) {
                pending.destroy();
                timer.postDelayed(this::open, 350);
            } else {
                recover(state.failure());
            }
        };
    }

    @Override
    protected CustomTabsCallback getCustomTabsCallback() {
        return new LaunchCallback(() -> runOnUiThread(() -> {
            mark("navigation-finished");
            complete();
        }),
                reason -> runOnUiThread(() -> recover(reason)));
    }

    private void recover(String reason) {
        if (isFinishing() || isDestroyed() || !state.recover(() -> {
            timer.removeCallbacksAndMessages(null);
            // Stop delayed service and splash callbacks before they can grant access to shared URIs.
            if (pending != null) pending.destroy();
        })) return;
        this.reason = reason;
        Log.w("SoHubLaunch", reason);
        LaunchRecovery.show(this, reason);
    }

    @Override
    protected void onSaveInstanceState(Bundle saved) {
        super.onSaveInstanceState(saved);
        saved.putString(PHASE, state.phase().name());
        saved.putLong(STARTED_AT, startedAt);
        if (reason != null) saved.putString(REASON, reason);
    }

    @Override
    protected void onDestroy() {
        state.close();
        timer.removeCallbacksAndMessages(null);
        super.onDestroy();
    }

    @Override
    protected Uri getUrlForIntent(Intent intent) {
        // Browser Helper also reads the original launch URL after getLaunchingUrl().
        Uri url = super.getUrlForIntent(intent);
        if (url != null && "https".equalsIgnoreCase(url.getScheme()) && url.getFragment() != null
                && url.getFragment().toLowerCase(Locale.ROOT).contains("phone")) {
            return url.buildUpon().fragment(null).build();
        }
        return url;
    }

    @Override
    protected Uri getLaunchingUrl() {
        Uri page = super.getLaunchingUrl();
        String place = page.getFragment();
        boolean phone = place != null && place.toLowerCase(Locale.ROOT).contains("phone");
        // A notification or a link already says where to go.
        if (place != null && !phone) return page;
        // What another application writes there about the phone is never passed on, whatever the address looks like.
        Uri.Builder clean = page.buildUpon().fragment(null);
        boolean site = BuildConfig.ORIGIN.equalsIgnoreCase(page.getScheme() + "://" + page.getAuthority());
        if (site) {
            try {
                // Local launch information only. Never put the model or version in a server URL.
                String release = Build.VERSION.RELEASE.split("\\.", 2)[0];
                clean.encodedFragment("phone=" + SpeechService.token(this)
                        + "&apk=" + Uri.encode(BuildConfig.VERSION_NAME)
                        + "&model=" + Uri.encode(Build.MODEL)
                        + "&android=" + Uri.encode(release)
                        + "&browser=" + Uri.encode(LaunchRecovery.browserPackage(this)));
            } catch (RuntimeException unavailable) {
                Log.w("SoHubLaunch", "speech-unavailable");
            }
        }
        return clean.build();
    }

    @Override
    public void startActivity(Intent intent, Bundle options) {
        if (!intent.hasExtra("android.support.customtabs.extra.SESSION")) {
            super.startActivity(intent, options);
            return;
        }
        if (isFinishing() || state.phase() != LaunchState.Phase.WAITING) return;
        try {
            intent.putExtra(KEEP_ALIVE, new Intent().setComponent(new ComponentName(this, SpeechService.class)));
            super.startActivity(intent, options);
        } catch (RuntimeException unavailable) {
            recover("activity-refused");
        }
    }
}
