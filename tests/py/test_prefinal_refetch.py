# -*- coding: utf-8 -*-
"""締切直前の直前情報の取り直し(prefinal_refetch.py。2026-12-27 に本番に入れた。影運用の判定 12/20 のあと)。"""
import os
import sys
import time
import unittest
from unittest import mock

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(HERE, '..', '..'))

import deadline_sync  # noqa: E402
import prefinal_refetch as pf  # noqa: E402
import scrape_boatrace  # noqa: E402
import scrape_live  # noqa: E402


def race(rid, sec, action):
    return {'race_id': rid, 'date': '2026-12-21', 'venue': '桐生', 'race_no': rid, 'scheduled_time': '10:30:00',
            'seconds_until_deadline': sec, 'action': action}


class PlanTest(unittest.TestCase):
    def test_plan_after_refetch(self):
        self.assertEqual(pf.plan_after_refetch(True, 500), 'complete')
        self.assertIsNone(pf.plan_after_refetch(False, 500), '締切の8分20秒前なら次の回にまわす')
        self.assertIsNone(pf.plan_after_refetch(False, 181))
        self.assertEqual(pf.plan_after_refetch(False, 180), 'cutoff', '次の回(1分後)は締切の2分前を過ぎるので、今固める')
        self.assertEqual(pf.plan_after_refetch(False, 130), 'cutoff')


class RoundTest(unittest.TestCase):
    def setUp(self):
        deadline_sync.reset()
        self.calls = []
        self.finalized = []

    def _api(self, races):
        def api(payload):
            if payload['mode'] == 'targets':
                return {'races': races, 'last_sec': 120}
            if payload['mode'] == 'finalized':
                self.finalized.append((payload['race_id'], payload['reason'], payload['note']))
                return {'status': 'ok'}
            raise AssertionError(payload)
        return api

    def _run(self, races, exhibits):
        def before(r):
            self.calls.append(('before', r['race_id']))
            scrape_boatrace.LAST_RESPONSE.update({'exhibit': exhibits[r['race_id']]})
            return True
        done, stats = set(), {'refetch': 0, 'complete': 0, 'cutoff': 0}
        with mock.patch.object(pf, 'api', side_effect=self._api(races)), \
             mock.patch.object(scrape_live, '_scrape_beforeinfo_for_race', side_effect=before), \
             mock.patch.object(pf, 'refresh_odds3t', side_effect=lambda r: self.calls.append(('odds', r['race_id']))), \
             mock.patch.object(scrape_live, '_predict', side_effect=lambda r: self.calls.append(('predict', r['race_id'])) or 'ok'):
            pf.one_round(done, stats)
        return done, stats

    def test_complete_race_is_finalized_with_odds_then_predict(self):
        done, stats = self._run([race(1, 400, 'finalize')], {})
        self.assertEqual(self.calls, [('odds', 1), ('predict', 1)], '展示がそろっているので取り直さずに固める')
        self.assertEqual(self.finalized, [(1, 'complete', 'predict=ok')])
        self.assertEqual(done, {1})

    def test_missing_exhibit_is_refetched_and_finalized_when_it_arrives(self):
        done, stats = self._run([race(2, 500, 'refetch'), race(3, 500, 'refetch')],
                                {2: {'complete': True, 'exhibit': 6, 'st': 6}, 3: {'complete': False, 'exhibit': 0, 'st': 0}})
        self.assertEqual(self.calls, [('before', 2), ('odds', 2), ('predict', 2), ('before', 3)])
        self.assertEqual(self.finalized, [(2, 'complete', 'predict=ok')])
        self.assertEqual(done, {2}, '3R は次の回に取り直す')
        self.assertEqual(stats, {'refetch': 2, 'complete': 1, 'cutoff': 0})

    def test_last_chance_finalizes_without_exhibit(self):
        done, stats = self._run([race(4, 170, 'refetch')], {4: {'complete': False, 'exhibit': 0, 'st': 0}})
        self.assertEqual(self.calls, [('before', 4), ('odds', 4), ('predict', 4)])
        self.assertEqual(self.finalized, [(4, 'cutoff', 'predict=ok')])
        self.assertEqual(stats['cutoff'], 1)

    def test_changed_deadline_during_the_run_is_used(self):
        # 取り直しの応答で締切が10分遅れたと分かれば、締切の2分前の判定も遅れた締切で行う
        def before(r):
            deadline_sync.note_schedule('2026-12-21', '桐生', {'changes': [
                {'race_id': 5, 'race_no': 5, 'old': '10:30', 'new': '10:40', 'seconds_until_deadline': 770}]})
            scrape_boatrace.LAST_RESPONSE.update({'exhibit': {'complete': False, 'exhibit': 0, 'st': 0}})
            return True
        with mock.patch.object(pf, 'api', side_effect=self._api([race(5, 170, 'refetch')])), \
             mock.patch.object(scrape_live, '_scrape_beforeinfo_for_race', side_effect=before), \
             mock.patch('builtins.print'):
            done = set()
            pf.one_round(done, {'refetch': 0, 'complete': 0, 'cutoff': 0})
        self.assertEqual(self.finalized, [], '変更後の締切まで12分あるので、まだ固めない')
        self.assertEqual(done, set())

    def test_skips_races_already_done_in_this_run(self):
        done, _ = set([1]), None
        with mock.patch.object(pf, 'api', side_effect=self._api([race(1, 400, 'finalize')])), \
             mock.patch.object(scrape_live, '_predict', side_effect=AssertionError('呼ばない')):
            pf.one_round(done, {'refetch': 0, 'complete': 0, 'cutoff': 0})


class ExhibitLogTest(unittest.TestCase):
    def test_first_seen_and_complete_are_logged(self):
        with mock.patch('builtins.print') as p:
            scrape_boatrace.note_exhibit('桐生', 3, {'newly_seen': True, 'newly_complete': True, 'exhibit': 5, 'st': 5,
                                                     'absent': [4], 'seconds_until_deadline': 930,
                                                     'last_empty_at': '2026-12-21 11:13:00'})
            scrape_boatrace.note_exhibit('桐生', 3, None)
        out = [c.args[0] for c in p.call_args_list]
        self.assertEqual(len(out), 2)
        self.assertIn('[展示が見えた] 桐生 3R 締切の15.5分前', out[0])
        self.assertIn('前回見えなかった取得 2026-12-21 11:13:00', out[0])
        self.assertIn('[展示がそろった] 桐生 3R 締切の15.5分前(欠場とみなした艇 [4])', out[1])


if __name__ == '__main__':
    unittest.main()
