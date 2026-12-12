#!/usr/bin/env python3
"""
艇王 - boatrace.jp スクレイピング
当日の直前情報（展示タイム・ST・気象）を取得してDBに登録する

使い方:
  python scrape_boatrace.py
  python scrape_boatrace.py --jcd 01
  python scrape_boatrace.py --date 20260617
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
import deadline_sync

# ─── 設定 ──────────────────────────────────────────────
API_URL   = os.environ.get('API_URL', 'https://2410049.moo.jp/import_beforeinfo.php')
API_KEY   = os.environ.get('API_KEY', 'teio2025')
SLEEP_SEC = 3
BASE_URL  = 'https://www.boatrace.jp'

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

WIND_DIR_MAP = {
    1: '北',    2: '北北東', 3: '北東',  4: '東北東',
    5: '東',    6: '東南東', 7: '南東',  8: '南南東',
    9: '南',   10: '南南西', 11: '南西', 12: '西南西',
    13: '西',  14: '西北西', 15: '北西', 16: '北北西',
}




def get_today_venues(hd: str) -> list:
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


def scrape_beforeinfo(jcd: str, rno: int, hd: str):
    url = f'{BASE_URL}/owpc/pc/race/beforeinfo?rno={rno}&jcd={jcd}&hd={hd}'
    try:
        res = fetch(url, timeout=30)
        soup = BeautifulSoup(res.text, 'html.parser')
    except Exception as e:
        print(f'    [ERROR] {e}')
        return None

    # ⚠️ 以下はすべて boatrace.jp PC版 beforeinfo の2026年時点のDOM構造に依存。
    # クラス名・rowspan構造が変わると取得が壊れるため、サイトリニューアル時は要検証。
    result = {
        'jcd':              jcd,
        'venue':            VENUES.get(jcd, jcd),
        'race_no':          rno,
        'date':             f'{hd[:4]}-{hd[4:6]}-{hd[6:]}',
        'players':          [],
        'weather':          {},
        'start_exhibition': [],
        # その場の全レースの締切予定時刻(当日の遅れも反映される。サーバーが races の締切を直す。2026-12-12〜)
        'deadlines':        deadline_sync.parse_deadlines(soup),
    }

    # 選手ごとの展示タイム
    # is-w748 クラスはページ内で選手テーブル固有。他のテーブルと区別するために指定
    for tbody in soup.select('table.is-w748 tbody'):
        # クラス名が is-boatColor1〜6 と枠番付きのため部分一致(class*=)で取得
        waku_td = tbody.select_one('td[class*="is-boatColor"]')
        if not waku_td:
            continue
        try:
            waku = int(waku_td.get_text(strip=True))
        except:
            continue

        player_link = tbody.select_one('a[href*="toban="]')
        if not player_link:
            continue
        m = re.search(r'toban=(\d+)', player_link['href'])
        if not m:
            continue
        player_id = int(m.group(1))

        exhibit_time  = None
        tilt          = None
        adjust_weight = None
        propeller_mark = None
        parts_exchange = None

        # rowspan=4セルの並び順: [0]=F/フライング [1]=モーター [2]=ボート [3]=展示タイム [4]=チルト [5]=プロペラ [6]=部品交換
        rowspan4 = [td for td in tbody.find_all('td') if td.get('rowspan') == '4']
        # rowspan=2セルの[0]が調整重量。他のrowspan=2セルと混在しないよう先頭のみ取得
        rowspan2 = [td for td in tbody.find_all('td') if td.get('rowspan') == '2']

        if len(rowspan4) >= 4:
            try:
                exhibit_time = float(rowspan4[3].get_text(strip=True))
            except Exception:
                pass
            try:
                tilt = float(rowspan4[4].get_text(strip=True))
            except Exception:
                pass
        if len(rowspan4) >= 6:
            prop_text = rowspan4[5].get_text(strip=True)
            if prop_text:
                propeller_mark = prop_text
        if len(rowspan4) >= 7:
            items = [li.get_text(strip=True) for li in rowspan4[6].select('li') if li.get_text(strip=True)]
            if items:
                parts_exchange = '・'.join(items)

        if rowspan2:
            try:
                adjust_weight = float(rowspan2[0].get_text(strip=True).replace('kg', ''))
            except Exception:
                pass

        result['players'].append({
            'waku':           waku,
            'player_id':      player_id,
            'exhibit_time':   exhibit_time,
            'tilt':           tilt,
            'adjust_weight':  adjust_weight,
            'propeller_mark': propeller_mark,
            'parts_exchange': parts_exchange,
        })

    # スタート展示（コース・ST）- lane indexed
    # .table1_boatImage1 の出現順がコース1〜6に対応。is-typeN クラスがそのコースに入った枠番Nを示す。
    # コースと枠番のマッピングはここで確定し、PHP側は $starts[$lane-1] でアクセスする。
    start_by_lane = {}
    for i, div in enumerate(soup.select('.table1_boatImage1')):
        course_no = i + 1
        number_span = div.select_one('.table1_boatImage1Number')
        time_span   = div.select_one('.table1_boatImage1Time')
        if not number_span:
            continue
        # is-type{N} クラスの N が枠番。クラス文字列からパースして取得
        type_cls = [c for c in (number_span.get('class') or []) if c.startswith('is-type')]
        if not type_cls:
            continue
        try:
            lane = int(type_cls[0].replace('is-type', ''))
        except Exception:
            continue
        st_val = None
        is_f   = False
        if time_span:
            st_text = time_span.get_text(strip=True)
            is_f = 'F' in st_text
            try:
                st_val = float(st_text.replace('F', '')) * -1 if is_f else float('0' + st_text)
            except Exception:
                pass
        start_by_lane[lane] = {'st': st_val, 'is_flying': is_f, 'course': course_no}
    # lane順リスト（index 0 = 1号艇）に変換。PHP側が $starts[$lane-1] でアクセスする
    result['start_exhibition'] = [start_by_lane.get(lane) for lane in range(1, 7)]

    # 気象情報
    weather = {}
    wind_speed = soup.select_one('.weather1_bodyUnit.is-wind .weather1_bodyUnitLabelData')
    if wind_speed:
        try:
            weather['wind_speed'] = float(wind_speed.get_text(strip=True).replace('m', ''))
        except:
            pass

    wave = soup.select_one('.weather1_bodyUnit.is-wave .weather1_bodyUnitLabelData')
    if wave:
        try:
            weather['wave_height'] = int(wave.get_text(strip=True).replace('cm', ''))
        except:
            pass

    wind_dir_el = soup.select_one('.weather1_bodyUnit.is-windDirection p')
    if wind_dir_el:
        classes = wind_dir_el.get('class', [])
        for cls in classes:
            m = re.search(r'is-wind(\d+)', cls)
            if m:
                code = int(m.group(1))
                weather['wind_dir'] = WIND_DIR_MAP.get(code, str(code))
                break

    # 天候テキストのみ LabelTitle に入っており、他の気象値が使う LabelData とは異なるクラスを参照
    weather_cond_el = soup.select_one('.weather1_bodyUnit.is-weather .weather1_bodyUnitLabelTitle')
    if weather_cond_el:
        w_text = weather_cond_el.get_text(strip=True)
        if w_text:
            weather['weather'] = w_text

    # 気温のブロックは is-direction クラスを持つ（is-temperature ではない点に注意）
    temp_el = soup.select_one('.weather1_bodyUnit.is-direction .weather1_bodyUnitLabelData')
    if temp_el:
        try:
            weather['temperature'] = float(temp_el.get_text(strip=True).replace('℃', ''))
        except Exception:
            pass

    # 水温
    water_temp_el = (
        soup.select_one('.weather1_bodyUnit.is-waterTemperature .weather1_bodyUnitLabelData')
        or soup.select_one('.weather1_bodyUnit.is-water .weather1_bodyUnitLabelData')
    )
    if water_temp_el:
        try:
            weather['water_temperature'] = float(water_temp_el.get_text(strip=True).replace('℃', ''))
        except Exception:
            pass

    result['weather'] = weather
    return result


SEND_RETRY_WAITS = [3, 10]   # 送信失敗時の再試行の待ち秒数(計3回送信)


LAST_RESPONSE = {}   # 直前の send_data が成功したときの応答(締切直前の取り直しが exhibit を読む。prefinal_refetch.py)


def note_exhibit(venue, race_no, ex) -> None:
    """展示が初めて見えた・そろったときにログに出す(計測。prefinal_lib.php の exhibit_watch にも残る)"""
    if not isinstance(ex, dict):
        return
    sec = ex.get('seconds_until_deadline')
    left = f'締切の{sec / 60:.1f}分前' if isinstance(sec, (int, float)) else '締切不明'
    if ex.get('newly_seen'):
        print(f'    [展示が見えた] {venue} {race_no}R {left}(展示タイム{ex.get("exhibit")}艇・ST{ex.get("st")}艇'
              f' / 前回見えなかった取得 {ex.get("last_empty_at") or "なし"})')
    if ex.get('newly_complete'):
        absent = ex.get('absent') or []
        print(f'    [展示がそろった] {venue} {race_no}R {left}' + (f'(欠場とみなした艇 {absent})' if absent else ''))


def send_data(data: dict) -> bool:
    """自サイトの API へ送信する。通信エラー・JSON 以外の応答は再試行する。
    API がエラーを JSON で返した場合(入力不正など)は再試行しない。"""
    for attempt in range(len(SEND_RETRY_WAITS) + 1):
        try:
            res = requests.post(API_URL, json={
                'api_key': API_KEY,
                'data':    data,
            }, timeout=30)
            result = res.json()
            if result.get('error'):
                print(f'    [API ERROR] {result["error"]}')
                return False
            print(f'    → 登録OK')
            deadline_sync.note_schedule(data.get('date'), data.get('venue'), result.get('schedule'))
            LAST_RESPONSE.clear()
            LAST_RESPONSE.update(result)
            note_exhibit(data.get('venue'), data.get('race_no'), result.get('exhibit'))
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
    args = parser.parse_args()

    import boatrace_http
    boatrace_http.abort_after_blocks = 5   # 連続 403 なら打ち切って失敗にする

    JST = timezone(timedelta(hours=9))
    hd = (args.date or datetime.now(JST).strftime('%Y%m%d')).replace('-', '')

    if args.jcd:
        jcds = [args.jcd]
    else:
        print(f'[{hd}] 開催場を取得中...')
        jcds = get_today_venues(hd)
        print(f'  開催場: {[VENUES.get(j, j) for j in jcds]}')
        time.sleep(SLEEP_SEC)

    sent = 0
    for jcd in jcds:
        venue_name = VENUES.get(jcd, jcd)
        rnos = [args.rno] if args.rno else range(1, 13)

        for rno in rnos:
            print(f'  [{venue_name}] {rno}R 取得中...', end=' ', flush=True)
            data = scrape_beforeinfo(jcd, rno, hd)

            if data is None or not data['players']:
                print('データなし')
                time.sleep(1)
                continue

            print(f'{len(data["players"])}選手', end=' ', flush=True)
            if send_data(data):
                sent += 1
            time.sleep(SLEEP_SEC)

    print(f'\n完了! 送信 {sent}件')
    # 朝は直前情報が未公開(データなし)なのが正常なので0件では失敗にしない。403 で1件も取れていない場合は失敗
    if boatrace_http.blocked_total > 0 and sent == 0:
        print(f'[ERROR] boatrace.jp に {boatrace_http.blocked_total} 回拒否(403)され、1件も取得できませんでした')
        sys.exit(1)


if __name__ == '__main__':
    main()
