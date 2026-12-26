# @author Florent HAZARD <f.hazard@sowapps.com>
"""Run production callback code against the cached Android Browser Helper. No device or signing."""
import os
from pathlib import Path
import subprocess
import tempfile
import zipfile


ROOT = Path(__file__).resolve().parents[1]
SOURCES = ROOT / 'android/app/src/main/java/com/sowapps/sohub'
TOOLS = Path(os.environ['SOHUB_ANDROID_TOOLS']).resolve()
CACHE = TOOLS / 'cache/caches/modules-2/files-2.1'
# An immediate Handler makes the helper's posted exception observable by the calling test.
FRAMEWORK = {
    'Bundle': '''public class Bundle {
        public static final Bundle EMPTY = new Bundle();
        private final java.util.Map<String, String> values = new java.util.HashMap<>();
        public String getString(String key) { return values.get(key); }
        public void putString(String key, String value) { values.put(key, value); }
        public void putBoolean(String key, boolean value) { values.put(key, Boolean.toString(value)); }
    }''',
    'Looper': 'public class Looper { public static Looper getMainLooper() { return new Looper(); } }',
    'Handler': '''public class Handler {
        public Handler(Looper looper) {}
        public boolean post(Runnable action) { action.run(); return true; }
    }''',
}


def library(temp, module, version):
    group, name = module.split(':')
    candidates = list((CACHE / group / name / version).glob('*/' + name + '-' + version + '.aar'))
    if len(candidates) != 1:
        raise SystemExit('Expected one cached ' + module + ' ' + version + ' after the Android build.')
    target = temp / (name + '.jar')
    with zipfile.ZipFile(candidates[0]) as archive:
        target.write_bytes(archive.read('classes.jar'))
    return target


with tempfile.TemporaryDirectory() as folder:
    temp = Path(folder)
    classpath = os.pathsep.join(map(str, [
        temp, library(temp, 'com.google.androidbrowserhelper:androidbrowserhelper', '2.8.0'),
        library(temp, 'androidx.browser:browser', '1.10.0'), TOOLS / 'sdk/platforms/android-36/android.jar',
        *CACHE.glob('androidx.annotation/annotation-jvm/1.9.1/*/annotation-jvm-1.9.1.jar'),
        *CACHE.glob('org.jetbrains.kotlin/kotlin-stdlib/2.2.10/*/kotlin-stdlib-2.2.10.jar'),
    ]))
    for name, body in FRAMEWORK.items():
        (temp / (name + '.java')).write_text('package android.os; ' + body)
    subprocess.run([TOOLS / 'jdk/bin/javac', '-proc:none', '-classpath', classpath, '-d', temp, *temp.glob('*.java'),
                    SOURCES / 'LaunchState.java', SOURCES / 'LaunchCallback.java',
                    ROOT / 'tests/android/LaunchTest.java'], check=True)
    subprocess.run([TOOLS / 'jdk/bin/java', '-ea', '-classpath', classpath, 'com.sowapps.sohub.LaunchTest'], check=True)
