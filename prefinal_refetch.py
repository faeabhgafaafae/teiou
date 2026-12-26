"""
prefinal_refetch.py — 締切直前の直前情報の取り直し(設計: docs/prefinal_refetch_20261212.md。サーバー側は prefinal_lib.php)。
2026-12-27 に本番に入れた(影運用の判定 12/20 のあと)。live.yml の prefinal ジョブから起動する(15分ごと、1回の起動で約13分回る)。

約1分ごとに prefinal.php の targets(締切の10分前〜2分前で、まだ固めていないレース)を聞き、
  - refetch: 展示が欠けている → 直前情報を取り直す。そろえば固める。
             次の回が締切の2分前を過ぎてしまうなら、そろっていなくても今のデータで固める(cutoff)。
  - finalize: 展示がそろっている → 固める。
「固める」= 3連単オッズを取り直し → 予想・買い目を作り直す(api_predict.php)→ prefinal.php に記録。
固めたレースは pregenerate_upcoming.py が作り直さない(prefinal.php の finalized_ids)。
展示が初めて見えた時刻は、直前情報の取込み(import_beforeinfo.php)が記録してログにも出す([展示が見えた])。
"""
import os
import sys
import time

import api_retry
import deadline_sync

API_KEY      = os.environ.get('API_KEY', '')
API_PREFINAL = os.environ.get('API_PREFINAL') or 'https://2410049.moo.jp/prefinal.php'
INTERVAL_SEC = int(os.environ.get('PREFINAL_INTERVAL_SEC', '60'))
RUN_SEC      = int(os.environ.get('PREFINAL_RUN_SEC', '780'))   # 1回の起動で回す長さ(timeout-minutes: 15 に余白を残す)
LAST_SEC     = 120   # 締切の2分前までに固める(サーバーの PREFINAL_LAST_SEC と同じ。targets の応答の値を優先)
RETRY_UNTIL  = None  # 送り直し(api_retry.py)の期限(time.monotonic())。main() が1回の起動の終わりに合わせる


def api(payload: dict) -> dict:
    """prefinal.php を呼ぶ。5xx・接続の失敗は送り直す(api_retry.py。1回の起動の長さの中で)"""
    res = api_retry.request('POST', API_PREFINAL, label=f"prefinal.php {payload.get('mode')}", until=RETRY_UNTIL,
                            need_json=True, json={'api_key': API_KEY, **payload}, timeout=30)
    res.raise_for_status()
    return res.json()


def plan_after_refetch(complete: bool, sec_left: float, last_sec: int = LAST_SEC, interval: int = INTERVAL_SEC):
    """取り直したあと、どうするか。'complete'(そろった → 固める)/ 'cutoff'(次の回では締切の last_sec 前を過ぎる → 今固める)/ None(次の回にまわす)"""
    if complete:
        return 'complete'
    if sec_left - interval <= last_sec:
        return 'cutoff'
    return None


def _label(r) -> str:
    return f"[{r['venue']}] {int(r['race_no'])}R(締切{str(r.get('scheduled_time'))[:5]})"


def refresh_odds3t(r: dict) -> bool:
    """3連単オッズだけを取り直す(pregenerate_upcoming.py と同じ。公式サイトへのリクエストを1件に抑える。
    他券種は scrape_live.py の15分ごとの取得のまま)"""
    import scrape_live
    jcd = scrape_live.VENUE_TO_JCD.get(r['venue'])
    if not jcd:
        return False
    try:
        odds, deadlines = scrape_live.scrape_odds_page(jcd, int(r['race_no']), r['date'].replace('-', ''))
        time.sleep(scrape_live.ODDS_SLEEP_SEC)
        return bool(odds) and scrape_live.send_odds(r['date'], r['venue'], int(r['race_no']), odds, deadlines=deadlines)
    except Exception as e:
        print(f'  {_label(r)} [ODDS ERROR] {e}')
        return False


def finalize(r: dict, reason: str, note: str = '') -> str:
    """オッズを取り直して予想・買い目を作り直し、固めたことを記録する"""
    import scrape_live
    if scrape_live.before_deadline(r) is False:
        print(f'  {_label(r)} 締切を過ぎたため固めない')
        return 'too_late'
    refresh_odds3t(r)
    pred = scrape_live._predict(r)
    status = api({'mode': 'finalized', 'race_id': int(r['race_id']), 'reason': reason,
                  'note': f'predict={pred}' + (f' {note}' if note else '')}).get('status')
    left = deadline_sync.deadline_ts(r)
    left_txt = f'締切の{(left - time.time()) / 60:.1f}分前' if left else ''
    print(f'  [固めた] {_label(r)} {left_txt} 理由={reason} 予想={pred} 記録={status}')
    return status or 'error'


def refetch(r: dict) -> dict:
    """直前情報を取り直して、取込みの応答の exhibit を返す(取れなければ {})"""
    import scrape_boatrace
    import scrape_live
    scrape_boatrace.LAST_RESPONSE.clear()
    scrape_live._scrape_beforeinfo_for_race(r)
    ex = scrape_boatrace.LAST_RESPONSE.get('exhibit')
    return ex if isinstance(ex, dict) else {}


def one_round(done: set, stats: dict) -> None:
    data = api({'mode': 'targets'})
    last_sec = int(data.get('last_sec') or LAST_SEC)
    asked = time.time()
    races = [r for r in data.get('races') or [] if int(r['race_id']) not in done]
    for r in races:
        r['_deadline_ts'] = asked + int(r['seconds_until_deadline'])
        if r.get('action') == 'finalize':
            reason = 'complete'
        else:
            stats['refetch'] += 1
            ex = refetch(r)
            sec_left = (deadline_sync.deadline_ts(r) or r['_deadline_ts']) - time.time()
            reason = plan_after_refetch(bool(ex.get('complete')), sec_left, last_sec)
            if reason is None:
                print(f'  {_label(r)} 展示がまだ(展示タイム{ex.get("exhibit", "?")}艇・ST{ex.get("st", "?")}艇)。次の回に取り直す')
                continue
        st = finalize(r, reason)
        if st in ('ok', 'already', 'too_late'):
            done.add(int(r['race_id']))
        stats[reason] += 1


def main() -> int:
    if not API_KEY:
        print('[ERROR] API_KEY が未設定です')
        return 1
    import boatrace_http
    import scrape_boatrace
    import scrape_live
    boatrace_http.abort_after_blocks = 5
    scrape_boatrace.API_URL = scrape_live.API_BEFOREINFO
    scrape_boatrace.API_KEY = API_KEY

    global RETRY_UNTIL
    RETRY_UNTIL = scrape_live.RETRY_UNTIL = scrape_boatrace.RETRY_UNTIL = time.monotonic() + RUN_SEC + 30
    start = time.time()
    done = set()
    stats = {'refetch': 0, 'complete': 0, 'cutoff': 0}
    print(f'[prefinal_refetch] 締切の10分前〜2分前のレースを約{INTERVAL_SEC}秒ごとに見る({RUN_SEC}秒)')
    while time.time() - start < RUN_SEC:
        t0 = time.time()
        try:
            one_round(done, stats)
        except boatrace_http.BlockedError:
            raise
        except Exception as e:
            print(f'  [ERROR] {e}')
        wait = INTERVAL_SEC - (time.time() - t0)
        if time.time() - start + max(wait, 0) >= RUN_SEC:
            break
        if wait > 0:
            time.sleep(wait)
    print(f'完了: 取り直し {stats["refetch"]}回 / そろって固めた {stats["complete"]}R / '
          f'そろわず締切の2分前に固めた {stats["cutoff"]}R')
    return 0


if __name__ == '__main__':
    sys.exit(main())
