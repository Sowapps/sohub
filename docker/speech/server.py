# @author Florent HAZARD <f.hazard@sowapps.com>
"""Turn a short recording into text. Nothing is written, kept or logged. One recording at a time."""
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
import os
from pathlib import Path
import sys
import threading

import numpy as np
import sherpa_onnx

RATE = 16000
LIMIT = RATE*2*62
folder = Path(os.environ.get('SPEECH_MODEL', '/model'))
recognizer = sherpa_onnx.OfflineRecognizer.from_transducer(
    encoder=str(folder/'encoder.int8.onnx'), decoder=str(folder/'decoder.int8.onnx'), joiner=str(folder/'joiner.int8.onnx'),
    tokens=str(folder/'tokens.txt'), num_threads=2, model_type='nemo_transducer')
turn = threading.Lock()


def transcribe(raw):
    samples = np.frombuffer(raw, '<i2').astype(np.float32)/32768
    # Silence has no words. The model would sometimes invent some.
    if samples.size < RATE//4 or float(np.sqrt(np.mean(samples**2))) < .0015:
        return ''
    stream = recognizer.create_stream()
    stream.accept_waveform(RATE, samples)
    recognizer.decode_stream(stream)
    return stream.result.text.strip()


class Handler(BaseHTTPRequestHandler):
    timeout = 20

    def log_message(self, *_):
        pass

    def reply(self, status, body=b''):
        self.send_response(status)
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        self.reply(204 if self.path == '/ready' else 404)

    def do_POST(self):
        size = self.headers.get('Content-Length', '')
        if self.path != '/text' or not size.isdigit() or not 0 < int(size) <= LIMIT or int(size) % 2:
            return self.reply(400)
        raw = self.rfile.read(int(size))
        if len(raw) != int(size):
            return self.reply(400)
        if not turn.acquire(timeout=8):
            return self.reply(503)
        try:
            text = transcribe(raw)
        except Exception as error:
            print(type(error).__name__, file=sys.stderr, flush=True)
            return self.reply(500)
        finally:
            turn.release()
        self.reply(200, json.dumps({'text': text}, ensure_ascii=False).encode())


if __name__ == '__main__':
    transcribe(bytes(RATE*2))
    print('Ready', flush=True)
    ThreadingHTTPServer(('0.0.0.0', 8080), Handler).serve_forever()
