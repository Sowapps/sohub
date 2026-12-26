// @author Florent HAZARD <f.hazard@sowapps.com>
package com.sowapps.sohub;

import android.app.Activity;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.content.pm.ResolveInfo;
import android.net.Uri;
import android.provider.Settings;
import android.view.View;
import android.widget.Button;
import android.widget.TextView;
import java.util.ArrayList;

/** Recovery deliberately starts from a new public home URL, with no extras from the failed intent. */
final class LaunchRecovery {
    private static Intent browser(Activity activity) {
        PackageManager manager = activity.getPackageManager();
        // Looking up the verified app URL would often return SoHub itself. This lookup sends no request.
        Intent lookup = new Intent(Intent.ACTION_VIEW, Uri.parse("https://example.invalid/"))
                .addCategory(Intent.CATEGORY_BROWSABLE);
        ResolveInfo preferred = manager.resolveActivity(lookup, PackageManager.MATCH_DEFAULT_ONLY);
        ArrayList<Intent> choices = new ArrayList<>();
        for (ResolveInfo candidate : manager.queryIntentActivities(lookup, PackageManager.MATCH_DEFAULT_ONLY)) {
            String name = candidate.activityInfo.packageName;
            if (!candidate.activityInfo.exported || name.equals(activity.getPackageName())) continue;
            Intent open = new Intent(Intent.ACTION_VIEW, Uri.parse(activity.getString(R.string.launch_url)))
                    .addCategory(Intent.CATEGORY_BROWSABLE).setPackage(name);
            if (preferred != null && name.equals(preferred.activityInfo.packageName)) return open;
            choices.add(open);
        }
        if (choices.isEmpty()) return null;
        if (choices.size() == 1) return choices.get(0);
        Intent chooser = Intent.createChooser(choices.remove(0), null);
        return chooser.putExtra(Intent.EXTRA_INITIAL_INTENTS, choices.toArray(new Intent[0]));
    }

    static void show(Activity activity) {
        activity.setContentView(R.layout.recovery);
        TextView version = activity.findViewById(R.id.recovery_version);
        version.setText(activity.getString(R.string.recovery_version, BuildConfig.VERSION_NAME));
        Button action = activity.findViewById(R.id.recovery_action);
        Intent browser;
        try {
            browser = browser(activity);
        } catch (RuntimeException unavailable) {
            missing(activity, action);
            return;
        }
        if (browser == null) {
            missing(activity, action);
            return;
        }
        action.setOnClickListener(view -> {
            try {
                activity.startActivity(browser);
                activity.finish();
            } catch (RuntimeException unavailable) {
                missing(activity, action);
            }
        });
    }

    private static void missing(Activity activity, Button action) {
        ((TextView) activity.findViewById(R.id.recovery_title)).setText(R.string.missing_title);
        ((TextView) activity.findViewById(R.id.recovery_detail)).setText(R.string.missing_detail);
        action.setText(R.string.missing_action);
        action.setOnClickListener(view -> {
            try {
                activity.startActivity(new Intent(Settings.ACTION_SETTINGS));
                activity.finish();
            } catch (RuntimeException unavailable) {
                action.setVisibility(View.GONE);
            }
        });
    }
}
