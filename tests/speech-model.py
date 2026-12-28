# @author Florent HAZARD <f.hazard@sowapps.com>
"""Optional, offline measurement of a local speech image with bounded test samples."""
import base64
import json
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


def stream():
    service = runpy.run_path('/server.py')
    service['model']()
    print('ready', flush=True)
    for line in sys.stdin.buffer:
        pcm = base64.b64decode(line.strip(), validate=True)
        if not 0 < len(pcm) <= 16*RATE*2:
            raise ValueError('Unexpected live window')
        print(json.dumps(service['transcribe'](pcm)), flush=True)


def live(command, sample, language='en'):
    # The browser and model each have a single private pipe. Feed only the
    # known test sample. The editor sends its actual recognition windows.
    with subprocess.Popen(command, stdin=subprocess.PIPE, stdout=subprocess.PIPE) as model:
        if model.stdout.readline().strip() != b'ready':
            raise RuntimeError('Model unavailable')
        if language == 'fr':
            # Compare to isolated recognition, not to a human transcript.
            model.stdin.write(base64.b64encode(sample)+b'\n')
            model.stdin.flush()
            isolated = re.findall(r'\w+',json.loads(model.stdout.readline()).lower())
            if not isolated:
                raise RuntimeError('Empty reference')
        else:
            isolated = ' '.join(PHRASES).lower().split()
        with subprocess.Popen(['node', Path(__file__).with_name('speech-live.cjs')],
                              stdin=subprocess.PIPE,stdout=subprocess.PIPE) as browser:
            browser.stdin.write(base64.b64encode(sample)+b'\n')
            browser.stdin.flush()
            for line in browser.stdout:
                if line.startswith(b'{'):
                    result = json.loads(line)
                    words = re.findall(r'\w+',result.pop('text').lower())
                    reference = isolated*(result['seconds']*RATE*2//len(sample))
                    result.update(language=language, words=len(words), reference=len(reference), edits=edits(reference,words))
                    print(json.dumps(result),flush=True)
                    continue
                model.stdin.write(line)
                model.stdin.flush()
                answer=model.stdout.readline()
                if not answer:
                    raise RuntimeError('Missing recognition')
                browser.stdin.write(answer)
                browser.stdin.flush()
            if browser.wait():
                raise RuntimeError('Browser failed')
        model.stdin.close()
        if model.wait():
            raise RuntimeError('Model failed')


def synthetic(root):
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
    return phrases, clips


def run():
    root = Path(__file__).resolve().parents[1]
    if sys.argv[1:] != ['--live-fr']:
        phrases, clips = synthetic(root)
    if sys.argv[1:] == ['--prepare']:
        print('18 synthetic passages,',sum(len(clip)-4 for clip in clips)*6,'PCM bytes after preparation')
        return
    model = Path(os.environ.get('SOHUB_SPEECH_MODEL',
        root/'local/forge/speech/sherpa-onnx-nemo-parakeet-tdt-0.6b-v3-int8')).resolve(strict=True)
    if not (model/'tokens.txt').is_file():
        raise ValueError('Expected the installed speech model')
    # Run this same benchmark in the installed image. Only the public model
    # is mounted. No microphone, network, installed service or saved audio.
    command = [
        'docker','--host',f'unix:///run/user/{os.getuid()}/docker.sock','run','--rm','--pull=never',
        '--network=none','--read-only','--cap-drop=ALL','--security-opt=no-new-privileges',
        '--cpus=2','--memory=1536m','--pids-limit=64','-i',
        '--mount',f'type=bind,src={model},dst=/model,readonly',
        os.environ.get('SOHUB_SPEECH_IMAGE','sowapps/sohub-speech:dev'),
        'python','-IBc',Path(__file__).read_text(),
    ]
    if sys.argv[1:] == ['--live-fr']:
        source = model/'test_wavs/fr.wav'
        if not source.is_file() or source.resolve().parent != model/'test_wavs':
            raise ValueError('Missing French model fixture')
        sample = subprocess.check_output([
            'ffmpeg','-v','error','-i',str(source),'-ac','1','-ar',str(RATE),'-f','s16le','-',
        ])
        if not 4*RATE*2 <= len(sample) <= 5*RATE*2:
            raise ValueError('Expected the five-second French model fixture')
        live(command+['stream'], sample.ljust(5*RATE*2,b'\0'), 'fr')
    elif sys.argv[1:] == ['--live']:
        sample = b''.join(phrase+bytes(RATE//2) for phrase in phrases)
        live(command+['stream'], sample.ljust(10*RATE*2,b'\0'))
    else:
        subprocess.run(command+['measure'],input=b''.join(clips)*6,check=True)


if __name__ == '__main__':
    if sys.argv[1:] == ['measure']:
        measure()
    elif sys.argv[1:] == ['stream']:
        stream()
    elif sys.argv[1:] in ([], ['--prepare'], ['--live'], ['--live-fr']):
        run()
    else:
        raise SystemExit('Usage: python3 -IB tests/speech-model.py [--prepare|--live|--live-fr]')
