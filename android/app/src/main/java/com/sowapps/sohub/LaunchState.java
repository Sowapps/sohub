// @author Florent HAZARD <f.hazard@sowapps.com>
package com.sowapps.sohub;

/** One browser handoff. All events are serialized on the activity thread. */
final class LaunchState {
    enum Phase { WAITING, STARTED, RECOVERY, DONE }
    private Phase phase = Phase.WAITING;

    Phase phase() { return phase; }

    boolean returnedEarly(boolean launcherVisible) {
        return phase == Phase.STARTED && launcherVisible;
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
        if (phase != Phase.STARTED) return false;
        phase = Phase.DONE;
        return true;
    }

    void close() {
        phase = Phase.DONE;
    }
}
