# -*- coding: utf-8 -*-
"""ヘルスチェック自身が公式サイトの 403 を受けたとき(2026-12-15〜)
- そのチェックは「要対応」にせず、前の記録を上書きしない。次の回でもう一度確かめる
- 2回続けて確認できなければ警告
- 403 は scrape_blocks に job=healthcheck で数え、確認できたら cleared を送る"""
import datetime as dt
import os
import sys
import unittest
from unittest import mock

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(HERE, '..', '..'))

import requests  # noqa: E402
import healthcheck as hc  # noqa: E402
from boatrace_http import BlockedError  # noqa: E402


def _status(streak=0, unsettled=0, races=None):
    return {'checks': [], 'healthcheck_403_streak': streak,
            'summary': {'venues_with_entries': ['丸亀'], 'odds_missing_upcoming': 0, 'upcoming': 4,
                        'races': 12, 'unsettled_past_deadline': unsettled, 'past_deadline': 12, 'missing_strategy': 0},
            'unsettled_races': races or [], 'scrape_blocks': None, 'known_gap': False, 'completeness': None}


class _Base(unittest.TestCase):
    def setUp(self):
        hc.OFFICIAL['blocked'].clear()
        hc.OFFICIAL['ok'] = False
        hc.ALERTS.clear()
        hc.RECORD_ERRORS.clear()
        hc.DISPATCHED.clear()
        self._dry = hc.DRY_RUN
        hc.DRY_RUN = False

    def tearDown(self):
        hc.DRY_RUN = self._dry
        hc.OFFICIAL['blocked'].clear()
        hc.OFFICIAL['ok'] = False
        hc.ALERTS.clear()

    def _run(self, st_today, st_yday, at, venues):
        posted, sent = [], []

        def post(url, params=None, timeout=None, json=None):
            posted.append((json['date'], json['check'], json['status'], json['detail']))
            r = requests.Response(); r.status_code = 200; r._content = b'{}'
            return r

        fixed = dt.datetime(2026, 12, 14, *at, tzinfo=hc.JST)
        with mock.patch.object(hc, 'API_KEY', 'k'), \
             mock.patch.object(hc, 'get_status', side_effect=lambda d: st_today if d == '2026-12-14' else st_yday), \
             mock.patch.object(hc, 'get_today_venues', side_effect=venues), \
             mock.patch.object(hc.requests, 'post', side_effect=post), \
             mock.patch.object(hc.scrape_block_report, 'send', side_effect=lambda *a, **k: sent.append((a, k))), \
             mock.patch.object(hc, 'dispatch', return_value=True), \
             mock.patch.object(hc.time, 'sleep'), \
             mock.patch.object(hc.dt, 'datetime', wraps=dt.datetime) as m, \
             mock.patch('builtins.print'):
            m.now.return_value = fixed
            rc = hc.main()
        return rc, posted, sent

class OfficialBlockedTest(_Base):
    def test_first_403_keeps_the_previous_record_and_counts_the_block(self):
        blocked = BlockedError('403 Forbidden(取得先の WAF に拒否されました): index')
        rc, posted, sent = self._run(_status(0), _status(0), (14, 45), blocked)
        self.assertNotIn('racelist', [p[1] for p in posted], '前の記録を上書きしない')
        self.assertEqual(rc, 0, '要対応にしない')
        self.assertEqual(sent, [(('blocked', 'healthcheck', 1), {'force': True})])

    def test_second_403_in_a_row_is_an_alert(self):
        blocked = BlockedError('403 Forbidden: index')
        rc, posted, sent = self._run(_status(1), _status(0), (15, 20), blocked)
        rl = [p for p in posted if p[1] == 'racelist']
        self.assertEqual(len(rl), 1)
        self.assertEqual(rl[0][2], 'alert')
        self.assertIn('2回続けて確認できていない', rl[0][3])
        self.assertEqual(rc, 1)
        self.assertEqual(sent[0][0], ('blocked', 'healthcheck', 1))

    def test_success_after_a_403_clears_the_streak(self):
        rc, posted, sent = self._run(_status(1), _status(0), (16, 20), lambda hd: ['15'])
        self.assertIn(('2026-12-14', 'racelist', 'ok', '問題なし'), posted)
        self.assertEqual(sent, [(('cleared', 'healthcheck', 1), {'force': True})])
        # 403 が続いていなければ何も送らない
        hc.OFFICIAL['ok'] = False
        rc, posted, sent = self._run(_status(0), _status(0), (17, 20), lambda hd: ['15'])
        self.assertEqual(sent, [])

    def test_other_errors_are_still_an_alert(self):
        rc, posted, sent = self._run(_status(0), _status(0), (10, 20), requests.ConnectionError('timeout'))
        self.assertEqual([p[2] for p in posted if p[1] == 'racelist'], ['alert'], '403 以外は今までどおり')
        self.assertEqual(sent, [])

    def test_cancel_check_403_does_not_alert_results(self):
        races = [{'race_id': i, 'venue': '丸亀', 'race_no': i} for i in range(1, 6)]
        yday = _status(0, unsettled=5, races=races)
        with mock.patch.object(hc, 'fetch', side_effect=BlockedError('403 Forbidden: raceresult')) as f:
            rc, posted, sent = self._run(_status(0), yday, (7, 20), lambda hd: [])
        self.assertEqual(f.call_count, 1, '1回の 403 で打ち切る')
        self.assertNotIn(('2026-12-13', 'results'), [(p[0], p[1]) for p in posted], '再実行も警告もしない')
        self.assertEqual(rc, 0)
        self.assertEqual(sent[0][0], ('blocked', 'healthcheck', 1))
        # 前の回も確認できていなければ警告
        hc.OFFICIAL['blocked'].clear()
        with mock.patch.object(hc, 'fetch', side_effect=BlockedError('403 Forbidden: raceresult')):
            rc, posted, sent = self._run(_status(1), yday, (8, 20), lambda hd: [])
        self.assertEqual([p[2] for p in posted if p[1] == 'results'], ['alert'])


class RacelistNoDataTest(_Base):
    """公式の出走表(1R)が「データなし」の場は、出走表のチェックで数えない(2026-12-15〜。12/14 の大村)"""

    def _page(self, has):
        r = mock.Mock()
        r.text = '<a href="/owpc/pc/data/racersearch/profile?toban=4444">' if has else '<p>データはありません</p>'
        return r

    def test_venue_without_official_racelist_is_not_counted(self):
        with mock.patch.object(hc, 'fetch', return_value=self._page(False)) as f:
            rc, posted, sent = self._run(_status(0), _status(0), (18, 20), lambda hd: ['15', '24'])
        self.assertIn('jcd=24', f.call_args.args[0])
        self.assertIn('rno=1', f.call_args.args[0])
        self.assertIn(('2026-12-14', 'racelist', 'ok', '問題なし'), posted, '大村は数えない')
        self.assertEqual(rc, 0)

    def test_venue_with_official_racelist_is_still_missing(self):
        with mock.patch.object(hc, 'fetch', return_value=self._page(True)),              mock.patch.object(hc, 'dispatch', return_value=True) as d:
            rc, posted, sent = self._run(_status(0), _status(0), (10, 20), lambda hd: ['15', '24'])
        rl = [p for p in posted if p[1] == 'racelist']
        self.assertEqual(rl[0][2], 'retrying')
        self.assertIn('出走表なし 1場(大村)/ 開催2場', rl[0][3])

    def test_403_on_the_racelist_page_is_unconfirmed(self):
        with mock.patch.object(hc, 'fetch', side_effect=BlockedError('403 Forbidden: racelist')):
            rc, posted, sent = self._run(_status(0), _status(0), (18, 20), lambda hd: ['15', '24'])
        self.assertNotIn('racelist', [p[1] for p in posted], '確かめられないので記録を残す')
        self.assertEqual(sent[0][0], ('blocked', 'healthcheck', 1))

    def test_other_errors_keep_counting_the_venue(self):
        with mock.patch.object(hc, 'fetch', side_effect=requests.ConnectionError('timeout')):
            rc, posted, sent = self._run(_status(0), _status(0), (10, 20), lambda hd: ['15', '24'])
        self.assertEqual([p[2] for p in posted if p[1] == 'racelist'], ['retrying'], '確かめられなければ今までどおり')


if __name__ == '__main__':
    unittest.main()
