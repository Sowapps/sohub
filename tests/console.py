# @author Florent HAZARD <f.hazard@sowapps.com>
"""Copy with the mouse and scroll through two real nested tmux, with the real Claude client and a synthetic model.

The outer console has the settings of the development host. A pseudo-terminal plays the operator's terminal: it sends
mouse reports and receives the clipboard sequence.
"""
import base64, fcntl, importlib.util, json, os, pty, re, select, shlex, shutil, struct, subprocess as sp, sys, tempfile
import termios, threading, time, uuid
from http.server import ThreadingHTTPServer
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('terminal', ROOT/'tests/terminal.py')
terminal = importlib.util.module_from_spec(spec)
spec.loader.exec_module(terminal)
PARAGRAPH = 'Le guide des consoles commence ici ' + 'avec une phrase assez longue pour occuper plusieurs lignes ' * 4 + 'et finit là.'
COMMANDS = 'rm -rf ' + 'a' * 50 + '\n' + './' + 'b' * 60 + '.sh\necho ' + 'c' * 130
NESTED = 'def f():\n    return 1'
REPLY = '\n\n'.join(['\n'.join(f'- ligne numéro {n}' for n in range(1, 61)), PARAGRAPH, '```bash\n' + COMMANDS + '\n```', '```python\n' + NESTED + '\n```',
                       '```bash\necho premier\necho second\n```'])
OUTER = ("set -g status off\nset -g prefix None\nset -g escape-time 10\nset -g default-terminal 'xterm-256color'\n"
         "set -g history-limit 50000\nset -g mouse on\nunbind -n MouseDown3Pane\n")
COLS, ROWS = 113, 53
CHECKS = 0


def check(value, label):
    global CHECKS
    if not value:
        raise AssertionError(label)
    CHECKS += 1


class Handler(terminal.Handler):
    def do_POST(self):
        obj = json.loads(self.rfile.read(int(self.headers.get('Content-Length', 0))))
        events = [
            dict(type='message_start', message=dict(id='msg_1', type='message', role='assistant', content=[], model=obj['model'],
                 stop_reason=None, stop_sequence=None, usage=dict(input_tokens=10, output_tokens=0))),
            dict(type='content_block_start', index=0, content_block=dict(type='text', text='')),
            dict(type='content_block_delta', index=0, delta=dict(type='text_delta', text=REPLY)),
            dict(type='content_block_stop', index=0),
            dict(type='message_delta', delta=dict(stop_reason='end_turn', stop_sequence=None), usage=dict(output_tokens=4)),
            dict(type='message_stop')]
        self.send_response(200)
        self.send_header('Content-Type', 'text/event-stream')
        self.end_headers()
        for event in events:
            self.wfile.write(('event: '+event['type']+'\ndata: '+json.dumps(event)+'\n\n').encode())


class Operator:
    """The operator's terminal: a pseudo-terminal attached to the outer console."""
    def __init__(self, command, env):
        self.pid, self.fd = pty.fork()
        if self.pid == 0:
            os.execvpe(command[0], command, env)
        fcntl.ioctl(self.fd, termios.TIOCSWINSZ, struct.pack('HHHH', ROWS, COLS, 0, 0))
        self.data = b''

    def read(self, seconds):
        end = time.monotonic() + seconds
        while time.monotonic() < end:
            if select.select([self.fd], [], [], .05)[0]:
                self.data += os.read(self.fd, 65536)

    def mouse(self, code, x, y, final='M'):
        os.write(self.fd, f'\x1b[<{code};{x};{y}{final}'.encode())
        self.read(.06)

    def drag(self, start, end):
        """Select, release, and return what reached the clipboard."""
        self.data = b''
        self.mouse(0, *start)
        self.mouse(32, start[0]+1, start[1])
        self.mouse(32, *end)
        self.mouse(0, *end, final='m')
        self.read(1.5)
        found = re.findall(rb'\x1b\]52;[a-z]*;([A-Za-z0-9+/=]+)(?:\x07|\x1b\\)', self.data)
        return base64.b64decode(found[-1]).decode() if found else None


def session(fullscreen, corrected):
    with tempfile.TemporaryDirectory(prefix='sohub-test-') as name, ThreadingHTTPServer(('127.0.0.1', 0), Handler) as server:
        root = Path(name)
        work = root/'work'
        work.mkdir()
        (root/'tmp').mkdir()
        (root/'.claude').mkdir()
        (root/'.claude/.claude.json').write_text(json.dumps(dict(hasCompletedOnboarding=True, theme='dark', lastOnboardingVersion='2.1.347')))
        (root/'outer.conf').write_text(OUTER)
        threading.Thread(target=server.serve_forever, daemon=True).start()
        env = dict(HOME=name, PATH='/usr/local/bin:/usr/bin:/bin', TERM='xterm-256color', LANG='C.UTF-8', TMPDIR=name+'/tmp', TMUX_TMPDIR=name,
                   DISABLE_AUTOUPDATER='1', DISABLE_TELEMETRY='1', CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC='1',
                   HTTPS_PROXY='http://127.0.0.1:1', HTTP_PROXY='http://127.0.0.1:1', NO_PROXY='localhost,127.0.0.1',
                   CLAUDE_CONFIG_DIR=name+'/.claude', ANTHROPIC_API_KEY='local-only',
                   ANTHROPIC_BASE_URL='http://127.0.0.1:'+str(server.server_port))
        thread = str(uuid.uuid4())
        if not fullscreen:
            env['CLAUDE_CODE_DISABLE_ALTERNATE_SCREEN'] = '1'
        if corrected:
            env.update(SOHUB_CONSOLE_COPY=str(ROOT/'scripts/dev/console.py'), SOHUB_CONSOLE_THREAD=thread)
        sp.run(['git', '-c', 'init.templateDir=', 'init', '-q', str(work)], env=env, check=True, timeout=5)
        inner, outer = name+'/inner', f'{name}/tmux-{os.getuid()}/console'

        def mux(*args):
            return sp.run(['tmux', '-S', inner, *args], env=env, cwd=work, capture_output=True, text=True, timeout=5, check=True).stdout

        def lines():
            return mux('capture-pane', '-p', '-t', 'lead').split('\n')

        def until(found, label):
            end = time.monotonic() + 15
            while time.monotonic() < end:
                if found('\n'.join(lines())):
                    return
                operator.read(.1)
            raise AssertionError(label+'\n'+'\n'.join(lines())[-1500:])

        claude = [shutil.which('claude'), '--session-id', thread, '--model', 'sonnet', '--tools', '', '--strict-mcp-config', '--setting-sources', '',
                  '--settings', json.dumps(dict(tui='fullscreen'))]
        conf = str(ROOT/'scripts/dev/console.conf') if corrected else '/dev/null'
        mux('-f', conf, 'new-session', '-d', '-s', 'lead', '-x', str(COLS), '-y', str(ROWS), shlex.join(['exec', *claude]))
        operator = Operator(['tmux', '-L', 'console', '-f', name+'/outer.conf', 'new-session',
                             shlex.join(['exec', 'env', '-u', 'TMUX', '-u', 'TMUX_PANE', 'tmux', '-S', inner, 'attach-session', '-t', 'lead'])], env)
        try:
            # Only the disposable project and the synthetic local model key.
            # Slow startup can present either prompt after the first paint.
            # The first trust screen may paint before the input handler is
            # installed. Observe the same disposable prompt across two reads.
            operator.read(3)
            answered=set()
            def ready(screen):
                if 'Yes, I trust this folder' in screen and str(work) in screen:
                    if 'trust' not in answered and '❯ No, exit' in screen:
                        operator.read(.4)
                        if lines() != screen.split('\n'):
                            return False
                        answered.add('trust')
                        mux('send-keys','-t','lead','Down','Enter')
                    return False
                if 'Do you want to use this API key?' in screen:
                    if 'key' not in answered:
                        operator.read(.4)
                        if lines() != screen.split('\n'):
                            return False
                        answered.add('key')
                        mux('send-keys','-t','lead','Up','Enter')
                    return False
                return '❯' in screen and 'API key?' not in screen and 'trust this folder' not in screen.lower()
            until(ready,'startup')
            mux('send-keys', '-t', 'lead', '-l', 'Show the guide')
            operator.read(.4)
            mux('send-keys', '-t', 'lead', 'Enter')
            until(lambda s: 'echo second' in s, 'reply')
            operator.read(1)
            yield operator, lines, mux
        finally:
            os.close(operator.fd)
            for socket in (outer, inner):
                sp.run(['tmux', '-S', socket, 'kill-server'], capture_output=True, timeout=5)
            os.waitpid(operator.pid, 0)
            server.shutdown()


def row(lines, text):
    return next(i for i, line in enumerate(lines()) if text in line) + 1


def exercise(fullscreen, corrected):
    for operator, lines, mux in session(fullscreen, corrected):
        first, last = row(lines, 'Le guide des consoles'), row(lines, 'et finit là')
        copied = operator.drag((3, first), (COLS, last))
        if not corrected:
            check(copied is None, 'The reported failure is no longer reproduced: '+repr(copied))
            print('reproduced', 'fullscreen' if fullscreen else 'classic', flush=True)
            continue
        check(copied == PARAGRAPH, 'Paragraph: '+repr(copied))
        code = operator.drag((1, row(lines, 'echo premier')), (COLS, row(lines, 'echo second')))
        check(code == 'echo premier\necho second', 'Code: '+repr(code))
        commands = operator.drag((3, row(lines, 'rm -rf')), (COLS, row(lines, 'def f()') - 2))
        check(commands == COMMANDS, 'Commands: '+repr(commands))
        nested = operator.drag((1, row(lines, 'def f()')), (COLS, row(lines, 'return 1')))
        check(nested == NESTED, 'Indentation: '+repr(nested))
        items = operator.drag((3, row(lines, 'numéro 58')), (COLS, row(lines, 'numéro 60')))
        check(items == '- ligne numéro 58\n- ligne numéro 59\n- ligne numéro 60', 'List: '+repr(items))
        check(mux('display-message', '-p', '-t', 'lead', '#{pane_in_mode}').strip() == '0', 'Copy mode left open')
        def top():
            return min(int(n) for n in re.findall('ligne numéro ([0-9]+)', '\n'.join(lines())))
        before = top()
        for _ in range(16):
            operator.mouse(64, 20, 20)
        operator.read(.8)
        shown = mux('display-message', '-p', '-t', 'lead', '#{scroll_position}').strip()
        if fullscreen:
            check(top() < before, f'The wheel does not scroll: {before} {top()}')
        else:
            check(shown.isdigit() and int(shown) > 20, 'The wheel does not reach the history: '+shown)
            for _ in range(40):
                operator.mouse(65, 20, 20)
            operator.read(.5)
            check(mux('display-message', '-p', '-t', 'lead', '#{pane_in_mode}').strip() == '0', 'Still paused at the bottom')
        print('copied and scrolled', 'fullscreen' if fullscreen else 'classic', flush=True)


CASES = {'full': (True, False), 'classic': (False, False), 'full-corrected': (True, True), 'classic-corrected': (False, True)}

if __name__ == '__main__':
    if len(sys.argv) == 2:
        exercise(*CASES[sys.argv[1]])
        print(CHECKS, 'checks passed')
    else:
        # Independent sockets, homes and models. Every exit status counts.
        jobs = [sp.Popen([sys.executable, '-IBu', __file__, name]) for name in CASES]
        sys.exit(any([job.wait(timeout=90) for job in jobs]))
