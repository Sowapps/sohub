#!/usr/bin/env bash
# @author Florent HAZARD <f.hazard@sowapps.com>
# Local dictation service of the Forge. Usage: speech.sh fetch|build|start|status|stop
# fetch downloads the public model once and checks it. No recording ever leaves this host.
set -euo pipefail
cd -P -- "$(dirname -- "$(realpath -- "${BASH_SOURCE[0]}")")/../.."
umask 077
export DOCKER_HOST="unix:///run/user/$(id -u)/docker.sock" COMPOSE_DISABLE_ENV_FILE=1
# Parakeet TDT 0.6B v3, NVIDIA, CC-BY-4.0, int8 build published by the sherpa-onnx project.
name=sherpa-onnx-nemo-parakeet-tdt-0.6b-v3-int8
digest=45894326b0394a80b928be7f80dad937e94275acd0ebbd8de356c95f4d539f9d
store="$PWD/local/forge/speech"
export SOHUB_SPEECH_MODEL="$store/$name"
compose=(docker compose --project-name sohub-speech --file docker/compose.speech.yaml)
case "${1:-}" in
    fetch)
        [[ ! -d "$SOHUB_SPEECH_MODEL" ]] || { echo 'Model already present.'; exit 0; }
        mkdir -p "$store"
        archive="$store/$name.tar.bz2"
        [[ -f "$archive" ]] || { curl -sSfL -o "$archive.part" "https://github.com/k2-fsa/sherpa-onnx/releases/download/asr-models/$name.tar.bz2" && mv "$archive.part" "$archive"; }
        sha256sum --check --status <<<"$digest  $archive" || { echo 'The archive is not the expected one.' >&2; exit 1; }
        tar -xjf "$archive" -C "$store" --no-same-owner
        # The service runs as another user and only reads.
        chmod 755 "$store" "$SOHUB_SPEECH_MODEL"
        chmod 644 "$SOHUB_SPEECH_MODEL"/*.onnx "$SOHUB_SPEECH_MODEL"/*.weights "$SOHUB_SPEECH_MODEL"/tokens.txt
        ;;
    build) "${compose[@]}" build ;;
    start) "${compose[@]}" up --detach --wait ;;
    status) "${compose[@]}" ps --all ;;
    stop) "${compose[@]}" down ;;
    *) echo 'Usage: scripts/dev/speech.sh fetch|build|start|status|stop' >&2; exit 2 ;;
esac
