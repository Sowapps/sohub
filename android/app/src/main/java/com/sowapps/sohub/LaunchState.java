// @author Florent HAZARD <f.hazard@sowapps.com>
package com.sowapps.sohub;

/** One browser handoff. All events are serialized on the activity thread. */
final class LaunchState {
    enum Phase { WAITING, STARTED, RECOVERY, DONE }
    private Phase phase = Phase.WAITING;
    private boolean visible = true; // No proof of a handoff before the first pause.
    private boolean retried;
    private boolean launcherReturned;
    private String failure = "no-provider";

    // LauncherActivity.launchTwa keeps working on shortcuts after TwaLauncher.launch has
    // returned. A failure there must leave the pending connection, retry or recovery alone.
    boolean request(Runnable launch) {
        launcherReturned = false;
        try {
            launch.run();
            return true;
        } catch (RuntimeException unavailable) {
            return launcherReturned;
        }
    }

    void launcherReturned() { launcherReturned = true; }

    void connecting() { failure = "connection"; }
    void preparing() { failure = "preparation"; }
    String failure() { return failure; }

    // Never start a second activity after intent preparation or an uncertain share.
    boolean retryConnection(boolean plainHome) {
        if (!plainHome || retried || phase != Phase.WAITING || !"connection".equals(failure)) return false;
        retried = true;
        failure = "no-provider";
        return true;
    }

    static boolean uncertainShare(String savedPhase, boolean sharing) {
        return sharing && Phase.WAITING.name().equals(savedPhase);
    }

    Phase phase() { return phase; }

    void visibilityChanged(boolean visible) {
        this.visible = visible;
    }

    boolean returnedEarly() {
        return phase == Phase.STARTED && visible;
    }

    static long observationLeft(long startedAt, long now) {
        // Missing timestamps and a clock reset cannot establish a recent handoff.
        if (startedAt < 0 || startedAt > now) return 0;
        return Math.max(0, 2_500 - (now - startedAt));
    }

    void started() {
        if (phase == Phase.WAITING) phase = Phase.STARTED;
    }

    boolean recover(Runnable cancelPending) {
        if (phase == Phase.DONE || phase == Phase.RECOVERY) return false;
        phase = Phase.RECOVERY;
        cancelPending.run();
        return true;
    }

    boolean completed() {
        // A provider can report navigation before the launcher has left the foreground.
        if (phase != Phase.STARTED || visible) return false;
        phase = Phase.DONE;
        return true;
    }

    void close() {
        phase = Phase.DONE;
    }
}
