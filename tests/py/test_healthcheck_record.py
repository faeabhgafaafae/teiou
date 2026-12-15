# -*- coding: utf-8 -*-
"""healthcheck.py の record(): 記録に失敗しても例外で止めず、残りのチェックを続ける(2026-12-13〜)"""
import os
import sys
import unittest
from unittest import mock

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(HERE, '..', '..'))

import requests  # noqa: E402
import healthcheck as hc  # noqa: E402


def _resp(code, text='{"error": "date / check が不正"}'):
    r = requests.Response()
    r.status_code = code
    r._content = text.encode('utf-8')
    return r


class RecordTest(unittest.TestCase):
    def setUp(self):
        hc.RECORD_ERRORS.clear()
        hc.ALERTS.clear()
        self._dry = hc.DRY_RUN
        hc.DRY_RUN = False

    def tearDown(self):
        hc.DRY_RUN = self._dry
        hc.RECORD_ERRORS.clear()
        hc.ALERTS.clear()

    def test_http_error_is_logged_and_does_not_raise(self):
        with mock.patch.object(hc.requests, 'post', return_value=_resp(400)) as post, \
             mock.patch('builtins.print') as p:
            hc.record('2026-12-13', 'blocked', 'ok', '403 で止まった回なし', False)
            hc.record('2026-12-13', 'odds', 'ok', '問題なし', False)   # 後の記録も続けて送る
        self.assertEqual(post.call_count, 2)
        self.assertEqual(len(hc.RECORD_ERRORS), 2)
        self.assertTrue(hc.RECORD_ERRORS[0].startswith('2026-12-13 blocked ok: 400'))
        logs = [str(c.args[0]) for c in p.call_args_list]
        self.assertTrue(any('[RECORD ERROR] 2026-12-13 blocked ok の記録に失敗' in s and 'check が不正' in s for s in logs))

    def test_connection_error_is_logged_and_does_not_raise(self):
        with mock.patch.object(hc.requests, 'post', side_effect=requests.ConnectionError('down')) as post,              mock.patch.object(hc.api_retry.time, 'sleep') as sleep,              mock.patch.object(hc, 'RETRY_UNTIL', None),              mock.patch('builtins.print'):
            hc.record('2026-12-13', 'racelist', 'alert', 'x', False)
        self.assertEqual(hc.RECORD_ERRORS, ['2026-12-13 racelist alert: down'])
        self.assertEqual(post.call_count, 4, '接続の失敗は 5秒・15秒・30秒待って送り直す(2026-12-15〜)')
        self.assertEqual([c.args[0] for c in sleep.call_args_list], [5, 15, 30])
        ids = {c.kwargs['json']['send_id'] for c in post.call_args_list}
        self.assertEqual(len(ids), 1, '送り直しでも同じ send_id(サーバーが2回目を無視する)')
        self.assertRegex(ids.pop(), r'^[0-9a-f]{32}$')
        self.assertEqual(hc.ALERTS, ['2026-12-13 racelist: x'], '警告は記録の成否と関係なく数える')

    def test_retries_stop_at_the_step_budget(self):
        """ステップの制限(4分)の内側に収める。期限を過ぎていれば送り直さない"""
        with mock.patch.object(hc.requests, 'post', return_value=_resp(500, 'busy')) as post,              mock.patch.object(hc.api_retry.time, 'sleep') as sleep,              mock.patch.object(hc, 'RETRY_UNTIL', 0.0),              mock.patch('builtins.print'):
            hc.record('2026-12-13', 'odds', 'ok', '', False)
        self.assertEqual(post.call_count, 1)
        sleep.assert_not_called()
        self.assertEqual(len(hc.RECORD_ERRORS), 1)

    def test_success_records_nothing(self):
        with mock.patch.object(hc.requests, 'post', return_value=_resp(200, '{"ok": true}')), \
             mock.patch('builtins.print'):
            hc.record('2026-12-13', 'blocked', 'ok', '', False)
        self.assertEqual(hc.RECORD_ERRORS, [])

    def test_run_continues_after_a_failed_record_and_ends_as_failure(self):
        """blocked の記録が 400 でも、そのあとのオッズのチェックと自動の取り直しまで進む"""
        st = {'checks': [], 'summary': {'venues_with_entries': [], 'odds_missing_upcoming': 5, 'upcoming': 6},
              'scrape_blocks': {'stopped': 1, 'unrecovered': 0, 'alert': False, 'detail': 'd'},
              'known_gap': True}
        posted = []

        def post(url, params=None, timeout=None, json=None):
            posted.append(json['check'])
            return _resp(400 if json['check'] == 'blocked' else 200, '{}')

        import datetime as dt
        fixed = dt.datetime(2026, 12, 13, 10, 0, tzinfo=hc.JST)
        with mock.patch.object(hc, 'API_KEY', 'k'), \
             mock.patch.object(hc, 'get_status', return_value=st), \
             mock.patch.object(hc, 'get_today_venues', return_value=[]), \
             mock.patch.object(hc.requests, 'post', side_effect=post), \
             mock.patch.object(hc, 'dispatch', return_value=True) as disp, \
             mock.patch.object(hc.dt, 'datetime', wraps=dt.datetime) as m, \
             mock.patch('builtins.print'):
            m.now.return_value = fixed
            rc = hc.main()
        self.assertIn('blocked', posted)
        self.assertIn('odds', posted, 'blocked の記録の失敗で止まらない')
        disp.assert_called_once_with('odds', None)
        self.assertEqual(rc, 1, '記録の失敗はジョブの失敗として残す')


if __name__ == '__main__':
    unittest.main()
