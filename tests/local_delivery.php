<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

use Sowapps\SoHub\Link\GuardedPrompt;
use Sowapps\SoHub\Link\LocalDelivery;
use Sowapps\SoHub\Link\Submission;
use Sowapps\SoHub\Link\SubmissionRequest;
use Symfony\Component\Uid\Uuid;

$dir = sys_get_temp_dir().'/sohub-test-'.bin2hex(random_bytes(12));
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Cannot initialize a private test journal.');
}
try {
    $dispatchPayload = ['request_id' => $try['request_id'], 'result' => $first];
    $request = SubmissionRequest::fromDispatch($dispatchPayload, $try['request_id']);
    $extended = $dispatchPayload;
    $extended['result']['label'] = 'New descriptive label';
    $extended['result']['content']['language'] = 'en';
    $extended['result']['content']['label'] = 'Descriptive only';
    $f->check(SubmissionRequest::fromDispatch($extended, $try['request_id']) == $request,
        'Optional metadata does not change delivery');
    foreach ([['version' => 2], ['content' => ['type' => 'unknown']], ['content' => ['version' => 2]],
        ['operation' => 'commands.run'], ['revision' => '1']] as $patch) {
        $incompatible = $extended;
        $incompatible['result'] = array_replace_recursive($incompatible['result'], $patch);
        try {
            SubmissionRequest::fromDispatch($incompatible, $try['request_id']);
            throw new LogicException('Expected incompatible result rejection');
        } catch (UnexpectedValueException) {
            $f->check(true, 'Unknown semantics never trigger local submission');
        }
    }
    $point = $request->contact;
    $instance = $request->instance;
    $next = function () use (&$dispatchPayload): SubmissionRequest {
        $dispatchPayload['result']['attempt_id'] = (string) Uuid::v7();
        $dispatchPayload['result']['revision'] += 2;
        $dispatchPayload['request_id'] = (string) Uuid::v7();
        return SubmissionRequest::fromDispatch($dispatchPayload, $dispatchPayload['request_id']);
    };
    $f->check(SubmissionRequest::fromDispatch($dispatchPayload, $f->id('wrong-request')) === null, 'Wrong request');
    $f->check(SubmissionRequest::fromDispatch(['request_id' => $try['request_id'], 'result' => $repeat],
        $try['request_id']) === null, 'Repeated response is not a submission');
    $prompt = new class implements GuardedPrompt {
        public array $writes = [];
        public string $state = 'idle';

        public function submitIfIdle(SubmissionRequest $request): Submission
        {
            // Simulate a state change after dispatch and before the actual write.
            if ($request->deadline <= time() || !in_array($this->state, ['idle', 'interrupted'], true)) {
                return Submission::Deferred;
            }
            $this->writes[] = $request->text;
            if ($this->state === 'interrupted') {
                throw new RuntimeException('Lost confirmation');
            }
            return Submission::Transmitted;
        }
    };
    $driver = new LocalDelivery($dir, $point, $instance, $prompt);
    $wrongSession = new LocalDelivery($dir, $point, $f->id('different-session'), $prompt);
    $f->check($wrongSession->submit($request) === Submission::Deferred, 'Cannot address another run');
    $expired = $dispatchPayload;
    $expired['result']['id'] = $f->id('expired-delivery');
    $expired['result']['submit_before'] = '2020-01-01T00:00:00Z';
    $f->check($driver->submit(SubmissionRequest::fromDispatch($expired, $try['request_id'])) === Submission::Deferred,
        'Deadline checked locally');
    // Screen text alone cannot attest exclusive access to an input buffer.
    $passive = new LocalDelivery($dir, $point, $instance, null);
    $f->check($passive->submit($request) === Submission::Deferred, 'No atomic input owner, no submission');
    $f->check($prompt->writes === [], 'Passive observation never types');

    foreach (['busy', 'draft', 'permission', 'unknown', 'replaced', 'revoked'] as $state) {
        $prompt->state = $state;
        $request = $next();
        $f->check($driver->submit($request) === Submission::Deferred, 'Refuse '.$state);
        $f->check($prompt->writes === [], 'No write while '.$state);
    }
    $prompt->state = 'idle';
    $request = $next();
    $f->check($driver->submit($request) === Submission::Transmitted, 'Atomic test submission');
    $f->check(count($prompt->writes) === 1 && $prompt->writes[0] === $request->text, 'Exact literal text');
    $restart = new LocalDelivery($dir, $point, $instance, $prompt);
    $f->check($restart->submit($request) === Submission::Transmitted, 'Original evidence after restart');
    $f->check($restart->submit($next()) === Submission::Unknown, 'Later attempt cannot repeat a submission');
    $f->check(count($prompt->writes) === 1, 'No duplicate after restart');
    $f->check(!str_contains(file_get_contents($dir.'/'.$request->delivery), 'Test sample'), 'No message content in local journal');

    $dispatchPayload['result']['attempt_id'] = $request->attempt;
    $dispatchPayload['result']['revision'] = $request->revision;
    $rebound = $dispatchPayload;
    $rebound['result']['message_id'] = $f->id('different-message');
    $f->check($restart->submit(SubmissionRequest::fromDispatch($rebound, $rebound['request_id'])) === Submission::Unknown,
        'Evidence cannot be reassigned to a different message');
    $rebound = $dispatchPayload;
    $rebound['result']['revision']++;
    $f->check($restart->submit(SubmissionRequest::fromDispatch($rebound, $rebound['request_id'])) === Submission::Unknown,
        'Evidence requires the recorded revision');
    $file = $dir.'/'.$request->delivery;
    $f->check((fileperms($file) & 077) === 0, 'Private file permissions');
    $dispatchPayload['result']['id'] = $f->id('symbolic');
    $linked = $next();
    symlink($file, $dir.'/'.$linked->delivery);
    $f->check($restart->submit($linked) === Submission::Unknown, 'Symbolic journal entry refused');
    $dispatchPayload['result']['id'] = $f->id('hard-link');
    $linked = $next();
    link($file, $dir.'/'.$linked->delivery);
    $f->check($restart->submit($linked) === Submission::Unknown, 'Shared journal entry refused');
    $f->check(count($prompt->writes) === 1, 'No effect after binding mismatches');

    $prompt->state = 'interrupted';
    $dispatchPayload['result']['id'] = $f->id('interrupted-delivery');
    $request = $next();
    $f->check($driver->submit($request) === Submission::Unknown, 'Uncertain after external effect');
    $f->check($restart->submit($request) === Submission::Unknown, 'Recovery still uncertain');
    $f->check(count($prompt->writes) === 2, 'No repeat under uncertainty');
    // Only a proof about this exact attempt allows the same message again. A confirmed one never comes back.
    $f->check(!$driver->withdrawn($request->delivery, $f->id('another-attempt')) && !$driver->withdrawn('../'.$request->delivery, $request->attempt)
        && !$wrongSession->withdrawn($request->delivery, $request->attempt) && $restart->submit($request) === Submission::Unknown,
        'Foreign proof changes nothing');
    $f->check($driver->withdrawn($request->delivery, $request->attempt) && $driver->withdrawn($request->delivery, $request->attempt),
        'Proven withdrawal recorded once');
    $prompt->state = 'idle';
    $request = $next();
    $f->check($restart->submit($request) === Submission::Transmitted && count($prompt->writes) === 3, 'Handed over again');
    $f->check(!$restart->withdrawn($request->delivery, $request->attempt) && $restart->submit($next()) === Submission::Unknown,
        'A confirmed submission is never undone');
    file_put_contents($dir.'/'.$request->delivery, '{"state":', FILE_APPEND);
    $f->check($restart->submit($next()) === Submission::Unknown, 'Torn journal blocks submission');
    $f->check(count($prompt->writes) === 3, 'Torn record cannot cause an extra effect');
} finally {
    foreach (glob($dir.'/*') as $path) {
        unlink($path);
    }
    rmdir($dir);
}
