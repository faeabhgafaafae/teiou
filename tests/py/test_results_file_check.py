"""results_file_check.py(成績ファイルの中身の確認)と check_export_csv.py(夜の CSV の確認)のテスト。
python -m unittest discover -s tests/py"""
import os
import sys
import tempfile
import unittest
from datetime import date

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
sys.path.insert(0, ROOT)

import download_results as dr  # noqa: E402
import results_file_check as rc  # noqa: E402
import check_export_csv as cc  # noqa: E402

DAY = date(2026, 11, 18)


def sample():
    with open(os.path.join(os.path.dirname(__file__), 'fixtures', 'k_sample.txt'), encoding='utf-8') as f:
        return f.read()


def run(content, day=DAY):
    recs, pays, sts = dr.parse_txt(content, day)
    off, vd, pend = rc.parse_official(content, dr.normalize_venue, dr.venue_pattern)
    return off, rc.check_day(content, day, recs, pays, sts, off, vd, pend, dr.parse_result_line, dr.parse_status_line)


class ResultsFileCheckTest(unittest.TestCase):
    def test_sample_is_ok(self):
        off, problems = run(sample())
        self.assertEqual([], problems)
        self.assertEqual([('若松', 1, 'cancelled'), ('若松', 2, 'cancelled'), ('徳山', 1, 'ok'), ('徳山', 2, 'ok')],
                         [(r['venue'], r['race_no'], r['status']) for r in off])

    def test_venue_without_results_does_not_stop_the_day(self):
        s = sample().replace('FINALK', '09KBGN\n\n\nボートレース\u3000津\u3000\nデータは、この場の全レース終了後に登録されます。\n\n\n09KEND\nFINALK')
        off, problems = run(s)
        self.assertEqual([], problems, '結果が未登録の場があっても、ほかの場は取り込む')
        self.assertEqual(['津'], rc.parse_official(s, dr.normalize_venue, dr.venue_pattern)[2])
        self.assertEqual(4, len(off))

    def test_wrong_date_stops(self):
        _, problems = run(sample(), date(2026, 11, 19))
        self.assertTrue(any('見出しの日付が対象日と違う' in p for p in problems), problems)

    def test_truncated_file_stops(self):
        s = sample()
        _, problems = run(s[:s.index('FINALK')])
        self.assertTrue(any('FINALK' in p for p in problems), problems)

    def test_missing_result_rows_stop(self):
        s = sample()
        a = s.index('   2R ', s.index('[払戻金]', s.index('徳')) + 200)   # 徳山 2R の成績表
        _, problems = run(s[:a] + s[s.index('18KEND'):])
        self.assertTrue(any('成績の行が無いレース 1件(徳山2R)' in p for p in problems), problems)

    def test_broken_result_line_stops(self):
        s = sample().replace('  03  3 4315 ', '  03 3  4315 ', 1)   # 枠の列がずれた行
        _, problems = run(s)
        self.assertTrue(any(p.startswith('読めない成績の行 1行') for p in problems), problems)

    def test_void_and_dead_heat_summary(self):
        s = sample().replace('           2R  1-2-3     570', '           2R  不成立           \n               1-3-2     600    1-2-3     280\n           3R  中　止\n           9R  1-2-3     570', 1)
        off, _ = run(s)
        self.assertEqual(['ok', 'void', 'cancelled', 'ok'], [r['status'] for r in off if r['venue'] == '徳山'],
                         '同着の2行目(R番号なし)で読み取りを止めない')


class ExportCsvCheckTest(unittest.TestCase):
    def write(self, d, name, text):
        with open(os.path.join(d, name), 'w', encoding='utf-8', newline='') as f:
            f.write(text)

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        d = self.tmp.name
        self.files = {k: os.path.join(d, f'{k}_2026-12-06.csv') for k in cc.HEADERS}
        self.write(d, 'odds_2026-12-06.csv', 'race_id,combo,odds\n10,1-2-3,8.7\n11,1-2-3,9.1\n')
        self.write(d, 'payouts_2026-12-06.csv', 'race_id,combo,amount\n10,1-2-3,870\n11,1-2-3,910\n')
        self.write(d, 'finish_2026-12-06.csv', 'race_id,rank,lane\n10,1,1\n10,2,2\n10,3,3\n11,1,1\n11,2,2\n11,3,3\n')
        self.write(d, 'lr_v3_2026-12-06.csv', 'race_id,date,venue,lane,player_id,x\n10,2026-12-06,戸田,1,5000,0.1\n11,2026-12-06,戸田,1,5001,0.2\n')
        self.status = {os.path.basename(p): '200' for p in self.files.values()}
        self.expected = {'race_ids': [10, 11], 'with_results': 2, 'with_payouts': 2}

    def tearDown(self):
        self.tmp.cleanup()

    def test_ok(self):
        self.assertEqual([], cc.check('2026-12-06', self.files, self.status, self.expected))

    def test_http_error(self):
        self.status['odds_2026-12-06.csv'] = '500'
        self.assertIn('odds_2026-12-06.csv: HTTP 500', cc.check('2026-12-06', self.files, self.status, self.expected))

    def test_wrong_columns_date_and_counts(self):
        self.write(self.tmp.name, 'finish_2026-12-06.csv', '{"error":"x"}\n')
        self.write(self.tmp.name, 'lr_v3_2026-12-06.csv', 'race_id,date,venue,lane,player_id,x\n10,2026-12-05,戸田,1,5000,0.1\n99,2026-12-06,戸田,1,5001,0.2\n')
        self.write(self.tmp.name, 'payouts_2026-12-06.csv', 'race_id,combo,amount\n10,1-2-3,870\n')
        ps = cc.check('2026-12-06', self.files, self.status, self.expected)
        self.assertTrue(any(p.startswith('finish_2026-12-06.csv: 列名が違う') for p in ps), ps)
        self.assertTrue(any('date 列が対象日でない' in p for p in ps), ps)
        self.assertTrue(any('対象日のレースでない race_id' in p for p in ps), ps)
        self.assertTrue(any('payouts のレース数 1' in p for p in ps), ps)

    def test_header_only_is_error(self):
        self.write(self.tmp.name, 'odds_2026-12-06.csv', 'race_id,combo,odds\n')
        self.assertTrue(any('0行' in p for p in cc.check('2026-12-06', self.files, self.status, self.expected)))


if __name__ == '__main__':
    unittest.main()
