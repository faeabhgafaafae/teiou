#!/usr/bin/env python3
"""
finalize_upcoming.py — 締切の直前に直前情報(展示タイム・展示ST)を取り直してから、予想・買い目を固める(2026-12-06 準備。本番未適用)

背景(docs/exhibit_timing_20261206.md):
  本番の予想・買い目は live.yml の pregenerate_upcoming.py が15分ごとに作り直し、締切前の最後の作成で固まる。
  直前情報は同じ起動の scrape_live.py が並行して取りに行くため、最後の作成の時点で展示がまだ DB に入っていない
  レースが約3割あった(9/29〜 916R / 2,674R)。

やること:
  1回の起動(15分ごと)の中で約1分ごとに、締切まで FINAL_LO〜FINAL_HI 分のレースを探し、レースごとに1回だけ
    1. 直前情報を取り直す(DB に展示・ST がそろっていれば取らない。--always-beforeinfo で常に取る)
    2. 3連単オッズを取り直す(締切前のオッズ。pregenerate_upcoming.py と同じ)
    3. api_predict.php を呼ぶ(本番の予想・買い目と、影運用の予想を同じ入力で作り直す)
  締切を過ぎたレースは触らない(締切後は保存済みの予想・買い目が凍結される。prediction_guard_lib.php)。

環境変数: API_KEY / API_PENDING / API_PREDICT / API_ODDS / API_URL(import_beforeinfo.php)
          FINAL_LO / FINAL_HI(締切まで何分のレースを固めるか。既定 2〜6分)/ FINAL_BUDGET_SEC(既定 780 = 13分)
"""
import argparse
import datetime as dt
import os
import sys
import time

import requests

import scrape_boatrace
from scrape_boatrace import scrape_beforeinfo, send_data
from pregenerate_upcoming import generate, refresh_odds
from scrape_live import VENUE_TO_JCD, before_deadline, mark_deadlines

API_KEY = os.environ.get('API_KEY', '')
API_PENDING = os.environ.get('API_PENDING') or 'https://2410049.moo.jp/get_pending_races.php'
FINAL_LO = float(os.environ.get('FINAL_LO', '2'))
FINAL_HI = float(os.environ.get('FINAL_HI', '6'))
BUDGET_SEC = int(os.environ.get('FINAL_BUDGET_SEC', '780'))
POLL_SEC = 60
SAFETY_SEC = 75     # 締切までこの秒数を切ったら、そのレースは作り直さない(api_predict が締切に間に合うように)
JST = dt.timezone(dt.timedelta(hours=9))


def pending() -> list:
    """締切まで0〜60分のレース(needs_scrape = 展示タイムか展示STが空の艇がいる)。get_pending_races.php の既定の出力"""
    res = requests.get(API_PENDING, params={'api_key': API_KEY}, timeout=30)
    res.raise_for_status()
    data = res.json()
    if 'error' in data:
        raise RuntimeError(data['error'])
    return mark_deadlines(data.get('races', []))


def due(races: list, done: set) -> list:
    out = []
    for r in races:
        sec = r['_deadline_ts'] - time.time()
        if r['race_id'] not in done and FINAL_LO * 60 <= sec <= FINAL_HI * 60:
            out.append(r)
    return sorted(out, key=lambda r: r['_deadline_ts'])


def finalize(r: dict, always_beforeinfo: bool, stats: dict) -> None:
    date_str, venue, race_no = r['date'], r['venue'], int(r['race_no'])
    jcd = VENUE_TO_JCD.get(venue)
    label = f'[{venue}] {race_no}R(締切まで{(r["_deadline_ts"] - time.time()) / 60:.1f}分)'
    if not jcd:
        print(f'  {label} 会場コード不明')
        return
    got = 'DB にそろっている'
    if always_beforeinfo or r.get('needs_scrape', True):
        data = scrape_beforeinfo(jcd, race_no, date_str.replace('-', ''))
        stats['beforeinfo'] += 1
        ex = sum(1 for p in (data or {}).get('players', []) if p.get('exhibit_time'))
        st = sum(1 for s in (data or {}).get('start_exhibition', []) if s and s.get('st') is not None)
        got = f'公式 展示{ex}艇・ST{st}艇'
        if data and data['players']:
            send_data(data)
    if not before_deadline(r, SAFETY_SEC):
        print(f'  {label} {got} → 締切が近いため作り直さない')
        stats['late'] += 1
        return
    if refresh_odds(date_str, venue, race_no):
        stats['odds'] += 1
    if not before_deadline(r, SAFETY_SEC):
        print(f'  {label} {got} → 締切が近いため作り直さない')
        stats['late'] += 1
        return
    result = generate(date_str, venue, race_no)
    stats[result] = stats.get(result, 0) + 1
    print(f'  {label} {got} → 予想・買い目 {result}')


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument('--always-beforeinfo', action='store_true', help='DB に展示・ST がそろっていても直前情報を取り直す')
    args = ap.parse_args()
    if not API_KEY:
        print('[ERROR] API_KEY が未設定です')
        return 1
    scrape_boatrace.API_KEY = API_KEY
    scrape_boatrace.API_URL = os.environ.get('API_URL') or scrape_boatrace.API_URL
    import boatrace_http
    boatrace_http.abort_after_blocks = 5
    stats = {'races': 0, 'beforeinfo': 0, 'odds': 0, 'late': 0}
    done = set()
    start = time.monotonic()
    while True:
        try:
            for r in due(pending(), done):
                done.add(r['race_id'])
                stats['races'] += 1
                try:
                    finalize(r, args.always_beforeinfo, stats)
                except Exception as e:
                    print(f'  [{r["venue"]}] {r["race_no"]}R [ERROR] {e}')
        except Exception as e:
            print(f'[WARN] {e}')
        if time.monotonic() - start + POLL_SEC > BUDGET_SEC:
            break
        time.sleep(POLL_SEC)
    print(f'完了: 対象 {stats["races"]}R / 直前情報の取り直し {stats["beforeinfo"]} / オッズ {stats["odds"]} / '
          f'予想 ok {stats.get("ok", 0)}・skip {stats.get("skip", 0)}・error {stats.get("error", 0)} / 締切が近く見送り {stats["late"]}')
    return 0


if __name__ == '__main__':
    sys.exit(main())
