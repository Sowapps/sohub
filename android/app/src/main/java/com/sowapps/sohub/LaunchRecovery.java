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
import java.util.HashSet;

/** Recovery deliberately starts from a new public home URL, with no extras from the failed intent. */
final class LaunchRecovery {
    // Only the system default or a sole eligible browser can be named by a
    // trusted launch. The recovery screen may also ask the person to choose.
    static String browserPackage(Activity activity) {
        try {
            Intent target = browser(activity);
            return target == null || target.getPackage() == null ? "" : target.getPackage();
        } catch (RuntimeException unavailable) {
            return "";
        }
    }

    private static Intent browser(Activity activity) {
        PackageManager manager = activity.getPackageManager();
        // Looking up the verified app URL would often return SoHub itself. This lookup sends no request.
        Intent lookup = new Intent(Intent.ACTION_VIEW, Uri.parse("https://example.invalid/"))
                .addCategory(Intent.CATEGORY_BROWSABLE);
        ResolveInfo preferred = manager.resolveActivity(lookup, PackageManager.MATCH_DEFAULT_ONLY);
        ArrayList<Intent> choices = new ArrayList<>();
        // The resolver reports activities. The destination is a browser package.
        HashSet<String> packages = new HashSet<>();
        for (ResolveInfo candidate : manager.queryIntentActivities(lookup, PackageManager.MATCH_DEFAULT_ONLY)) {
            String name = candidate.activityInfo.packageName;
            if (!candidate.activityInfo.exported || name.equals(activity.getPackageName()) || !packages.add(name)) continue;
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

    static void show(Activity activity, String reason) {
        activity.setContentView(R.layout.recovery);
        int detail = switch (reason) {
            case "no-provider" -> R.string.failure_provider;
            case "connection" -> R.string.failure_connection;
            case "preparation" -> R.string.failure_preparation;
            case "timeout" -> R.string.failure_timeout;
            case "early-return" -> R.string.failure_returned;
            case "navigation-failed" -> R.string.failure_navigation;
            case "browser-error" -> R.string.failure_browser;
            case "activity-refused" -> R.string.failure_refused;
            case "launch-refused" -> R.string.failure_launch;
            case "share-interrupted" -> R.string.failure_share;
            default -> R.string.recovery_title;
        };
        TextView explanation = activity.findViewById(R.id.recovery_detail);
        explanation.setText(activity.getString(R.string.recovery_detail, activity.getString(detail)));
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
            if (activity.isFinishing() || activity.isDestroyed()) return;
            action.setOnClickListener(null);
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
            if (activity.isFinishing() || activity.isDestroyed()) return;
            action.setOnClickListener(null);
            try {
                activity.startActivity(new Intent(Settings.ACTION_SETTINGS));
                activity.finish();
            } catch (RuntimeException unavailable) {
                action.setVisibility(View.GONE);
            }
        });
    }
}
