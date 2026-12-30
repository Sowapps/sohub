<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Link;

/** Closed vocabulary. Never accept screen text or exception messages as event names. */
enum PermissionEvent: string
{
    case Offered = 'offered';
    case Withdrawn = 'withdrawn';
    case WithdrawalAcknowledged = 'withdrawal_acknowledged';
    case WithdrawalLost = 'withdrawal_lost';
    case SameObservation = 'same_observation';
    case Replaced = 'replaced';
    case Expired = 'expired';
    case ObservationLost = 'observation_lost';
    case PollLost = 'poll_lost';
    case InvalidDecision = 'invalid_decision';
    case Claimed = 'claimed';
    case SignalAttempt = 'key_attempt';
    case SignalAccepted = 'tmux_accepted';
    case SignalRefused = 'tmux_refused';
    case SignalUnknown = 'tmux_unknown';
    case EditorObserved = 'editor_observed';
    case DifferentMenu = 'different_menu';
    case IdenticalMenu = 'identical_menu';
    case SuccessorMenu = 'successor_menu';
    case Unconfirmed = 'unconfirmed';
    case NotSent = 'not_sent';
    case Reported = 'reported';
    case ReportLost = 'report_lost';
}
