#!/usr/bin/env python3
"""
艇王 - 出走表スクレイピング
boatrace.jp の出走表から選手情報・モーター2連率・勝率を取得して
ロリポップのPHP APIに送信しDBに登録する

使い方:
  # 今日の全場を取得
  python scrape_racelist.py

  # 場コード指定
  python scrape_racelist.py --jcd 01

  # 日付指定
  python scrape_racelist.py --date 20260617
"""

import os
import re
import sys
import time
import argparse
import requests
from datetime import datetime, timezone, timedelta
from bs4 import BeautifulSoup
from boatrace_http import BROWSER_HEADERS, SESSION, BlockedError, fetch, make_session  # noqa: F401

# ─── 設定 ──────────────────────────────────────────────
API_URL  = os.environ.get('API_URL_RACELIST', 'https://2410049.moo.jp/import_racelist.php')
API_KEY  = os.environ.get('API_KEY', 'teio2025')
API_GRADES = os.environ.get('API_URL_GRADES') or 'https://2410049.moo.jp/import_grades.php'
SLEEP_SEC = 3

BASE_URL = 'https://www.boatrace.jp'

VENUES = {
    '01': '桐生', '02': '戸田', '03': '江戸川', '04': '平和島',
    '05': '多摩川', '06': '浜名湖', '07': '蒲郡', '08': '常滑',
    '09': '津',   '10': '三国', '11': '琵琶湖', '12': '住之江',
    '13': '尼崎', '14': '鳴門', '15': '丸亀', '16': '児島',
    '17': '宮島', '18': '徳山', '19': '下関', '20': '若松',
    '21': '芦屋', '22': '福岡', '23': '唐津', '24': '大村',
}

# boatrace.jp / mbrace.or.jp の取得は共通モジュール(ブラウザ相当のヘッダ。2026-11-18 の 403 障害対策)
HEADERS = BROWSER_HEADERS




def scrape_schedule_times(jcd: str, hd: str) -> dict[int, str]:
    """raceindexページから全レースの締切予定時刻を取得"""
    url = f'{BASE_URL}/owpc/pc/race/raceindex?jcd={jcd}&hd={hd}'
    try:
        res = fetch(url, timeout=30)
        soup = BeautifulSoup(res.text, 'html.parser')
    except Exception as e:
        print(f'    [時刻取得ERROR] {e}')
        return {}

    times = {}
    time_pattern = re.compile(r'^\d{1,2}:\d{2}$')
    race_no = 1
    for td in soup.find_all('td'):
        text = td.get_text(strip=True)
        if time_pattern.match(text) and race_no <= 12:
            times[race_no] = text
            race_no += 1

    return times


GRADE_CLASS_RE = re.compile(r'<td[^>]*\bclass="is-(SG|G1|G2|G3|ippan)[a-z]*\b')


def parse_venue_grades(html: str) -> dict:
    """boatrace.jp の開催一覧(race/index)から 会場コード => {'grade': 'SG|G1|G2|G3|一般', 'title': 開催名}。
    各会場の行(tbody)にある会場画像 text_place1_XX.png と、グレードのセル(class="is-G1b" / "is-ippan" 等)、
    開催名(raceindex へのリンク文字列)を読む。"""
    out = {}
    for block in html.split('<tbody>'):
        m = re.search(r'text_place1_(\d{2})\.png', block)
        g = GRADE_CLASS_RE.search(block)
        if not m or not g:
            continue
        t = re.search(r'raceindex\?jcd=\d{2}&amp;hd=\d{8}">([^<]+)</a>', block)
        out[m.group(1)] = {
            'grade': '一般' if g.group(1) == 'ippan' else g.group(1),
            'title': t.group(1).strip() if t else '',
        }
    return out


def get_venue_grades(hd: str) -> dict:
    """指定日(YYYYMMDD)の会場ごとのグレード。過去日も hd 指定で取得できる"""
    res = fetch(f'{BASE_URL}/owpc/pc/race/index?hd={hd}', timeout=30)
    return parse_venue_grades(res.text)


def send_grades(hd: str) -> bool:
    """会場ごとの開催グレード・開催名を races に保存する(import_grades.php)。失敗しても出走表の取込みは成功扱い"""
    try:
        grades = {VENUES.get(j, j): v for j, v in get_venue_grades(hd).items()}
        date_str = f'{hd[:4]}-{hd[4:6]}-{hd[6:]}'
        res = requests.post(API_GRADES, json={'api_key': API_KEY, 'date': date_str, 'grades': grades}, timeout=30)
        print(f'  グレード: {len(grades)}場 → {res.json()}')
        return True
    except Exception as e:
        print(f'  [GRADE ERROR] {e}')
        return False


def get_today_venues(hd: str) -> list[str]:
    """hd(YYYYMMDD)の開催場コードを取得。以前は hd を無視して当日分を返していた(過去日の取り直し用に修正)"""
    url = f'{BASE_URL}/owpc/pc/race/index?hd={hd}'
    res = fetch(url, timeout=30)
    soup = BeautifulSoup(res.text, 'html.parser')
    jcds = []
    for a in soup.find_all('a', href=True):
        m = re.search(r'jcd=(\d{2})', a['href'])
        if m:
            jcd = m.group(1)
            if jcd not in jcds:
                jcds.append(jcd)
    return jcds


def scrape_racelist(jcd: str, rno: int, hd: str) -> dict | None:
    """1レース分の出走表を取得"""
    url = f'{BASE_URL}/owpc/pc/race/racelist?rno={rno}&jcd={jcd}&hd={hd}'
    try:
        res = fetch(url, timeout=30)
        soup = BeautifulSoup(res.text, 'html.parser')
    except Exception as e:
        print(f'    [ERROR] {e}')
        return None

    result = {
        'jcd':     jcd,
        'venue':   VENUES.get(jcd, jcd),
        'race_no': rno,
        'date':    f'{hd[:4]}-{hd[4:6]}-{hd[6:]}',
        'players': [],
    }

    # ⚠️ 以下は boatrace.jp PC版 racelist の2026年時点のDOM構造に依存。
    # クラス名・rowspan構造が変わると取得が壊れるため、サイトリニューアル時は要検証。

    # racelist テーブルには beforeinfo の is-w748 のような固有クラスがないため全 table tbody を対象とする
    for tbody in soup.select('table tbody'):
        tds = tbody.find_all('td', recursive=False)
        if not tds:
            trs = tbody.find_all('tr')
            if not trs:
                continue
            # クラス名が is-boatColor1〜6 と枠番付きのため部分一致(class*=)で取得
            waku_td = tbody.select_one('td[class*="is-boatColor"]')
            if not waku_td:
                continue
            try:
                # 一部環境で枠番が全角数字で出力されるため正規化
                waku = int(waku_td.get_text(strip=True).replace('１','1').replace('２','2')
                           .replace('３','3').replace('４','4').replace('５','5').replace('６','6'))
            except:
                text = waku_td.get_text(strip=True)
                num_map = {'１':1,'２':2,'３':3,'４':4,'５':5,'６':6}
                waku = num_map.get(text)
                if not waku:
                    continue

            # 登番
            player_link = tbody.select_one('a[href*="toban="]')
            if not player_link:
                continue
            m = re.search(r'toban=(\d+)', player_link['href'])
            if not m:
                continue
            player_id = int(m.group(1))

            # rowspan=4セルの並び順: [0]=枠色 [1]=写真 [2]=名前 [3]=F/L/平均ST [4]=全国成績 [5]=当地成績 [6]=モーター [7]=ボート
            rowspan4_tds = [td for td in tbody.find_all('td') if td.get('rowspan') == '4']

            # 氏名・級別・支部 (rowspan=4の3番目)。選手マスタに無い新人の自動登録に使う(import_racelist.php)
            name, grade, branch = parse_player_profile(rowspan4_tds[2]) if len(rowspan4_tds) >= 3 else (None, None, None)

            # F数・L数・平均ST (rowspan=4の4番目)
            f_count = l_count = avg_st = None
            if len(rowspan4_tds) >= 4:
                fl_text = rowspan4_tds[3].get_text(strip=True)
                # 'F0\nL0\n0.19' 形式
                fl_lines = [x.strip() for x in rowspan4_tds[3].get_text().split('\n') if x.strip()]
                for line in fl_lines:
                    if line.startswith('F'):
                        try: f_count = int(line[1:])
                        except: pass
                    elif line.startswith('L'):
                        try: l_count = int(line[1:])
                        except: pass
                    elif '.' in line:
                        try: avg_st = float(line)
                        except: pass

            # 全国勝率・2連率・3連率 (rowspan=4の5番目)
            win_rate_n = fukusho_n = rank3_n = None
            if len(rowspan4_tds) >= 5:
                lines = [x.strip() for x in rowspan4_tds[4].get_text().split('\n') if x.strip()]
                if len(lines) >= 1:
                    try: win_rate_n = float(lines[0])
                    except: pass
                if len(lines) >= 2:
                    try: fukusho_n = float(lines[1])
                    except: pass
                if len(lines) >= 3:
                    try: rank3_n = float(lines[2])
                    except: pass

            # 当地勝率・2連率・3連率 (rowspan=4の6番目)
            win_rate_l = fukusho_l = rank3_l = None
            if len(rowspan4_tds) >= 6:
                lines = [x.strip() for x in rowspan4_tds[5].get_text().split('\n') if x.strip()]
                if len(lines) >= 1:
                    try: win_rate_l = float(lines[0])
                    except: pass
                if len(lines) >= 2:
                    try: fukusho_l = float(lines[1])
                    except: pass
                if len(lines) >= 3:
                    try: rank3_l = float(lines[2])
                    except: pass

            # モーター番号・2連率 (rowspan=4の7番目)
            motor_no = motor_2rate = None
            if len(rowspan4_tds) >= 7:
                lines = [x.strip() for x in rowspan4_tds[6].get_text().split('\n') if x.strip()]
                if len(lines) >= 1:
                    try: motor_no = int(lines[0])
                    except: pass
                if len(lines) >= 2:
                    try: motor_2rate = float(lines[1])
                    except: pass

            # ボート番号・2連率 (rowspan=4の8番目)
            boat_no = boat_2rate = None
            if len(rowspan4_tds) >= 8:
                lines = [x.strip() for x in rowspan4_tds[7].get_text().split('\n') if x.strip()]
                if len(lines) >= 1:
                    try: boat_no = int(lines[0])
                    except: pass
                if len(lines) >= 2:
                    try: boat_2rate = float(lines[1])
                    except: pass

            result['players'].append({
                'waku':        waku,
                'player_id':   player_id,
                'name':        name,
                'grade':       grade,
                'branch':      branch,
                'f_count':     f_count,
                'l_count':     l_count,
                'avg_st':      avg_st,
                'win_rate_national':    win_rate_n,
                'fukusho_national':     fukusho_n,
                'rank3_national':       rank3_n,
                'win_rate_local':       win_rate_l,
                'fukusho_local':        fukusho_l,
                'rank3_local':          rank3_l,
                'motor_no':    motor_no,
                'motor_2rate': motor_2rate,
                'boat_no':     boat_no,
                'boat_2rate':  boat_2rate,
            })

    return result if result['players'] else None


def parse_player_profile(td):
    """出走表の選手セル → (氏名, 級別, 支部)。取れないものは None。
    セルの中身は「4111 / A2」「奥田　　　誠」「広島/広島」(支部/出身地)「46歳/54.6kg」の順"""
    divs = td.find_all('div', recursive=False) or [td]
    name = grade = branch = None
    a = td.select_one('a[href*="toban="]')
    if a:
        name = re.sub(r'[\s　]+', '　', a.get_text().strip(' \t\r\n　')) or None
    m = re.search(r'\b(A1|A2|B1|B2)\b', divs[0].get_text())
    if m:
        grade = m.group(1)
    if len(divs) >= 3:
        first = divs[2].get_text('\n', strip=True).split('\n')[0]
        b = first.split('/')[0].strip()
        branch = b or None
    return name, grade, branch


SEND_RETRY_WAITS = [3, 10]   # 送信失敗時の再試行の待ち秒数(計3回送信)


def send_data(data: dict) -> bool:
    """自サイトの API へ送信する。通信エラー・JSON 以外の応答(2026-10-22 の全件失敗)は再試行する。
    API がエラーを JSON で返した場合(入力不正など)は再試行しない。"""
    for attempt in range(len(SEND_RETRY_WAITS) + 1):
        try:
            res = requests.post(API_URL, json={
                'api_key': API_KEY,
                'data':    data,
            }, timeout=15)
            result = res.json()
            if result.get('error'):
                print(f'    [API ERROR] {result["error"]}')
                return False
            n_err = len(result.get('errors') or [])
            print(f'    → {result.get("ok", 0)}件登録' + (f' / {n_err}件失敗' if n_err else ''))
            for w in result.get('schedule_warnings') or []:
                print(f'    [締切時刻の確認] {w}')
            for p in result.get('auto_registered') or []:
                print(f'    [選手マスタに自動登録] {p.get("player_id")} {p.get("name")} {p.get("grade") or ""} {p.get("branch") or ""}')
            return True
        except Exception as e:
            if attempt < len(SEND_RETRY_WAITS):
                print(f'    [SEND ERROR] {e} → {SEND_RETRY_WAITS[attempt]}秒後に再試行', end=' ')
                time.sleep(SEND_RETRY_WAITS[attempt])
            else:
                print(f'    [SEND ERROR] {e}')
    return False


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--date', default=None)
    parser.add_argument('--jcd',  default=None)
    parser.add_argument('--rno',  default=None, type=int)
    parser.add_argument('--keep-schedule', action='store_true',
                        help='締切時刻を送らない(DB の締切時刻を変えない)。過去日の取り直し用。過去日の raceindex は'
                             '中止場などで当日と違う時刻を表示し、締切前に買い目を作ったかの判定が変わってしまうため')
    parser.add_argument('--races', default=None,
                        help='取り込むレースだけを「場コード:R番号」のカンマ区切りで指定(例 24:8,15:3)。過去日の取り直し用')
    parser.add_argument('--allow-empty', action='store_true',
                        help='開催場0・取込み0件でも成功で終える(既定は失敗)')
    args = parser.parse_args()

    only_races = None   # 場コード => {R番号}
    if args.races:
        only_races = {}
        for item in args.races.split(','):
            j, r = item.strip().split(':')
            only_races.setdefault(j.zfill(2), set()).add(int(r))

    JST = timezone(timedelta(hours=9))
    hd = (args.date or datetime.now(JST).strftime('%Y%m%d')).replace('-', '')

    if only_races is not None:
        jcds = sorted(only_races)
    elif args.jcd:
        jcds = [args.jcd]
    else:
        print(f'[{hd}] 開催場を取得中...')
        jcds = get_today_venues(hd)
        print(f'  開催場: {[VENUES.get(j, j) for j in jcds]}')
        time.sleep(SLEEP_SEC)

    send_ok = 0
    send_attempted = 0
    failed = []   # 送信に失敗したデータ(最後にまとめて再送する)

    for jcd in jcds:
        venue_name = VENUES.get(jcd, jcd)
        rnos = sorted(only_races[jcd]) if only_races is not None else ([args.rno] if args.rno else range(1, 13))

        schedule_times = {}
        if args.keep_schedule:
            print(f'  [{venue_name}] 締切時刻は送りません(--keep-schedule)')
        else:
            print(f'  [{venue_name}] 締切時刻を取得中...')
            schedule_times = scrape_schedule_times(jcd, hd)
            if schedule_times:
                print(f'    → {len(schedule_times)}レース分の時刻を取得')
            else:
                print(f'    → 時刻データなし')
            time.sleep(SLEEP_SEC)

        for rno in rnos:
            print(f'  [{venue_name}] {rno}R 取得中...', end=' ')
            data = scrape_racelist(jcd, rno, hd)

            if data is None or not data['players']:
                print('データなし')
                time.sleep(1)
                continue

            if rno in schedule_times:
                data['scheduled_time'] = schedule_times[rno]

            print(f'{len(data["players"])}選手', end=' ')
            send_attempted += 1
            if send_data(data):
                send_ok += 1
            else:
                failed.append(data)
            time.sleep(SLEEP_SEC)

    # サーバー側の一時的な障害に備え、失敗分を少し待ってからもう一度送る
    if failed:
        print(f'\n送信失敗 {len(failed)}件を60秒後に再送します')
        time.sleep(60)
        for data in failed:
            print(f'  [{data.get("venue")}] {data.get("race_no")}R 再送', end=' ')
            if send_data(data):
                send_ok += 1
            time.sleep(SLEEP_SEC)

    print(f'\n完了! 送信{send_attempted}件中、{send_ok}件成功')

    # 開催グレード・開催名(races の行ができた後に保存する)
    if not args.rno and only_races is None:
        send_grades(hd)

    # DB送信が1件も成功していない場合、boatrace.jp側の取得自体は動いていても
    # 実質的にDBへ何も反映されていない(2026-09-01の障害で判明した問題)。
    # GitHub Actionsがfailureとして検知できるようexit 1にする。
    if send_attempted > 0 and send_ok == 0:
        print('[ERROR] DB送信が全件失敗しました')
        sys.exit(1)
    # 取込み0件(開催場が取れない・全レース「データなし」)も失敗にする。2026-11-18〜 boatrace.jp の 403 で
    # 何も取れないまま成功表示になり、10日以上気づかなかったため(design_scrape_block_20261130.md)
    if send_ok == 0 and not args.allow_empty:
        print(f'[ERROR] 出走表の取込みが0件です(開催場 {len(jcds)}場)')
        sys.exit(1)


if __name__ == '__main__':
    main()
