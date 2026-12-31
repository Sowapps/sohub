<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

use Sowapps\SoHub\Protocol\Contract;
use Sowapps\SoHub\Protocol\Json;
use Sowapps\SoHub\Protocol\Operation;
use Symfony\Component\Uid\Uuid;
use UnexpectedValueException;

// Runs on the host. The remote party cannot select a terminal or create a binding.
final readonly class MachineLink
{
    /** @param array<string, LocalDelivery> $bindings Indexed by the approved contact ID. */
    public function __construct(private DeliveryTransport $transport, private array $bindings,
        private ?DeliveryEvidence $prompt = null, private ?Cancellation $cancel = null,
        private ?DraftTarget $draft = null, private ?PermissionRelay $permissions = null)
    {
        if ($prompt instanceof ReceptionTarget) $prompt->configureReception(null);
    }

    /** One bounded page. The caller schedules further polls and owns the cursor. */
    public function poll(?string $cursor = null, ?callable $retryRead = null, ?bool &$advanced = null,
        ?\Closure &$wake = null): ?string
    {
        $advanced = false;
        $wake = null;
        if ($ack = $this->prompt?->acknowledgement()) {
            $this->acknowledge($ack);
            $advanced = true;
        }
        $parameters = $cursor === null ? [] : ['cursor' => $cursor];
        if ($this->prompt instanceof ReceptionTarget && count($this->bindings) === 1) {
            $parameters['reception'] = array_key_first($this->bindings);
        }
        $status = $this->prompt instanceof SteeringStatus && $this->prompt->hubQueue() ? $this->prompt : null;
        if ($status && count($this->bindings)===1) $parameters['hub_queue'] = array_key_first($this->bindings);
        if ($this->prompt instanceof NativeQueue && $this->prompt->nativeQueue() && count($this->bindings) === 1) {
            $parameters['native_queue'] = array_key_first($this->bindings);
        }
        // Recover a short outage during discovery only. Never repeat dispatch or
        // terminal input when evidence is missing.
        for ($attempt = 1; ; ++$attempt) {
            try {
                $page = $this->call(Operation::Poll, $parameters)['result'];
                break;
            } catch (LinkUnavailable $error) {
                if ($retryRead ? !$retryRead($attempt) : $attempt > 1) {
                    throw $error;
                }
                if (!$retryRead) {
                    usleep(300000);
                }
            }
        }
        if (isset($parameters['reception'])) $this->prompt->configureReception($page['reception'] ?? null);
        if ($this->cancel?->beforeDelivery($page['items'])
            || ($this->draft && $this->transport instanceof DraftChannel && $this->transport->handleDraft($this->draft))
            || $this->permissions?->beforeDelivery()) {
            $advanced = true;
            return null;
        }
        $candidate = null;
        $status?->reviewQueue($page['steer_message'] ?? null);
        foreach ($page['items'] as $entry) {
            $native = isset($entry['native_queue']);
            $guideAt = isset($entry['guide_at']) ? strtotime($entry['guide_at']) : null;
            $binding = $this->bindings[$entry['contact_point_id']] ?? null;
            if (!$binding) continue;
            $steer = $status && $guideAt !== null ? $entry['steer_message'] ?? null : null;
            if (!$binding->supports($entry['contact_point_id'], $entry['instance'], $entry['id'], $guideAt, $native)) {
                // A held offer can become eligible between idle polls. A local
                // change only wakes discovery. Never dispatch a cached offer.
                if (isset($parameters['hub_queue'])) {
                    $expires = strtotime($entry['expires_at']);
                    $observed = time();
                    // A fresh poll can disambiguate guidance offered in the
                    // first second of a turn. Only its new timestamp counts.
                    $candidate ??= static fn (): bool => time() < $expires
                        && $binding->supports($entry['contact_point_id'], $entry['instance'], $entry['id'],
                            $guideAt === null ? null : $guideAt + max(0, time() - $observed), $native);
                }
                // In particular, an observation alone cannot request the body.
                if ($steer && strtotime($entry['expires_at']) > time()) {
                    $status->blocked($steer, $entry['contact_point_id'], $entry['instance']);
                }
                continue;
            }
            $deadline = min(time() + 30, strtotime($entry['expires_at']));
            if ($deadline <= time()) continue;
            $request = [
                'request_id' => (string) Uuid::v4(), 'expected_revision' => $entry['revision'],
                'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $deadline),
                'input' => ['delivery_id' => $entry['id'], 'instance' => $entry['instance']],
            ];
            if ($native) $request['input']['native_queue'] = true;
            if (($entry['documents'] ?? false) === true) $request['input']['documents'] = true;
            $batch = ($entry['batch_limit'] ?? null) === 5 && $binding->acceptsBatch($entry['id']);
            if ($batch) $request['input']['batch_limit'] = 5;
            $batchReplies = $batch && ($entry['batch_replies'] ?? false);
            if ($batchReplies) $request['input']['batch_replies'] = true;
            try {
                $payload = $this->call(Operation::Dispatch, $request);
            } catch (LinkOutdated) {
                // Withdrawn or forced since the poll. Nothing was handed over: the next poll tells the new state.
                continue;
            }
            $submission = SubmissionRequest::fromDispatch($payload, $request['request_id'], $guideAt, $batch, $batchReplies);
            if (!$submission || $submission->nativeQueue !== $native || $submission->delivery !== $entry['id'] || $submission->instance !== $entry['instance']
                || $submission->contact !== $entry['contact_point_id'] || $submission->deadline > $deadline
                || ($steer && $submission->message !== $steer) || $submission->revision !== 1 + $entry['revision']) {
                throw new UnexpectedValueException('Unexpected dispatch response.');
            }
            $outcome = $binding->submit($submission);
            if ($steer && $outcome === Submission::Deferred) {
                $status->blocked($steer, $submission->contact, $submission->instance);
            }
            $ack = [
                'request_id' => (string) Uuid::v4(), 'expected_revision' => $submission->revision,
                'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600),
                'input' => ['delivery_id' => $submission->delivery,
                    'attempt_id' => $submission->attempt, 'evidence' => $outcome->value],
            ];
            $this->prompt?->evidence($ack);
            $this->acknowledge($ack);
            if ($outcome === Submission::Transmitted) $advanced = true;
        }
        // Publish the hint only after the whole poll succeeds. A refusal
        // during status reporting or dispatch must leave no wake-up armed.
        $wake = $candidate;
        return $page['next_cursor'] ?? null;
    }

    private function acknowledge(array $ack): void
    {
        if (strtotime($ack['expires_at']) <= time()) {
            // An unconfirmed write can only be retried under the original intent.
            $this->prompt?->evidence(null);
            return;
        }
        if ($ack['input']['evidence'] === 'deferred') {
            // Before the hub queues it again. Without this local record the next attempt would stay uncertain.
            $noted = false;
            foreach ($this->bindings as $binding) {
                $noted = $binding->withdrawn($ack['input']['delivery_id'], $ack['input']['attempt_id']) || $noted;
            }
            if (!$noted) $ack['input']['evidence'] = 'failed';
        }
        try {
            $evidence = $this->call(Operation::Acknowledge, $ack)['result'];
        } catch (LinkOutdated) {
            // A definitive conflict cannot be retried against this revision. Rediscover without resubmitting input.
            $this->prompt?->evidence(null);
            return;
        }
        if ($evidence['id'] !== $ack['input']['delivery_id'] || $evidence['attempt_id'] !== $ack['input']['attempt_id']
            || $evidence['revision'] <= $ack['expected_revision']) {
            throw new UnexpectedValueException('Unexpected delivery evidence response.');
        }
        $this->prompt?->evidence(null, $evidence['revision']);
    }

    private function call(Operation $operation, array $parameters): array
    {
        $retriedProof = false;
        while (true) {
            try {
                $raw = $this->transport->exchange($operation, $parameters);
                break;
            } catch (LinkUnavailable $outage) {
                // A lost ACK response is safe to resolve with its exact request ID.
                // Dispatch and terminal writes never enter this retry path.
                if ($operation !== Operation::Acknowledge || $retriedProof
                    || strtotime($parameters['expires_at']) <= time()) throw $outage;
                $retriedProof = true;
            } catch (LinkThrottled $refusal) {
                // Retry only explicitly refused evidence, never terminal input.
                if ($operation !== Operation::Acknowledge) throw $refusal;
                $deadline = strtotime($parameters['expires_at']);
                if ($refusal->seconds < 1 || $refusal->seconds > 60 || time() + $refusal->seconds >= $deadline) {
                    throw new \RuntimeException('Acknowledgement would expire during backoff.');
                }
                if (sleep($refusal->seconds) || time() >= $deadline) {
                    throw new \RuntimeException('Acknowledgement interrupted.');
                }
            }
        }
        // Check wire shapes before associative decoding can turn an object into a list.
        Contract::received($operation, Json::object($raw));
        $payload = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if ($operation->writes() && $payload['request_id'] !== $parameters['request_id']) {
            throw new UnexpectedValueException('Unrelated delivery response.');
        }
        return $payload;
    }
}
