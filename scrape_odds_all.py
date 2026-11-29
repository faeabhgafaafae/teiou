#!/usr/bin/env python3
"""
艇王 - 当日全レースのオッズ一括取得
get_pending_races.php?all=1 で当日の全レースを取得し、
各レースのオッズ(odds3t)をスクレイピングしてAPIに送信する
"""

import argparse
import os
import sys
import time
import signal
import requests

from scrape_boatrace import VENUES
from scrape_live import (
    API_PENDING, API_KEY, SLEEP_SEC, ODDS_SLEEP_SEC,
    VENUE_TO_JCD, scrape_odds, scrape_all_odds, send_odds,
)

# 1レースあたりの処理時間の上限。boatrace.jp側の応答が遅延・エラーを繰り返すと
# fetch()のリトライが重なって1レースが異常に長引くことがあるため、
# signal.alarmでブロッキング中の通信呼び出し自体を強制中断し、次のレースへ進める。
# (GitHub Actionsのubuntu-latestランナー=Unix環境が前提。Windows等では動作しない)
RACE_TIMEOUT_SEC = 60


class RaceTimeoutError(Exception):
    pass


def _alarm_handler(signum, frame):
    raise RaceTimeoutError()


def get_all_races() -> list:
    res = requests.get(API_PENDING, params={
        'api_key': API_KEY,
        'all':     '1',
    }, timeout=15)
    res.raise_for_status()
    data = res.json()
    if 'error' in data:
        raise RuntimeError(f'get_all_races error: {data["error"]}')
    return data.get('races', [])


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--jcd-min', default=None,
                        help='処理するJCDの下限 (例: "01"). 省略時は全会場')
    parser.add_argument('--jcd-max', default=None,
                        help='処理するJCDの上限 (例: "12"). 省略時は全会場')
    args = parser.parse_args()

    label = ''
    if args.jcd_min or args.jcd_max:
        label = f' (JCD {args.jcd_min or "01"}〜{args.jcd_max or "24"})'
    print(f'[scrape_odds_all] 当日全レースのオッズ取得開始{label}...')
    try:
        races = get_all_races()
    except Exception as e:
        print(f'[ERROR] レース一覧取得失敗: {e}')
        sys.exit(1)
    n_all = len(races)

    if args.jcd_min or args.jcd_max:
        races = [
            r for r in races
            if (args.jcd_min is None or VENUE_TO_JCD.get(r['venue'], '99') >= args.jcd_min)
            and (args.jcd_max is None or VENUE_TO_JCD.get(r['venue'], '99') <= args.jcd_max)
        ]

    import boatrace_http
    boatrace_http.abort_after_blocks = 5   # 連続 403 なら打ち切って失敗にする

    print(f'  対象: {len(races)}レース')
    if not races:
        # 分割ジョブ(JCD 範囲)では、その範囲に開催が無い日もあるので成功。
        # 当日のレースが DB に1件も無いのは出走表の取込み失敗(2026-11-19〜 403 障害で毎日これが成功表示だった)
        if n_all == 0:
            print('[ERROR] 当日のレースが DB に1件もありません(出走表の取込みが失敗している)')
            sys.exit(1)
        print('  対象レースなし(この JCD 範囲は開催なし)')
        return

    odds_ok = 0
    total = len(races)

    for race in races:
        date_str = race['date']
        venue    = race['venue']
        race_no  = int(race['race_no'])
        jcd      = VENUE_TO_JCD.get(venue)

        print(f'\n  [{venue}] {race_no}R', end='')

        if not jcd:
            print(f' [SKIP] 会場コード不明: {venue}')
            continue

        hd = date_str.replace('-', '')

        race_start = time.time()
        signal.signal(signal.SIGALRM, _alarm_handler)
        signal.alarm(RACE_TIMEOUT_SEC)
        try:
            odds = scrape_odds(jcd, race_no, hd)
            time.sleep(ODDS_SLEEP_SEC)
            odds_multi = scrape_all_odds(jcd, race_no, hd)
            if odds:
                print(f' オッズ: {len(odds)}通り', end=' ')
                if send_odds(date_str, venue, race_no, odds, odds_multi):
                    odds_ok += 1
            else:
                print(f' オッズ: データなし')
        except RaceTimeoutError:
            elapsed = time.time() - race_start
            print(f' [TIMEOUT SKIP] {elapsed:.0f}秒経過のため打ち切り')
        except Exception as e:
            print(f' [ERROR] {e}')
        finally:
            signal.alarm(0)

        time.sleep(SLEEP_SEC)

    print(f'\n完了! 対象{total}レース中、オッズ{odds_ok}件 成功')
    # 対象があるのに1件も登録できなければ失敗(2026-11-18 は全件 403 で「0件 成功」のまま成功終了していた)
    if odds_ok == 0:
        print(f'[ERROR] オッズの取込みが0件です(403 拒否 {boatrace_http.blocked_total}回)')
        sys.exit(1)


if __name__ == '__main__':
    main()
