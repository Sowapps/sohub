#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
# Android application of this installation. Usage: android.sh key|build|print
#   key    create the private signing key once, outside the repository
#   build  build and check the signed file for the version of the application
#   print  show the public certificate that the site must publish
# The tools (JDK, SDK, Gradle, speech library) are expected in SOHUB_ANDROID_TOOLS.
set -euo pipefail
cd -- "$(dirname -- "$0")/../.."
tools="${SOHUB_ANDROID_TOOLS:?Folder of the Android tools}"
# On the development host, never generate a replacement or fall back to a checkout copy.
managed=/opt/sowapps/data/secrets/projects/sohub/android
store="${SOHUB_ANDROID_STORE:-}"
if [[ -f /srv/forge/forge-guide.md ]]; then
    [[ ${1:-} != key ]] || { echo 'Signing keys are managed by the host.' >&2; exit 1; }
    store="${store:-$managed}"
    store="$(realpath -e -- "$store")"
    [[ "$store" == "$managed" ]] || { echo 'Use the managed signing directory.' >&2; exit 1; }
fi
: "${store:?Private folder of the signing key}"
if [[ ${1:-} == print || ${1:-} == build ]]; then
    for part in sohub.p12 password; do
        [[ -f "$store/$part" && -r "$store/$part" && ! -L "$store/$part" ]] ||
            { echo 'Signing material unavailable. Restore the original key.' >&2; exit 1; }
    done
fi
host="${SOHUB_ANDROID_HOST:-sohub.forge.sowapps.com}"
export JAVA_HOME="$tools/jdk" ANDROID_HOME="$tools/sdk" GRADLE_USER_HOME="$tools/cache" PATH="$tools/jdk/bin:$PATH"
bin="$ANDROID_HOME/build-tools/36.1.0"
case "${1:-}" in
    key)
        [[ ! -e "$store/sohub.p12" ]] || { echo 'The key already exists. Losing it would block every update.' >&2; exit 1; }
        umask 077
        mkdir -p "$store"
        openssl rand -hex 24 > "$store/password"
        "$JAVA_HOME/bin/keytool" -genkeypair -keystore "$store/sohub.p12" -storetype PKCS12 -storepass:file "$store/password" \
            -alias sohub -keyalg RSA -keysize 4096 -validity 10950 -dname 'CN=SoHub, O=Sowapps' 2> /dev/null
        echo 'Key created. Keep a copy with the backups.'
        ;;
    print)
        "$JAVA_HOME/bin/keytool" -list -v -keystore "$store/sohub.p12" -storepass:file "$store/password" -alias sohub | sed -n 's/^.*SHA256: //p'
        ;;
    build)
        version=$(sed -n "s/.*VERSION = '\(v[0-9.]*-r[0-9]*\|v[0-9.]*\)'.*/\1/p" src/Http/Web.php)
        # A later file always replaces an earlier one.
        code=$(git rev-list --count HEAD)
        "$tools/gradle/bin/gradle" --project-dir android --project-cache-dir "$tools/project-cache" --no-daemon --console=plain --quiet \
            --no-configuration-cache -PsohubCode="$code" -PsohubVersion="$version" -PsohubHost="$host" -PsohubSpeech="$tools/speech.aar" \
            -PsohubStore="$(realpath "$store/sohub.p12")" -PsohubStorePassword="$(realpath "$store/password")" "${@:2}" :app:assembleRelease :app:lintVitalRelease
        file=android/app/build/outputs/apk/release/app-release.apk
        "$bin/apksigner" verify --min-sdk-version 29 "$file"
        "$bin/zipalign" -c -P 16 4 "$file"
        echo "Built $version ($code), $(( $(stat -c %s "$file") / 1048576 )) MB, $(sha256sum "$file" | cut -c1-16)"
        ;;
    *) echo 'Usage: scripts/dev/android.sh key|build|print' >&2; exit 2 ;;
esac
