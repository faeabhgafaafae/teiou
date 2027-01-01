"""
healthcheck.py — データ取得・生成・清算の毎時ヘルスチェックと自動再実行(2026-11-07〜)

cron-job.org から毎時 healthcheck.yml を起動して実行する。当日と前日について health_check.php で
状態を確認し、欠けがあれば boatrace.yml を job / target_date を指定して再実行する。
同じ日・同じ項目の再実行は最大 MAX_ATTEMPTS 回まで。それでも直らなければ alert として記録し、
admin.php のデータ品質欄に警告を出す(再実行の直後は結果待ちとして WAIT_MIN 分は再実行しない)。

| 項目 | 対象日・時刻(JST) | 欠けの判定 | 再実行 |
|---|---|---|---|
| racelist(出走表) | 当日 8:00〜20:00 | boatrace.jp の開催場のうち、出走表が1件も無い場 | job=racelist |
| odds(オッズ) | 当日 8:30〜20:30 | 締切60分以内のレースの半数以上(3R以上)でオッズなし | job=odds |
| results(成績・買い目) | 前日(終日)・当日 23:00〜 | 締切済みで未清算、または買い目なしのレースが3R以上 | job=results + target_date |
| completeness(データのそろい具合) | 前日(終日)・当日 23:00〜 | 成績ファイルの公式のレース一覧と比べ、レース・成績・3連単の払戻が1Rでも欠けている、または一覧が未取込み | job=results + target_date |

[2026-11-30] alert が1件でもあればジョブを失敗(exit 1)で終え、Step Summary に一覧を出す(GitHub の失敗通知で
気づけるように)。boatrace.jp の開催場が取れない・前日のレースが DB に0件、も alert にする。data_quality.php に
欠損日として登録済みの日(health_check.php の known_gap)は成績・買い目の判定から外す。

環境変数: API_KEY / HEALTH_URL / GH_TOKEN(GITHUB_TOKEN、actions: write)/ GITHUB_REPOSITORY
"""
import datetime as dt
import json
import os
import subprocess
import sys

import time

import requests

import api_retry
import boatrace_http
import scrape_block_report
from boatrace_http import BlockedError
from scrape_racelist import get_today_venues, VENUES, fetch

API_KEY      = os.environ.get('API_KEY', '')
HEALTH_URL   = os.environ.get('HEALTH_URL') or 'https://2410049.moo.jp/health_check.php'
ADMIN_REFRESH_URL = os.environ.get('API_ADMIN_REFRESH') or 'https://2410049.moo.jp/admin_refresh.php'   # 管理画面の集計と、前日より前の警告の確認し直し
LIVE_URL     = os.environ.get('API_LIVE_RESULTS') or 'https://2410049.moo.jp/live_results.php'   # 中止と確かめたレースの記録
REPO         = os.environ.get('GITHUB_REPOSITORY', 'faeabhgafaafae/teiou')
DRY_RUN      = os.environ.get('HEALTH_DRY_RUN') == '1'   # 1 なら再実行・記録をせず判定だけ表示
MAX_ATTEMPTS = 2
WAIT_MIN     = 75     # 再実行してからこの分数は結果待ち(boatrace.yml の各ジョブは長いもので約60分)
MIN_BAD      = 3      # 中止レース等の誤検知を避けるため、これ未満の欠けは問題にしない
JST          = dt.timezone(dt.timedelta(hours=9))
CANCEL_CHECK_BUDGET = 90   # 中止確認(boatrace.jp を1件ずつ)に使う時間の上限(秒)。ジョブの制限時間は 5分
# 記録・状態の取得の送り直し(api_retry.py)は、起動から RETRY_BUDGET_SEC 秒までに収める(ステップの制限 4分)
RETRY_BUDGET_SEC = 180
RETRY_UNTIL = time.monotonic() + RETRY_BUDGET_SEC


JCD_OF = {name: jcd for jcd, name in VENUES.items()}


def mark_cancelled(race_id: int) -> None:
    """中止と確かめたレースを記録する(live_results.php mark。日中の結果取込みと同じ表 live_result_log)。
    次の回は health_check.php が known_cancelled で返すので、確かめ直さない。送れなくても止めない(次の回に確かめ直すだけ)"""
    if DRY_RUN:
        return
    try:
        api_retry.request('POST', LIVE_URL, label=f'中止の記録 {race_id}', until=RETRY_UNTIL, timeout=30,
                          json={'api_key': API_KEY, 'mode': 'mark', 'race_id': int(race_id), 'status': 'cancelled'}).raise_for_status()
    except Exception as e:
        print(f'  [中止の記録] {race_id} の記録に失敗: {e}')


def cancelled_races(date: str, races: list, budget_sec: float = CANCEL_CHECK_BUDGET) -> set:
    """未清算レースのうち、boatrace.jp の結果ページが「レース中止」のもの(race_id の集合)。
    中止レースは結果が出ないため、未清算として再実行・警告の対象にしない(11-06 常滑の全レース中止で判明)
    [2026-12-05] 全体で budget_sec 秒を超えたら確認を打ち切る(未清算が多い日にこれだけでジョブの制限時間を
    使い切り、再実行まで進まずキャンセルされた。#746・#747)。打ち切り後のレースは中止扱いにしない
    [2026-12-29] 中止と分かっているレース(known_cancelled: 成績ファイル・前の回の確認)は確かめ直さずに数える。
    確かめて中止だったレースは記録し(mark_cancelled)、次の回は続きから確かめる(12/26 三国の全レース中止で、
    毎回 10/12R で時間切れになり「未清算」の警告が出続けた)"""
    out = {r['race_id'] for r in races if r.get('known_cancelled')}
    if out:
        print(f'  中止と分かっているレース {len(out)}R(成績ファイル・前の回の確認)は確かめ直さない')
    hd = date.replace('-', '')
    deadline = time.monotonic() + budget_sec
    targets = [r for r in races if not r.get('known_cancelled')][:40]
    for i, r in enumerate(targets):
        left = deadline - time.monotonic()
        if left <= 0:
            print(f'  中止確認を打ち切り({budget_sec:.0f}秒超過、{i}/{len(targets)}R 確認済み)')
            break
        jcd = JCD_OF.get(r['venue'])
        if not jcd:
            continue
        try:
            html = fetch(f'https://www.boatrace.jp/owpc/pc/race/raceresult?rno={r["race_no"]}&jcd={jcd}&hd={hd}',
                         timeout=max(1.0, min(15.0, left))).text
            OFFICIAL['ok'] = True
            if 'レース中止' in html:
                out.add(r['race_id'])
                mark_cancelled(r['race_id'])
        except BlockedError as e:
            # 公式サイトに拒否された(2026-12-15〜): 中止かどうか確かめられない。残りも同じなので打ち切る
            raise OfficialBlocked(str(e)) from e
        except Exception as e:
            print(f'  [{r["venue"]}] {r["race_no"]}R 中止確認に失敗: {e}')
        time.sleep(1)
    return out


def official_racelist_has_data(jcd: str, hd: str) -> bool:
    """公式の出走表(1R)に選手が載っているか。403 は BlockedError のまま投げる。ほかの失敗は「載っている」とみなす
    (確かめられないときは、今までどおり出走表なしとして数える)"""
    if not jcd:
        return True
    try:
        html = fetch(f'https://www.boatrace.jp/owpc/pc/race/racelist?rno=1&jcd={jcd}&hd={hd}', timeout=15).text
    except BlockedError:
        raise
    except Exception as e:
        print(f'  [racelist] 公式の出走表(jcd={jcd} 1R)を確かめられない: {e}')
        return True
    OFFICIAL['ok'] = True
    return 'toban=' in html


def refresh_admin() -> None:
    """前日より前の日に残った警告を今のデータで確認し直し、管理画面の重い集計を計算して置く(admin_refresh.php。2026-12-29〜)。
    失敗してもヘルスチェックの結果は変えない(次の回にやり直す)"""
    if DRY_RUN:
        return
    try:
        res = api_retry.request('POST', ADMIN_REFRESH_URL, label='管理画面の集計', until=RETRY_UNTIL, timeout=60, json={'api_key': API_KEY})
        res.raise_for_status()
        d = res.json()
        for r in d.get('resolved') or []:
            print(f'  [{r["date"]} {r["check"]}] 前の警告は解消: {r["text"]}')
        print(f'  管理画面の集計(秒): {d.get("sec")}')
        for j in d.get('judged') or []:   # 期間が終わった影運用の判定(2027-01-02〜。判定前のものは返ってこない)
            print(f'  [判定] {j.get("title")}: {j.get("text")} {json.dumps(j, ensure_ascii=False)}')
    except Exception as e:
        print(f'  [管理画面の集計] 失敗: {e}')


def results_stalled(unsettled: int, past_deadline: int) -> bool:
    """締切済みレースの半数以上が未清算 = 中止ではなく成績の取込み自体が動いていない。
    この場合は1件ずつの中止確認をせず、すぐ再実行する(2026-12-05 #746・#747)"""
    return unsettled >= MIN_BAD and unsettled * 2 >= past_deadline


def get_status(date: str) -> dict:
    res = api_retry.request('GET', HEALTH_URL, label=f'状態の取得 {date}', until=RETRY_UNTIL, params={'api_key': API_KEY, 'date': date}, timeout=60)
    res.raise_for_status()
    return res.json()


# この実行で起動した再実行(同じ job・対象日を1回の実行で2回起動しない。2026-12-06〜)
DISPATCHED: set = set()

# この実行で alert になった項目。1件でもあればジョブを失敗(exit 1)にして GitHub の通知メールで気づけるようにする
# (2026-11-18〜 alert は管理画面にしか出ず、取得が10日以上止まったまま気づかなかった。design_scrape_block_20261130.md)
ALERTS: list[str] = []

# ── ヘルスチェック自身が公式サイトの 403 を受けたとき(2026-12-15〜) ─────────────────
# 公式サイトに取りに行って 403 を受けたチェックは「要対応」にしない。「確認できず(403)」として前の記録を
# 上書きせず、次の回でもう一度確かめる。2回続けて確認できなければ警告(alert)にする。
# 403 は scrape_blocks に job=healthcheck で数える(blocked)。403 のあと公式サイトから取れたら cleared を送り、
# 続けて確認できなかった回数(health_check.php の healthcheck_403_streak)を 0 に戻す。
HC_JOB = 'healthcheck'


class OfficialBlocked(Exception):
    """公式サイトに 403 で拒否され、チェックに要るものを取れなかった"""


# この実行で 403 を受けたチェック / 公式サイトから取れたか
OFFICIAL: dict = {'blocked': [], 'ok': False}


def official_unavailable(date: str, check: str, what: str, streak_before: int) -> None:
    """403 で確認できなかったチェック。前の回も確認できていなければ alert、そうでなければ記録を残さない"""
    OFFICIAL['blocked'].append(f'{date} {check}')
    if streak_before >= 1:
        record(date, check, 'alert', f'{what}を確認できず(公式サイトの403)。2回続けて確認できていない', False)
    else:
        print(f'  [{date} {check}] 確認できず(403): {what}を取れなかった。前の記録を残し、次の回でもう一度確かめる')


def report_official(streak_before: int) -> None:
    """この実行の 403 を scrape_blocks に送る。403 のあと取れたら cleared"""
    if DRY_RUN:
        return
    if OFFICIAL['blocked']:
        scrape_block_report.send('blocked', HC_JOB, 1, force=True)
    elif OFFICIAL['ok'] and streak_before >= 1:
        scrape_block_report.send('cleared', HC_JOB, 1, force=True)


# この実行で health_check.php への記録に失敗した項目(2026-12-13〜 失敗しても残りのチェックは続ける)
RECORD_ERRORS: list[str] = []


def record(date: str, check: str, status: str, detail: str, action: bool) -> None:
    print(f'  [{date} {check}] {status}{" (再実行)" if action else ""}: {detail}')
    if status == 'alert':
        ALERTS.append(f'{date} {check}: {detail}')
    if DRY_RUN:
        return
    # [2026-12-13] 記録に失敗しても止めない(blocked が受け付けの一覧に無く 400 になり、それより後のチェックと
    # 自動の取り直しが動かなかった)。失敗はログに残し、最後にジョブを失敗で終える
    try:
        # [2026-12-15] 5xx・接続の失敗なら待ち時間を伸ばしながら送り直す(api_retry.py)。send_id は送り直しでも同じ値で、
        # サーバーは2回目を無視する(再実行の回数 attempts を2回数えない)
        api_retry.request('POST', HEALTH_URL, label=f'記録 {date} {check}', until=RETRY_UNTIL, params={'api_key': API_KEY}, timeout=60, json={
            'date': date, 'check': check, 'status': status, 'detail': detail, 'action': action,
            'send_id': api_retry.new_send_id(),
        }).raise_for_status()
    except Exception as e:
        body = ''
        res = getattr(e, 'response', None)
        if res is not None:
            body = ' ' + (res.text or '')[:200]
        print(f'  [RECORD ERROR] {date} {check} {status} の記録に失敗: {e}{body}')
        RECORD_ERRORS.append(f'{date} {check} {status}: {e}')


def dispatch(job: str, target_date: str | None = None) -> bool:
    if (job, target_date) in DISPATCHED:
        print(f'  → この実行で起動済み(job={job} {target_date or ""})')
        return True
    DISPATCHED.add((job, target_date))
    cmd = ['gh', 'workflow', 'run', 'boatrace.yml', '--repo', REPO, '-f', f'job={job}']
    if target_date:
        cmd += ['-f', f'target_date={target_date}']
    print('  → ' + ' '.join(cmd))
    if DRY_RUN:
        return True
    r = subprocess.run(cmd, capture_output=True, text=True)
    if r.returncode != 0:
        print(f'  [DISPATCH ERROR] {r.stderr.strip()}')
    return r.returncode == 0


def handle(date: str, check: str, problem: str | None, job: str, target_date: str | None,
           prev: dict | None, now: dt.datetime) -> None:
    """problem が None なら ok。あれば再実行の上限・待ち時間に応じて retrying / alert を記録する"""
    if problem is None:
        record(date, check, 'ok', '問題なし', False)
        return
    attempts = int(prev['attempts']) if prev else 0
    last = prev.get('last_action_at') if prev else None
    if last:
        since = (now - dt.datetime.strptime(last, '%Y-%m-%d %H:%M:%S').replace(tzinfo=JST)).total_seconds() / 60
        if since < WAIT_MIN:
            record(date, check, 'retrying', f'{problem}(再実行{attempts}回目の結果待ち)', False)
            return
    if attempts >= MAX_ATTEMPTS:
        record(date, check, 'alert', f'{problem}(自動再実行 {attempts}回でも解消せず。手動対応が必要)', False)
        return
    ok = dispatch(job, target_date)
    record(date, check, 'retrying' if ok else 'alert',
           f'{problem}(自動再実行 {attempts + 1}回目)' if ok else f'{problem}(再実行の起動に失敗)', ok)


def main() -> int:
    if not API_KEY:
        print('[ERROR] API_KEY が未設定です')
        return 1
    now = dt.datetime.now(JST)
    today = now.strftime('%Y-%m-%d')
    yesterday = (now - dt.timedelta(days=1)).strftime('%Y-%m-%d')
    hm = now.strftime('%H:%M')
    print(f'[healthcheck] {now:%Y-%m-%d %H:%M} JST')

    # 公式サイトの 403 は自分で扱う(1回で打ち切り。boatrace_http の「5回で終了」は使わない)
    boatrace_http.abort_after_blocks = 0
    st_today = get_status(today)
    st_yday = get_status(yesterday)
    streak = int(st_today.get('healthcheck_403_streak') or 0)
    prev = {(c['check_date'], c['check_name']): c for c in st_today['checks'] + st_yday['checks']}
    s = st_today['summary']

    # 出走表: boatrace.jp の開催場と、DB で出走表のある場を比べる
    if '08:00' <= hm <= '20:00':
        try:
            expected = [VENUES.get(j, j) for j in get_today_venues(now.strftime('%Y%m%d'))]
            OFFICIAL['ok'] = True
        except BlockedError:
            # このランナーが公式サイトに拒否されている(取得ジョブが止まっているとは限らない)。2026-12-15〜
            official_unavailable(today, 'racelist', 'boatrace.jp の開催場', streak)
            expected = None
        except Exception as e:
            # boatrace.jp に拒否・接続できない = 全取得ジョブが止まっている。再実行しても直らないので即 alert
            record(today, 'racelist', 'alert', f'boatrace.jp の開催場を取得できません({e})。取得ジョブ全体が止まっている可能性', False)
            expected = None
        if expected is not None:
            have = set(s['venues_with_entries'])
            missing = [v for v in expected if v not in have]
            # [2026-12-15] 公式の出走表(1R)が「データなし」の場は数えない。公式の開催場の一覧には、夕方から
            # 翌日開催の場が出ることがある(12/14 の大村。その日のレースは無く、出走表のページは全R データなし)
            nodata = []
            try:
                for v in missing:
                    if not official_racelist_has_data(JCD_OF.get(v, ''), now.strftime('%Y%m%d')):
                        nodata.append(v)
            except BlockedError:
                official_unavailable(today, 'racelist', '公式の出走表', streak)
                missing = None
            if missing is not None:
                if nodata:
                    print(f'  [{today} racelist] 公式の出走表(1R)がデータなしの場は数えない: {"・".join(nodata)}')
                missing = [v for v in missing if v not in nodata]
                n_open = len(expected) - len(nodata)
                problem = (f'出走表なし {len(missing)}場({"・".join(missing)})/ 開催{n_open}場'
                           + (f'(公式の出走表なし {"・".join(nodata)} を除く)' if nodata else '')) if missing else None
                handle(today, 'racelist', problem, 'racelist', None, prev.get((today, 'racelist')), now)

    # 締切時刻: 8:00 より前 / 21:30 より後(ミッドナイト開催を除く)/ R番号と締切の順が逆(schedule_check_lib.php。2026-12-06〜)。
    # 取り直しでは直らない(公式の値と比べて手で直す)ので、見つかったら即 alert
    if hm >= '08:00':
        for date, st in [(today, st_today), (yesterday, st_yday)]:
            warns = st.get('schedule_warnings') or []
            if warns:
                record(date, 'schedule', 'alert', f'締切時刻のおかしなレース {len(warns)}件: ' + ' / '.join(warns[:5])
                       + (' ほか' if len(warns) > 5 else '') + '(公式の出走表と比べて確認)', False)
            elif (date, 'schedule') in prev or date == today:
                record(date, 'schedule', 'ok', '締切時刻に問題なし', False)

    # 公式サイトの 403 で止まった回(2026-12-13〜。scrape_blocks_lib.php)。警告(alert)は、やり直しでも取れなかった回
    # (やり直しも 403・やり直す時間なし)が1回でもあるときだけ。やり直しで取れた回は回数だけ残して ok。
    # 前日は確定した回数を残す。取り直しでは直らない(ランナーの割り当て次第)ので再実行はしない
    for date, st in [(yesterday, st_yday), (today, st_today)]:
        sb = st.get('scrape_blocks')
        if not sb:
            continue
        if date == today or sb.get('stopped') or sb.get('unrecovered') or (date, 'blocked') in prev:
            record(date, 'blocked', 'alert' if sb.get('alert') else 'ok', sb.get('detail') or '', False)

    # オッズ: 締切60分以内のレースのオッズ
    if '08:30' <= hm <= '20:30':
        bad, total = s['odds_missing_upcoming'], s['upcoming']
        problem = (f'締切60分以内の{total}R中{bad}Rでオッズなし'
                   if bad >= MIN_BAD and bad * 2 >= total else None)
        handle(today, 'odds', problem, 'odds', None, prev.get((today, 'odds')), now)

    # 成績・買い目: 前日は終日、当日は 23:00 以降
    targets = [(yesterday, st_yday)] + ([(today, st_today)] if hm >= '23:00' else [])
    for date, st in targets:
        sm = st['summary']
        if st.get('known_gap'):
            # data_quality.php に欠損日として登録済み(予測・買い目なしは既知。結果確定後の後追い生成はしない)
            print(f'  [{date} results] 既知の欠損日(data_quality.php)のため判定しない')
            continue
        if sm['races'] == 0:
            # 前日のレースが DB に1件も無い = 出走表も成績も入っていない(2026-11-19〜 この状態が検知されなかった)。
            # 毎日どこかで開催があるので、0件は取込みの停止とみなす。成績の再実行では直らない(買い目も作れない)ので即 alert
            if date == yesterday:
                record(date, 'results', 'alert', '前日のレースが DB に0件(出走表・成績とも未取込み)。取得ジョブが止まっている可能性', False)
            continue
        parts = []
        unsettled = sm['unsettled_past_deadline']
        n_cancel = 0
        cancel_blocked = False
        if results_stalled(unsettled, sm['past_deadline']):
            print(f'  [{date} results] 締切済み {sm["past_deadline"]}R中 {unsettled}R が未清算。取込みが動いていないとみなし中止確認を省略')
        elif unsettled >= MIN_BAD:
            try:
                n_cancel = len(cancelled_races(date, st.get('unsettled_races', [])))
                unsettled -= n_cancel
            except OfficialBlocked:
                cancel_blocked = True
        if unsettled >= MIN_BAD:
            parts.append(f'未清算 {unsettled}R' + (f'(ほか中止 {n_cancel}R)' if n_cancel else ''))
        if sm['missing_strategy'] >= MIN_BAD:
            parts.append(f'買い目なし {sm["missing_strategy"]}R')
        problem = ' / '.join(parts) + f'(締切済み {sm["past_deadline"]}R)' if parts else None
        if cancel_blocked and problem:
            # 未清算が中止レースかどうか確かめられない(公式サイトの 403)。再実行も警告もせず、次の回で確かめる
            official_unavailable(date, 'results', '未清算のレースが中止かどうか', streak)
        else:
            handle(date, 'results', problem, 'results', date, prev.get((date, 'results')), now)

        # データのそろい具合(2026-12-06〜): 成績ファイルの公式のレース一覧と比べて、レース・成績・3連単の払戻が欠けていないか。
        # 成績の取り直し(job=results)で直るので再実行し、直らなければ alert
        dc = st.get('completeness')
        if dc and dc.get('status') in ('ok', 'gap'):
            problem = ' / '.join(dc['gaps']) if dc['status'] == 'gap' else None
            if problem and dc.get('missing'):
                problem += '(' + '、'.join(f'{x}' for xs in dc['missing'].values() for x in xs[:3]) + ' など)'
            handle(date, 'completeness', problem, 'results', date, prev.get((date, 'completeness')), now)

    report_official(streak)
    refresh_admin()
    summary = os.environ.get('GITHUB_STEP_SUMMARY')
    if RECORD_ERRORS:
        print('\n[RECORD ERROR] health_check.php への記録に失敗した項目があります(管理画面に出ません):')
        for a in RECORD_ERRORS:
            print(f'  - {a}')
        if summary:
            with open(summary, 'a', encoding='utf-8') as f:
                f.write('## ⚠️ ヘルスチェックの記録に失敗\n\n' + ''.join(f'- {a}\n' for a in RECORD_ERRORS))
    if ALERTS:
        print('\n[ALERT] 自動再実行で解消しない問題があります(ジョブを失敗にします):')
        for a in ALERTS:
            print(f'  - {a}')
        if summary:
            with open(summary, 'a', encoding='utf-8') as f:
                f.write('## ⚠️ ヘルスチェック警告\n\n' + ''.join(f'- {a}\n' for a in ALERTS))
    return 1 if (ALERTS or RECORD_ERRORS) else 0


if __name__ == '__main__':
    sys.exit(main())
