# @author Florent HAZARD <f.hazard@sowapps.com>
"""Exercise the cached Android Browser Helper and production recovery. No device or signing."""
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
import xml.etree.ElementTree as ET
import zipfile


ROOT = Path(__file__).resolve().parents[1]
SOURCES = ROOT / 'android/app/src/main/java/com/sowapps/sohub'
TOOLS = Path(os.environ['SOHUB_ANDROID_TOOLS']).resolve()
CACHE = TOOLS / 'cache/caches/modules-2/files-2.1'
# An immediate Handler makes the helper's posted exception observable by the calling test.
FRAMEWORK = {
    'android.os.Bundle': '''public class Bundle {
        public static final Bundle EMPTY = new Bundle();
        private final java.util.Map<String, String> values = new java.util.HashMap<>();
        public String getString(String key) { return values.get(key); }
        public void putString(String key, String value) { values.put(key, value); }
        public void putBoolean(String key, boolean value) { values.put(key, Boolean.toString(value)); }
    }''',
    'android.os.Looper': 'public class Looper { public static Looper getMainLooper() { return new Looper(); } }',
    'android.os.Handler': '''public class Handler {
        public Handler(Looper looper) {}
        public boolean post(Runnable action) { action.run(); return true; }
    }''',
    'android.os.Build': '''public class Build {
        public static class VERSION { public static int SDK_INT = 29; }
    }''',
    'android.content.Context': '''public class Context {
        public final android.content.pm.PackageManager pm = new android.content.pm.PackageManager();
        public android.content.pm.PackageManager getPackageManager() { return pm; }
        public Object getSystemService(Class<?> type) { return new android.content.pm.ShortcutManager(); }
        public String getPackageName() { return "test.sohub"; }
        public String getString(int resource) { return "https://example.invalid/app/"; }
        public String getString(int resource, Object... args) { return ""; }
    }''',
    'android.content.ComponentName': '''public class ComponentName {
        public final String name;
        public ComponentName(Context context, Class<?> type) { name = type.getName(); }
    }''',
    'android.content.pm.ShortcutManager': '''public class ShortcutManager {
        public void removeDynamicShortcuts(java.util.List<String> ids) {}
    }''',
    'android.content.pm.PackageManager': '''import android.content.*;
        import java.util.*;
        public class PackageManager {
            public static final int MATCH_DEFAULT_ONLY = 65536;
            public final Set<String> declared = new HashSet<>();
            public final List<ResolveInfo> browsers = new ArrayList<>();
            public int setting, preferred;
            public void setComponentEnabledSetting(ComponentName target, int state, int flags) {
                if (!declared.contains(target.name)) throw new IllegalArgumentException(target.name);
                setting = state;
            }
            public List<ResolveInfo> queryIntentServices(Intent intent, int flags) {
                return List.of(new ResolveInfo("test.browser"));
            }
            public List<ResolveInfo> queryIntentActivities(Intent intent, int flags) { return browsers; }
            public ResolveInfo resolveActivity(Intent intent, int flags) {
                return browsers.isEmpty() || preferred < 0 ? null : browsers.get(preferred);
            }
        }''',
    'android.content.pm.ResolveInfo': '''public class ResolveInfo {
        public final ActivityInfo activityInfo = new ActivityInfo();
        public ResolveInfo(String name) { activityInfo.packageName = name; }
    }''',
    'android.content.pm.ActivityInfo': '''public class ActivityInfo {
        public String packageName;
        public boolean exported = true;
    }''',
    'android.content.Intent': '''import android.net.Uri;
        public class Intent {
            public static final String ACTION_VIEW = "view", CATEGORY_BROWSABLE = "browse", EXTRA_INITIAL_INTENTS = "extra";
            public String action, target;
            public Intent first;
            public Intent[] alternatives;
            public Uri data;
            public Intent(String action) { this.action = action; }
            public Intent(String action, Uri data) { this(action); this.data = data; }
            public Intent(Context context, Class<?> type) { target = type.getName(); }
            public Intent setAction(String name) { action = name; return this; }
            public Intent setPackage(String name) { target = name; return this; }
            public String getPackage() { return target; }
            public Intent addCategory(String category) { return this; }
            public Intent putExtra(String name, Intent[] extra) { alternatives = extra; return this; }
            public static Intent createChooser(Intent first, String title) {
                Intent chooser = new Intent("chooser");
                chooser.first = first;
                return chooser;
            }
        }''',
    'android.net.Uri': '''public record Uri(String value) {
        public static Uri parse(String value) { return new Uri(value); }
    }''',
    'android.view.View': '''public class View {
        public static final int GONE = 8;
        public interface OnClickListener { void onClick(View view); }
        private OnClickListener listener;
        public void setOnClickListener(OnClickListener listener) { this.listener = listener; }
        public void click() { if (listener != null) listener.onClick(this); }
        public void setVisibility(int visibility) {}
    }''',
    'android.widget.TextView': '''public class TextView extends android.view.View {
        public void setText(Object text) {}
    }''',
    'android.widget.Button': 'public class Button extends TextView {}',
    'android.app.Activity': '''import android.content.*;
        public class Activity extends Context {
            public final android.widget.Button action = new android.widget.Button();
            public final java.util.List<Intent> opened = new java.util.ArrayList<>();
            public boolean refuse;
            public boolean finished;
            public void finish() { finished = true; }
            public boolean isFinishing() { return finished; }
            public boolean isDestroyed() { return false; }
            public void setContentView(int layout) {}
            public android.widget.Button findViewById(int id) { return action; }
            public void startActivity(Intent intent) {
                if (refuse) throw new IllegalStateException();
                opened.add(intent);
            }
        }''',
    'com.sowapps.sohub.BuildConfig': 'class BuildConfig { static final String VERSION_NAME = "test"; }',
    'com.sowapps.sohub.R': '''class R {
        static class layout { static int recovery; }
        static class id { static int recovery_title, recovery_version, recovery_action, recovery_detail; }
        static class string {
            static int failure_provider, failure_connection, failure_preparation, failure_timeout, failure_returned,
                failure_navigation, failure_browser, failure_refused, failure_launch, failure_share, recovery_title,
                recovery_detail, recovery_version, launch_url, missing_action, missing_title, missing_detail;
        }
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
    # The recovery policy depends on the ordering in the installed helper.
    code = subprocess.check_output([TOOLS / 'jdk/bin/javap', '-classpath', classpath, '-p', '-c',
                                    'com.google.androidbrowserhelper.trusted.LauncherActivity'], text=True)
    launch = code.split('protected void launchTwa();', 1)[1].split('\n\n', 1)[0]
    assert launch.index('TwaLauncher.launch:') < launch.index('ManageDataLauncherActivity.addSiteSettingsShortcut:')
    for path, body in FRAMEWORK.items():
        package, name = path.rsplit('.', 1)
        (temp / (name + '.java')).write_text('package ' + package + '; ' + body)
    subprocess.run([TOOLS / 'jdk/bin/javac', '-proc:none', '-classpath', classpath, '-d', temp, *temp.glob('*.java'),
                    SOURCES / 'LaunchState.java', SOURCES / 'LaunchCallback.java', SOURCES / 'LaunchRecovery.java',
                    ROOT / 'tests/android/LaunchTest.java', ROOT / 'tests/android/DispatchTest.java'], check=True)
    java = [TOOLS / 'jdk/bin/java', '-ea', '-classpath', classpath]
    subprocess.run([*java, 'com.sowapps.sohub.LaunchTest'], check=True)
    android = '{http://schemas.android.com/apk/res/android}'
    manifest = ET.parse(ROOT / 'android/app/src/main/AndroidManifest.xml')
    declared = {item.attrib[android + 'name']: item for item in manifest.findall('application/activity')}
    entry = declared['.LaunchActivity']
    routes = {route.find('action').get(android+'name'): route for route in entry.findall('intent-filter')}
    assert routes['android.intent.action.MAIN'].find('category').get(android+'name') == 'android.intent.category.LAUNCHER'
    links = routes['android.intent.action.VIEW']
    assert links.get(android+'autoVerify') == 'true'
    assert [item.attrib for item in links.findall('data')] == [{
        android+'scheme': 'https', android+'host': '${host}', android+'pathPrefix': '/app/'}]
    metadata = {item.get(android+'name'): item for item in entry.findall('meta-data')}
    assert metadata['android.support.customtabs.trusted.DEFAULT_URL'].get(android+'value') == '@string/launch_url'
    assert metadata['android.support.customtabs.trusted.METADATA_SHARE_TARGET'].get(android+'resource') == '@string/share_target'
    for action in ('SEND', 'SEND_MULTIPLE'):
        route = routes['android.intent.action.'+action]
        assert route.find('category').get(android+'name') == 'android.intent.category.DEFAULT'
        assert [node.get(android+'mimeType') for node in route.findall('data')] == ['*/*']
    assert not any(key.endswith('ADDITIONAL_TRUSTED_ORIGINS') for key in metadata)
    build = (ROOT / 'android/app/build.gradle').read_text().replace(
        "' + value('sohubHost') + '", "${value('sohubHost')}")
    assert "manifestPlaceholders = [host: value('sohubHost')]" in build
    declarations = re.split(r'(?m)^\s*(?:buildConfigField|resValue) ', build)
    host = "https://${value('sohubHost')}"
    for key, path in (('ORIGIN', ''), ('launch_url', '/app/'), ('asset_statements', ''), ('share_target', '/app/share')):
        field, = [part for part in declarations if "'"+key+"'" in part]
        assert host+path in field and field.count('https://') == 1, key
    # The helper reads streams independently of EXTRA_TEXT and maps them
    # through the manifest resource. Verify the complete multipart contract.
    helper = subprocess.check_output([TOOLS / 'jdk/bin/javap', '-classpath', classpath, '-c',
                                      'com.google.androidbrowserhelper.trusted.SharingUtils'], text=True)
    assert 'getParcelableExtra:' in helper and 'getParcelableArrayListExtra:' in helper
    assert 'android.intent.extra.STREAM' in helper and 'android.intent.extra.TEXT' in helper
    assert 'SharingUtils.parseShareTargetJson:' in code and 'TrustedWebActivityIntentBuilder.setShareParams:' in code
    source = field.split("'share_target', ",1)[1].split('}}',1)[0]+'}}'
    target = json.loads(re.sub(r"'\s*\+\s*'", '', source.strip("'")).replace(r'\\"','"').replace(host,''))
    assert target == json.loads((ROOT/'web/manifest.webmanifest').read_text())['share_target']
    assert target['method']=='POST' and target['enctype']=='multipart/form-data'
    assert target['params']['files']==[{'name':'files','accept':['*/*']}]
    subprocess.run([*java, 'com.sowapps.sohub.DispatchTest', *declared], check=True)
    settings = declared['com.google.androidbrowserhelper.trusted.ManageDataLauncherActivity']
    assert settings.get(android + 'exported') == settings.get(android + 'enabled') == 'false'
    assert settings.find('intent-filter') is None
    assert any(item.get(android + 'name') == 'android.support.customtabs.trusted.MANAGE_SPACE_URL'
               and item.get(android + 'value') == '@string/launch_url' for item in settings.findall('meta-data'))
