# -*- coding: utf-8 -*-
"""
poll_exhibit.py — 展示タイム・展示ST が公式サイト(直前情報ページ)に出る時刻と、こちらの DB にそろう時刻
(get_pending_races.php の needs_scrape)を記録する(2026-12-06。読み取り専用。docs/exhibit_timing_20261206.md)。

締切まで45分〜4時間のレースを場ごとに数レース選び、締切の約50分前から締切の1分後まで、2分ごとに直前情報ページを読む。
使い方(リポジトリの直下で。キーは環境変数から読み、表示しない):
  API_KEY=... python tools/exhibit_timing_20261206/poll_exhibit.py OUT.jsonl [場ごとのレース数]
"""
import datetime as dt
import json
import os
import sys
import time

import requests

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..'))
from scrape_boatrace import scrape_beforeinfo  # noqa: E402
from fetch_results_live import JCD  # noqa: E402

JST = dt.timezone(dt.timedelta(hours=9))
INTERVAL = 120


def api_get(path, params):
    r = requests.get('https://2410049.moo.jp/' + path, params={**params, 'api_key': os.environ['API_KEY']}, timeout=60)
    r.raise_for_status()
    return r.json()


def deadline(r):
    return dt.datetime.strptime(r['date'] + ' ' + r['scheduled_time'][:5], '%Y-%m-%d %H:%M').replace(tzinfo=JST)


def main(out, per_venue=2):
    now = dt.datetime.now(JST)
    today = now.strftime('%Y-%m-%d')
    allr = api_get('get_pending_races.php', {'date': today, 'all': '1'})['races']
    by_v = {}
    for r in allr:
        if 45 * 60 <= (deadline(r) - now).total_seconds() <= 4 * 3600:
            by_v.setdefault(r['venue'], []).append(r)
    targets = []
    for rs in by_v.values():
        rs.sort(key=deadline)
        targets += rs[::max(1, len(rs) // per_venue)][:per_venue]
    targets.sort(key=deadline)
    print('targets', [(r['venue'], r['race_no'], r['scheduled_time'][:5]) for r in targets], flush=True)
    f = open(out, 'a', encoding='utf-8')
    while True:
        now = dt.datetime.now(JST)
        live = [r for r in targets if -60 <= (deadline(r) - now).total_seconds() <= 50 * 60]
        if not live and all((deadline(r) - now).total_seconds() < -60 for r in targets):
            break
        pend = {}
        try:
            for p in api_get('get_pending_races.php', {'date': today})['races']:
                pend[p['race_id']] = p.get('needs_scrape')
        except Exception as e:
            print('pending err', e, flush=True)
        for r in live:
            try:
                d = scrape_beforeinfo(JCD[r['venue']], int(r['race_no']), today.replace('-', ''))
                ex = sum(1 for p in d['players'] if p.get('exhibit_time')) if d else None
                st = sum(1 for s in d['start_exhibition'] if s and s.get('st') is not None) if d else None
            except Exception:
                ex = st = None
            rec = {'t': dt.datetime.now(JST).strftime('%H:%M:%S'), 'race_id': r['race_id'], 'venue': r['venue'],
                   'race_no': r['race_no'], 'deadline': r['scheduled_time'][:5],
                   'min_to_deadline': round((deadline(r) - dt.datetime.now(JST)).total_seconds() / 60, 1),
                   'official_exhibit': ex, 'official_st': st, 'db_needs_scrape': pend.get(r['race_id'])}
            f.write(json.dumps(rec, ensure_ascii=False) + '\n')
            f.flush()
            time.sleep(1.5)
        time.sleep(max(5, INTERVAL - (dt.datetime.now(JST) - now).total_seconds()))
    print('done', flush=True)


if __name__ == '__main__':
    main(sys.argv[1], int(sys.argv[2]) if len(sys.argv) > 2 else 2)
