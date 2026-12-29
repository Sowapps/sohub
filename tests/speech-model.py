# @author Florent HAZARD <f.hazard@sowapps.com>
"""Optional, offline measurement of a local speech image with bounded test samples."""
from array import array
import base64
import json
import os
from pathlib import Path
import random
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


def differences(reference, heard):
    """Word edits. For ties prefer fewer missing or extra words."""
    row = [(j,j,0) for j in range(len(heard)+1)]
    for i, word in enumerate(reference, 1):
        above, row = row, [(i,0,i)]
        for j, other in enumerate(heard, 1):
            count, added, missing = above[j-1]
            drop, a, m = above[j]
            insert, b, n = row[-1]
            row.append(min((count+(word != other),added,missing),
                           (drop+1,a,m+1), (insert+1,b+1,n)))
    count, added, missing = row[-1]
    return dict(edits=count, substitutions=count-added-missing, added=added, missing=missing)


def edits(reference, heard):
    return differences(reference, heard)['edits']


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


def fixture(model, language):
    source = model/f'test_wavs/{language}.wav'
    if not source.is_file() or source.resolve().parent != model/'test_wavs':
        raise ValueError('Missing model fixture')
    sample = subprocess.check_output([
        'ffmpeg','-v','error','-i',str(source),'-ac','1','-ar',str(RATE),'-f','s16le','-',
    ])
    if not 3*RATE*2 <= len(sample) <= 5*RATE*2:
        raise ValueError('Unexpected fixture duration')
    return sample


def pauses(command, root, french, english):
    """Compare the same model on the isolated phrases and their noisy variants."""
    prepare = runpy.run_path(str(root/'tests/test_speech.py'))['prepare']
    if sys.byteorder != 'little':
        raise RuntimeError('Expected little endian PCM16')
    soft = array('h',(round(x/50) for x in array('h',french))).tobytes()
    rng = random.Random(42)
    hiss = array('h',(rng.randint(-32,32) for _ in range(8*RATE))).tobytes()
    with subprocess.Popen(command, stdin=subprocess.PIPE, stdout=subprocess.PIPE) as model:
        if model.stdout.readline().strip() != b'ready':
            raise RuntimeError('Model unavailable')

        def words(pcm):
            if not pcm:
                return []
            model.stdin.write(base64.b64encode(pcm)+b'\n')
            model.stdin.flush()
            return re.findall(r'\w+',json.loads(model.stdout.readline()).lower())

        fr, en = words(french), words(english)
        if not fr or not en:
            raise RuntimeError('Empty reference')
        changed = []
        for case, raw, expected in (
            ('silence',bytes(len(hiss)),[]),
            ('hiss',hiss,[]),
            ('fr-tail',french+hiss,fr),
            ('fr-soft-tail',soft+hiss,fr),
            ('fr-fr-250ms',french+hiss[:RATE//2]+french,fr+fr),
            ('fr-fr-5s',french+hiss[:10*RATE]+french,fr+fr),
            ('fr-en-250ms',french+hiss[:RATE//2]+english,fr+en),
            ('fr-en-5s',french+hiss[:10*RATE]+english,fr+en),
        ):
            clean = prepare(raw)
            before = differences(expected,words(raw))
            after = differences(expected,words(clean)) if clean != raw else before
            print(json.dumps(dict(case=case, reference=len(expected), raw=before, prepared=after,
                                  submittedMs=round(1000*len(clean)/(2*RATE)))),flush=True)
            if after['edits']:
                changed.append(case)
        model.stdin.close()
        if model.wait():
            raise RuntimeError('Model failed')
        if changed:
            raise AssertionError('Check against isolated phrases: '+', '.join(changed))


def tail_cases(french):
    """Same public phrase with or without a spoken English ending, dry and reverberant."""
    thanks = subprocess.check_output([
        'ffmpeg','-v','error','-f','lavfi','-i','flite=text=Thank you:voice=slt',
        '-ac','1','-ar',str(RATE),'-f','s16le','-',
    ])
    if sys.byteorder != 'little' or not 0 < len(thanks) <= 3*2*RATE:
        raise ValueError('Expected short PCM16 ending')
    for spoken in (False,True):
        clip = french + bytes(RATE//2) + (thanks if spoken else bytes(len(thanks))) + bytes(4*RATE)
        # Fixed decaying early reflections and tail. Keep the direct level
        # identical and reserve headroom for every reflection.
        original = array('h',(round(x*.5) for x in array('h',clip)))
        wet = array('h',original)
        for ms, gain in ((29,.32),(57,.24),(93,.16),(153,.10),(247,.07),(391,.04),(627,.02)):
            delay = ms*RATE//1000
            for i in range(delay,len(wet)):
                wet[i] += round(gain*original[i-delay])
        yield spoken, False, original.tobytes()
        yield spoken, True, wet.tobytes()


def tail(command, root, french):
    prepare = runpy.run_path(str(root/'tests/test_speech.py'))['prepare']
    with subprocess.Popen(command, stdin=subprocess.PIPE, stdout=subprocess.PIPE) as model:
        if model.stdout.readline().strip() != b'ready':
            raise RuntimeError('Model unavailable')
        for spoken, reverb, clip in tail_cases(french):
            for stage, pcm in (('raw',clip), ('prepared',prepare(clip))):
                model.stdin.write(base64.b64encode(pcm)+b'\n')
                model.stdin.flush()
                text = json.loads(model.stdout.readline())
                found = re.findall(r'\w+',text.lower())[-2:] == ['thank','you']
                print(json.dumps(dict(spoken=spoken, reverb=reverb, stage=stage, heard=text,
                                      thank_you=found, matches=found==spoken),ensure_ascii=False),flush=True)
        model.stdin.close()
        if model.wait():
            raise RuntimeError('Model failed')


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
    if sys.argv[1:] not in (['--live-fr'], ['--pauses'], ['--tail']):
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
    if sys.argv[1:] in (['--live-fr'], ['--pauses'], ['--tail']):
        sample = fixture(model,'fr')
        if sys.argv[1:] == ['--tail']:
            return tail(command+['stream'],root,sample)
        if not 4*RATE*2 <= len(sample) <= 5*RATE*2:
            raise ValueError('Expected the five-second French model fixture')
        if sys.argv[1:] == ['--pauses']:
            return pauses(command+['stream'],root,sample.ljust(5*RATE*2,b'\0'),fixture(model,'en'))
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
    elif sys.argv[1:] in ([], ['--prepare'], ['--live'], ['--live-fr'], ['--pauses'], ['--tail']):
        run()
    else:
        raise SystemExit('Usage: python3 -IB tests/speech-model.py [--prepare|--live|--live-fr|--pauses|--tail]')
