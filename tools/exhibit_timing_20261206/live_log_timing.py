# -*- coding: utf-8 -*-
"""
live_log_timing.py — live.yml の Actions のログから、今の直前情報の取り込みの時刻と、本番の予想・買い目を固めた時刻を
レースごとに集める(2026-12-06。読み取り専用)。

  python live_log_timing.py <ログのフォルダ(gh run view ID --log の出力 *.log)> <out.csv>

  scrape_live ジョブ   : 「[フェーズ1] 直前情報取得」の中の各レースの行の時刻 = 直前情報を取りに行った時刻
  pregenerate_upcoming : 「[場] NR 締切N分前 ok」の行の時刻 = 予想・買い目を作り直した時刻(締切前の最後のものが本番で固まる)
時刻は Actions のログの時刻(UTC)を JST にしたもの。締切は各行の「締切HH:MM」。
"""
import csv
import datetime as dt
import glob
import os
import re
import sys

JST = dt.timezone(dt.timedelta(hours=9))
LABEL = re.compile(r'\[(\S+?)\] (\d+)R \(締切(\d{1,2}:\d{2})')
PREGEN = re.compile(r'\[(\S+?)\] (\d+)R 締切(-?\d+)分前 ok')
TS = re.compile(r'^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})')


def main(log_dir, out_csv):
    rows = []
    for f in sorted(glob.glob(os.path.join(log_dir, '*.log'))):
        phase = None
        for line in open(f, encoding='utf-8', errors='replace'):
            parts = line.rstrip('\n').split('\t', 2)
            if len(parts) < 3:
                continue
            job, _, rest = parts
            m = TS.match(rest)
            if not m:
                continue
            t = dt.datetime.fromisoformat(m.group(1)).replace(tzinfo=dt.timezone.utc).astimezone(JST)
            txt = rest[28:]
            if job == 'scrape_live':
                if '[フェーズ1]' in txt:
                    phase = 1
                elif '[フェーズ2]' in txt:
                    phase = 2
                mm = LABEL.search(txt)
                if mm and phase == 1:
                    dl = dt.datetime.combine(t.date(), dt.time.fromisoformat(mm.group(3).zfill(5))).replace(tzinfo=JST)
                    rows.append({'kind': 'beforeinfo', 'date': t.date().isoformat(), 'venue': mm.group(1), 'race_no': int(mm.group(2)),
                                 'deadline': mm.group(3).zfill(5), 'at': t.strftime('%H:%M:%S'),
                                 'min_before': round((dl - t).total_seconds() / 60, 1)})
            elif job == 'pregenerate_upcoming':
                mm = PREGEN.search(txt)
                if mm:
                    rows.append({'kind': 'predict', 'date': t.date().isoformat(), 'venue': mm.group(1), 'race_no': int(mm.group(2)),
                                 'deadline': '', 'at': t.strftime('%H:%M:%S'), 'min_before': int(mm.group(3))})
    with open(out_csv, 'w', encoding='utf-8', newline='') as fh:
        w = csv.DictWriter(fh, fieldnames=['kind', 'date', 'venue', 'race_no', 'deadline', 'at', 'min_before'])
        w.writeheader()
        w.writerows(rows)
    print('rows', len(rows))


if __name__ == '__main__':
    main(sys.argv[1], sys.argv[2])
