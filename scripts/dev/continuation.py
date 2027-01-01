# @author Florent HAZARD <f.hazard@sowapps.com>
"""Replay scheduling decisions from an approved scope. No storage or external actions."""


def validate_new_scope(data, window=None):
    """Check new development baselines only. Preserve existing immutable approvals."""
    if len(data['criteria']) >= 3 and 'dependencies' not in data:
        raise ValueError('Declare independent lots with [] or provide justified dependencies')
    if 'dependencies' in data:
        Schedule(data, window)


class Schedule:
    def __init__(self, data, window):
        self.groups = data['criteria']
        self.delivery = len(self.groups) - 2
        self.window = window
        self.development = {}
        self.shipment = set()
        self.ready = set()
        self.consumed = set()
        self.resuming = {}
        edges = data['dependencies']
        if self.delivery < 1 or not isinstance(edges, list):
            raise ValueError('Expected regular work, delivery and opening')
        seen = set()
        for edge in edges:
            if not isinstance(edge, dict) or set(edge) != {'lot', 'requires', 'phase', 'reason'}:
                raise ValueError('Incomplete dependency')
            target, source, phase = edge['lot'], edge['requires'], edge['phase']
            if (type(target) is not int or type(source) is not int or
                    not 1 <= source < target <= self.delivery or
                    phase not in ('development', 'shipment') or
                    not isinstance(edge['reason'], str) or not edge['reason'].strip() or
                    (target, source, phase) in seen):
                raise ValueError('Invalid dependency')
            seen.add((target, source, phase))
            if phase == 'development':
                self.development.setdefault(target - 1, set()).add(source - 1)
            else:
                self.shipment.add((target - 1, source - 1))

    def unblock(self, key, source, index, opened, ended, latest, at):
        receipt = (key, source.strip())
        if (index not in ended or index >= self.delivery or self.delivery in opened or
                latest[key]['status'] == 'passed' or key in self.ready or
                receipt in self.consumed or
                self.window and at >= self.window[0]):
            raise ValueError('No matching pending blocker')
        self.consumed.add(receipt)
        self.ready.add(key)

    def advancing(self, index, key):
        if index in self.resuming:
            if key not in self.resuming[index]:
                raise ValueError('Only reassess the released items')
            self.resuming[index].remove(key)

    def transition(self, status, index):
        if status == 'reopen':
            items = self.ready.intersection(self.groups[index])
            self.resuming[index] = items
            self.ready -= items
        if status == 'finish' and self.resuming.pop(index, set()):
            raise ValueError('Missing observation after resumption')

    def complete(self, index, ended, latest):
        return index in ended and all(latest[k]['status'] == 'passed' for k in self.groups[index])

    def check_shipping(self, opened, ended, latest):
        for target, source in self.shipment:
            if target in opened and not self.complete(source, ended, latest):
                raise ValueError('Unresolved shipment dependency')

    def choose(self, opened, ended, latest, now, waived):
        """First available in approved order. Active independent work can continue."""
        opening = self.delivery + 1
        active = opened.keys() - ended.keys()
        if waived or opening in opened or (self.window and active):
            return None
        if self.delivery in opened:
            return ('start', opening) if self.delivery in ended else None
        if not self.window or now < self.window[0]:
            for index in range(self.delivery):
                if index in active:
                    continue
                if index in ended:
                    if self.ready.intersection(self.groups[index]):
                        return 'reopen', index
                    continue
                if all(self.complete(i, ended, latest) for i in self.development.get(index, ())):
                    return 'start', index
                if self.window:  # A minimum preserves strict proposal order.
                    return None
            if len(ended) < self.delivery:
                return None
        return ('start' if self.window else 'delivery'), self.delivery
