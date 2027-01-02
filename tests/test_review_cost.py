# @author Florent HAZARD <f.hazard@sowapps.com>
from copy import deepcopy
from pathlib import Path
import runpy
import unittest

tool = runpy.run_path(str(Path(__file__).resolve().parents[1]/'scripts/dev/review_cost.py'))


class ReviewComparison(unittest.TestCase):
    def setUp(self):
        report = dict(base='a',head='b',files={'f':'checked'},criteria={'c':'checked'},
                      principles={k:dict(evidence='proof') for k in tool['branch']['PRINCIPLES']},
                      verdict='REVISE',findings=['one','two'])
        sample = dict(cost=dict(calls=2,cached=12,fresh=9,output=5),report=report,
                      decisions=['A','false_positive'],gaps=[])
        self.pair = dict(base='a',head='b',baseline=sample,candidate=deepcopy(sample),defects=['A','B'])

    def test_quality_and_cost_are_independent_of_acceptance(self):
        sample = self.pair['candidate']
        sample['decisions'] = ['A','B']
        result = tool['compare'](self.pair,['f'],['c'])
        self.assertEqual(result['baseline']['false_positives'],1)
        self.assertEqual(result['baseline']['missed'],1)
        self.assertEqual(result['candidate']['detected'],2)
        self.assertRaises(ValueError,tool['branch']['compare'],sample['report'],'a','b',['f'],['c'])

    def test_incomplete_pairs_refused(self):
        for path,value in [('report.head','other'),('report.criteria',{}),('report.files',{}),
                           ('report.principles',{}),('cost.output',None),('decisions',['A']),
                           ('decisions',['A','C']),('gaps',['unknown'])]:
            pair = deepcopy(self.pair)
            node = pair['candidate']
            for key in path.split('.')[:-1]:
                node = node[key]
            node[path.split('.')[-1]] = value
            self.assertRaises(ValueError,tool['compare'],pair,['f'],['c'])


if __name__ == '__main__':
    unittest.main()
