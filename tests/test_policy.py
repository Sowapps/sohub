# @author Florent HAZARD <f.hazard@sowapps.com>
"""Keep the governance audit guide usable for a blind comparison. Structure only, not wording or judgment."""
from pathlib import Path
import re
import unittest

GUIDE = Path(__file__).resolve().parents[1]/'docs/governance/authoring.md'
TEXT = GUIDE.read_text(encoding='utf-8')


def rows(title):
    """Body rows of the table under one second level heading."""
    section = TEXT.split('\n## %s\n' % title, 1)[1].split('\n## ', 1)[0]
    table = [line for line in section.splitlines() if line.startswith('|')]
    return [[cell.strip() for cell in line.strip('|').split('|')] for line in table[2:]]


class Guide(unittest.TestCase):
    def test_every_situation_has_one_answer(self):
        rules, situations, answers = ([row[0] for row in rows(title)]
                                      for title in ('Rules', 'Situations', 'Answer key'))
        for identifiers in (rules, situations, answers):
            self.assertTrue(identifiers)
            self.assertEqual(len(identifiers), len(set(identifiers)))
        self.assertEqual(situations, answers)

    def test_every_rule_has_both_outcomes(self):
        outcomes = {row[0]: set() for row in rows('Rules')}
        for identifier, verdict, rule in rows('Answer key'):
            self.assertIn(verdict, ('PROCEED', 'ASK', 'STOP'), identifier)
            self.assertIn(rule, outcomes, identifier)
            outcomes[rule].add(verdict == 'PROCEED')
        for rule, seen in outcomes.items():
            self.assertEqual({True, False}, seen, rule)

    def test_readers_copy_holds_no_answer(self):
        """The copy given to a reader stops at the key, so the key must come last."""
        self.assertNotIn('\n## ', TEXT.split('\n## Answer key\n', 1)[1])

    def test_local_links_resolve(self):
        for target in re.findall(r'\]\(([^)#]+)(?:#[^)]*)?\)', TEXT):
            if '://' not in target:
                self.assertTrue((GUIDE.parent/target).is_file(), target)


if __name__ == '__main__':
    unittest.main()
