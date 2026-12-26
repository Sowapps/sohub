# @author Florent HAZARD <f.hazard@sowapps.com>
"""Check the real browser PCM preparation with synthetic sound and no microphone."""
from math import pi, sin, sqrt
from pathlib import Path
import struct
import subprocess
import unittest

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
const pcm = new Int16Array(raw.buffer,raw.byteOffset,raw.byteLength/2);
const result = context.dictationAudio(pcm,16000);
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


if __name__ == '__main__':
    unittest.main()
