#!/usr/bin/env python3
"""
艇王 - 日中の結果取り込み(2026-12-06〜)

締切を過ぎて結果がまだ入っていないレースについて、boatrace.jp の結果ページ(raceresult)から
着順・公式の払戻金・艇の印(欠場・フライング・出遅れ・失格など)を読み、live_results.php に送る。
サーバー側で results / race_payouts / race_lane_status に書き、公式の払戻金で清算する
(夜の一括取り込みと同じ official_settle_race)。的中一覧(hits.php)とトップの的中の帯に早く出すため。

- 取りに行くのは「締切を過ぎていて、結果がまだ入っていないレース」だけ(対象はサーバーが決める。live_results_lib.php)。
- オッズは取らない(締切後のオッズは取らない決まり)。
- 結果がまだ出ていなければ、そのレースは次の回にまわす(サーバーが試した時刻を覚え、間隔を空ける)。
- 夜の一括取り込み(download_results.py、公式の成績ファイル)はそのまま。食い違いがあれば夜の方で直し、
  live_result_log に残す。
- live.yml から15分ごとに起動し、1回の起動の中で約1分ごとに対象を聞き直して取りに行く(LOOP_BUDGET_SEC まで)。
"""

import os
import re
import sys
import time

import requests
from bs4 import BeautifulSoup

import api_retry
import boatrace_http
import deadline_sync
from boatrace_http import fetch

API_LIVE = os.environ.get('API_LIVE_RESULTS', 'https://2410049.moo.jp/live_results.php')
API_SCHEDULE = os.environ.get('API_SCHEDULE') or 'https://2410049.moo.jp/import_schedule.php'
API_KEY = os.environ.get('API_KEY', '')

BASE_URL = 'https://www.boatrace.jp'
LOOP_BUDGET_SEC = int(os.environ.get('LIVE_RESULTS_BUDGET_SEC', '780'))   # 13分(ジョブの制限 15分、次の起動は15分後)
POLL_SEC = 60            # 対象を聞き直す間隔
SLEEP_SEC = 2            # boatrace.jp への取得の間隔
MAX_PER_ROUND = 40       # 1回の聞き直しで取りに行く最大レース数

JCD = {
    '桐生': '01', '戸田': '02', '江戸川': '03', '平和島': '04', '多摩川': '05', '浜名湖': '06',
    '蒲郡': '07', '常滑': '08', '津': '09', '三国': '10', '琵琶湖': '11', '住之江': '12',
    '尼崎': '13', '鳴門': '14', '丸亀': '15', '児島': '16', '宮島': '17', '徳山': '18',
    '下関': '19', '若松': '20', '芦屋': '21', '福岡': '22', '唐津': '23', '大村': '24',
}

ZEN2HAN = str.maketrans('０１２３４５６７８９ＦＬＳＫ', '0123456789FLSK')
BET_TYPES = {'3連単', '3連複', '2連単', '2連複', '拡連複', '単勝', '複勝'}
# 着の欄が数字でない艇の印 → 成績ファイルの印の頭文字(返還になるのは K・F・L。失格などは S)
RANK_MARK_CODE = {'F': 'F', 'L': 'L', '欠': 'K', '失': 'S', '転': 'S', '落': 'S', '沈': 'S',
                  '妨': 'S', 'エ': 'S', '不': 'S'}

race_time_re = re.compile(r"^(\d)'(\d{2})\"(\d)$")


def _text(el) -> str:
    return el.get_text(' ', strip=True) if el is not None else ''


def _find_table(soup, header: str):
    for tb in soup.find_all('table'):
        th = tb.find('th')
        if th is not None and th.get_text(strip=True) == header:
            return tb
    return None


def parse_raceresult(html: str) -> dict:
    """結果ページを読む。
    戻り値: {'status': 'not_yet'} / {'status': 'cancelled'} /
            {'status': 'ok', 'records': [...], 'payouts': [...], 'statuses': [...], 'refund_lanes': [...]}
    records・payouts・statuses の形は download_results.py(成績ファイル)と同じ(date / venue / race_no は呼び出し側で付ける)。"""
    # 着順の表が無いときだけ中止かどうかを見る(結果のあるページの文中に「レース中止」があっても取り込めるように)
    no_result = {'status': 'cancelled' if 'レース中止' in html else 'not_yet'}
    soup = BeautifulSoup(html, 'html.parser')
    rank_tb = _find_table(soup, '着')
    pay_tb = _find_table(soup, '勝式')
    if rank_tb is None or pay_tb is None:
        return no_result

    # スタート情報: 上から順に進入コース1〜6。ST の「F.03」はフライング(成績ファイルの取込みと同じく -0.001)
    course_of, st_of = {}, {}
    st_tb = _find_table(soup, 'スタート情報')
    if st_tb is not None:
        for i, div in enumerate(st_tb.select('div.table1_boatImage1'), start=1):
            num = div.select_one('.table1_boatImage1Number')
            tm = div.select_one('.table1_boatImage1TimeInner')
            try:
                lane = int(_text(num))
            except ValueError:
                continue
            course_of[lane] = i
            first = (_text(tm).split() or [''])[0]
            m = re.match(r'^([FL])?\.(\d{2})$', first)
            if m:
                st_of[lane] = -0.001 if m.group(1) == 'F' else float('0.' + m.group(2))

    records, statuses = [], []
    for tr in rank_tb.select('tbody tr'):
        tds = tr.find_all('td')
        if len(tds) < 4:
            continue
        mark = _text(tds[0]).translate(ZEN2HAN)
        try:
            lane = int(_text(tds[1]))
        except ValueError:
            continue
        spans = tds[2].find_all('span')
        pid_s = _text(spans[0]) if spans else ''
        if not pid_s.isdigit():
            continue
        pid = int(pid_s)
        name = re.sub(r'[ 　]+', '　', _text(spans[1]).strip(' 　')) if len(spans) > 1 else None
        if mark.isdigit():
            m = race_time_re.match(_text(tds[3]))
            records.append({
                'actual_rank': int(mark), 'lane': lane, 'player_id': pid, 'player_name': name or None,
                'course': course_of.get(lane), 'start_timing': st_of.get(lane),
                'race_time': f'{m.group(1)}.{m.group(2)}.{m.group(3)}' if m else None,
            })
        elif mark:
            statuses.append({'lane': lane, 'player_id': pid, 'code': RANK_MARK_CODE.get(mark[0], 'S')})
    if not records:
        return no_result

    payouts = []
    for tbody in pay_tb.find_all('tbody'):
        bet = None
        for tr in tbody.find_all('tr'):
            tds = tr.find_all('td')
            if tds and tds[0].get('rowspan'):
                bet = _text(tds[0])
                tds = tds[1:]
            if bet not in BET_TYPES or len(tds) < 2:
                continue
            nums = [_text(s) for s in tds[0].select('.numberSet1_number')]
            amount_s = re.sub(r'[^\d]', '', _text(tds[1]))
            if not nums or not amount_s:
                continue
            pop_s = re.sub(r'[^\d]', '', _text(tds[2])) if len(tds) > 2 else ''
            payouts.append({'bet_type': bet, 'combo': '-'.join(nums), 'amount': int(amount_s),
                            'popularity': int(pop_s) if pop_s and bet not in ('単勝', '複勝') else None})

    refund_lanes = []
    ref_tb = _find_table(soup, '返還')
    if ref_tb is not None:
        for s in ref_tb.select('.numberSet1_number'):
            t = _text(s)
            if t.isdigit():
                refund_lanes.append(int(t))
    return {'status': 'ok', 'records': records, 'payouts': payouts, 'statuses': statuses,
            'refund_lanes': sorted(set(refund_lanes))}


# 送り直し(api_retry.py)の期限(time.monotonic())。main() がこの起動の予算の終わりに合わせる
RETRY_UNTIL: float | None = None


def api(payload: dict) -> dict:
    # [2026-12-15] 500・接続の失敗は待ち時間を伸ばしながら送り直す(共有の DB サーバーの混雑。docs/server_500_20261215.md)。
    # 取込み(import)は上書きなので2回届いても重複しない
    res = api_retry.request('POST', API_LIVE, label=f"live_results.php {payload.get('mode')}", until=RETRY_UNTIL,
                            json={'api_key': API_KEY, **payload}, timeout=30)
    res.raise_for_status()
    data = res.json()
    if data.get('error'):
        raise RuntimeError(data['error'])
    return data


def sync_deadline(r: dict, html: str) -> None:
    """結果ページの締切予定時刻が、このレースの DB の締切と違えば、サーバーに送って直す(2026-12-12〜)。
    締切が遅れていたレースは、変更後の締切の11分後から取りに行き直す(live_results_due が DB の締切を使う)。
    直前情報・オッズの取得で見逃した遅れ(最終レースなど)も、ここで当日中に直る"""
    try:
        deadlines = deadline_sync.parse_deadlines(BeautifulSoup(html, 'html.parser'))
        mine = deadlines.get(int(r['race_no']))
        if not mine or mine == str(r.get('scheduled_time') or '')[:5]:
            return
        res = api_retry.request('POST', API_SCHEDULE, label='import_schedule.php', until=RETRY_UNTIL, need_json=True,
                                json={'api_key': API_KEY, 'mode': 'apply', 'date': r['date'], 'venue': r['venue'],
                                      'deadlines': deadlines, 'source': 'raceresult'}, timeout=30)
        body = res.json()
        for c in (body.get('changes') or []):
            print(f"    [締切の変更] {r['venue']} {c.get('race_no')}R {c.get('old')} → {c.get('new')}")
        for x in (body.get('rejected') or []):
            no = f"{x.get('race_no')}R " if x.get('race_no') else ''
            print(f"    [締切の取り込みを見送り] {r['venue']} {no}{x.get('old') or ''} → {x.get('new') or ''}({x.get('reason')})")
    except Exception as e:
        print(f'    [締切の反映 ERROR] {e}')


def one_round(stats: dict, stop_at: float) -> int:
    """対象を聞いて取りに行く。取りに行った件数を返す。stop_at(time.monotonic)を過ぎたら途中でやめる
    (2026-12-06: たまっていたレースを1回で取りに行き、ジョブが15分を超えて次の起動に打ち切られたため)"""
    due = api({'mode': 'due'}).get('races', [])[:MAX_PER_ROUND]
    for r in due:
        if time.monotonic() >= stop_at:
            print('  時間切れ。残りは次の起動で取りに行きます')
            break
        jcd = JCD.get(r['venue'])
        if not jcd:
            continue
        hd = r['date'].replace('-', '')
        label = f"[{r['venue']}] {int(r['race_no'])}R(締切{r.get('scheduled_time', '')[:5]})"
        try:
            html = fetch(f"{BASE_URL}/owpc/pc/race/raceresult?rno={int(r['race_no'])}&jcd={jcd}&hd={hd}", timeout=20).text
            stats['requests'] += 1
            parsed = parse_raceresult(html)
            sync_deadline(r, html)
        except SystemExit:
            raise
        except Exception as e:
            print(f'  {label} 取得失敗: {e}')
            api({'mode': 'mark', 'race_id': r['race_id'], 'status': 'error'})
            stats['error'] += 1
            time.sleep(SLEEP_SEC)
            continue
        if parsed['status'] != 'ok':
            api({'mode': 'mark', 'race_id': r['race_id'], 'status': parsed['status']})
            stats[parsed['status']] += 1
            print(f'  {label} {"まだ結果なし" if parsed["status"] == "not_yet" else "レース中止"}')
        else:
            out = api({'mode': 'import', 'race_id': r['race_id'], 'records': parsed['records'],
                       'payouts': parsed['payouts'], 'statuses': parsed['statuses'],
                       'refund_lanes': parsed['refund_lanes']})
            stats['imported'] += 1
            print(f"  {label} 取込み: 着順{len(parsed['records'])} 払戻{len(parsed['payouts'])} "
                  f"印{len(parsed['statuses'])} → {out.get('status')} 清算 {out.get('settle')}")
        time.sleep(SLEEP_SEC)
    return len(due)


def main():
    if not API_KEY:
        print('[ERROR] API_KEY が未設定です')
        sys.exit(1)
    boatrace_http.abort_after_blocks = 1   # 403 を受けたらそのランナーではすぐ終える(別のランナーでやり直す。2026-12-13〜)
    stats = {'requests': 0, 'imported': 0, 'not_yet': 0, 'cancelled': 0, 'error': 0}
    start = time.monotonic()
    stop_at = start + LOOP_BUDGET_SEC
    global RETRY_UNTIL
    RETRY_UNTIL = stop_at + 30   # 予算の終わりから30秒まで(ジョブの制限 15分の内側)
    while True:
        try:
            one_round(stats, stop_at)
        except SystemExit:
            raise
        except Exception as e:
            print(f'[WARN] {e}')
        if time.monotonic() - start + POLL_SEC > LOOP_BUDGET_SEC:
            break
        time.sleep(POLL_SEC)
    print(f"完了: boatrace.jp への取得 {stats['requests']}回 / 取込み {stats['imported']}R / "
          f"まだ結果なし {stats['not_yet']}回 / 中止 {stats['cancelled']}回 / 失敗 {stats['error']}回")


if __name__ == '__main__':
    main()
