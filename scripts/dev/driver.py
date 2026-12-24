# @author Florent HAZARD <f.hazard@sowapps.com>
"""Supervise the private offer pipe. Never replay a credential or restart a registered driver."""
import subprocess as sp
import time

# Only scripts/link.php can report EOF before receiving any host credential.
EMPTY_PIPE = 75
BACKOFF = (1, 2, 4, 8, 15, 20, 30)


def supervise(command, env, link, host, messages, monitor, recheck, until, package=None):
    replacing = package is not None
    for attempt in range(len(BACKOFF)+1):
        if attempt:
            delay = BACKOFF[attempt-1]
            if time.time()+delay+60 >= until:
                return 1
            messages.write(b'Waiting for the web service to return.\n')
            messages.flush()
            time.sleep(delay)
            recheck()
        offer = driver = None
        try:
            if not replacing:
                offer = sp.Popen(command, env=env, stdin=sp.PIPE, stdout=sp.PIPE, stderr=messages)
            driver = sp.Popen(link, env=host, stdin=offer.stdout if offer else sp.PIPE,
                              stdout=messages, stderr=messages)
            if offer:
                offer.stdout.close()
            else:
                driver.stdin.write(package)
                driver.stdin.close()
                del package
            while driver.poll() is None:
                monitor()
                time.sleep(3)
            if driver.returncode != EMPTY_PIPE or replacing:
                if driver.returncode:
                    messages.write(b'Local driver exited unsuccessfully.\n')
                return driver.returncode
            # A normal offer exit signals a successful credential handoff. Fail closed on disagreement.
            if offer.wait(timeout=8) == 0:
                return 1
        finally:
            if offer and offer.stdin:
                offer.stdin.close()
            for process in (driver, offer):
                if process and process.poll() is None:
                    process.terminate()
                    try:
                        process.wait(timeout=8)
                    except sp.TimeoutExpired:
                        process.kill()
                        process.wait(timeout=8)
    return 1
