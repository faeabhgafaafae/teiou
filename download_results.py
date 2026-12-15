#!/usr/bin/env python3
"""
艇王 - 競走成績ダウンローダー
mbrace.or.jp から競走成績ファイルをダウンロードして
ロリポップのPHP APIに送信しDBに登録する

使い方:
  # 直近2年分をダウンロード＆登録
  python download_results.py

  # 期間指定
  python download_results.py --start 2024-01-01 --end 2024-12-31

  # ダウンロードのみ（送信しない）
  python download_results.py --download-only
"""

import os
import re
import sys
import time
import glob
import shutil
import platform
import requests
import api_retry
import argparse
import tempfile
import subprocess
from datetime import date, datetime, timezone, timedelta
from boatrace_http import BROWSER_HEADERS, SESSION, BlockedError, fetch, make_session  # noqa: F401
import results_file_check as rfc

# ─── 設定 ──────────────────────────────────────────────
API_URL          = os.environ.get('API_URL', 'https://2410049.moo.jp/import_results.php')
API_URL_PAYOUTS  = os.environ.get('API_URL_PAYOUTS', 'https://2410049.moo.jp/save_payouts.php')
API_URL_LANE_STATUS = os.environ.get('API_URL_LANE_STATUS', 'https://2410049.moo.jp/save_lane_status.php')
API_URL_OFFICIAL = os.environ.get('API_URL_OFFICIAL', 'https://2410049.moo.jp/save_official_status.php')
API_KEY          = os.environ.get('API_KEY', 'teio2025')
SLEEP_SEC = 3


def write_summary(text: str) -> None:
    path = os.environ.get('GITHUB_STEP_SUMMARY')
    if not path:
        return
    with open(path, 'a', encoding='utf-8') as f:
        f.write(text)

def get_7zip():
    if platform.system() != 'Windows':
        return shutil.which('7z') or '7z'
    return r'C:\Program Files\7-Zip\7z.exe'

SEVENZIP = get_7zip()

# boatrace.jp / mbrace.or.jp の取得は共通モジュール(ブラウザ相当のヘッダ。2026-11-18 の 403 障害対策)
HEADERS = BROWSER_HEADERS



# ─── 場名マスタ ────────────────────────────────────────
VENUE_MAP = {
    '桐　生': '桐生', '戸　田': '戸田', '江戸川': '江戸川',
    '平和島': '平和島', '多摩川': '多摩川', '浜名湖': '浜名湖',
    '蒲　郡': '蒲郡', '常　滑': '常滑', '津　　': '津',
    '　津　': '津',   '三　国': '三国', 'びわこ': '琵琶湖',
    '住之江': '住之江', '尼　崎': '尼崎', '鳴　門': '鳴門',
    '高　松': '高松', '丸　亀': '丸亀', '児　島': '児島',
    '宮　島': '宮島', '徳　山': '徳山', '下　関': '下関',
    '若　松': '若松', '芦　屋': '芦屋', '福　岡': '福岡',
    '唐　津': '唐津', '大　村': '大村',
}

venue_pattern   = re.compile(r'^(.{3}|.{4})［成績］\s+(\d+)/\s*(\d+)')
race_pattern    = re.compile(r'^\s{1,3}(\d{1,2})R\s')
weather_pattern = re.compile(r'風\s+(\S+)\s+(\d+)m.*波\s+(\d+)cm')

# ─── 払戻金ブロック ────────────────────────────────────
# 例: "        ３連単   4-1-2    15610  人気    42 "
#     "        複勝     4          130  1          120  "
BET_TYPE_NORMALIZE = {
    '単勝':   '単勝',
    '複勝':   '複勝',
    '２連単': '2連単',
    '２連複': '2連複',
    '拡連複': '拡連複',
    '３連単': '3連単',
    '３連複': '3連複',
}
CONTINUABLE_LABELS = ('複勝', '拡連複')

payout_label_pattern = re.compile(
    r'^[ 　]*(単勝|複勝|２連単|２連複|拡連複|３連単|３連複)[ 　]*(.*)$'
)
# 組番（ハイフン区切り）＋ 金額 ＋（任意で）人気
combo_amount_pattern = re.compile(
    r'(\d+(?:[-－]\d+)+)[ 　]+([\d,]+)(?:[ 　]*人気[ 　]*(\d+))?'
)
# 単勝・複勝用（枠番 ＋ 金額のペア。複勝は同一行に複数ペア）
lane_amount_pattern = re.compile(
    r'(\d+)[ 　]+([\d,]+)'
)
# レースタイム（着順タイム）: "1.49.7" = 1分49秒7
race_time_pattern = re.compile(r'^\d\.\d{2}\.\d$')


def normalize_venue(raw):
    s = raw.replace('\u3000', '　').strip()
    return VENUE_MAP.get(s, s)


def normalize_k_name(raw):
    """成績ファイルの氏名欄(1文字ずつ全角空白区切り、姓と名の間は2つ以上。例「松　尾　　青　波」)
    → 「松尾　青波」。選手マスタに無い新人の自動登録に使う(import_results.php)。空なら None"""
    s = raw.strip(' \t　')
    if not s:
        return None
    parts = [re.sub(r'[ 　]+', '', p) for p in re.split(r'[ 　]{2,}', s)]
    return '　'.join(p for p in parts if p) or None


def parse_result_line(line):
    if len(line) < 58:
        return None
    try:
        rank_s      = line[2:4].strip()
        lane_s      = line[6:7].strip()
        pid_s       = line[8:12].strip()
        exhibit_s   = line[31:35].strip()
        course_s    = line[38:39].strip()
        st_s        = line[43:47].strip()
        race_time_s = line[52:58].strip()

        if not (rank_s.isdigit() and lane_s.isdigit() and pid_s.isdigit()):
            return None

        exhibit = None
        try: exhibit = float(exhibit_s)
        except: pass

        course = None
        try: course = int(course_s)
        except: pass

        st = None
        if st_s.startswith('F'):
            st = -0.001
        elif st_s:
            try: st = float(st_s)
            except: pass

        race_time = race_time_s if race_time_pattern.match(race_time_s) else None

        return {
            'actual_rank':  int(rank_s),
            'lane':         int(lane_s),
            'player_id':    int(pid_s),
            'player_name':  normalize_k_name(line[13:21]),
            'exhibit_time': exhibit,
            'course':       course,
            'start_timing': st,
            'race_time':    race_time,
        }
    except Exception:
        return None


# 着順の代わりに印が付く行(欠場 K0/K1・フライング F・出遅れ L0/L1・失格 S0〜S2 など)。2026-12-06〜 race_lane_status に保存する。
# 3連単の返還(K・F・L)を公式の扱いに合わせるため(影運用の比較 docs/shadow_v3w_cal_20261205.md §5 追記3)
status_code_pattern = re.compile(r'^[A-Z]\d?$')


def parse_status_line(line):
    """着順が数字でない行(K0・F・L1・S0 など)から {'lane', 'player_id', 'code'} を返す。該当しなければ None"""
    if len(line) < 12:
        return None
    code = line[2:4].strip()
    lane_s = line[6:7].strip()
    pid_s = line[8:12].strip()
    if not (status_code_pattern.match(code) and lane_s.isdigit() and pid_s.isdigit()):
        return None
    return {'lane': int(lane_s), 'player_id': int(pid_s), 'code': code}


def _extract_payout_entries(label, remainder):
    """ラベル除去後の残り文字列から (combo, amount, popularity) のリストを返す"""
    entries = []
    if label in ('単勝', '複勝'):
        for lane_s, amount_s in lane_amount_pattern.findall(remainder):
            entries.append((lane_s, int(amount_s.replace(',', '')), None))
    else:
        for combo_s, amount_s, pop_s in combo_amount_pattern.findall(remainder):
            combo = combo_s.replace('－', '-')
            popularity = int(pop_s) if pop_s else None
            entries.append((combo, int(amount_s.replace(',', '')), popularity))
    return entries


def parse_payout_block(lines, start_idx):
    """
    lines[start_idx] が払戻金ブロックの先頭行（"単勝"行）である前提で、
    ブロックが終わる（空行 or 後続行が payout パターンに一致しない）まで読み進める。

    拡連複・複勝はラベルの付かない継続行が続くことがあるため、
    直前のラベルを引き継いで読み取る。

    戻り値: (payouts, next_idx)
      payouts  : [{'bet_type', 'combo', 'amount', 'popularity'}, ...]
      next_idx : ブロックの次に読み始めるべき行インデックス
    """
    payouts = []
    current_label = None
    i = start_idx
    n = len(lines)

    while i < n:
        line = lines[i]
        if not line.strip():
            # 空行のすぐ後(2行以内)に払戻の行が続くなら、同じブロックとして読み続ける(2026-12-06〜)。
            # 拡連複が2組しかない・「不成立」のレースでは拡連複の後に空行が入り、その後の３連単を読み落としていた
            # (公式の払戻金が無いとして清算できなかった24R。docs/payout_official_20261206.md)
            j = i
            while j < n and not lines[j].strip() and j - i < 2:
                j += 1
            if j < n and payout_label_pattern.match(lines[j]):
                i = j
                continue
            break

        m = payout_label_pattern.match(line)
        if m:
            current_label = m.group(1)
            for combo, amount, popularity in _extract_payout_entries(current_label, m.group(2)):
                payouts.append({
                    'bet_type':   BET_TYPE_NORMALIZE[current_label],
                    'combo':      combo,
                    'amount':     amount,
                    'popularity': popularity,
                })
            i += 1
            continue

        if current_label in CONTINUABLE_LABELS:
            entries = _extract_payout_entries(current_label, line)
            if entries:
                for combo, amount, popularity in entries:
                    payouts.append({
                        'bet_type':   BET_TYPE_NORMALIZE[current_label],
                        'combo':      combo,
                        'amount':     amount,
                        'popularity': popularity,
                    })
                i += 1
                continue

        break

    return payouts, i


def parse_txt(content, file_date):
    lines = content.splitlines()
    records = []
    payouts = []
    statuses = []
    current_venue   = None
    current_race    = None
    current_weather = {}

    i = 0
    n = len(lines)
    while i < n:
        line = lines[i]

        m = venue_pattern.match(line)
        if m:
            current_venue = normalize_venue(m.group(1))
            current_race  = None
            i += 1
            continue

        m = race_pattern.match(line)
        if m and current_venue:
            current_race = int(m.group(1))
            wm = weather_pattern.search(line)
            if wm:
                current_weather = {
                    'wind_dir':    wm.group(1).strip(),
                    'wind_speed':  float(wm.group(2)),
                    'wave_height': int(wm.group(3)),
                }
            i += 1
            continue

        if line.lstrip().startswith('単勝') and current_venue and current_race:
            block, next_i = parse_payout_block(lines, i)
            for p in block:
                p.update({
                    'date':    file_date.isoformat(),
                    'venue':   current_venue,
                    'race_no': current_race,
                })
            payouts.extend(block)
            i = next_i
            continue

        r = parse_result_line(line)
        if r and current_venue and current_race:
            r.update({
                'date':        file_date.isoformat(),
                'venue':       current_venue,
                'race_no':     current_race,
                'wind_dir':    current_weather.get('wind_dir'),
                'wind_speed':  current_weather.get('wind_speed'),
                'wave_height': current_weather.get('wave_height'),
            })
            records.append(r)
        else:
            st = parse_status_line(line)
            if st and current_venue and current_race:
                st.update({'date': file_date.isoformat(), 'venue': current_venue, 'race_no': current_race})
                statuses.append(st)

        i += 1

    return records, payouts, statuses


def download_and_parse(target_date):
    """lzhをダウンロード→7-Zipで解凍→パース"""
    yyyymm = target_date.strftime('%Y%m')
    yymmdd = target_date.strftime('%y%m%d')
    url    = f'http://www1.mbrace.or.jp/od2/K/{yyyymm}/k{yymmdd}.lzh'

    # 404 = その日のファイルが未公開(開催なし・速報前)→ None。403(WAF 拒否)・解凍失敗などは例外を投げ、
    # 呼び出し側で失敗日として扱う(2026-11-18〜 403 を「レースなし」と表示して成功終了していた)
    try:
        res = fetch(url, timeout=30)
    except requests.exceptions.HTTPError as e:
        if e.response is not None and e.response.status_code == 404:
            return None
        raise
    # [2026-12-06] 200 以外(リダイレクト先のページなど)・LZH でない中身は、その日の取込みを止める
    if res.status_code != 200:
        raise RuntimeError(f'HTTP {res.status_code}({url})')
    if res.content[2:5] != b'-lh':
        raise RuntimeError(f'LZH ではない応答です(先頭 {res.content[:16]!r}、{len(res.content)} バイト)')
    # 一時ディレクトリに保存して解凍
    with tempfile.TemporaryDirectory() as tmpdir:
        lzh_path = os.path.join(tmpdir, f'k{yymmdd}.lzh')
        with open(lzh_path, 'wb') as f:
            f.write(res.content)

        # 7-Zipで解凍
        result = subprocess.run(
            [SEVENZIP, 'x', lzh_path, f'-o{tmpdir}', '-y'],
            capture_output=True, text=True
        )
        if result.returncode != 0:
            raise RuntimeError(f'7Z ERROR: {result.stderr[:100]}')

        # 解凍されたtxtファイルを探す
        txts = glob.glob(os.path.join(tmpdir, '*.txt')) + \
               glob.glob(os.path.join(tmpdir, '*.TXT'))
        if not txts:
            raise RuntimeError('解凍後の txt が見つかりません')

        with open(txts[0], 'rb') as f:
            content = f.read().decode('shift_jis', errors='replace')

        records, payouts, statuses = parse_txt(content, target_date)
        # [2026-12-06] 中身の確認(results_file_check.py)。公式のレースの一覧(場・R・結果あり/中止/不成立)も返す
        races, pending = rfc.parse_official(content, normalize_venue, venue_pattern)
        problems = rfc.check_day(content, target_date, records, payouts, statuses, normalize_venue, venue_pattern,
                                 parse_result_line, parse_status_line)
        return records, payouts, statuses, {'races': races, 'pending': pending}, problems


def drop_stopped_venues(records, payouts, statuses, official, problems):
    """問題のあった場(problems のキー。'' はファイル全体)の行を除く。ほかの場はそのまま取り込む(2026-12-06〜)"""
    stopped = {v for v in problems if v != rfc.FILE}
    keep = lambda rows: [r for r in rows if r['venue'] not in stopped]
    off = {'races': keep(official['races']), 'pending': official['pending'],
           'stopped': {v: ' / '.join(ps) for v, ps in problems.items()}}
    return keep(records), keep(payouts), keep(statuses), off


def send_records(records, target_date):
    if not records:
        return True
    try:
        res = api_retry.request('POST', API_URL, label='import_results.php', need_json=True, json={
            'api_key': API_KEY,
            'date':    target_date.isoformat(),
            'records': records,
        }, timeout=30)
        data = res.json()
        if data.get('error'):
            print(f'  [API ERROR] {data["error"]}')
            return False
        print(f'  → {data.get("ok", 0)}件登録 / {data.get("skip", 0)}件スキップ')
        if data.get('first_error'):
            print(f'  [FIRST ERROR] {data["first_error"]}')
        for p in data.get('auto_registered') or []:
            print(f'  [選手マスタに自動登録] {p.get("player_id")} {p.get("name")}')
        return True
    except Exception as e:
        print(f'  [SEND ERROR] {e}')
        return False


def send_payouts(payouts, target_date):
    if not payouts:
        return True
    try:
        res = api_retry.request('POST', API_URL_PAYOUTS, label='save_payouts.php', need_json=True, json={
            'api_key': API_KEY,
            'date':    target_date.isoformat(),
            'payouts': payouts,
        }, timeout=30)
        data = res.json()
        if data.get('error'):
            print(f'  [PAYOUT API ERROR] {data["error"]}')
            return False
        print(f'  → 払戻金 {data.get("ok", 0)}件登録 / {data.get("skip", 0)}件スキップ / 清算 {data.get("settle")}')
        if data.get('first_error'):
            print(f'  [PAYOUT FIRST ERROR] {data["first_error"]}')
        # 日中の結果取り込み(fetch_results_live.py)との突き合わせ。食い違いはサーバーの live_result_log に残り、値は成績ファイルで直る
        lc = data.get('live_check') or {}
        if lc.get('checked'):
            print(f'  → 日中の取り込みと比較 {lc["checked"]}R / 食い違い {len(lc.get("diff") or {})}R / 消した払戻の行 {lc.get("pruned_payouts", 0)}')
            for rid, keys in (lc.get('diff') or {}).items():
                print(f'  [日中の取り込みと食い違い] race_id={rid}: {", ".join(keys)}(成績ファイルの値で直しました)')
        return True
    except Exception as e:
        print(f'  [PAYOUT SEND ERROR] {e}')
        return False


def send_lane_status(statuses, target_date):
    """艇の印(欠場・フライング・出遅れ・失格など)を保存する。0件の日も「取り込み済み」として記録する(返還なしと区別するため)"""
    try:
        res = api_retry.request('POST', API_URL_LANE_STATUS, label='save_lane_status.php', need_json=True, json={
            'api_key':  API_KEY,
            'date':     target_date.isoformat(),
            'statuses': statuses,
        }, timeout=30)
        data = res.json()
        if data.get('error'):
            print(f'  [LANE STATUS API ERROR] {data["error"]}')
            return False
        print(f'  → 艇の印 {data.get("ok", 0)}件登録 / {data.get("skip", 0)}件スキップ')
        return True
    except Exception as e:
        print(f'  [LANE STATUS SEND ERROR] {e}')
        return False


def send_official_status(official, target_date):
    """公式のレースの一覧(場・R・ok / void / cancelled)、結果が未登録の場、取込みを止めた場と理由を保存する。
    日ごとのそろい具合の確認(ヘルスチェックの警告・管理画面)に使う(2026-12-06〜)"""
    pending = official['pending']
    try:
        res = api_retry.request('POST', API_URL_OFFICIAL, label='save_official_status.php', need_json=True, json={
            'api_key': API_KEY,
            'date':    target_date.isoformat(),
            'races':   official['races'],
            'pending_venues': pending,
            'stopped_venues': official.get('stopped') or {},
        }, timeout=30)
        data = res.json()
        if res.status_code != 200 or data.get('error'):
            print(f'  [OFFICIAL STATUS API ERROR] HTTP {res.status_code} {data.get("error")}')
            return False
        print(f'  → 公式のレース一覧 {data.get("races", 0)}R(中止 {data.get("cancelled", 0)}R・不成立 {data.get("void", 0)}R)'
              + (f' / 結果が未登録の場: {"・".join(pending)}' if pending else ''))
        return True
    except Exception as e:
        print(f'  [OFFICIAL STATUS SEND ERROR] {e}')
        return False


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--start', default=None)
    parser.add_argument('--end',   default=None)
    parser.add_argument('--download-only', action='store_true')
    parser.add_argument('--payouts-only', action='store_true',
                        help='艇の印と払戻金だけを送る(成績は送らない)。払戻金の取込み後にサーバーが公式の払戻金で清算する。過去分の取り直し用')
    parser.add_argument('--lane-status-only', action='store_true',
                        help='艇の印(race_lane_status)だけを送る。成績・払戻は送らない(清算をやり直さない)。過去分の取込み用')
    parser.add_argument('--official-status-only', action='store_true',
                        help='公式のレースの一覧(結果あり・中止・不成立)だけを送る。成績・払戻は送らない。過去分の取込み用(2026-12-06〜)')
    parser.add_argument('--allow-empty', action='store_true',
                        help='取込み0件(全日ファイル未公開)でも成功で終える(既定は失敗。2026-11-18 の障害で0件のまま成功表示されたため)')
    args = parser.parse_args()

    JST = timezone(timedelta(hours=9))
    today = datetime.now(JST).date()
    start = date.fromisoformat(args.start) if args.start else date(today.year - 2, today.month, today.day)
    end   = date.fromisoformat(args.end)   if args.end   else today - timedelta(days=1)

    print(f'期間: {start} 〜 {end}')
    print()

    current = start
    ok_days = skip_days = 0
    total_records = 0
    failed_days = []
    problem_days = {}

    while current <= end:
        print(f'[{current}] ', end='', flush=True)

        try:
            result = download_and_parse(current)
        except Exception as e:
            print(f'[ERROR] {e}')
            failed_days.append(current.isoformat())
            current += timedelta(days=1)
            time.sleep(1)
            continue

        if result is None:
            print('レースなし')
            skip_days += 1
            current += timedelta(days=1)
            time.sleep(1)
            continue

        records, payouts, statuses, official, problems = result
        print(f'{len(records)}件パース / 払戻{len(payouts)}件 / 艇の印{len(statuses)}件 / 公式{len(official["races"])}R ', end='', flush=True)
        if official['pending']:
            print(f'[注意] 結果が未登録の場(開催中止など): {"・".join(official["pending"])} ', end='', flush=True)

        # [2026-12-06] 中身のおかしい場だけ取込みを止め(成績・払戻・印を送らない)、ほかの場は取り込む。
        # 止めた場と理由はサーバーに記録してヘルスチェックの警告に出し、この実行も失敗で終える(通知)
        records, payouts, statuses, official = drop_stopped_venues(records, payouts, statuses, official, problems)
        if problems:
            print()
            print('  [ERROR] 成績ファイルの確認で問題のある場の取込みを止めました(ほかの場は取り込みます):')
            for v, ps in problems.items():
                print(f'    - {v or "ファイル全体"}: {" / ".join(ps)}')
            failed_days.append(current.isoformat())
            problem_days[current.isoformat()] = [f'{v or "ファイル全体"}: {" / ".join(ps)}' for v, ps in problems.items()]
        total_records += len(records)

        if args.download_only:
            print('(送信スキップ)')
        elif args.official_status_only:
            if not send_official_status(official, current):
                failed_days.append(current.isoformat())
        elif args.lane_status_only:
            if not send_lane_status(statuses, current):
                failed_days.append(current.isoformat())
        elif args.payouts_only:
            ok_status  = send_lane_status(statuses, current)
            ok_payouts = send_payouts(payouts, current)
            ok_off     = send_official_status(official, current)
            if not (ok_status and ok_payouts and ok_off):
                failed_days.append(current.isoformat())
        else:
            # 清算(2026-12-06〜 公式の払戻金)は、成績・艇の印・払戻金がそろったところでサーバー側が行う。
            # 返還(K・F・L)を分かるようにするため、艇の印を払戻金より先に送る(save_payouts.php が取込み後に清算する)
            ok_records = send_records(records, current)
            ok_status  = send_lane_status(statuses, current)
            ok_payouts = send_payouts(payouts, current)
            ok_off     = send_official_status(official, current)
            if not (ok_records and ok_status and ok_payouts and ok_off):
                failed_days.append(current.isoformat())

        ok_days += 1
        current += timedelta(days=1)
        time.sleep(SLEEP_SEC)

    print()
    print(f'完了: 処理 {ok_days}日 / スキップ {skip_days}日')

    if failed_days:
        print(f'[FAILED] 送信失敗: {len(failed_days)}日 → {", ".join(failed_days)}')
        write_summary(
            f'## ⚠️ 競走成績取込 一部失敗\n\n'
            f'- 失敗日数: {len(failed_days)}日\n'
            f'- 失敗日: {", ".join(failed_days)}\n'
            + ''.join(f'- {d} 成績ファイルの確認で取込みを止めた場: {" / ".join(ps)}\n' for d, ps in problem_days.items())
        )
        sys.exit(1)

    if total_records == 0 and not args.allow_empty:
        print('[ERROR] 取込み0件です(成績ファイルが未公開、または取得できていません)。'
              '開催なしの日だと分かっている場合は --allow-empty を付けてください')
        write_summary(f'## ⚠️ 競走成績取込 0件\n\n- 期間: {start} 〜 {end}\n')
        sys.exit(1)


if __name__ == '__main__':
    main()
