# @author Florent HAZARD <f.hazard@sowapps.com>
"""Check the real browser PCM preparation with synthetic sound and no microphone."""
from math import pi, sin, sqrt
from pathlib import Path
import importlib.util
import random
import runpy
import socket
import struct
import subprocess
import unittest
from unittest.mock import patch

RATE = 16000
EDITOR = Path(__file__).resolve().parents[1] / 'web/dictation.js'
PAD = bytes(2 * 5600)
QUIET = bytes(2 * RATE * 4)


def prepare(raw):
    """Run the same PCM16 transformation as the editor, without a DOM or a model."""
    program = """
const fs = require('node:fs'), vm = require('node:vm');
const context = {document: {querySelector: () => null}};
vm.runInNewContext(fs.readFileSync(process.argv[1],'utf8'),context);
const raw = fs.readFileSync(0);
const original = Buffer.from(raw);
const pcm = new Int16Array(raw.buffer,raw.byteOffset,raw.byteLength/2);
const result = context.dictationAudio(pcm,16000);
if (!raw.equals(original)) throw new Error('Changed the recording');
process.stdout.write(Buffer.from(result.buffer,result.byteOffset,result.byteLength));
"""
    return subprocess.check_output(['node', '-e', program, str(EDITOR)], input=raw)


def probe(transcribe):
    """Optional real model observation. The caller supplies a local PCM16 bytes -> text adapter."""
    sample = subprocess.check_output([
        'ffmpeg', '-v', 'error', '-f', 'lavfi', '-i',
        'flite=text=We can meet again on Monday morning:voice=slt',
        '-ac', '1', '-ar', str(RATE), '-f', 's16le', '-',
    ])
    baseline = prepare(sample)
    padded = sample + QUIET + QUIET
    assert prepare(padded) == prepare(sample + PAD)
    results = {
        'silence': transcribe(QUIET),
        'phrase': transcribe(baseline),
        'long_pause_original': transcribe(padded),
        'long_pause_prepared': transcribe(prepare(padded)),
    }
    print(results)
    if results['silence'].strip() or not results['phrase'].strip():
        raise AssertionError('Expected silence and a nonempty phrase')
    return results


class Speech(unittest.TestCase):
    def test_dictation_edits(self):
        subprocess.run(['node',Path(__file__).with_name('dictation-edits.cjs')],check=True)

    def test_isolated_ending(self):
        cases = runpy.run_path(str(Path(__file__).with_name('speech-model.py')))['tail_cases']
        phrase = struct.pack('<h',12345)*RATE
        samples = {(spoken,wet):pcm for spoken,wet,pcm in cases(phrase)}
        self.assertEqual(len(samples),4)
        self.assertEqual(len(set(samples.values())),4)
        for wet in (False,True):
            dry = samples[False,wet]
            thanks = samples[True,wet]
            self.assertEqual(dry[:2*RATE],thanks[:2*RATE])
            self.assertGreater(len(prepare(thanks)),len(prepare(dry)))
            self.assertTrue(any(prepare(thanks)[2*RATE+RATE//2:]))

    def test_microphone_batches(self):
        program = """
const fs = require('node:fs'), vm = require('node:vm'), assert = require('node:assert/strict');
let Recorder, heard = 0;
const context = {AudioWorkletProcessor:class {port={}}, registerProcessor:(_,processor) => { Recorder = processor; }};
vm.runInNewContext(fs.readFileSync(process.argv[1],'utf8'),context);
const node = new Recorder();
node.port.postMessage = batch=>{
    assert.equal(batch.length,1024);
    for (const sample of batch) assert.equal(sample,heard++);
};
// Change block size mid-batch after a minute and a half, then run to three minutes.
const half = 90*16000;
for (let at=0; at<2*half;) {
    const size = at < half ? 128 : Math.min(1536,2*half-at);
    const data = Float32Array.from({length:size},(_,i) => at+i);
    assert(node.process([[data]]));
    at += size;
}
assert.equal(heard,Math.floor(2*half/1024)*1024);
assert.equal(node.size,2*half-heard);
for (let i=0; i<node.size; i++) assert.equal(node.held[i],heard+i);
node.port.postMessage = message=>assert.equal(message.erased,7);
node.port.onmessage({data:{erase:7}});
assert.equal(node.size,0);
node.port.postMessage = batch=>assert(batch.every(value=>value===42));
node.process([[new Float32Array(1024).fill(42)]]);
"""
        subprocess.run(['node', '-e', program, str(EDITOR.with_name('recorder.js'))], check=True)

    def test_silence(self):
        for block in (QUIET, struct.pack('<hh', -8, 8) * RATE):
            self.assertEqual(prepare(block), b'')

    def test_quiet_end_and_internal_pause(self):
        # Even a single quiet sample keeps the entire gap before it.
        first, last = struct.pack('<h', 3000), struct.pack('<h', -9)
        phrase = first + QUIET + last
        self.assertEqual(prepare(QUIET + phrase + QUIET), PAD + phrase + PAD)
        self.assertEqual(prepare(phrase + PAD), phrase + PAD)
        self.assertEqual(prepare(phrase), phrase)

    def test_sustained_hiss(self):
        rng = random.Random(42)
        hiss = b''.join(struct.pack('<h',rng.randint(-32,32)) for _ in range(2*RATE))
        voice = struct.pack('<h',3000)*RATE
        # A long noisy pause on both sides and between several phrases.
        margin = len(PAD)
        inner = hiss[:margin]+hiss[-margin:]
        self.assertEqual(prepare(hiss), b'')
        self.assertEqual(prepare(hiss+voice+hiss+voice+hiss+voice+hiss),
                         hiss[-margin:]+voice+inner+voice+inner+voice+hiss[:margin])
        # Appending background noise should not change an already settled preview.
        self.assertEqual(prepare(voice+hiss),prepare(voice+hiss+hiss[:150]))
        self.assertEqual(prepare(voice+hiss[:RATE//2]+voice),voice+hiss[:RATE//2]+voice)

    def test_quiet_speech_and_louder_noise(self):
        voice = struct.pack('<h',3000)*RATE
        # Low pitch, loud alternating samples, one isolated peak. None of
        # these meet all three requirements for a sustained noisy pause.
        for ending in (b''.join(struct.pack('<h',round(25*sin(2*pi*230*i/RATE))) for i in range(RATE)),
                       struct.pack('<hh',-50,50)*(RATE//2),
                       struct.pack('<hh',-25,25)*(RATE//2-1)+struct.pack('<hh',97,25)):
            self.assertEqual(prepare(voice+ending),voice+ending)

    def test_word_counts(self):
        compare = runpy.run_path(str(Path(__file__).with_name('speech-model.py')))['differences']
        self.assertEqual(compare(['la','porte'],['la','route','now']),
                         dict(edits=2,substitutions=1,added=1,missing=0))
        self.assertEqual(compare(['la','porte','now'],['la','porte']),
                         dict(edits=1,substitutions=0,added=0,missing=1))
        self.assertEqual(compare([],['hello']),dict(edits=1,substitutions=0,added=1,missing=0))

    def test_whole_clip_level(self):
        # Both supported recognizers reject a whole-clip RMS below .0015.
        # Long silence used to push a previously audible passage under that floor.
        tone = b''.join(struct.pack('<h', round(116*sin(2*pi*230*i/RATE))) for i in range(RATE))
        padded = QUIET + tone + QUIET

        def level(raw):
            return sqrt(sum(v*v for v, in struct.iter_unpack('<h', raw)) / (len(raw)//2)) / 32768

        self.assertGreater(level(tone), .0015)
        self.assertLess(level(padded), .0015)
        self.assertGreater(level(prepare(padded)), .0015)


class SpeechAccess(unittest.TestCase):
    """Run the HTTP adapter over a socket pair without a listener or a model."""

    @classmethod
    def setUpClass(cls):
        path = EDITOR.parents[1] / 'docker/speech/server.py'
        spec = importlib.util.spec_from_file_location('speech', path)
        cls.server = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(cls.server)

    def request(self, peer, *, ready=False, mime='application/octet-stream'):
        start = 'GET /ready' if ready else 'POST /text'
        headers = (f'{start} HTTP/1.0\r\nHost: speech\r\nX-Forwarded-For: 192.0.2.1\r\n'
                   f'Content-Type: {mime}\r\nContent-Length: 2\r\n\r\n')
        left, right = socket.socketpair()
        with left, right:
            right.sendall(headers.encode() + b'\x08\x00')
            self.server.Handler(left, (peer, 1234), None)
            left.shutdown(socket.SHUT_WR)
            with right.makefile('rb') as answer:
                status = int(answer.readline().split()[1])
                return status, answer.read().partition(b'\r\n\r\n')[2]

    def test_service_boundary(self):
        app = '192.0.2.1'
        with patch.object(socket, 'gethostbyname_ex', return_value=('sohub', [], [app])) as resolve, \
                patch.object(self.server, 'transcribe', return_value='bonjour') as model:
            self.assertEqual(self.request('127.0.0.1', ready=True), (204,b''))
            self.assertEqual(self.request(app, ready=True), (204,b''))
            self.assertEqual(self.request(app), (200,b'{"text": "bonjour"}'))
            model.assert_called_once_with(b'\x08\x00')
            self.assertEqual(self.request(app, mime='text/plain'), (400,b''))
            for peer in ('127.0.0.1','192.0.2.2'):
                self.assertEqual(self.request(peer), (403,b''))
            self.assertEqual(self.request('192.0.2.2', ready=True), (403,b''))
            resolve.return_value = ('sohub', [], [app,'192.0.2.2'])
            self.assertEqual(self.request(app), (403,b''))
            resolve.side_effect = socket.gaierror()
            self.assertEqual(self.request(app), (403,b''))
            model.assert_called_once()


if __name__ == '__main__':
    unittest.main()
