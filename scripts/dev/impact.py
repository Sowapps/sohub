# @author Florent HAZARD <f.hazard@sowapps.com>
"""Trace a reviewed change set to the behavior exercised by each test group."""
import hashlib
import re
import subprocess as sp

# A dependency points from changed behavior to affected consumers. A caller of
# a stable service exercises its own boundary without changing that service.
CONSUMERS = {
    'feature-index': {'assistant-content','message-lifetime'},
    'work-client': {'session-client','lot-progress'},
    'account-page': {'assistant-consent'},
    'spoken-input': {'shared-screen'},
    'session-storage': {'session-controls','recovery'},
    'session-link': {'session-controls','draft'},
    'session-controls': {'session-screen','assistant-rights'},
    'lot-progress': {'message-lifetime','session-screen','session-client'},
    'assistant-content': {'assistant-rights','session-client'},
    'shared-screen': {'assistant-consent','message-recovery','session-screen'},
    'message-storage': {'message-lifetime','recovery'},
    'message-lifetime': {'assistant-chat','message-recovery'},
    'assistant-storage': {'assistant-rights','recovery'},
    'assistant-rights': {'assistant-chat','assistant-consent'},
    'assistant-chat': {'assistant-callback'},
    'assistant-consent': {'assistant-transport'},
    'assistant-callback': {'assistant-transport'},
    'supervision': {'supervisor-storage'},
}
CHECKS = {
    'browser-fixtures': {'feature-api','work-client','spoken-input','account-page','message-phone','session-phone'},
    'feature-index': {'feature-api','session-ports'},
    'work-client': {'work-client'},
    'account-page': {'account-page'},
    'spoken-input': {'spoken-input','version-check'},
    'session-storage': {'session-api'}, 'session-controls': {'session-api'},
    'session-link': {'session-ports'}, 'session-screen': {'session-phone'},
    'lot-progress': {'message-receipts'}, 'session-client': {'session-mcp'},
    'assistant-content': {'foxie-api'}, 'shared-screen': {'session-phone'},
    'message-storage': {'message-receipts'}, 'message-lifetime': {'message-receipts'},
    'message-recovery': {'message-phone'},
    'assistant-storage': {'foxie-api'}, 'assistant-rights': {'foxie-api'},
    'assistant-chat': {'foxie-api'}, 'assistant-consent': {'foxie-api'},
    'assistant-callback': {'foxie-api'}, 'assistant-transport': {'foxie-services'},
    'recovery': {'restore'}, 'supervision': {'supervisor-unit'},
    'supervisor-storage': {'supervisor-integration'}, 'draft': {'terminal-draft'},
    'release-version': {'version-check'},
}
CATEGORIES = {
    'feature-api': 'functional', 'work-client': 'functional',
    'account-page': 'functional', 'spoken-input': 'functional',
    'session-api': 'functional', 'session-phone': 'functional',
    'session-ports': 'integration', 'session-mcp': 'integration',
    'message-receipts': 'functional', 'message-phone': 'functional',
    'supervisor-unit': 'unit',
    'supervisor-integration': 'integration', 'foxie-services': 'integration',
    'manifest': 'integration', 'version-check': 'integration', 'restore': 'integration',
    'foxie-api': 'functional', 'terminal-draft': 'functional',
}
# Restrict where a focused contract can apply. A reason documents each
# reviewed diff, including the scope of edits in a shared implementation.
ALLOWED = {
    'browser-fixtures': r'tests/(?:http/(?:router|run)\.php|access/(?:browser(?:-health|-open)?|launch-live)\.cjs|access/browser-policy\.json|account/site\.cjs)',
    'feature-index': r'(?:src/(?:Application/(?:FeatureIndex|OperationSurface|FolderRuns)|Protocol/(?:AccessAdvice|Fault))|tests/(?:features|integrity|mcp|versioning|access/launches))\.php',
    'work-client': r'(?:scripts/dev/agent|scripts/remote/claude-channel|tests/standalone-channel)\.py|docs/agent\.md|web/live\.js|tests/access/ongoing\.cjs|docs/design/lots-r14\.html',
    'account-page': r'web/account\.(?:css|php)|docs/design/compte-r14\.html',
    'spoken-input': r'web/(?:(?:voice-field|dictation|forms|form-schema|manage|folder-runs|trees)\.js|(?:app|touch|thread-drawer)\.css)|src/Http/Web\.php|tests/(?:access/(?:forms-r27|dictate|trees)|speech-live|dictation-edits)\.cjs|docs/design/(?:champ|dictee|micro)-r14\.html|docs/design/dictee-r15\.html',
    # Prefer the specific consumers over the broader, shared PHP adapters.
    'session-storage': r'database/087_session_context\.sql',
    'session-link': r'(?:scripts/link|src/Link/(?:CancelChannel|Cancellation|ContextTarget|HttpsDeliveryTransport|HttpsEndpoint|NativeTranscript|TmuxCancellation|TmuxEditor|TmuxPermission)|tests/cancel)\.php|tests/architecture\.py',
    'session-controls': r'(?:src/(?:Application/CancelRequests|Http/TerminalControls|Infrastructure/(?:DirectoryQuery|TerminalCancel|TerminalPermission|WebPush))|tests/access/(?:cancel|compact))\.php',
    'session-client': r'(?:scripts/dev/mcp-install|scripts/remote/exchange|tests/(?:mcp-install|test_mcp_client|workstation-exchange))\.py',
    'session-screen': r'web/(?:(?:attachments|cancel|capture-live|capture|lots|peers|pictures)\.js|(?:sessions|capture)\.css|dialogs\.php)|tests/access/(?:lots|peers|terminal-live|locations|session-control)\.cjs|docs/design/(?:assistant-peers|lots-r13|session-context|terminal-r13)\.html',
    'shared-screen': r'web/(?:shell\.php|locales/(?:en|fr)\.json)',
    'lot-progress': r'(?:src/(?:Application/(?:ActionStore|Actions|LotProgress|OngoingWork)|Infrastructure/(?:AgentActions|OperationHistory)|Protocol/(?:ActionContract|WorkProgress))|tests/access/(?:actions|operations))\.php',
    'assistant-content': r'src/(?:Http/(?:Api|Mcp/Tools)|Protocol/(?:Contract|DocumentPage|ProjectContract)|Application/(?:AssistantDocuments|DocumentReader|ProjectStore|Projects|Registry))\.php',
    'message-storage': r'database/[0-9]+_message_lifetime\.sql|scripts/dev/queue\.sql',
    'message-lifetime': r'(?:src/(?:Application/(?:Access|Actions|Mailbox|MessageLifetime)|Infrastructure/(?:HostLink|DirectMessages|CurrentAccess|PendingReceipt|WebInbox|ConversationDirectory|Queue/HeldMessages)|Protocol/Operation)|tests/(?:run|message-lifetime|access/(?:actions|late|operations)))\.php',
    'message-recovery': r'web/(?:(?:app|scope|sessions|thread-drawer)\.js|conversation\.css|shell\.php|read-policy\.json)|tests/access/(?:message-recovery|pending-menu|steady|acceptance|continuity)\.cjs|docs/design/(?:message-recovery|entree-r15)\.html',
    'assistant-storage': r'database/[0-9]+_assistant_[a-z]+\.sql',
    'assistant-rights': r'(?:src/(?:Identity|Infrastructure)/[A-Za-z]+|src/Application/AssistantRights|src/Protocol/Operation|scripts/install)\.php',
    'assistant-chat': r'(?:src/(?:Http/Mcp|Infrastructure)/[A-Za-z]+|public/index|tests/access(?:/assistant[-a-z]*)?|tests/assistant-journey/(?:setup|fixture))\.php|tests/assistant-journey\.py',
    'assistant-consent': r'(?:src/Http/AccountSite|web/account|docs/design/assistant-(?:consent|wake|identity)|tests/account/(?:assistant-refresh|consent))\.php|web/locales/(?:en|fr)\.json|web/account\.css|docs/design/(?:assistant-content\.html|sohub\.png)',
    'assistant-callback': r'(?:src/(?:Infrastructure|Application)/[A-Za-z]+|scripts/worker)\.php|src/Infrastructure/assistant-wake\.json|docker/compose\.forge\.yaml',
    'assistant-transport': r'scripts/dev/assistant(?:_tunnel)?\.py|scripts/dev/assistant_(?:guide|service)\.(?:py|service)|tests/assistant-(?:tunnel|service|guide)\.py|scripts/dev/assistant-service\.json|docs/design/assistant-link\.html',
    'supervision': r'(?:scripts/dev|tests)/(?:adp|supervisor|resumption|fixtures|memory|assignments|authority|continuation|evidence|matrix|impact|check_time|effort|diagnostic|review_cost|branch-review|budget|watch|review|work|test_(?:review_cost|diagnostic|effort|assignments|budget|work|watch|impact|incident))\.py|scripts/dev/checks\.sh|tests/browser-health\.cjs',
    'draft': r'tests/terminal\.py',
    'release-version': r'src/Http/Web\.php|scripts/remote/(?:\.claude-plugin/plugin\.json|claude-channel\.py)',
}


def trace(contracts):
    reasons = {}
    seen = set()
    remaining = list(contracts)
    while remaining:
        contract = remaining.pop()
        if contract not in seen:
            seen.add(contract)
            for name in CHECKS[contract]:
                reasons.setdefault(name,set()).add(contract)
            remaining.extend(CONSUMERS.get(contract,()))
    return reasons


def deployable(groups):
    """A narrowly reviewed code delivery must exercise the live API and release identity."""
    return {'foxie-api','version-check'} <= groups


def patch_id(root, base, head, paths):
    data = sp.check_output(['git','diff','--no-ext-diff','--no-textconv','--binary',
                            '--full-index','--no-renames',base,head,'--',*sorted(paths)],cwd=root)
    return hashlib.sha256(data).hexdigest()


def validate(files, entries):
    if not files or not isinstance(entries,dict) or set(files)!=set(entries):
        raise ValueError('Unexplained changed path or stale mapping')
    for path, entry in entries.items():
        if (not isinstance(entry,dict) or set(entry)!={'contract','reason'}
                or entry['contract'] not in ALLOWED or not re.fullmatch(ALLOWED[entry['contract']],path)
                or not isinstance(entry['reason'],str) or not entry['reason'].strip()):
            raise ValueError('Missing impact rationale or incompatible contract')
    return trace(entry['contract'] for entry in entries.values())


def guarded_patch(root, base, head, name, speech=False):
    lines = sp.check_output(['git','diff','--no-ext-diff','--no-textconv','-U0',base,head,'--',name],
                            cwd=root, text=True).splitlines()
    edits = [line for line in lines[4:] if line.startswith(('+','-'))]
    if speech:
        return speech_asset_only(edits)
    if name == 'docker/compose.forge.yaml':
        return edits in (['+    SOHUB_EVENT_CALLBACK_ORIGIN: ${SOHUB_EVENT_CALLBACK_ORIGIN:-}'],
                         ['+    SOHUB_EVENT_CALLBACK_DOMAINS: ${SOHUB_EVENT_CALLBACK_DOMAINS:-}'])
    if name == 'web/account.css':
        return edits == ['+.rows .wake { flex: 1 1 100%; display: grid; gap: 8px; justify-items: start; }']
    return version_only(name, edits)


def speech_asset_only(edits):
    if len(edits)==4 and version_only('src/Http/Web.php', edits[:2]):
        edits = edits[2:]
    anchor = "'dictation.js' => 'text/javascript',"
    addition = "'voice-field.js' => 'text/javascript', "
    return (len(edits)==2 and edits[0].startswith('-') and edits[1].startswith('+')
            and anchor in edits[0] and addition not in edits[0]
            and edits[0][1:].replace(anchor,addition+anchor,1)==edits[1][1:])


def version_only(name, edits):
    templates = {
        'src/Http/Web.php': "private const string VERSION = 'v{}';",
        'scripts/remote/.claude-plugin/plugin.json': '"version": "{}",',
        'scripts/remote/claude-channel.py': "'serverInfo': {{'name': 'sohub', 'version': '{}'}},",
    }
    template = re.escape(templates[name].format('RELEASE'))
    pattern = template.replace('RELEASE',r'[0-9]+\.[0-9]+\.[0-9]+(?:-r[0-9]+)?')
    return (len(edits)==2 and edits[0].startswith('-') and edits[1].startswith('+')
            and all(re.fullmatch(pattern, line[1:].strip()) for line in edits))


def select(root, record, head, changes, documentation, manifest):
    files = {path for path in changes if not documentation(path)}
    if (not all(changes.values()) or manifest['baseline']!=record['baseline']
            or manifest['base']!=record['base'] or manifest['revision']!=head
            or manifest['patch']!=patch_id(root,record['base'],head,files)):
        raise ValueError('Unreviewed change or stale impact analysis')
    reasons = validate(files,manifest['paths'])
    for name in files:
        # A change beyond the single historical rule needs the full account
        # browser journey in addition to the API and assistant consent checks.
        if name == 'web/account.css' and manifest['paths'][name]['contract'] == 'account-page':
            continue
        speech = name=='src/Http/Web.php' and manifest['paths'][name]['contract']=='spoken-input'
        if speech or manifest['paths'][name]['contract']=='release-version' or name in ('docker/compose.forge.yaml','web/account.css'):
            if not guarded_patch(root,record['base'],head,name,speech):
                raise ValueError('Shared interface requires a new impact analysis')
    return reasons
