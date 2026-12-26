# -*- coding: utf-8 -*-
"""api_retry.py: こちらのサーバーへの送信は、5xx・接続の失敗なら 5秒・15秒・30秒待って送り直す(2026-12-15〜)。
共有の DB サーバーの混雑(docs/server_500_20261215.md)が引くのを待って取り直す"""
import os
import sys
import unittest
from unittest import mock

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(HERE, '..', '..'))

import requests  # noqa: E402
import api_retry  # noqa: E402
import scrape_block_report as sbr  # noqa: E402


def _res(code, text='{}'):
    r = requests.Response()
    r.status_code = code
    r._content = text.encode('utf-8')
    r.encoding = 'utf-8'
    return r


class ApiRetryTest(unittest.TestCase):
    def setUp(self):
        p = mock.patch.object(api_retry.time, 'sleep')
        self.sleep = p.start()
        self.addCleanup(p.stop)
        q = mock.patch('builtins.print')
        self.print = q.start()
        self.addCleanup(q.stop)

    def logs(self) -> str:
        return ' '.join(str(c) for c in self.print.call_args_list)

    def waits(self) -> list:
        return [c.args[0] for c in self.sleep.call_args_list]

    def test_waits_grow_until_the_server_answers(self):
        seq = [_res(500, '{"error":"DB接続失敗"}'), _res(503), _res(200)]
        with mock.patch.object(requests, 'post', side_effect=seq) as post:
            r = api_retry.request('POST', 'https://x/a.php', label='a.php', json={'k': 1}, timeout=5)
        self.assertEqual((r.status_code, post.call_count), (200, 3))
        self.assertEqual(self.waits(), [5, 15])
        self.assertIn('DB接続失敗', self.logs(), '失敗の中身をログに残す')
        self.assertIn('a.php は 2回目の送り直しで成功', self.logs(), '送り直しで救えた回数を数えられる')
        for c in post.call_args_list:
            self.assertEqual(c.kwargs, {'json': {'k': 1}, 'timeout': 5}, '毎回同じ中身を送る')

    def test_gives_up_after_three_retries_and_returns_the_last_response(self):
        with mock.patch.object(requests, 'get', side_effect=[_res(500)] * 3 + [_res(503, 'busy')]) as get:
            r = api_retry.request('GET', 'https://x/a.php', label='a.php', timeout=5)
        self.assertEqual((r.status_code, get.call_count), (503, 4))
        self.assertEqual(self.waits(), [5, 15, 30])
        self.assertIn('a.php は送り直しても失敗(503 busy)', self.logs())

    def test_4xx_is_not_retried(self):
        with mock.patch.object(requests, 'post', return_value=_res(400)) as post:
            r = api_retry.request('POST', 'https://x/a.php')
        self.assertEqual((r.status_code, post.call_count), (400, 1))
        self.sleep.assert_not_called()

    def test_connection_error_and_timeout_are_retried_then_raised(self):
        for exc in (requests.ConnectionError('reset'), requests.Timeout('slow')):
            self.sleep.reset_mock()
            with mock.patch.object(requests, 'post', side_effect=exc) as post:
                with self.assertRaises(type(exc)):
                    api_retry.request('POST', 'https://x/a.php')
            self.assertEqual(post.call_count, 4, type(exc).__name__)

    def test_unreachable_server_exits_with_code_3_only_in_live_jobs(self):
        # 2026-12-27〜 送り直しても繋がらなければ、live.yml のジョブ(UNREACHABLE_EXIT=1)は終了コード 3 で終える
        for exc in (requests.ConnectTimeout('connect timeout'),
                    requests.ConnectionError('HTTPSConnectionPool: Max retries exceeded (Caused by NewConnectionError(...))')):
            self.assertTrue(api_retry.is_unreachable(exc), exc)
            with mock.patch.dict(os.environ, {'UNREACHABLE_EXIT': '1'}, clear=False), \
                 mock.patch.object(requests, 'get', side_effect=[exc] * 4) as get:
                with self.assertRaises(SystemExit) as cm:
                    api_retry.request('GET', 'https://x/get_pending_races.php', label='get_pending_races.php')
            self.assertEqual((cm.exception.code, get.call_count), (3, 4), '送り直し(5・15・30秒)のあとで終える')
            self.assertIn('[unreachable]', self.logs())
            # live.yml 以外(UNREACHABLE_EXIT なし)・記録の送信(exit_on_unreachable=False)は今までどおり例外を投げる
            with mock.patch.dict(os.environ, {'UNREACHABLE_EXIT': ''}, clear=False), \
                 mock.patch.object(requests, 'get', side_effect=[exc] * 4):
                with self.assertRaises(type(exc)):
                    api_retry.request('GET', 'https://x/a.php')
            with mock.patch.dict(os.environ, {'UNREACHABLE_EXIT': '1'}, clear=False), \
                 mock.patch.object(requests, 'get', side_effect=[exc] * 4):
                with self.assertRaises(type(exc)):
                    api_retry.request('GET', 'https://x/a.php', exit_on_unreachable=False)

    def test_slow_or_broken_responses_are_not_unreachable(self):
        # 読み取りの時間切れ・途中で切れた応答・5xx はサーバー側の混雑。ランナーを替えても直らないので、やり直さない
        for exc in (requests.ReadTimeout('read timeout'), requests.ConnectionError('Connection reset by peer'),
                    requests.exceptions.ChunkedEncodingError('broken')):
            self.assertFalse(api_retry.is_unreachable(exc), exc)
            with mock.patch.dict(os.environ, {'UNREACHABLE_EXIT': '1'}, clear=False), \
                 mock.patch.object(requests, 'get', side_effect=[exc] * 4):
                with self.assertRaises(type(exc)):
                    api_retry.request('GET', 'https://x/a.php')
        with mock.patch.dict(os.environ, {'UNREACHABLE_EXIT': '1'}, clear=False), \
             mock.patch.object(requests, 'get', side_effect=[_res(500)] * 4):
            self.assertEqual(api_retry.request('GET', 'https://x/a.php').status_code, 500)

    def test_block_report_send_never_exits(self):
        with mock.patch.dict(os.environ, {'UNREACHABLE_EXIT': '1', 'SCRAPE_BLOCK_REPORT': '1'}, clear=False), \
             mock.patch.object(requests, 'post', side_effect=[requests.ConnectTimeout('x')] * 3):
            sbr.send('unreachable', 'scrape_live', 1)   # 送れなくても止めない(SystemExit にならない)
        self.assertIn('記録を送れませんでした', self.logs())

    def test_until_stops_retrying_when_the_job_budget_runs_out(self):
        with mock.patch.object(api_retry.time, 'monotonic', return_value=100.0), \
             mock.patch.object(requests, 'get', return_value=_res(500)) as get:
            r = api_retry.request('GET', 'https://x/a.php', until=110.0)   # 5秒は待てるが 15秒は待てない
        self.assertEqual((r.status_code, get.call_count), (500, 2))
        self.assertEqual(self.waits(), [5])
        self.assertIn('時間が足りないので送り直さない', self.logs())

    def test_keep_going_false_stops_retrying(self):
        """締切を過ぎたら予想・買い目の作り直しを送り直さない"""
        alive = iter([True, False])
        with mock.patch.object(requests, 'get', return_value=_res(500)) as get:
            api_retry.request('GET', 'https://x/api_predict.php', keep_going=lambda: next(alive))
        self.assertEqual(get.call_count, 2)
        self.assertIn('送り直しの条件を外れたので送り直さない', self.logs())

    def test_need_json_retries_an_html_error_page(self):
        with mock.patch.object(requests, 'post', side_effect=[_res(200, '<html>Service Unavailable</html>'),
                                                              _res(200, '{"ok": 1}')]) as post:
            r = api_retry.request('POST', 'https://x/a.php', need_json=True)
        self.assertEqual((r.json(), post.call_count), ({'ok': 1}, 2))

    def test_without_need_json_html_is_returned_as_is(self):
        with mock.patch.object(requests, 'post', return_value=_res(200, '<html></html>')) as post:
            api_retry.request('POST', 'https://x/a.php')
        self.assertEqual(post.call_count, 1)

    def test_block_report_logs_a_failed_send_with_the_same_send_id(self):
        with mock.patch.dict(os.environ, {'SCRAPE_BLOCK_REPORT': '1', 'API_KEY': 'k'}), \
             mock.patch.object(sbr, 'runner_region', return_value='us-west-2'), \
             mock.patch.object(sbr, 'run_at_jst', return_value=None), \
             mock.patch.object(requests, 'post', side_effect=[_res(500), _res(500), _res(500, 'boom')]) as post:
            sbr.send('recovered', 'fetch_results_live', 2)
        self.assertEqual(post.call_count, 3, 'ジョブの終わりぎわにも呼ぶので 5秒・15秒の2回まで')
        self.assertEqual(self.waits(), [5, 15])
        self.assertIn('記録を送れませんでした(recovered fetch_results_live): 500 boom', self.logs())
        ids = {c.kwargs['json']['send_id'] for c in post.call_args_list}
        self.assertEqual(len(ids), 1, '送り直しでも同じ send_id(サーバーが2回目を残さない)')


class CallersUseRetryTest(unittest.TestCase):
    """GitHub Actions からこちらの API を呼ぶ所は、すべて api_retry.request を通す"""
    CALLERS = ['fetch_results_live.py', 'pregenerate_upcoming.py', 'scrape_live.py', 'scrape_boatrace.py',
               'scrape_racelist.py', 'scrape_odds_all.py', 'download_results.py', 'backfill_beforeinfo.py',
               'backfill_odds_from_gap.py', 'generate_strategies_for_date.py', 'check_export_csv.py',
               'healthcheck.py', 'scrape_block_report.py', 'prefinal_refetch.py']

    def test_no_direct_requests_to_our_api(self):
        import re
        root = os.path.join(HERE, '..', '..')
        for f in self.CALLERS:
            src = open(os.path.join(root, f), encoding='utf-8').read()
            # requests.get/post で URL の変数を直接呼んでいる所(公式サイトの取得は boatrace_http.fetch)
            direct = [m.group(0) for m in re.finditer(r'requests\.(get|post)\((\w+)', src)]
            self.assertEqual(direct, [], f)
            self.assertIn('api_retry.request(', src, f)


if __name__ == '__main__':
    unittest.main()
