# -*- coding: utf-8 -*-
"""scrape_live.py の全体の時間の上限(2026-12-12〜)。
12/12 10:45・11:30 は、フェーズ1のはみ出しとセットアップで 900秒(timeout-minutes: 15)に届いて打ち切られた。
"""
import os
import sys
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(HERE, '..', '..'))

import scrape_live  # noqa: E402


class Phase2BudgetTest(unittest.TestCase):
    def setUp(self):
        self._start = scrape_live.RUN_START
        scrape_live.RUN_START = 1000.0

    def tearDown(self):
        scrape_live.RUN_START = self._start

    def test_normal_phase1_keeps_full_phase2_budget(self):
        # フェーズ1が予算どおり 300秒で終われば、フェーズ2は 540秒のまま(合計 840 > 780 なので 480秒)
        self.assertEqual(scrape_live.phase2_budget(1000.0 + 200), 540)
        self.assertEqual(scrape_live.phase2_budget(1000.0 + 300), 480)

    def test_overrun_of_phase1_shrinks_phase2(self):
        # 12/12 のようにフェーズ1が 330秒かかったら、フェーズ2は残りの 450秒
        self.assertEqual(scrape_live.phase2_budget(1000.0 + 330), 450)
        self.assertEqual(scrape_live.phase2_budget(1000.0 + 900), 0)

    def test_total_leaves_margin_under_job_timeout(self):
        # セットアップ 30秒 + 全体の上限 + 最後の1件の余白 が 900秒に収まる
        self.assertLessEqual(30 + scrape_live.TOTAL_BUDGET_SEC + 60, 900)


if __name__ == '__main__':
    unittest.main()
