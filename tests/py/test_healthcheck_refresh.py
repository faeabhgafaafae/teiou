# -*- coding: utf-8 -*-
"""毎時のヘルスチェックの最後に、管理画面の集計と前日より前の警告の確認し直しを頼む(admin_refresh.php。2026-12-29〜)。
失敗してもヘルスチェックは止めない"""
import os
import sys
import unittest
from unittest import mock

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..'))
import healthcheck as hc  # noqa: E402


class RefreshAdminTest(unittest.TestCase):
    def test_posts_key_in_body_and_prints_resolved(self):
        res = mock.Mock()
        res.json.return_value = {'resolved': [{'date': '2026-12-26', 'check': 'results', 'text': '未清算 0R・中止 12R'}], 'sec': {'top1': 2.0}}
        with mock.patch.object(hc, 'DRY_RUN', False), mock.patch.object(hc, 'API_KEY', 'k'), \
             mock.patch.object(hc.api_retry, 'request', return_value=res) as req, mock.patch('builtins.print') as p:
            hc.refresh_admin()
        self.assertEqual(('POST', hc.ADMIN_REFRESH_URL), req.call_args.args)
        self.assertEqual({'api_key': 'k'}, req.call_args.kwargs['json'])
        self.assertNotIn('params', req.call_args.kwargs)
        self.assertIn('未清算 0R・中止 12R', ''.join(str(c) for c in p.call_args_list))

    def test_prints_finished_judgements_only_when_returned(self):
        for judged, n in [([], 0), ([{'title': '一撃重視の2回目', 'text': '条件を満たさず、一撃重視は v2 のまま'}], 1)]:
            res = mock.Mock()
            res.json.return_value = {'sec': {}, 'judged': judged}
            with mock.patch.object(hc, 'DRY_RUN', False), mock.patch.object(hc.api_retry, 'request', return_value=res), \
                 mock.patch('builtins.print') as p:
                hc.refresh_admin()
            out = [c.args[0] for c in p.call_args_list if c.args and '[判定]' in str(c.args[0])]
            self.assertEqual(n, len(out))
            if n:
                self.assertIn('一撃重視は v2 のまま', out[0])

    def test_failure_does_not_stop_the_run(self):
        with mock.patch.object(hc, 'DRY_RUN', False), mock.patch('builtins.print'), \
             mock.patch.object(hc.api_retry, 'request', side_effect=RuntimeError('x')):
            hc.refresh_admin()


if __name__ == '__main__':
    unittest.main()
