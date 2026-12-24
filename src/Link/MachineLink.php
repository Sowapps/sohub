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
    public function __construct(private DeliveryTransport $transport, private array $bindings) {}

    /** One bounded page. The caller schedules further polls and owns the cursor. */
    public function poll(?string $cursor = null, ?callable $retryRead = null, ?bool &$advanced = null): ?string
    {
        $advanced = false;
        $parameters = $cursor === null ? [] : ['cursor' => $cursor];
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
        foreach ($page['items'] as $entry) {
            $guideAt = isset($entry['guide_at']) ? strtotime($entry['guide_at']) : null;
            $binding = $this->bindings[$entry['contact_point_id']] ?? null;
            if (!$binding || !$binding->supports($entry['contact_point_id'], $entry['instance'], $entry['id'], $guideAt)) {
                // In particular, tmux observation alone cannot request the body.
                continue;
            }
            $deadline = min(time() + 30, strtotime($entry['expires_at']));
            if ($deadline <= time()) {
                continue;
            }
            $request = [
                'request_id' => (string) Uuid::v4(), 'expected_revision' => $entry['revision'],
                'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $deadline),
                'input' => ['delivery_id' => $entry['id'], 'instance' => $entry['instance']],
            ];
            $payload = $this->call(Operation::Dispatch, $request);
            $submission = SubmissionRequest::fromDispatch($payload, $request['request_id'], $guideAt);
            if (!$submission || $submission->delivery !== $entry['id'] || $submission->instance !== $entry['instance']
                || $submission->contact !== $entry['contact_point_id'] || $submission->deadline > $deadline
                || $submission->revision !== 1 + $entry['revision']) {
                throw new UnexpectedValueException('Unexpected dispatch response.');
            }
            $outcome = $binding->submit($submission);
            $evidence = $this->call(Operation::Acknowledge, [
                'request_id' => (string) Uuid::v4(), 'expected_revision' => $submission->revision,
                'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 90),
                'input' => ['delivery_id' => $submission->delivery,
                    'attempt_id' => $submission->attempt, 'evidence' => $outcome->value],
            ])['result'];
            if ($evidence['id'] !== $submission->delivery || $evidence['attempt_id'] !== $submission->attempt
                || $evidence['revision'] <= $submission->revision) {
                throw new UnexpectedValueException('Unexpected delivery evidence response.');
            }
            if ($outcome === Submission::Transmitted) $advanced = true;
        }
        return $page['next_cursor'] ?? null;
    }

    private function call(Operation $operation, array $parameters): array
    {
        try {
            $raw = $this->transport->exchange($operation, $parameters);
        } catch (LinkThrottled $refusal) {
            // Preserve a completed terminal effect. Only an explicit refusal
            // before admission permits resubmitting its identical evidence.
            if ($operation !== Operation::Acknowledge) throw $refusal;
            if (time() + $refusal->seconds >= strtotime($parameters['expires_at'])) {
                throw new \RuntimeException('Acknowledgement would expire during backoff.');
            }
            if (sleep($refusal->seconds)) throw new \RuntimeException('Acknowledgement interrupted.');
            try {
                $raw = $this->transport->exchange($operation, $parameters);
            } catch (LinkThrottled $again) {
                throw new \RuntimeException('Acknowledgement still refused.', previous: $again);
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
