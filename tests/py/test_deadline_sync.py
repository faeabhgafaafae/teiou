# -*- coding: utf-8 -*-
"""締切時刻の変更に追いつく(2026-12-12〜。deadline_sync.py / scrape_live.py / fetch_results_live.py)。

fixtures は 12/7 福岡 9R の公式ページ(9R 14:44→14:59、10R 15:18→15:28 に遅れた後の表)。
"""
import os
import sys
import time
import unittest
from unittest import mock

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(HERE, '..', '..'))

from bs4 import BeautifulSoup  # noqa: E402

import deadline_sync  # noqa: E402
import scrape_boatrace  # noqa: E402
import scrape_live  # noqa: E402
import fetch_results_live  # noqa: E402

OFFICIAL = {1: '10:47', 2: '11:14', 3: '11:43', 4: '12:13', 5: '12:41', 6: '13:14', 7: '13:44', 8: '14:14',
            9: '14:59', 10: '15:28', 11: '15:53', 12: '16:30'}


def fixture(name):
    with open(os.path.join(HERE, 'fixtures', name), encoding='utf-8') as f:
        return f.read()


class Resp:
    status_code = 200   # api_retry.request が応答の番号を見る(2026-12-15〜)

    def __init__(self, text='', data=None):
        self.text = text
        self._data = data or {}

    def json(self):
        return self._data

    def raise_for_status(self):
        pass


class ParseTest(unittest.TestCase):
    def test_beforeinfo_page(self):
        soup = BeautifulSoup(fixture('beforeinfo_fukuoka9_20261207.html'), 'html.parser')
        self.assertEqual(deadline_sync.parse_deadlines(soup), OFFICIAL)

    def test_scrape_beforeinfo_sends_the_table(self):
        with mock.patch.object(scrape_boatrace, 'fetch', return_value=Resp(fixture('beforeinfo_fukuoka9_20261207.html'))):
            d = scrape_boatrace.scrape_beforeinfo('22', 9, '20261207')
        self.assertEqual(d['deadlines'], OFFICIAL)
        self.assertEqual(len(d['players']), 6, '直前情報の読み取りは変わらない')

    def test_odds_page_odds_and_table(self):
        with mock.patch.object(scrape_live, 'fetch', return_value=Resp(fixture('odds3t_fukuoka9_20261207.html'))):
            odds, dl = scrape_live.scrape_odds_page('22', 9, '20261207')
            self.assertEqual(scrape_live.scrape_odds('22', 9, '20261207'), odds)
        self.assertEqual(len(odds), 120, '3連単の読み取りは変わらない')
        self.assertEqual(dl, OFFICIAL)

    def test_page_without_table(self):
        self.assertEqual(deadline_sync.parse_deadlines(BeautifulSoup('<table><tr><td>x</td></tr></table>', 'html.parser')), {})
        soup = BeautifulSoup('<table><tr><td>締切予定時刻</td><td>10:00</td><td></td><td>中止</td><td>11:05</td></tr></table>',
                             'html.parser')
        self.assertEqual(deadline_sync.parse_deadlines(soup), {1: '10:00', 4: '11:05'})


class OverrideTest(unittest.TestCase):
    def setUp(self):
        deadline_sync.reset()

    def test_changed_deadline_is_used_during_the_run(self):
        race = {'race_id': 109, 'date': '2026-12-07', 'venue': '福岡', 'race_no': 9, '_deadline_ts': time.time() - 30}
        self.assertFalse(scrape_live.before_deadline(race), '古い締切では締切後')
        deadline_sync.note_schedule('2026-12-07', '福岡', {'changes': [
            {'race_id': 109, 'race_no': 9, 'old': '14:44', 'new': '14:59', 'seconds_until_deadline': 600}]})
        self.assertTrue(scrape_live.before_deadline(race), '変更後の締切では締切前')
        self.assertEqual(len(deadline_sync.CHANGES), 1)

    def test_ignores_bad_responses(self):
        self.assertEqual(deadline_sync.note_schedule('2026-12-07', '福岡', None), [])
        self.assertEqual(deadline_sync.note_schedule('2026-12-07', '福岡', {'changes': [{'race_no': 9}]}), [])
        self.assertEqual(deadline_sync.OVERRIDES, {})

    def test_rejected_values_are_logged_and_not_used(self):
        race = {'race_id': 112, 'date': '2026-12-07', 'venue': '福岡', 'race_no': 12, '_deadline_ts': time.time() + 600}
        with mock.patch('builtins.print') as p:
            deadline_sync.note_schedule('2026-12-07', '福岡', {'changes': [], 'rejected': [
                {'race_no': 12, 'old': '16:30', 'new': '17:30', 'reason': '今の締切から60分以上離れている'}]})
        out = ' '.join(str(c.args[0]) for c in p.call_args_list)
        self.assertIn('[締切の取り込みを見送り] 福岡 12R 16:30 → 17:30(今の締切から60分以上離れている)', out)
        self.assertEqual(deadline_sync.REJECTED, [('2026-12-07', '福岡', 12, '16:30', '17:30', '今の締切から60分以上離れている')])
        self.assertEqual(deadline_sync.OVERRIDES, {}, '見送った値で締切を上書きしない')
        self.assertEqual(deadline_sync.deadline_ts(race), race['_deadline_ts'])

    def test_revived_race_is_fetched_and_predicted_right_away(self):
        rev = {'race_id': 109, 'date': '2026-12-07', 'venue': '福岡', 'race_no': 9, 'scheduled_time': '14:59:00',
               'seconds_until_deadline': 540}
        deadline_sync.note_schedule('2026-12-07', '福岡', {'changes': [], 'revived': [rev]})
        calls = []
        with mock.patch.object(scrape_live, '_scrape_beforeinfo_for_race', side_effect=lambda r: calls.append('before')), \
             mock.patch.object(scrape_live, '_scrape_odds_for_race', side_effect=lambda r: calls.append('odds')), \
             mock.patch.object(scrape_live, '_predict', side_effect=lambda r: calls.append('predict') or 'ok'):
            n = scrape_live.handle_revived(seen={110})
            self.assertEqual(n, 1)
            self.assertEqual(calls, ['before', 'odds', 'predict'])
            # 同じ実行の中で2回目は処理しない・もともと対象のレースは処理しない
            deadline_sync.note_schedule('2026-12-07', '福岡', {'revived': [rev, {**rev, 'race_id': 110, 'race_no': 10}]})
            self.assertEqual(scrape_live.handle_revived(seen={109, 110}), 0)

    def test_send_odds_passes_table_and_notes_changes(self):
        sent = {}

        def post(url, json, timeout):
            sent.update(json)
            return Resp(data={'ok': 120, 'schedule': {'changes': [
                {'race_id': 110, 'race_no': 10, 'old': '15:18', 'new': '15:28', 'seconds_until_deadline': 900}]}})
        with mock.patch.object(scrape_live.requests, 'post', side_effect=post):
            self.assertTrue(scrape_live.send_odds('2026-12-07', '福岡', 10, {'1-2-3': 5.0}, None, OFFICIAL))
        self.assertEqual(sent['data']['deadlines'], OFFICIAL)
        self.assertIn(('2026-12-07', '福岡', 10), deadline_sync.OVERRIDES)


class ResultPageTest(unittest.TestCase):
    def test_posts_only_when_this_race_differs(self):
        html = fixture('beforeinfo_fukuoka9_20261207.html')   # 結果ページにも同じ表がある
        with mock.patch.object(fetch_results_live.requests, 'post', return_value=Resp(data={'changes': []})) as p:
            fetch_results_live.sync_deadline({'date': '2026-12-07', 'venue': '福岡', 'race_no': 8, 'scheduled_time': '14:14:00'}, html)
            p.assert_not_called()
            fetch_results_live.sync_deadline({'date': '2026-12-07', 'venue': '福岡', 'race_no': 9, 'scheduled_time': '14:44:00'}, html)
            p.assert_called_once()
            body = p.call_args.kwargs['json']
            self.assertEqual((body['source'], body['deadlines'][9]), ('raceresult', '14:59'))


if __name__ == '__main__':
    unittest.main()
