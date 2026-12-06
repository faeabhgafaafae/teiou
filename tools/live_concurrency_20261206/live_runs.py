# -*- coding: utf-8 -*-
"""
live_runs.py — live.yml の実行を日ごとにまとめる(2026-12-06。読み取り専用。gh CLI を使う)

  python live_runs.py 2026-12-06 [2026-12-07 ...]

日ごと(日本時間)に:
  - 起動の種類(workflow_dispatch = cron-job.org / schedule = GitHub の予備の定期起動)ごとの回数と結果
  - キャンセルされた回と、その中で途中で止まったジョブ(開始してからキャンセルされたもの)
  - ジョブごとの開始の遅れ(実行が作られた時刻 → ジョブの開始。順番待ちの時間を含む)の中央値・90%点・最大
"""
import datetime as dt
import json
import statistics
import subprocess
import sys

JST = dt.timezone(dt.timedelta(hours=9))


def gh(args):
    out = subprocess.run(['gh'] + args, capture_output=True, text=True, encoding='utf-8', check=True).stdout
    return json.loads(out)


def ts(s):
    return dt.datetime.fromisoformat(s.replace('Z', '+00:00')) if s else None


def q(xs, p):
    xs = sorted(xs)
    return xs[min(len(xs) - 1, int(round(p * (len(xs) - 1))))]


def day(date):
    d0 = dt.datetime.fromisoformat(date).replace(tzinfo=JST)
    lo, hi = d0.astimezone(dt.timezone.utc), (d0 + dt.timedelta(days=1)).astimezone(dt.timezone.utc)
    runs = gh(['run', 'list', '-w', 'live.yml', '--limit', '300', '--created',
               f'{lo:%Y-%m-%dT%H:%M:%SZ}..{hi:%Y-%m-%dT%H:%M:%SZ}',
               '--json', 'databaseId,createdAt,event,status,conclusion'])
    print(f'## {date}(日本時間) live.yml {len(runs)}回')
    by = {}
    for r in runs:
        k = (r['event'], r['conclusion'] or r['status'])
        by[k] = by.get(k, 0) + 1
    for k, n in sorted(by.items()):
        print(f'  {k[0]:18s} {k[1]:12s} {n}')
    delays, cut = {}, []
    for r in runs:
        if r['status'] != 'completed':
            continue
        jobs = gh(['run', 'view', str(r['databaseId']), '--json', 'jobs'])['jobs']
        created = ts(r['createdAt'])
        for j in jobs:
            st = ts(j.get('startedAt'))
            if j['conclusion'] in ('skipped',) or st is None:
                continue
            delays.setdefault(j['name'], []).append((st - created).total_seconds())
            if j['conclusion'] == 'cancelled':
                cut.append((created.astimezone(JST).strftime('%H:%M'), r['event'], j['name'],
                            round((ts(j['completedAt']) - st).total_seconds() / 60, 1)))
    print(f'  途中で止まったジョブ: {len(cut)}件')
    for c in cut:
        print(f'    {c[0]} {c[1]} {c[2]}(開始から {c[3]}分で停止)')
    print('  ジョブの開始の遅れ(秒): 中央値 / 90% / 最大 (件数)')
    for name, xs in sorted(delays.items()):
        print(f'    {name:22s} {statistics.median(xs):6.0f} / {q(xs, .9):6.0f} / {max(xs):6.0f} ({len(xs)})')


if __name__ == '__main__':
    for d in sys.argv[1:]:
        day(d)
