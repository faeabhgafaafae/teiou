#!/usr/bin/env python3
"""
艇王 - 締切間近レースの直前情報・オッズ軽量取得
get_pending_races.php で対象レースを絞り込み、
直前情報(beforeinfo)とオッズ(odds3t)を取得してAPIに送信する
"""

import os
import sys
import time
import requests
from bs4 import BeautifulSoup

from scrape_boatrace import (
    BASE_URL, HEADERS, VENUES,
    fetch, scrape_beforeinfo, send_data,
)
import api_retry
import deadline_sync

# ─── 設定 ──────────────────────────────────────────────
API_PENDING    = os.environ.get('API_PENDING',    'https://2410049.moo.jp/get_pending_races.php')
API_BEFOREINFO = os.environ.get('API_URL',        'https://2410049.moo.jp/import_beforeinfo.php')
API_ODDS       = os.environ.get('API_ODDS',       'https://2410049.moo.jp/import_odds.php')
API_KEY        = os.environ.get('API_KEY',         'teio2025')
API_SCHEDULE   = os.environ.get('API_SCHEDULE') or 'https://2410049.moo.jp/import_schedule.php'
API_PREDICT    = os.environ.get('API_PREDICT') or 'https://2410049.moo.jp/api_predict.php'
SLEEP_SEC      = 3

VENUE_TO_JCD = {v: k for k, v in VENUES.items()}
# こちらのサーバーへの送り直し(api_retry.py。500・接続の失敗は 5秒・15秒・30秒待って送り直す)の期限(time.monotonic())。
# main()(pregenerate_upcoming.py から使うときはその main())が、その起動の予算の終わりに合わせる。None なら期限なし
RETRY_UNTIL = None
ODDS_SLEEP_SEC = 1


def mark_deadlines(races: list) -> list:
    """API が返した「締切までの秒数」から、このマシンの時計での締切時刻(_deadline_ts)を付ける。
    締切を過ぎたレースは外す(2026-12-06〜。レース後のオッズで odds_3t を上書きしないため)"""
    now = time.time()
    out = []
    for r in races:
        sec = r.get('seconds_until_deadline')
        if sec is None:
            m = r.get('minutes_until_deadline')
            sec = int(m) * 60 if m is not None else None
        if sec is None or int(sec) <= 0:
            continue
        out.append({**r, '_deadline_ts': now + int(sec)})
    return out


def before_deadline(race, margin_sec: int = 0) -> bool:
    """取得する直前に、まだ締切前か(実行中に締切を過ぎたレースは取らない)。
    実行中に公式の締切の変更を見つけていれば、変更後の締切で判定する(2026-12-12〜 deadline_sync.py)"""
    ts = deadline_sync.deadline_ts(race)
    return ts is not None and time.time() + margin_sec < ts


RECHECK = []   # 締切の表を読み直すレース(get_pending_races.php の recheck。場ごとに1つ)


def get_pending_races() -> list:
    """締切前(締切まで0〜60分)のレース一覧を取得する(絞り込みはAPI側。2026-12-06〜 締切後のレースは含めない)。
    あわせて、締切の表を読み直すレース(recheck)を RECHECK に入れる(2026-12-12〜)"""
    res = api_retry.request('GET', API_PENDING, label='get_pending_races.php', until=RETRY_UNTIL, params={
        'api_key': API_KEY,
    }, timeout=15)
    res.raise_for_status()
    data = res.json()
    if 'error' in data:
        raise RuntimeError(f'get_pending_races error: {data["error"]}')
    races = mark_deadlines(data.get('races', []))
    RECHECK[:] = data.get('recheck') or []

    # API側でもソート済みだが、念のためここでも
    # 「exhibit_time/start_timing未取得(needs_scrape)」→「締切が近い順」で並べ直す。
    # timeout-minutesに引っかかって処理が途中で切れても、優先度の高いレースから確実に処理されるようにする。
    races.sort(key=lambda r: (
        not r.get('needs_scrape', True),
        r.get('minutes_until_deadline') if r.get('minutes_until_deadline') is not None else 9999,
    ))
    return races


def scrape_odds(jcd: str, rno: int, hd: str) -> dict | None:
    return scrape_odds_page(jcd, rno, hd)[0]


def scrape_odds_page(jcd: str, rno: int, hd: str):
    """3連単オッズと、ページにあるその場の全レースの締切予定時刻({R番号: 'HH:MM'})"""
    url = f'{BASE_URL}/owpc/pc/race/odds3t?rno={rno}&jcd={jcd}&hd={hd}'
    try:
        res = fetch(url, timeout=30)
        soup = BeautifulSoup(res.text, 'html.parser')
    except Exception as e:
        print(f'    [ODDS ERROR] {e}')
        return None, {}
    return _parse_odds3t(soup), deadline_sync.parse_deadlines(soup)


def _parse_odds3t(soup) -> dict | None:

    tables = soup.find_all('table')
    if len(tables) < 2:
        print('    [ODDS ERROR] オッズテーブルが見つかりません')
        return None

    odds_table = tables[1]

    thead = odds_table.find('thead')
    first_boats = []
    for th in thead.find_all('th'):
        cls = th.get('class', [])
        if any('is-boatColor' in c for c in cls) and 'is-borderLeftNone' not in cls:
            try:
                first_boats.append(int(th.get_text(strip=True)))
            except ValueError:
                pass
    if len(first_boats) != 6:
        print(f'    [ODDS ERROR] 1着ヘッダ数が不正: {len(first_boats)}')
        return None

    tbody = odds_table.find('tbody')
    if not tbody:
        print('    [ODDS ERROR] tbody が見つかりません')
        return None

    trs = tbody.find_all('tr')
    if len(trs) != 20:
        print(f'    [ODDS ERROR] 行数が不正: {len(trs)} (期待: 20)')
        return None

    odds = {}
    for block_start in range(0, 20, 4):
        block_trs = trs[block_start:block_start + 4]
        first_row_tds = block_trs[0].find_all('td')

        rs4_second_boats = []
        for td in first_row_tds:
            if td.get('rowspan') == '4':
                try:
                    rs4_second_boats.append(int(td.get_text(strip=True)))
                except ValueError:
                    rs4_second_boats.append(None)

        for row_offset, tr in enumerate(block_trs):
            all_tds = tr.find_all('td')
            if row_offset == 0:
                for grp in range(6):
                    base = grp * 3
                    if base + 2 >= len(all_tds):
                        continue
                    second = int(all_tds[base].get_text(strip=True))
                    third = int(all_tds[base + 1].get_text(strip=True))
                    odds_val = all_tds[base + 2].get_text(strip=True)
                    combo = f'{first_boats[grp]}-{second}-{third}'
                    try:
                        odds[combo] = float(odds_val)
                    except ValueError:
                        odds[combo] = odds_val
            else:
                for grp in range(6):
                    base = grp * 2
                    if base + 1 >= len(all_tds):
                        continue
                    third = int(all_tds[base].get_text(strip=True))
                    odds_val = all_tds[base + 1].get_text(strip=True)
                    second = rs4_second_boats[grp]
                    combo = f'{first_boats[grp]}-{second}-{third}'
                    try:
                        odds[combo] = float(odds_val)
                    except ValueError:
                        odds[combo] = odds_val

    return odds


def _expand_grid(table) -> list:
    """rowspanを考慮してtbody内の<tr>をrow x colの密な二次元配列に展開する"""
    ncols = len(table.find_all('colgroup'))
    tbody = table.find('tbody')
    if not tbody or ncols == 0:
        return []

    grid = []
    pending = {}
    for tr in tbody.find_all('tr'):
        tds = iter(tr.find_all('td'))
        row = []
        for col in range(ncols):
            if col in pending:
                text, classes, remaining = pending[col]
                row.append((text, classes))
                if remaining - 1 <= 0:
                    del pending[col]
                else:
                    pending[col] = (text, classes, remaining - 1)
                continue
            td = next(tds, None)
            if td is None:
                row.append(('', []))
                continue
            text = td.get_text(strip=True)
            classes = td.get('class') or []
            rowspan = int(td.get('rowspan', 1) or 1)
            row.append((text, classes))
            if rowspan > 1:
                pending[col] = (text, classes, rowspan - 1)
        grid.append(row)
    return grid


def _fetch_odds_page(path: str, jcd: str, rno: int, hd: str):
    url = f'{BASE_URL}/owpc/pc/race/{path}?rno={rno}&jcd={jcd}&hd={hd}'
    res = fetch(url, timeout=30)
    return BeautifulSoup(res.text, 'html.parser')


def scrape_odds3f(jcd: str, rno: int, hd: str) -> dict | None:
    """3連複オッズ"""
    try:
        soup = _fetch_odds_page('odds3f', jcd, rno, hd)
    except Exception as e:
        print(f'    [ODDS3F ERROR] {e}')
        return None

    tables = soup.find_all('table')
    if len(tables) < 2:
        print('    [ODDS3F ERROR] オッズテーブルが見つかりません')
        return None

    grid = _expand_grid(tables[1])
    odds = {}
    for row in grid:
        for g in range(6):
            base = g * 3
            if base + 2 >= len(row):
                continue
            second_cell, third_cell, odds_cell = row[base], row[base + 1], row[base + 2]
            if 'is-disabled' in odds_cell[1]:
                continue
            try:
                nums = sorted([g + 1, int(second_cell[0]), int(third_cell[0])])
                val = float(odds_cell[0])
            except ValueError:
                continue
            odds['-'.join(str(n) for n in nums)] = val
    return odds


def scrape_oddsk(jcd: str, rno: int, hd: str) -> dict | None:
    """拡連複オッズ（値は "1.1-1.3" のようなレンジ文字列）"""
    try:
        soup = _fetch_odds_page('oddsk', jcd, rno, hd)
    except Exception as e:
        print(f'    [ODDSK ERROR] {e}')
        return None

    tables = soup.find_all('table')
    if len(tables) < 2:
        print('    [ODDSK ERROR] オッズテーブルが見つかりません')
        return None

    grid = _expand_grid(tables[1])
    odds = {}
    for row in grid:
        for g in range(6):
            base = g * 2
            if base + 1 >= len(row):
                continue
            num_cell, odds_cell = row[base], row[base + 1]
            if 'is-disabled' in odds_cell[1]:
                continue
            try:
                nums = sorted([g + 1, int(num_cell[0])])
            except ValueError:
                continue
            if not odds_cell[0]:
                continue
            odds['-'.join(str(n) for n in nums)] = odds_cell[0]
    return odds


def scrape_odds2tf(jcd: str, rno: int, hd: str):
    """2連単・2連複オッズ。(rentan2, renfuku2) のタプルを返す"""
    try:
        soup = _fetch_odds_page('odds2tf', jcd, rno, hd)
    except Exception as e:
        print(f'    [ODDS2TF ERROR] {e}')
        return None

    tables = soup.find_all('table')
    if len(tables) < 3:
        print('    [ODDS2TF ERROR] オッズテーブルが見つかりません')
        return None

    rentan2 = {}
    for row in _expand_grid(tables[1]):
        for g in range(6):
            base = g * 2
            if base + 1 >= len(row):
                continue
            num_cell, odds_cell = row[base], row[base + 1]
            if 'is-disabled' in odds_cell[1]:
                continue
            try:
                second = int(num_cell[0])
                val = float(odds_cell[0])
            except ValueError:
                continue
            rentan2[f'{g + 1}-{second}'] = val

    renfuku2 = {}
    for row in _expand_grid(tables[2]):
        for g in range(6):
            base = g * 2
            if base + 1 >= len(row):
                continue
            num_cell, odds_cell = row[base], row[base + 1]
            if 'is-disabled' in odds_cell[1]:
                continue
            try:
                nums = sorted([g + 1, int(num_cell[0])])
                val = float(odds_cell[0])
            except ValueError:
                continue
            renfuku2['-'.join(str(n) for n in nums)] = val

    return rentan2, renfuku2


def scrape_oddstf(jcd: str, rno: int, hd: str):
    """単勝・複勝オッズ。(tansho, fukusho) のタプルを返す（複勝はレンジ文字列）"""
    try:
        soup = _fetch_odds_page('oddstf', jcd, rno, hd)
    except Exception as e:
        print(f'    [ODDSTF ERROR] {e}')
        return None

    tables = soup.find_all('table')
    if len(tables) < 3:
        print('    [ODDSTF ERROR] オッズテーブルが見つかりません')
        return None

    tansho = {}
    for tbody in tables[1].find_all('tbody'):
        tr = tbody.find('tr')
        if not tr:
            continue
        tds = tr.find_all('td')
        if len(tds) < 3:
            continue
        try:
            boat = int(tds[0].get_text(strip=True))
            val = float(tds[2].get_text(strip=True))
        except ValueError:
            continue
        tansho[str(boat)] = val

    fukusho = {}
    for tbody in tables[2].find_all('tbody'):
        tr = tbody.find('tr')
        if not tr:
            continue
        tds = tr.find_all('td')
        if len(tds) < 3:
            continue
        try:
            boat = int(tds[0].get_text(strip=True))
        except ValueError:
            continue
        val = tds[2].get_text(strip=True)
        if not val:
            continue
        fukusho[str(boat)] = val

    return tansho, fukusho


def scrape_all_odds(jcd: str, rno: int, hd: str) -> dict:
    """3連単以外の全券種オッズをまとめて取得する"""
    result = {}

    sanrenfuku = scrape_odds3f(jcd, rno, hd)
    if sanrenfuku:
        result['sanrenfuku'] = sanrenfuku
    time.sleep(ODDS_SLEEP_SEC)

    tf2 = scrape_odds2tf(jcd, rno, hd)
    if tf2:
        rentan2, renfuku2 = tf2
        if rentan2:
            result['rentan2'] = rentan2
        if renfuku2:
            result['renfuku2'] = renfuku2
    time.sleep(ODDS_SLEEP_SEC)

    kakurenku = scrape_oddsk(jcd, rno, hd)
    if kakurenku:
        result['kakurenku'] = kakurenku
    time.sleep(ODDS_SLEEP_SEC)

    tf = scrape_oddstf(jcd, rno, hd)
    if tf:
        tansho, fukusho = tf
        if tansho:
            result['tansho'] = tansho
        if fukusho:
            result['fukusho'] = fukusho

    return result


def send_odds(date_str: str, venue: str, race_no: int, odds: dict, odds_multi: dict | None = None,
              deadlines: dict | None = None) -> bool:
    try:
        payload = {
            'date':    date_str,
            'venue':   venue,
            'race_no': race_no,
            'odds':    odds,
        }
        if odds_multi:
            payload['odds_multi'] = odds_multi
        if deadlines:
            payload['deadlines'] = deadlines   # サーバーが races の締切を直す(2026-12-12〜)

        # オッズは上書き(ON DUPLICATE KEY UPDATE)なので、送り直しで2回届いても重複しない
        res = api_retry.request('POST', API_ODDS, label=f'import_odds.php {venue} {race_no}R', until=RETRY_UNTIL,
                                need_json=True, json={
            'api_key': API_KEY,
            'data': payload,
        }, timeout=30)
        result = res.json()
        if result.get('error'):
            print(f'    [ODDS API ERROR] {result["error"]}')
            return False
        ok = result.get('ok', 0)
        ok_multi = result.get('ok_multi', 0)
        errors = result.get('errors', [])
        print(f'    → オッズ {ok}件登録 (他券種{ok_multi}件)', end='')
        if errors:
            print(f' (エラー{len(errors)}件)')
        else:
            print()
        deadline_sync.note_schedule(date_str, venue, result.get('schedule'))
        return True
    except Exception as e:
        print(f'    [ODDS SEND ERROR] {e}')
        return False


# ─── 2フェーズ制のタイムバジェット ─────────────────────
# ワークフローの timeout-minutes: 15 (900秒) に対して、
# フェーズ1(直前情報)5分 + フェーズ2(オッズ)9分 = 14分とし、
# GitHub Actionsのcheckout/pip install等のセットアップ余白を1分確保する。
PHASE1_BUDGET_SEC = 300   # 直前情報: 約5分
PHASE2_BUDGET_SEC = 540   # オッズ: 約9分
# 全体の上限(2026-12-12〜)。フェーズ1は1件ずつ予算を確かめるため最後の1件の分だけはみ出し、セットアップ(約20〜30秒)と
# 合わせて 900秒に届くことがあった(12/12 10:45・11:30 の2回、15分で打ち切られた。対象 23〜24レースでフェーズ2が予算いっぱい)。
# フェーズ2は「残りの全体の予算」と PHASE2_BUDGET_SEC の小さい方で打ち切る。最後の1件(オッズ+締切前に戻ったレース)の余白を残す。
# 別のランナーでのやり直し(2026-12-13〜。live.yml の scrape_live_retry)は、次の起動の前に終わるよう
# LIVE_BUDGET_SEC で短くする。フェーズ1はその4割まで。
TOTAL_BUDGET_SEC = min(780, int(os.environ.get('LIVE_BUDGET_SEC') or 780))
PHASE1_BUDGET_SEC = min(PHASE1_BUDGET_SEC, int(TOTAL_BUDGET_SEC * 0.4))
RUN_START = time.time()


def phase2_budget(now=None) -> float:
    """フェーズ2の予算(秒)。全体の上限 TOTAL_BUDGET_SEC から、ここまでに使った時間を引いた残りと PHASE2_BUDGET_SEC の小さい方"""
    now = time.time() if now is None else now
    return max(0.0, min(PHASE2_BUDGET_SEC, TOTAL_BUDGET_SEC - (now - RUN_START)))

# 優先度設計③: オッズがこの分数以内に更新済みなら、締切間際でない限り再取得をスキップする
ODDS_SKIP_RECENT_MIN = 5
# 締切までこの分数以内のレースは、直近更新済みでも必ず再取得する(価値が最も高いため)
ODDS_URGENT_DEADLINE_MIN = 15


def _race_label(race) -> str:
    sched = race.get('scheduled_time', '??:??')
    mins  = race.get('minutes_until_deadline')
    label = f'締切{sched}'
    if mins is not None:
        label += f' (残{mins}分=直前)' if mins <= 10 else f' (残{mins}分)'
    return f'[{race["venue"]}] {int(race["race_no"])}R ({label})'


def _scrape_beforeinfo_for_race(race) -> bool:
    """直前情報を1レース分取得・送信する。成功したらTrueを返す"""
    venue   = race['venue']
    race_no = int(race['race_no'])
    jcd     = VENUE_TO_JCD.get(venue)

    print(f'\n  {_race_label(race)}')

    if not jcd:
        print(f'    [SKIP] 会場コード不明: {venue}')
        return False

    hd = race['date'].replace('-', '')

    try:
        data = scrape_beforeinfo(jcd, race_no, hd)
        ok = False
        if data and data['players']:
            print(f'    直前情報: {len(data["players"])}選手', end=' ')
            ok = send_data(data)
        else:
            print('    直前情報: データなし')
        time.sleep(SLEEP_SEC)
        return ok
    except Exception as e:
        print(f'    [ERROR] {e}')
        return False


def _scrape_odds_for_race(race) -> bool:
    """オッズ(3連単 + 他券種)を1レース分取得・送信する。成功したらTrueを返す"""
    date_str = race['date']
    venue    = race['venue']
    race_no  = int(race['race_no'])
    jcd      = VENUE_TO_JCD.get(venue)

    print(f'\n  {_race_label(race)}')

    if not jcd:
        print(f'    [SKIP] 会場コード不明: {venue}')
        return False

    hd = date_str.replace('-', '')

    try:
        odds, deadlines = scrape_odds_page(jcd, race_no, hd)
        time.sleep(ODDS_SLEEP_SEC)
        odds_multi = scrape_all_odds(jcd, race_no, hd)
        ok = False
        if odds:
            print(f'    オッズ: {len(odds)}通り', end=' ')
            ok = send_odds(date_str, venue, race_no, odds, odds_multi, deadlines)
        else:
            print('    オッズ: データなし')
        time.sleep(SLEEP_SEC)
        return ok
    except Exception as e:
        print(f'    [ERROR] {e}')
        return False


def _should_skip_odds(race) -> bool:
    """優先度設計③: 直近更新済み(かつ締切間際でない)レースはオッズ再取得をスキップする"""
    mins_since_update = race.get('minutes_since_odds_update')
    if mins_since_update is None:
        return False  # 未取得(NULL)は必ず取得する

    mins_until_deadline = race.get('minutes_until_deadline')
    is_urgent = mins_until_deadline is not None and mins_until_deadline <= ODDS_URGENT_DEADLINE_MIN
    if is_urgent:
        return False  # 締切間際は直近更新済みでも必ず再取得する

    return mins_since_update < ODDS_SKIP_RECENT_MIN


def _recheck_deadlines(race) -> None:
    """締切を過ぎたが、その場にほかに締切前のレースが無いレース(最終レースの遅れなど)のページから、
    締切の表だけを読んでサーバーに送る(直前情報・オッズは取り込まない)。締切前に戻ったら take_revived で拾う"""
    jcd = VENUE_TO_JCD.get(race['venue'])
    if not jcd:
        return
    hd = race['date'].replace('-', '')
    try:
        res = fetch(f'{BASE_URL}/owpc/pc/race/beforeinfo?rno={int(race["race_no"])}&jcd={jcd}&hd={hd}', timeout=30)
        deadlines = deadline_sync.parse_deadlines(BeautifulSoup(res.text, 'html.parser'))
        time.sleep(SLEEP_SEC)
        if not deadlines:
            return
        r = api_retry.request('POST', API_SCHEDULE, label='import_schedule.php', until=RETRY_UNTIL, need_json=True,
                              json={'api_key': API_KEY, 'mode': 'apply', 'date': race['date'],
                                    'venue': race['venue'], 'deadlines': deadlines, 'source': 'recheck'}, timeout=30)
        deadline_sync.note_schedule(race['date'], race['venue'], r.json())
    except Exception as e:
        print(f'    [締切の見直し ERROR] {race["venue"]} {race["race_no"]}R {e}')


def _predict(race) -> str:
    """締切前に戻ったレースの予想・買い目を作り直す(api_predict.php。pregenerate_upcoming.py と同じ呼び方)"""
    try:
        # 送り直しは締切前のあいだだけ(締切後に作り直さない)
        res = api_retry.request('GET', API_PREDICT, label=f"api_predict.php {race['venue']} {int(race['race_no'])}R",
                                until=RETRY_UNTIL, keep_going=lambda: before_deadline(race),
                                params={'date': race['date'], 'venue': race['venue'],
                                        'race_no': int(race['race_no'])}, timeout=30)
        res.raise_for_status()
        return 'skip' if 'error' in res.json() else 'ok'
    except Exception as e:
        print(f'    [PREDICT ERROR] {e}')
        return 'error'


def handle_revived(seen: set) -> int:
    """締切の変更で締切前に戻ったレース(古い締切で対象から外れていたもの)を、すぐに
    直前情報 → オッズ → 予想・買い目の作り直し、の順で処理する。処理したレース数を返す"""
    n = 0
    while True:
        todo = [r for r in deadline_sync.take_revived() if r['race_id'] not in seen]
        if not todo:
            return n
        for race in todo:
            seen.add(race['race_id'])
            if before_deadline(race) is False:   # 新しい締切も過ぎた
                continue
            print(f'\n  [締切の変更で締切前に戻ったレース] {race["venue"]} {int(race["race_no"])}R')
            _scrape_beforeinfo_for_race(race)
            if before_deadline(race):
                _scrape_odds_for_race(race)
            if before_deadline(race):
                print(f'    予想・買い目の作り直し: {_predict(race)}')
            n += 1


def main():
    global RUN_START, RETRY_UNTIL
    RUN_START = time.time()
    import scrape_boatrace
    scrape_boatrace.API_URL = API_BEFOREINFO
    scrape_boatrace.API_KEY = API_KEY
    # 送り直しは予算の終わりから30秒まで(ジョブの制限 15分の内側。2026-12-15〜)
    RETRY_UNTIL = scrape_boatrace.RETRY_UNTIL = time.monotonic() + TOTAL_BUDGET_SEC + 30

    print('[scrape_live] 対象レース取得中...')
    try:
        races = get_pending_races()
    except Exception as e:
        print(f'[ERROR] 対象レース取得失敗: {e}')
        sys.exit(1)

    print(f'  対象: {len(races)}レース / 締切の表を読み直す: {len(RECHECK)}レース')
    if not races and not RECHECK:
        print('  対象レースなし')
        return

    import boatrace_http
    boatrace_http.abort_after_blocks = 1   # 403 を受けたらそのランナーではすぐ終える(別のランナーでやり直す。2026-12-13〜 docs/scrape_403_20261213.md)

    # ─── 締切の見直し(2026-12-12〜): その場にほかに締切前のレースが無いレースの締切の表だけを読む ───
    seen = {r['race_id'] for r in races}
    revived_n = 0
    for race in RECHECK:
        print(f'\n  [締切の見直し] {race["venue"]} {int(race["race_no"])}R(締切{str(race.get("scheduled_time"))[:5]})')
        _recheck_deadlines(race)
    revived_n += handle_revived(seen)

    # ─── フェーズ1: 直前情報 (needs_scrape優先ソートのまま、予算5分) ───
    print(f'\n[フェーズ1] 直前情報取得 (予算{PHASE1_BUDGET_SEC}秒)')
    phase1_start = time.time()
    before_ok = 0
    phase1_processed = 0
    for race in races:
        if time.time() - phase1_start >= PHASE1_BUDGET_SEC:
            print(f'  [予算超過] フェーズ1を打ち切り ({phase1_processed}/{len(races)}件処理)')
            break
        if not before_deadline(race):
            continue   # 実行中に締切を過ぎた
        if _scrape_beforeinfo_for_race(race):
            before_ok += 1
        phase1_processed += 1
        revived_n += handle_revived(seen)

    # ─── フェーズ2: オッズ (締切近接順に再ソート、予算9分) ───
    # needs_scrapeを無視し、締切に近いレースほど優先して再取得する(優先度設計①)
    odds_races = sorted(
        races,
        key=lambda r: r.get('minutes_until_deadline') if r.get('minutes_until_deadline') is not None else 9999,
    )

    phase2_start = time.time()
    p2_budget = phase2_budget(phase2_start)
    print(f'\n[フェーズ2] オッズ取得 (予算{int(p2_budget)}秒)')
    odds_ok = 0
    odds_skipped = 0
    phase2_processed = 0
    for race in odds_races:
        if time.time() - phase2_start >= p2_budget:
            print(f'  [予算超過] フェーズ2を打ち切り ({phase2_processed}/{len(odds_races)}件処理, {odds_skipped}件スキップ)')
            break

        if not before_deadline(race):
            continue   # 締切を過ぎたレースのオッズは取らない(レース後のオッズで上書きしない)
        if _should_skip_odds(race):
            odds_skipped += 1
            continue

        if _scrape_odds_for_race(race):
            odds_ok += 1
        phase2_processed += 1
        revived_n += handle_revived(seen)

    print(
        f'\n完了! 対象{len(races)}レース中、'
        f'直前情報{before_ok}件・オッズ{odds_ok}件 成功 '
        f'(オッズ{odds_skipped}件は直近更新のためスキップ)'
    )
    if deadline_sync.CHANGES or revived_n:
        print(f'締切の変更 {len(deadline_sync.CHANGES)}件 / 締切前に戻って処理したレース {revived_n}件')
    # 403 で1件も取れていなければ失敗(2026-11-18〜 全件 403 のまま毎回成功表示だった)
    import boatrace_http
    if boatrace_http.blocked_total > 0 and before_ok == 0 and odds_ok == 0:
        print(f'[ERROR] boatrace.jp に {boatrace_http.blocked_total} 回拒否(403)され、1件も取得できませんでした')
        sys.exit(1)


if __name__ == '__main__':
    main()
