# -*- coding: utf-8 -*-
"""
poll_exhibit.py — 展示タイム・展示ST が公式サイト(直前情報ページ)に出る時刻と、こちらの DB にそろう時刻
(get_pending_races.php の needs_scrape)を記録する(2026-12-06〜。読み取り専用。docs/exhibit_timing_20261206.md)。

使い方(リポジトリの直下で。キーは環境変数から読み、表示しない):
  API_KEY=... python tools/exhibit_timing_20261206/poll_exhibit.py OUT.jsonl [場ごとのレース数] [日付 YYYY-MM-DD ...]

- 日付を渡すと、その日の最初のレースの前まで待ち、その日の全場から場ごとに数レース(1日に散らして)選ぶ。
  日付を渡さなければ今日の、締切まで45分〜4時間のレース(12/6 の初回の計測のやり方)。
- 締切の START_MIN 分前から INTERVAL 秒ごとに直前情報ページを読む。展示タイム・展示ST が全艇そろったら、
  そのレースの公式サイトへの取得はやめ、こちらの DB にそろうか締切を過ぎるまで自サーバー(get_pending_races.php)だけ見る。
  (12/6 の初回は締切の50分前から2分ごと。12/7〜 は公式サイトへのリクエストを減らし、分解能を1分にした)
- 締切が変わったレース(当日の遅れ)は、変更後の締切で計る(2026-12-12〜)。公式ページの締切予定時刻の表と、
  こちらの DB の締切(get_pending_races.php。本番が公式の表で直す)のどちらかで変更が分かったら、その時刻に直す。
  記録の official_deadline は、その回に公式ページで読んだそのレースの締切。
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
INTERVAL = int(os.environ.get('POLL_INTERVAL', '60'))
START_MIN = int(os.environ.get('POLL_START_MIN', '28'))


def api_get(path, params):
    r = requests.get('https://2410049.moo.jp/' + path, params={**params, 'api_key': os.environ['API_KEY']}, timeout=60)
    r.raise_for_status()
    return r.json()


def deadline(r):
    return dt.datetime.strptime(r['date'] + ' ' + r['scheduled_time'][:5], '%Y-%m-%d %H:%M').replace(tzinfo=JST)


def pick(allr, per_venue, lo_sec, hi_sec, now):
    by_v = {}
    for r in allr:
        if r.get('scheduled_time') and lo_sec <= (deadline(r) - now).total_seconds() <= hi_sec:
            by_v.setdefault(r['venue'], []).append(r)
    targets = []
    for rs in by_v.values():
        rs.sort(key=deadline)
        step = max(1, len(rs) // per_venue)
        targets += rs[step // 2::step][:per_venue]   # 1日に散らす
    return sorted(targets, key=deadline)


def run(out, targets, day):
    print(day, 'targets', len(targets), [(r['venue'], r['race_no'], r['scheduled_time'][:5]) for r in targets], flush=True)
    full = {}   # race_id → 公式に全艇そろった(展示タイム, 展示ST)
    f = open(out, 'a', encoding='utf-8')
    n_req = 0
    while True:
        now = dt.datetime.now(JST)
        live = [r for r in targets if -60 <= (deadline(r) - now).total_seconds() <= START_MIN * 60]
        if not live and all((deadline(r) - now).total_seconds() < -60 for r in targets):
            break
        if not live:
            nxt = min(deadline(r) for r in targets if (deadline(r) - now).total_seconds() >= -60)
            time.sleep(max(5, min(600, (nxt - now).total_seconds() - START_MIN * 60)))
            continue
        pend = {}
        try:
            for p in api_get('get_pending_races.php', {'date': day})['races']:
                pend[p['race_id']] = p.get('needs_scrape')
                for r in targets:   # 締切が変わっていれば、変更後の締切にする
                    if r['race_id'] == p['race_id'] and p.get('scheduled_time') and p['scheduled_time'][:5] != r['scheduled_time'][:5]:
                        print(day, r['venue'], r['race_no'], 'R 締切の変更(DB)', r['scheduled_time'][:5], '→', p['scheduled_time'][:5], flush=True)
                        r['scheduled_time'] = p['scheduled_time']
        except Exception as e:
            print('pending err', e, flush=True)
        for r in live:
            rid = r['race_id']
            off_dl = None
            if rid in full:
                ex, st = full[rid]   # 公式はそろった。こちらの DB だけ見る
            else:
                try:
                    d = scrape_beforeinfo(JCD[r['venue']], int(r['race_no']), day.replace('-', ''))
                    n_req += 1
                    ex = sum(1 for p in d['players'] if p.get('exhibit_time')) if d else None
                    st = sum(1 for s in d['start_exhibition'] if s and s.get('st') is not None) if d else None
                    n = len(d['players']) if d else 0
                    off_dl = (d.get('deadlines') or {}).get(int(r['race_no'])) if d else None
                    if off_dl and off_dl != r['scheduled_time'][:5]:
                        print(day, r['venue'], r['race_no'], 'R 締切の変更(公式)', r['scheduled_time'][:5], '→', off_dl, flush=True)
                        r['scheduled_time'] = off_dl + ':00'
                        targets.sort(key=deadline)
                    if n and ex == n and st == n:   # 欠場の艇がいるレースはそろわないので締切まで読む(まれ)
                        full[rid] = (ex, st)
                except Exception:
                    ex = st = None
                time.sleep(1.5)
            rec = {'date': day, 't': dt.datetime.now(JST).strftime('%H:%M:%S'), 'race_id': rid, 'venue': r['venue'],
                   'race_no': r['race_no'], 'deadline': r['scheduled_time'][:5],
                   'min_to_deadline': round((deadline(r) - dt.datetime.now(JST)).total_seconds() / 60, 1),
                   'official_exhibit': ex, 'official_st': st, 'db_needs_scrape': pend.get(rid),
                   'official_deadline': off_dl}
            f.write(json.dumps(rec, ensure_ascii=False) + '\n')
            f.flush()
        # 公式もこちらの DB もそろったレースは対象から外す
        targets = [r for r in targets if not (r['race_id'] in full and pend.get(r['race_id']) is False)]
        if not targets:
            break
        time.sleep(max(5, INTERVAL - (dt.datetime.now(JST) - now).total_seconds()))
    print(day, 'done 公式サイトへの取得', n_req, '回', flush=True)


def main(out, per_venue=2, days=()):
    if not days:
        now = dt.datetime.now(JST)
        today = now.strftime('%Y-%m-%d')
        allr = api_get('get_pending_races.php', {'date': today, 'all': '1'})['races']
        run(out, pick(allr, per_venue, 45 * 60, 4 * 3600, now), today)
        return
    for day in days:
        # 出走表が入るまで待つ(朝の取り込みは 7時台)
        while True:
            now = dt.datetime.now(JST)
            if now.strftime('%Y-%m-%d') > day:
                print(day, 'skip(過ぎた日)', flush=True)
                break
            try:
                allr = api_get('get_pending_races.php', {'date': day, 'all': '1'})['races']
            except Exception as e:
                print('pending err', e, flush=True)
                allr = []
            if now.strftime('%Y-%m-%d') == day and allr:
                run(out, pick(allr, per_venue, START_MIN * 60 + 60, 24 * 3600, now), day)
                break
            time.sleep(600)


if __name__ == '__main__':
    main(sys.argv[1], int(sys.argv[2]) if len(sys.argv) > 2 else 2, tuple(sys.argv[3:]))
