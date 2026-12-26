// @author Florent HAZARD <f.hazard@sowapps.com>
package com.sowapps.sohub;

import android.os.Bundle;
import androidx.browser.customtabs.CustomTabsCallback;
import java.util.function.Consumer;

/** Never echo a browser-provided failure reason. It may include the URL or personal data. */
final class LaunchCallback extends CustomTabsCallback {
    private final Runnable complete;
    private final Consumer<String> recover;

    LaunchCallback(Runnable complete, Consumer<String> recover) {
        this.complete = complete;
        this.recover = recover;
    }

    @Override
    public Bundle extraCallbackWithResult(String name, Bundle extras) {
        // The helper's default QualityEnforcer throws on the main thread.
        if ("quality_enforcement.crash".equals(name)) recover.accept("browser-error");
        return Bundle.EMPTY;
    }

    @Override
    public void onNavigationEvent(int event, Bundle extras) {
        if (event == NAVIGATION_FINISHED) complete.run();
        if (event == NAVIGATION_FAILED) recover.accept("navigation-failed");
    }
}
