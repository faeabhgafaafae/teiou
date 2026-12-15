# -*- coding: utf-8 -*-
"""api_retry.py: こちらのサーバーへの記録は 5xx・接続の失敗なら1回だけ送り直す(2026-12-15〜)"""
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

    def test_5xx_then_ok(self):
        with mock.patch.object(requests, 'post', side_effect=[_res(500, '{"error":"DB接続失敗"}'), _res(200)]) as post:
            r = api_retry.request('POST', 'https://x/a.php', json={'k': 1}, timeout=5)
        self.assertEqual(r.status_code, 200)
        self.assertEqual(post.call_count, 2)
        self.sleep.assert_called_once_with(api_retry.RETRY_WAIT_SEC)
        self.assertIn('DB接続失敗', str(self.print.call_args_list[0]), '1回目の失敗の中身をログに残す')

    def test_two_5xx_returns_the_second_response(self):
        with mock.patch.object(requests, 'get', side_effect=[_res(500), _res(503)]) as get:
            r = api_retry.request('GET', 'https://x/a.php', timeout=5)
        self.assertEqual((r.status_code, get.call_count), (503, 2), '送り直しは1回だけ')

    def test_4xx_is_not_retried(self):
        with mock.patch.object(requests, 'post', return_value=_res(400)) as post:
            r = api_retry.request('POST', 'https://x/a.php')
        self.assertEqual((r.status_code, post.call_count), (400, 1))
        self.sleep.assert_not_called()

    def test_connection_error_is_retried_once_then_raises(self):
        with mock.patch.object(requests, 'post', side_effect=requests.ConnectionError('reset')) as post:
            with self.assertRaises(requests.ConnectionError):
                api_retry.request('POST', 'https://x/a.php')
        self.assertEqual(post.call_count, 2)

    def test_block_report_logs_a_failed_send(self):
        with mock.patch.dict(os.environ, {'SCRAPE_BLOCK_REPORT': '1', 'API_KEY': 'k'}), \
             mock.patch.object(sbr, 'runner_region', return_value='us-west-2'), \
             mock.patch.object(sbr, 'run_at_jst', return_value=None), \
             mock.patch.object(requests, 'post', side_effect=[_res(500), _res(500, 'boom')]) as post:
            sbr.send('recovered', 'fetch_results_live', 2)
        self.assertEqual(post.call_count, 2)
        logs = ' '.join(str(c) for c in self.print.call_args_list)
        self.assertIn('記録を送れませんでした(recovered fetch_results_live): 500 boom', logs)


if __name__ == '__main__':
    unittest.main()
