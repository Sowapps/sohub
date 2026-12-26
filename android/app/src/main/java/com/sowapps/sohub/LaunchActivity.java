// @author Florent HAZARD <f.hazard@sowapps.com>
package com.sowapps.sohub;

import android.content.ComponentName;
import android.content.Intent;
import android.net.Uri;
import android.os.Bundle;
import com.google.androidbrowserhelper.trusted.LauncherActivity;
import java.util.Locale;

/** Opens the site in the browser engine of the phone, full screen. The person keeps their sign-in and notifications. */
public final class LaunchActivity extends LauncherActivity {
    // The browser binds this service for as long as the page is on screen, so that speech keeps running beside it.
    private static final String KEEP_ALIVE = "android.support.customtabs.extra.KEEP_ALIVE";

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
        return site ? clean.encodedFragment("phone=" + SpeechService.token(this)).build() : clean.build();
    }

    @Override
    public void startActivity(Intent intent, Bundle options) {
        if (intent.hasExtra("android.support.customtabs.extra.SESSION")) {
            intent.putExtra(KEEP_ALIVE, new Intent().setComponent(new ComponentName(this, SpeechService.class)));
        }
        super.startActivity(intent, options);
    }
}
