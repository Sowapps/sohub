# @author Florent HAZARD <f.hazard@sowapps.com>
"""Check inward dependencies of the protected SoHub boundaries."""
from pathlib import Path
import re

ROOT = Path(__file__).resolve().parents[1] / 'src'
CORE = re.compile(r'\\(?:Infrastructure|Http|Link)\\|\b(?:PDO|Redis|Tmux\w*|Codex|Claude)\b', re.I)
SESSION = re.compile(r'\b(?:Tmux\w*|AgentClient|ChannelPrompt|NativeTranscript|Https\w+|SessionReply|Codex|Claude)\b', re.I)
WEB = re.compile(r'\b(?:WebPush|Realtime|TerminalImage|LocalEnrollment|LocalAgents)\b')
PROTECTED = ('MachineLink LocalDelivery HostSession LocalPublisher IncomingMessageReader PeerNotices PeerReadiness SubmissionRequest GuardedPrompt '
             'DeliveryReadiness DeliveryEvidence DeliveryTransport PublisherSession SessionPublisher SessionBinding BatchPrompt '
             'CancelChannel CancelTarget ResumeTarget ContextTarget Cancellation DraftChannel DraftTarget SteeringStatus SavedCaptureReader '
             'PermissionChannel PermissionTarget PermissionRelay DocumentReader IncomingAttachments').split()


def check():
    for pattern, bad, good in [(CORE, r'use Sowapps\SoHub\Infrastructure\Services;', 'interface ImageStorage'),
                               (SESSION, 'new TmuxEditor()', 'SessionBinding $binding'),
                               (SESSION, "case 'claude':", 'SessionPublisher $publisher'),
                               (WEB, 'new WebPush()', 'ImageGateway $gateway')]:
        if not pattern.search(bad) or pattern.search(good):
            raise RuntimeError('Invalid dependency rule')
    rules = [(path, CORE) for folder in ('Application', 'Protocol') for path in (ROOT / folder).rglob('*.php')]
    rules += [(ROOT / 'Link' / (name + '.php'), SESSION) for name in PROTECTED]
    rules += [(ROOT / 'Http' / (name + '.php'), WEB) for name in ('Api', 'Web')]
    failures = []
    for path, pattern in rules:
        for i, line in enumerate(path.read_text().splitlines(), 1):
            if line.lstrip().startswith(('//', '/*', '*')):
                continue
            if match := pattern.search(line):
                failures.append(f'{path.relative_to(ROOT)}:{i} depends on {match[0]}')
    if failures:
        raise SystemExit('\n'.join(failures))
    print(len(rules), 'protected files checked, including forbidden dependency examples.')


if __name__ == '__main__':
    check()
