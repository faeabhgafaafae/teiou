# -*- coding: utf-8 -*-
"""公式サイトの 403 で止めたあとのやり直しの判断と記録(scrape_block_report.py / boatrace_http.py。2026-12-13〜)"""
import datetime as dt
import os
import sys
import unittest
from unittest import mock

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(HERE, '..', '..'))

import boatrace_http  # noqa: E402
import scrape_block_report as sbr  # noqa: E402

UTC = dt.timezone.utc
T0 = dt.datetime(2026, 12, 13, 0, 45, 0, tzinfo=UTC)   # その回の起動


def at(sec):
    return T0 + dt.timedelta(seconds=sec)


class DecideTest(unittest.TestCase):
    def test_retry_only_when_stopped_within_ten_minutes(self):
        self.assertTrue(sbr.decide(T0, at(35)), 'ふつうは最初の数秒〜数十秒で止まる')
        self.assertTrue(sbr.decide(T0, at(600)))
        self.assertFalse(sbr.decide(T0, at(601)), '次の起動まで5分を切ったら、やり直さない')

    def test_budget_ends_thirteen_minutes_after_the_trigger(self):
        self.assertEqual(sbr.budget(T0, at(70), 'scrape_live'), 710)
        self.assertEqual(sbr.budget(T0, at(70), 'pregenerate_upcoming'), 360, 'ジョブごとの上限')
        self.assertEqual(sbr.budget(T0, at(10), 'fetch_results_live'), 770)
        self.assertEqual(sbr.budget(T0, at(900), 'scrape_live'), 0)
        # 10分で止まってやり直しても、起動の13分後(次の起動の2分前)までに終わる
        self.assertLessEqual(600 + 60 + sbr.budget(T0, at(660), 'scrape_live'), 900 - 120)

    def test_retry_job_is_skipped_when_too_little_time_is_left(self):
        with mock.patch.object(sbr, 'run_created_at', return_value=T0), \
             mock.patch.object(sbr.dt, 'datetime', wraps=dt.datetime) as m, \
             mock.patch.object(sbr, 'send') as send, \
             mock.patch('builtins.print') as p:
            m.now.return_value = at(600)
            sbr.main(['x', 'budget', 'scrape_live'])
        out = [c.args[0] for c in p.call_args_list if not c.kwargs.get('file')]
        self.assertEqual(out, ['budget=180', 'run=false', 'run_at=2026-12-13 09:45:00'], '起動時刻(JST)をやり直しへ渡す')
        send.assert_called_once_with('skipped', 'scrape_live', 2)

    def test_decide_prints_outputs_and_records_skip(self):
        with mock.patch.object(sbr, 'run_created_at', return_value=T0), \
             mock.patch.object(sbr.dt, 'datetime', wraps=dt.datetime) as m, \
             mock.patch.object(sbr, 'send') as send, \
             mock.patch('builtins.print') as p:
            m.now.return_value = at(30)
            sbr.main(['x', 'decide', 'fetch_results_live'])
            m.now.return_value = at(700)
            sbr.main(['x', 'decide', 'fetch_results_live'])
        out = [c.args[0] for c in p.call_args_list if not c.kwargs.get('file')]
        self.assertEqual(out, ['retry=true', 'cause=blocked', 'retry=false', 'cause=blocked'])
        send.assert_called_once_with('skipped', 'fetch_results_live', 1)

    def test_unreachable_is_retried_like_403_but_not_sent_from_the_first_runner(self):
        # 2026-12-27〜 こちらのサーバーに繋がらず止まった(終了コード 3)。この runner からは記録を送れないので送らない
        with mock.patch.object(sbr, 'run_created_at', return_value=T0), \
             mock.patch.object(sbr.dt, 'datetime', wraps=dt.datetime) as m, \
             mock.patch.object(sbr, 'send') as send, \
             mock.patch('builtins.print') as p:
            m.now.return_value = at(200)
            sbr.main(['x', 'decide', 'scrape_live', 'unreachable'])
            m.now.return_value = at(700)
            sbr.main(['x', 'decide', 'scrape_live', 'unreachable'])
        out = [c.args[0] for c in p.call_args_list if not c.kwargs.get('file')]
        self.assertEqual(out, ['retry=true', 'cause=unreachable', 'retry=false', 'cause=unreachable'])
        send.assert_not_called()

    def test_retry_runner_records_the_unreachable_first_runner(self):
        with mock.patch.object(sbr, 'run_created_at', return_value=T0), \
             mock.patch.object(sbr.dt, 'datetime', wraps=dt.datetime) as m, \
             mock.patch.object(sbr, 'send') as send, \
             mock.patch.dict(os.environ, {'FIRST_CAUSE': 'unreachable'}, clear=False), \
             mock.patch('builtins.print') as p:
            m.now.return_value = at(240)
            sbr.main(['x', 'budget', 'pregenerate_upcoming'])
        send.assert_called_once_with('unreachable', 'pregenerate_upcoming', 1)
        out = [c.args[0] for c in p.call_args_list if not c.kwargs.get('file')]
        self.assertEqual(out[:2], ['budget=360', 'run=true'])

    def test_bad_cause_is_rejected(self):
        with mock.patch('builtins.print'):
            self.assertEqual(sbr.main(['x', 'decide', 'scrape_live', 'oops']), 2)


class BlockHookTest(unittest.TestCase):
    def setUp(self):
        self._abort = boatrace_http.abort_after_blocks
        boatrace_http.blocked_consecutive = 0

    def tearDown(self):
        boatrace_http.abort_after_blocks = self._abort
        boatrace_http.blocked_consecutive = 0

    def _res(self, code):
        r = mock.Mock()
        r.status_code = code
        r.url = 'https://www.boatrace.jp/owpc/pc/race/odds3t?rno=4&jcd=20&hd=20261213'
        return r

    def test_first_403_stops_the_runner_and_reports(self):
        boatrace_http.abort_after_blocks = 1
        with mock.patch.dict(os.environ, {'SCRAPE_BLOCK_REPORT': '1', 'SCRAPE_JOB': 'scrape_live', 'API_KEY': 'k',
                                          'GITHUB_RUN_ID': '123', 'LIVE_RUN_AT': '2026-12-13 09:45:00'}, clear=False), \
             mock.patch.object(sbr, 'runner_region', return_value='us-east-1'), \
             mock.patch.object(sbr.requests, 'post') as post, \
             mock.patch('builtins.print') as p:
            with self.assertRaises(SystemExit) as cm:
                boatrace_http.check_blocked(self._res(403))
        self.assertEqual(cm.exception.code, 2)
        body = post.call_args.kwargs['json']
        self.assertEqual({k: body[k] for k in ('mode', 'kind', 'job', 'attempt', 'run_id', 'region', 'run_at')},
                         {'mode': 'add', 'kind': 'blocked', 'job': 'scrape_live', 'attempt': 1, 'run_id': '123', 'region': 'us-east-1',
                          'run_at': '2026-12-13 09:45:00'})
        self.assertTrue(any('このランナーは公式サイトに拒否されている(場所 us-east-1)' in str(c.args[0]) for c in p.call_args_list))

    def test_other_workflows_do_not_report(self):
        boatrace_http.abort_after_blocks = 5
        env = {k: v for k, v in os.environ.items() if k != 'SCRAPE_BLOCK_REPORT'}
        with mock.patch.dict(os.environ, env, clear=True), mock.patch.object(sbr.requests, 'post') as post, \
             mock.patch('builtins.print'):
            for _ in range(4):
                with self.assertRaises(boatrace_http.BlockedError):
                    boatrace_http.check_blocked(self._res(403))
            with self.assertRaises(SystemExit):
                boatrace_http.check_blocked(self._res(403))
        post.assert_not_called()

    def test_recovered_is_reported_only_from_a_clean_retry(self):
        with mock.patch.dict(os.environ, {'SCRAPE_BLOCK_REPORT': '1', 'LIVE_RETRY': '1'}), \
             mock.patch.object(sbr, 'send') as send:
            sbr.on_exit(0, 30)
            sbr.on_exit(1, 30)
            sbr.on_exit(0, 0)
        send.assert_called_once_with('recovered')
        with mock.patch.dict(os.environ, {'SCRAPE_BLOCK_REPORT': '1', 'LIVE_RETRY': ''}), \
             mock.patch.object(sbr, 'send') as send:
            sbr.on_exit(0, 30)
        send.assert_not_called()


class RunAtTest(unittest.TestCase):
    def setUp(self):
        self._env = dict(os.environ)

    def tearDown(self):
        os.environ.clear()
        os.environ.update(self._env)

    def test_run_at_from_env_or_github(self):
        with mock.patch.dict(os.environ, {'LIVE_RUN_AT': '2026-12-14 16:30:26'}):
            self.assertEqual(sbr.run_at_jst(), '2026-12-14 16:30:26')
        env = {k: v for k, v in os.environ.items() if k not in ('LIVE_RUN_AT', 'GH_TOKEN')}
        with mock.patch.dict(os.environ, env, clear=True):
            self.assertIsNone(sbr.run_at_jst(), 'GitHub に聞けなければ None(記録した時刻で代用される)')
        out = mock.Mock(stdout='2026-12-14T07:30:26Z\n')
        with mock.patch.dict(os.environ, {'LIVE_RUN_AT': '', 'GH_TOKEN': 't', 'GITHUB_RUN_ID': '1', 'GITHUB_REPOSITORY': 'a/b'}), \
             mock.patch.object(sbr.subprocess, 'run', return_value=out):
            self.assertEqual(sbr.run_at_jst(), '2026-12-14 16:30:26')

    def test_force_sends_without_the_live_flag(self):
        env = {k: v for k, v in os.environ.items() if k != 'SCRAPE_BLOCK_REPORT'}
        with mock.patch.dict(os.environ, env, clear=True), mock.patch.object(sbr.requests, 'post') as post, \
             mock.patch.object(sbr, 'runner_region', return_value='us-west-2'), \
             mock.patch.object(sbr, 'run_at_jst', return_value=None):
            sbr.send('blocked', 'healthcheck', 1)
            post.assert_not_called()
            sbr.send('blocked', 'healthcheck', 1, force=True)
        self.assertEqual(post.call_args.kwargs['json']['job'], 'healthcheck')


class BudgetEnvTest(unittest.TestCase):
    def test_scrape_live_budget_follows_env(self):
        import importlib
        import scrape_live
        with mock.patch.dict(os.environ, {'LIVE_BUDGET_SEC': '600'}):
            m = importlib.reload(scrape_live)
            self.assertEqual((m.TOTAL_BUDGET_SEC, m.PHASE1_BUDGET_SEC), (600, 240))
        with mock.patch.dict(os.environ, {'LIVE_BUDGET_SEC': ''}):
            m = importlib.reload(scrape_live)
            self.assertEqual((m.TOTAL_BUDGET_SEC, m.PHASE1_BUDGET_SEC), (780, 300))


if __name__ == '__main__':
    unittest.main()


class NoRetryJobTest(unittest.TestCase):
    """やり直さないジョブ(朝・夜のオッズ取得・締切直前の取り直し)も 403 を記録する(2026-12-29〜)"""

    def test_no_retry_job_sends_noretry(self):
        with mock.patch.dict(os.environ, {'SCRAPE_BLOCK_REPORT': '1', 'SCRAPE_NO_RETRY': '1', 'SCRAPE_JOB': 'scrape_odds_b',
                                          'LIVE_RETRY': ''}), \
             mock.patch.object(sbr, 'runner_region', return_value=''), \
             mock.patch.object(sbr, 'send') as send, mock.patch('builtins.print'):
            sbr.on_blocked('https://www.boatrace.jp/owpc/pc/race/odds3t')
        send.assert_called_once_with('noretry', att=1)

    def test_retry_jobs_still_send_blocked(self):
        with mock.patch.dict(os.environ, {'SCRAPE_BLOCK_REPORT': '1', 'SCRAPE_NO_RETRY': '', 'LIVE_RETRY': ''}), \
             mock.patch.object(sbr, 'runner_region', return_value=''), \
             mock.patch.object(sbr, 'send') as send, mock.patch('builtins.print'):
            sbr.on_blocked('https://www.boatrace.jp/')
        send.assert_called_once_with('blocked')

    def test_no_retry_job_does_not_send_recovered(self):
        with mock.patch.dict(os.environ, {'SCRAPE_BLOCK_REPORT': '1', 'SCRAPE_NO_RETRY': '1', 'LIVE_RETRY': ''}), \
             mock.patch.object(sbr, 'send') as send:
            sbr.on_exit(0, 100)
        send.assert_not_called()
