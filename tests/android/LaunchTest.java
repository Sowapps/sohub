// @author Florent HAZARD <f.hazard@sowapps.com>
package com.sowapps.sohub;

import android.os.Bundle;
import androidx.browser.customtabs.CustomTabsCallback;
import com.google.androidbrowserhelper.trusted.QualityEnforcer;
import java.util.ArrayList;
import java.util.List;

/** Host JVM. Only callback and state behavior are under test. */
public final class LaunchTest {
    private final LaunchState state = new LaunchState();
    private final List<String> reasons = new ArrayList<>();
    private final LaunchCallback callback = new LaunchCallback(state::completed, reason -> {
        if (state.recover(() -> {})) reasons.add(reason);
    });

    public static void main(String[] args) {
        LaunchState binding = new LaunchState();
        assert binding.failure().equals("no-provider") && !binding.retryConnection(true);
        binding.connecting();
        assert !binding.retryConnection(false);
        assert binding.retryConnection(true);
        binding.connecting();
        assert !binding.retryConnection(true);
        LaunchState committed = new LaunchState();
        committed.connecting();
        committed.preparing();
        assert committed.failure().equals("preparation") && !committed.retryConnection(true);
        assert LaunchState.uncertainShare("WAITING", true);
        assert !LaunchState.uncertainShare("WAITING", false);
        assert !LaunchState.uncertainShare(null, true);
        assert !LaunchState.uncertainShare("STARTED", true);
        final String event = "quality_enforcement.crash";
        Bundle details = new Bundle();
        details.putString("crash_reason", "private fixture");
        try {
            new QualityEnforcer().extraCallbackWithResult(event, details);
            throw new AssertionError("Expected the old helper to throw");
        } catch (RuntimeException expected) {
            assert "private fixture".equals(expected.getMessage());
        }

        LaunchTest cold = new LaunchTest();
        assert !cold.state.returnedEarly();
        cold.state.started();
        cold.state.visibilityChanged(false);
        cold.callback.extraCallbackWithResult("unknown", details);
        assert cold.reasons.isEmpty();
        cold.callback.onNavigationEvent(CustomTabsCallback.NAVIGATION_FINISHED, null);
        assert cold.state.phase() == LaunchState.Phase.DONE;
        cold.state.visibilityChanged(true);
        assert !cold.state.returnedEarly();
        cold.callback.extraCallbackWithResult(event, details);
        assert cold.reasons.isEmpty();

        LaunchTest premature = new LaunchTest();
        premature.state.started();
        assert premature.state.returnedEarly();
        premature.callback.onNavigationEvent(CustomTabsCallback.NAVIGATION_FINISHED, null);
        assert premature.state.returnedEarly();
        premature.callback.onNavigationEvent(CustomTabsCallback.NAVIGATION_FAILED, null);
        assert premature.reasons.equals(List.of("navigation-failed"));

        assert LaunchState.observationLeft(1000, 1000) == 2500;
        assert LaunchState.observationLeft(1000, 3499) == 1;
        assert LaunchState.observationLeft(1000, 3500) == 0;
        assert LaunchState.observationLeft(1000, 900) == 0;
        assert LaunchState.observationLeft(-1, 200) == 0;

        LaunchTest warm = new LaunchTest();
        warm.state.started();
        warm.state.visibilityChanged(false);
        assert !warm.state.returnedEarly();
        warm.state.visibilityChanged(true);
        assert warm.state.returnedEarly();
        warm.callback.onNavigationEvent(CustomTabsCallback.NAVIGATION_FINISHED, null);
        assert warm.state.returnedEarly();
        assert warm.callback.extraCallbackWithResult(event, details) == Bundle.EMPTY;
        warm.callback.onNavigationEvent(CustomTabsCallback.NAVIGATION_FAILED, null);
        warm.callback.onNavigationEvent(CustomTabsCallback.NAVIGATION_FINISHED, null);
        assert warm.reasons.equals(List.of("browser-error"));
        assert warm.state.phase() == LaunchState.Phase.RECOVERY;

        LaunchTest missing = new LaunchTest();
        assert missing.state.recover(() -> {});
        missing.state.started();
        assert !missing.state.completed();
        assert missing.state.phase() == LaunchState.Phase.RECOVERY;
        missing.state.close();
        assert !missing.state.recover(() -> {});

        LaunchTest timeout = new LaunchTest();
        List<String> grants = new ArrayList<>();
        boolean[] connected = {true};
        Runnable lateSplash = () -> {
            if (connected[0]) {
                grants.add("shared-image");
                timeout.state.started();
            }
        };
        assert timeout.state.recover(() -> connected[0] = false);
        lateSplash.run();
        assert grants.isEmpty() && timeout.state.phase() == LaunchState.Phase.RECOVERY;
        assert !timeout.state.recover(() -> { throw new AssertionError("Cancelled twice"); });

        LaunchTest offline = new LaunchTest();
        offline.state.started();
        offline.callback.onNavigationEvent(CustomTabsCallback.NAVIGATION_FAILED, details);
        assert offline.reasons.equals(List.of("navigation-failed"));
        System.out.println("Helper crash callback reproduced. Launch callback and recovery state checks passed.");
    }
}
