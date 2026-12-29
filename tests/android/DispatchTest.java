// @author Florent HAZARD <f.hazard@sowapps.com>
package com.sowapps.sohub;

import android.app.Activity;
import android.content.Intent;
import android.content.pm.ResolveInfo;
import android.provider.Settings;
import com.google.androidbrowserhelper.trusted.ManageDataLauncherActivity;
import java.util.List;

/** Call the real helper against a package manager that rejects undeclared components. */
public final class DispatchTest {
    private static void settings(String[] declared, String provider, int expectedState) {
        Activity activity = new Activity();
        Runnable update = () -> ManageDataLauncherActivity.addSiteSettingsShortcut(activity, provider);
        try {
            update.run();
            throw new AssertionError("Undeclared activity was accepted");
        } catch (IllegalArgumentException missing) {
            assert ManageDataLauncherActivity.class.getName().equals(missing.getMessage());
        }

        LaunchState state = new LaunchState();
        assert state.request(() -> {
            state.connecting();
            state.launcherReturned();
            update.run();
        });
        assert state.phase() == LaunchState.Phase.WAITING;
        LaunchState accepted = new LaunchState();
        assert accepted.request(() -> {
            accepted.connecting();
            accepted.launcherReturned();
            update.run();
        });
        accepted.preparing();
        accepted.started();
        accepted.visibilityChanged(false);
        assert accepted.completed();
        accepted.visibilityChanged(true);
        assert !accepted.retryConnection(true) && !accepted.returnedEarly();
        assert state.retryConnection(true);
        assert !state.request(() -> {
            state.connecting();
            throw new IllegalStateException("Binding refused before return");
        });
        assert !state.retryConnection(true);

        activity.pm.declared.addAll(List.of(declared));
        update.run();
        assert activity.pm.setting == expectedState;
    }

    private static void recovery() {
        Activity activity = new Activity();
        activity.pm.browsers.add(new ResolveInfo(activity.getPackageName()));
        activity.pm.browsers.add(new ResolveInfo("test.browser"));
        assert "test.browser".equals(LaunchRecovery.browserPackage(activity));
        LaunchRecovery.show(activity, "launch-refused");
        assert activity.opened.isEmpty();
        activity.action.click();
        activity.action.click();
        assert activity.finished && activity.opened.size() == 1;
        Intent page = activity.opened.get(0);
        assert Intent.ACTION_VIEW.equals(page.action) && "test.browser".equals(page.target);
        assert "https://example.invalid/app/".equals(page.data.value());

        Activity onlySelf = new Activity();
        onlySelf.pm.browsers.add(new ResolveInfo(onlySelf.getPackageName()));
        assert LaunchRecovery.browserPackage(onlySelf).isEmpty();
        LaunchRecovery.show(onlySelf, "no-provider");
        onlySelf.action.click();
        onlySelf.action.click();
        assert onlySelf.opened.size() == 1 && Settings.ACTION_SETTINGS.equals(onlySelf.opened.get(0).action);

        Activity refused = new Activity();
        refused.pm.browsers.add(new ResolveInfo("test.browser"));
        LaunchRecovery.show(refused, "share-interrupted");
        refused.refuse = true;
        refused.action.click();
        assert !refused.finished && refused.opened.isEmpty();
        refused.refuse = false;
        refused.action.click();
        assert refused.opened.size() == 1 && Settings.ACTION_SETTINGS.equals(refused.opened.get(0).action);
    }

    private static void browsers() {
        Activity activity = new Activity();
        activity.pm.browsers.add(new ResolveInfo("test.first"));
        activity.pm.browsers.add(new ResolveInfo("test.preferred"));
        activity.pm.preferred = 1;
        assert "test.preferred".equals(LaunchRecovery.browserPackage(activity));
        activity.pm.preferred = -1;
        assert LaunchRecovery.browserPackage(activity).isEmpty();
        LaunchRecovery.show(activity, "connection");
        assert activity.opened.isEmpty();
        activity.action.click();
        Intent chooser = activity.opened.get(0);
        assert "chooser".equals(chooser.action);
        assert "test.first".equals(chooser.first.target);
        assert chooser.alternatives.length == 1 && "test.preferred".equals(chooser.alternatives[0].target);
        assert "https://example.invalid/app/".equals(chooser.first.data.value());
        assert chooser.first.data.equals(chooser.alternatives[0].data);

        Activity single = new Activity();
        single.pm.preferred = -1;
        single.pm.browsers.add(new ResolveInfo("test.private"));
        single.pm.browsers.get(0).activityInfo.exported = false;
        single.pm.browsers.add(new ResolveInfo("test.browser"));
        assert "test.browser".equals(LaunchRecovery.browserPackage(single));
        single.pm.browsers.add(new ResolveInfo("test.browser"));
        assert "test.browser".equals(LaunchRecovery.browserPackage(single)) : "One browser can export two activities";
    }

    public static void main(String[] args) {
        settings(args, null, 2);
        settings(args, "test.browser", 1);
        recovery();
        browsers();
        System.out.println("Missing component reproduced. Enable, disable, retry and browser recovery passed.");
    }
}
