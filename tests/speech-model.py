# @author Florent HAZARD <f.hazard@sowapps.com>
"""Optional, offline measurement of a local speech image with three minutes of synthetic audio."""
import os
from pathlib import Path
import re
import runpy
import subprocess
import sys
import time


RATE = 16000
PHRASES = (
    'We can meet again on Monday morning',
    'Please open the window before breakfast',
    'The last train leaves after dinner',
)


def edits(reference, heard):
    """Word errors with case and punctuation ignored."""
    row = list(range(len(heard)+1))
    for i, word in enumerate(reference, 1):
        above, row = row, [i]
        for j, other in enumerate(heard, 1):
            row.append(min(above[j]+1, row[-1]+1, above[j-1]+(word != other)))
    return row[-1]


def measure():
    service = runpy.run_path('/server.py')
    transcribe = service['transcribe']
    if 'model' in service:
        service['model']()
    errors = words = 0
    timings = []
    for part in range(18):
        length = int.from_bytes(sys.stdin.buffer.read(4), 'little')
        pcm = sys.stdin.buffer.read(length)
        if not 0 < length == len(pcm) <= RATE*2*10:
            raise ValueError('Missing synthetic audio')
        first = part % len(PHRASES)
        reference = ' '.join(PHRASES[first:]+PHRASES[:first]).lower().split()
        begin = time.monotonic()
        heard = re.findall(r'\w+',transcribe(pcm).lower())
        timings.append(time.monotonic()-begin)
        errors += edits(reference, heard)
        words += len(reference)
        seconds = (part+1)*10
        if seconds in (30,60,90,120,180):
            print(f'{seconds}s audio, {words} reference words, {errors} edits, '
                  f'{sum(timings):.2f}s inference, {max(timings):.2f}s slowest clip', flush=True)


def run():
    root = Path(__file__).resolve().parents[1]
    prepare = runpy.run_path(str(root/'tests/test_speech.py'))['prepare']
    phrases = []
    for phrase in PHRASES:
        audio = subprocess.check_output([
            'ffmpeg','-v','error','-f','lavfi','-i','flite=text='+phrase+':voice=slt',
            '-ac','1','-ar',str(RATE),'-f','s16le','-',
        ])
        phrases.append(audio)
    clips = []
    for i in range(len(phrases)):
        recording = b''.join(phrase+bytes(RATE//2) for phrase in phrases[i:]+phrases[:i])
        if len(recording) > 10*RATE*2:
            raise ValueError('Synthetic phrases do not fit in ten seconds')
        clip = prepare(recording.ljust(10*RATE*2,b'\0'))
        clips.append(len(clip).to_bytes(4,'little')+clip)
    if sys.argv[1:] == ['--prepare']:
        print('18 synthetic passages,',sum(len(clip)-4 for clip in clips)*6,'PCM bytes after preparation')
        return
    model = Path(os.environ.get('SOHUB_SPEECH_MODEL',
        root/'local/forge/speech/sherpa-onnx-nemo-parakeet-tdt-0.6b-v3-int8')).resolve(strict=True)
    if not (model/'tokens.txt').is_file():
        raise ValueError('Expected the installed speech model')
    # Run this same benchmark in the installed image. Only the public model
    # is mounted. No microphone, network, installed service or saved audio.
    subprocess.run([
        'docker','--host',f'unix:///run/user/{os.getuid()}/docker.sock','run','--rm','--pull=never',
        '--network=none','--read-only','--cap-drop=ALL','--security-opt=no-new-privileges',
        '--cpus=2','--memory=1536m','--pids-limit=64','-i',
        '--mount',f'type=bind,src={model},dst=/model,readonly',
        os.environ.get('SOHUB_SPEECH_IMAGE','sowapps/sohub-speech:dev'),
        'python','-IBc',Path(__file__).read_text(),'measure',
    ],input=b''.join(clips)*6,check=True)


if __name__ == '__main__':
    if sys.argv[1:] == ['measure']:
        measure()
    elif sys.argv[1:] in ([], ['--prepare']):
        run()
    else:
        raise SystemExit('Usage: python3 -IB tests/speech-model.py [--prepare]')
