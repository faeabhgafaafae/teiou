# -*- coding: utf-8 -*-
"""中止確認が時間切れでも前に進む(2026-12-29〜。12/26 三国の全レース中止で、確認が毎回 10/12R で時間切れになり
「未清算 4R」の警告が出続けた)
- 中止と分かっているレース(known_cancelled: 成績ファイル・前の回の確認)は確かめ直さずに数える
- 確かめて中止だったレースは記録する(mark_cancelled。次の回は known_cancelled で返る)
- 時間切れのあとのレースは中止扱いにしない(今までどおり)"""
import os
import sys
import unittest
from unittest import mock

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(HERE, '..', '..'))

import healthcheck as hc  # noqa: E402


class _Res:
    def __init__(self, text):
        self.text = text


def _races(n, known=()):
    return [{'race_id': 100 + i, 'venue': '三国', 'race_no': i, 'known_cancelled': ('live' if i in known else None)}
            for i in range(1, n + 1)]


class CancelledRacesTest(unittest.TestCase):
    def setUp(self):
        self._dry = hc.DRY_RUN
        hc.DRY_RUN = False

    def tearDown(self):
        hc.DRY_RUN = self._dry

    def _run(self, races, budget, fetched, marked):
        def fetch(url, timeout=None):
            fetched.append(url)
            return _Res('<p>レース中止</p>')
        with mock.patch.object(hc, 'fetch', side_effect=fetch), \
             mock.patch.object(hc, 'mark_cancelled', side_effect=marked.append), \
             mock.patch.object(hc.time, 'sleep'), \
             mock.patch('builtins.print'):
            return hc.cancelled_races('2026-12-26', races, budget_sec=budget)

    def test_known_cancelled_are_counted_without_fetching(self):
        fetched, marked = [], []
        out = self._run(_races(12, known=range(1, 13)), 0, fetched, marked)
        self.assertEqual(set(range(101, 113)), out)
        self.assertEqual([], fetched, '確かめ直さない')
        self.assertEqual([], marked)

    def test_resumes_from_where_it_stopped(self):
        # 1回目: 10R まで確かめたところで時間切れ(時計を進めて再現)。確かめた 10R は記録される
        clock = iter([0.0] + [float(i) for i in range(0, 10)] + [999.0] * 10)
        fetched, marked = [], []
        with mock.patch.object(hc.time, 'monotonic', side_effect=lambda: next(clock)):
            out1 = self._run(_races(12), 90, fetched, marked)
        self.assertEqual(set(range(101, 111)), out1)
        self.assertEqual(list(range(101, 111)), marked)
        # 2回目: 記録した 10R は known_cancelled で返り、残りの 2R だけ確かめる
        fetched2, marked2 = [], []
        out2 = self._run(_races(12, known=range(1, 11)), 90, fetched2, marked2)
        self.assertEqual(set(range(101, 113)), out2, '12R すべて中止として数える(未清算 0R)')
        self.assertEqual(2, len(fetched2))
        self.assertEqual([111, 112], marked2)

    def test_not_cancelled_is_not_recorded(self):
        fetched, marked = [], []
        with mock.patch.object(hc, 'fetch', return_value=_Res('<p>結果</p>')), \
             mock.patch.object(hc, 'mark_cancelled', side_effect=marked.append), \
             mock.patch.object(hc.time, 'sleep'), mock.patch('builtins.print'):
            out = hc.cancelled_races('2026-12-26', _races(3), budget_sec=90)
        self.assertEqual(set(), out)
        self.assertEqual([], marked)

    def test_mark_cancelled_posts_to_live_results(self):
        sent = []
        with mock.patch.object(hc, 'API_KEY', 'k'), \
             mock.patch.object(hc.api_retry, 'request', side_effect=lambda *a, **k: sent.append((a, k)) or mock.Mock()):
            hc.mark_cancelled(216551)
        (method, url), kw = sent[0]
        self.assertEqual(('POST', hc.LIVE_URL), (method, url))
        self.assertEqual({'api_key': 'k', 'mode': 'mark', 'race_id': 216551, 'status': 'cancelled'}, kw['json'])


if __name__ == '__main__':
    unittest.main()
