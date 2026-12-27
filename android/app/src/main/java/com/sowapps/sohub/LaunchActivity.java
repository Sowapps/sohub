// @author Florent HAZARD <f.hazard@sowapps.com>
package com.sowapps.sohub;

import android.content.ComponentName;
import android.content.Intent;
import android.net.Uri;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.os.SystemClock;
import android.util.Log;
import androidx.browser.customtabs.CustomTabsCallback;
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
    private final LaunchState state = new LaunchState();
    private final Handler timer = new Handler(Looper.getMainLooper());
    private long startedAt = -1;
    private TwaLauncher pending;

    @Override
    protected boolean shouldLaunchImmediately() {
        return false; // Restore the outcome first. Never send a share twice on recreation.
    }

    @Override
    protected void onCreate(Bundle saved) {
        super.onCreate(saved);
        if (isFinishing()) return; // A duplicate launcher, or a redirect to the application task.
        String previous = saved == null ? null : saved.getString(PHASE);
        if (LaunchState.Phase.RECOVERY.name().equals(previous)) {
            recover("restored");
        } else if (LaunchState.Phase.STARTED.name().equals(previous)) {
            // Resume only the observation. The browser already received the original intent.
            observe(saved.getLong(STARTED_AT, -1));
        } else if (previous != null && !LaunchState.Phase.WAITING.name().equals(previous)) {
            finish();
        } else {
            timer.postDelayed(() -> recover("timeout"), 10_000);
            try {
                launchTwa();
            } catch (RuntimeException unavailable) {
                recover("launch-refused");
            }
        }
    }

    @Override
    protected TwaLauncher createTwaLauncher() {
        // Keep the helper's provider selection, task identity and notification delegation.
        return pending = new TwaLauncher(this, getMetadata().launchingBrowser, SessionStore.makeSessionId(getTaskId()),
                new SharedPreferencesTokenStore(this), getMetadata().launchingBrowserToken) {
            @Override
            public void launch(TrustedWebActivityIntentBuilder builder, CustomTabsCallback callback,
                    SplashScreenStrategy splash, Runnable finishImmediately, FallbackStrategy fallback) {
                // The default callback finishes even if the browser immediately closes.
                super.launch(builder, callback, splash, LaunchActivity.this::started, fallback);
            }
        };
    }

    private void started() {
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
        state.visibilityChanged(false);
        super.onPause();
    }

    @Override
    protected TwaLauncher.FallbackStrategy getFallbackStrategy() {
        // Do not pass an unverified browser a dictation fragment or a share.
        return (context, builder, provider, callback) -> recover("no-provider");
    }

    @Override
    protected CustomTabsCallback getCustomTabsCallback() {
        return new LaunchCallback(() -> runOnUiThread(this::complete),
                reason -> runOnUiThread(() -> recover(reason)));
    }

    private void recover(String reason) {
        if (isFinishing() || isDestroyed() || !state.recover(() -> {
            timer.removeCallbacksAndMessages(null);
            // Stop delayed service and splash callbacks before they can grant access to shared URIs.
            if (pending != null) pending.destroy();
        })) return;
        Log.w("SoHubLaunch", reason);
        LaunchRecovery.show(this);
    }

    @Override
    protected void onSaveInstanceState(Bundle saved) {
        super.onSaveInstanceState(saved);
        saved.putString(PHASE, state.phase().name());
        saved.putLong(STARTED_AT, startedAt);
    }

    @Override
    protected void onDestroy() {
        state.close();
        timer.removeCallbacksAndMessages(null);
        super.onDestroy();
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
                clean.encodedFragment("phone=" + SpeechService.token(this));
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
