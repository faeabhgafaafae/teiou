"""
scrape_block_report.py — 公式サイトの 403 で止まった回の記録と、別のランナーでのやり直しの判断(2026-12-13〜)。
設計: docs/scrape_403_20261213.md。サーバー側は scrape_blocks_lib.php。

403 は AWS の場所の GitHub ランナー(IP)が最初のリクエストから拒否されるもの(12/1〜12/12 の21件すべて、
拒否されたランナーで後から取れたことは無い)。live.yml の各ジョブは:
  1. 1回目の 403 ですぐ終える(boatrace_http.abort_after_blocks = 1。終了コード 2)。
  2. 別のランナーで1回だけやり直す(live.yml の *_retry ジョブ。同じ順番待ちのグループ)。
     やり直すのは、その回の起動から RETRY_DECIDE_BY_SEC 秒以内に止まったときだけ。次の起動(15分後)の
     ジョブがまだ順番待ちに入っていない間なので、やり直しが次の回のジョブを押し出したり置き換えたりしない。
     やり直しの持ち時間は「起動の13分後」まで(次の起動の前に終える)。
記録(SCRAPE_BLOCK_REPORT=1 のときだけ送る): blocked(1 = 最初のランナー / 2 = やり直し)/ recovered / skipped。
[2026-12-15] 記録に、その回の起動時刻(run_at、JST)を付ける。サーバーは「同じジョブで続く2回の起動がどちらも
取れなかった」ときだけ警告にする(scrape_blocks_lib.php)。やり直しのジョブには budget の出力 run_at を LIVE_RUN_AT で渡す。
ヘルスチェック(healthcheck.py)も自分の 403 を job=healthcheck で送る(force=True)。

[2026-12-27] こちらのサーバーに繋がらなかったとき(api_retry.py の送り直しでも接続できず、終了コード 3)も、403 と同じく
別のランナーで1回やり直す(docs/after_20261220.md の 1)。記録の種類は unreachable に分け、403(blocked)と区別して数える。
繋がらないランナーからは記録を送れないので、unreachable(attempt 1)はやり直しのランナーが budget のときに送る
(FIRST_CAUSE=unreachable)。やり直す時間が無かった回・やり直しのランナーも繋がらなかった回は、送る先に繋がらないので
記録できない(ジョブの失敗として GitHub に残る)。

[2026-12-29] やり直さないジョブ(朝・夜のオッズ取得 boatrace.yml scrape_odds_*、締切直前の取り直し live.yml prefinal_refetch)も、
403 で止まったら記録する(SCRAPE_BLOCK_REPORT=1 と SCRAPE_NO_RETRY=1)。記録の種類は noretry(やり直しなし)。
今までは記録されず、ヘルスチェックの「403 で止まった回なし」と食い違っていた(12/27 に3回)。

コマンド:
  python scrape_block_report.py decide <job> [blocked|unreachable]
                                               … 最初のジョブが 403(終了コード 2)か繋がらない(3)で止まったあと。
                                                 retry=true|false と cause=… を出す(GITHUB_OUTPUT 用)。
                                                 403 で false なら skipped を記録する(繋がらないときは送れないので送らない)
  python scrape_block_report.py budget <job>   … やり直しのジョブの最初。budget=秒 と run=true|false を出す。
                                                 FIRST_CAUSE=unreachable なら、最初のランナーの unreachable を記録する
"""
import datetime as dt
import json
import os
import subprocess
import sys

import requests

import api_retry

INTERVAL_SEC = 900          # cron-job.org からの起動の間隔(15分)
END_MARGIN_SEC = 120        # 起動の13分後までに終える(最後の1件・1回の聞き直しのはみ出しで、次の起動の前に収まるように)
RETRY_DECIDE_BY_SEC = 600   # 起動からこの秒数以内に止まったときだけやり直す(次の起動の5分前)
RETRY_MIN_BUDGET_SEC = 240  # やり直しの持ち時間がこれ未満なら、やり直さない
JOB_CAP_SEC = {'scrape_live': 780, 'fetch_results_live': 780, 'pregenerate_upcoming': 360}

API_URL = os.environ.get('API_SCRAPE_BLOCKS') or 'https://2410049.moo.jp/scrape_blocks.php'
# 送り直しの待ち秒数。ジョブの終わりぎわにも呼ぶので短め(最長 15秒×3回 + 20秒 ≒ 65秒。2026-12-15〜)
SEND_RETRY_WAITS_SEC = (5, 15)


def enabled() -> bool:
    return os.environ.get('SCRAPE_BLOCK_REPORT') == '1'


def no_retry() -> bool:
    """別のランナーでやり直さないジョブか(SCRAPE_NO_RETRY=1。2026-12-29〜)"""
    return os.environ.get('SCRAPE_NO_RETRY') == '1'


def attempt() -> int:
    return 2 if os.environ.get('LIVE_RETRY') == '1' else 1


def job_name() -> str:
    return os.environ.get('SCRAPE_JOB') or os.path.splitext(os.path.basename(sys.argv[0] or 'unknown'))[0]


def runner_region() -> str:
    """ランナーの場所(分かれば)。Azure・AWS の仮想マシンの情報の窓口に短く聞く。分からなければ空"""
    try:
        r = requests.get('http://169.254.169.254/metadata/instance/compute/location',
                         params={'api-version': '2021-02-01', 'format': 'text'}, headers={'Metadata': 'true'}, timeout=1)
        if r.ok and r.text and len(r.text) < 40:
            return r.text.strip()
    except Exception:
        pass
    try:
        tok = requests.put('http://169.254.169.254/latest/api/token',
                           headers={'X-aws-ec2-metadata-token-ttl-seconds': '60'}, timeout=1)
        if tok.ok:
            r = requests.get('http://169.254.169.254/latest/meta-data/placement/region',
                             headers={'X-aws-ec2-metadata-token': tok.text}, timeout=1)
            if r.ok and len(r.text) < 40:
                return r.text.strip()
    except Exception:
        pass
    return ''


JST = dt.timezone(dt.timedelta(hours=9))


def run_at_jst() -> str | None:
    """その回の起動時刻(JST 'Y-m-d H:i:s')。LIVE_RUN_AT があればそれ、無ければ GitHub に聞く。分からなければ None"""
    v = os.environ.get('LIVE_RUN_AT') or ''
    if len(v) == 19 and v[4] == '-' and v[13] == ':':
        return v
    if not (os.environ.get('GH_TOKEN') and os.environ.get('GITHUB_RUN_ID') and os.environ.get('GITHUB_REPOSITORY')):
        return None
    try:
        out = subprocess.run(['gh', 'api', f"repos/{os.environ['GITHUB_REPOSITORY']}/actions/runs/{os.environ['GITHUB_RUN_ID']}",
                              '--jq', '.created_at'], capture_output=True, text=True, timeout=30)
        t = dt.datetime.fromisoformat(out.stdout.strip().replace('Z', '+00:00'))
        return t.astimezone(JST).strftime('%Y-%m-%d %H:%M:%S')
    except Exception:
        return None


def send(kind: str, job: str | None = None, att: int | None = None, force: bool = False) -> None:
    """記録を1行送る。送れなくても止めない。force=True は SCRAPE_BLOCK_REPORT が無くても送る(ヘルスチェック用)"""
    if not (force or enabled()):
        return
    # [2026-12-15] 応答を確かめ、5xx・接続の失敗なら待ち時間を伸ばしながら送り直す(api_retry.py)。それでも失敗したらログに残す。
    # send_id は送り直しでも同じ値にし、サーバーは2回目を残さない(1回目が保存済みで応答だけ返らなかったときに2行にしない)
    try:
        res = api_retry.request('POST', API_URL, label='scrape_blocks.php', timeout=15, waits=SEND_RETRY_WAITS_SEC,
                                exit_on_unreachable=False, json={
            'api_key': os.environ.get('API_KEY', ''), 'mode': 'add', 'kind': kind,
            'job': job or job_name(), 'attempt': att or attempt(),
            'run_id': os.environ.get('GITHUB_RUN_ID'), 'region': runner_region(), 'run_at': run_at_jst(),
            'send_id': api_retry.new_send_id()})
        if not res.ok:
            print(f'[scrape_block_report] 記録を送れませんでした({kind} {job or job_name()}): '
                  f'{res.status_code} {(res.text or "")[:200]}', flush=True)
    except Exception as e:
        print(f'[scrape_block_report] 記録を送れませんでした({kind} {job or job_name()}): {e}', flush=True)


def on_blocked(url: str) -> None:
    """boatrace_http が 403 で止めるときに呼ぶ(live.yml のジョブだけ。boatrace.yml などは今までどおり)"""
    if not enabled():
        return
    region = runner_region()
    if no_retry():
        print(f'[403] このランナーは公式サイトに拒否されている(場所 {region or "不明"})。このジョブはやり直さない(この回はここまで): {url}', flush=True)
        send('noretry', att=1)
        return
    nxt = '別のランナーでやり直す' if attempt() == 1 else 'やり直しのランナーも拒否された(この回はここまで)'
    print(f'[403] このランナーは公式サイトに拒否されている(場所 {region or "不明"})。すぐ終えて{nxt}: {url}', flush=True)
    send('blocked')


def on_exit(blocked_total: int, request_count: int) -> None:
    """やり直しのランナーで取れたら recovered を残す(boatrace_http の終了時)"""
    if attempt() == 2 and blocked_total == 0 and request_count > 0:
        send('recovered')


def run_created_at() -> dt.datetime:
    """その回(workflow run)の起動時刻。分からなければ今(= やり直さない側に倒れる)"""
    try:
        out = subprocess.run(['gh', 'api', f"repos/{os.environ['GITHUB_REPOSITORY']}/actions/runs/{os.environ['GITHUB_RUN_ID']}",
                              '--jq', '.created_at'], capture_output=True, text=True, timeout=30)
        return dt.datetime.fromisoformat(out.stdout.strip().replace('Z', '+00:00'))
    except Exception:
        return dt.datetime.now(dt.timezone.utc) - dt.timedelta(seconds=INTERVAL_SEC)


def decide(created: dt.datetime, now: dt.datetime) -> bool:
    """最初のジョブが止まった時点で、やり直すか(次の起動のジョブが順番待ちに入る前で、持ち時間が残っている)"""
    return (now - created).total_seconds() <= RETRY_DECIDE_BY_SEC


def budget(created: dt.datetime, now: dt.datetime, job: str) -> int:
    """やり直しの持ち時間(秒)。起動の13分後まで、ジョブごとの上限まで"""
    left = (created + dt.timedelta(seconds=INTERVAL_SEC - END_MARGIN_SEC) - now).total_seconds()
    return int(max(0, min(left, JOB_CAP_SEC.get(job, 780))))


CAUSES = ('blocked', 'unreachable')


def main(argv: list) -> int:
    if len(argv) < 3 or argv[1] not in ('decide', 'budget') or (len(argv) > 3 and argv[3] not in CAUSES):
        print(__doc__)
        return 2
    job = argv[2]
    cause = argv[3] if len(argv) > 3 else 'blocked'
    first_cause = os.environ.get('FIRST_CAUSE') or 'blocked'
    if first_cause not in CAUSES:
        first_cause = 'blocked'

    now = dt.datetime.now(dt.timezone.utc)
    created = run_created_at()
    # 起動時刻はここで分かっているので、記録に付ける run_at をもう一度聞かない
    os.environ['LIVE_RUN_AT'] = created.astimezone(JST).strftime('%Y-%m-%d %H:%M:%S')
    if argv[1] == 'decide':
        ok = decide(created, now)
        print(f'retry={"true" if ok else "false"}')
        print(f'cause={cause}')
        why = 'こちらのサーバーに繋がらず' if cause == 'unreachable' else ''
        print(f'[decide] 起動から{(now - created).total_seconds():.0f}秒で{why}止まった → '
              f'{"別のランナーでやり直す" if ok else "次の起動が近いのでやり直さない"}', file=sys.stderr)
        if not ok and cause == 'blocked':
            send('skipped', job, 1)
        return 0
    if first_cause == 'unreachable':
        send('unreachable', job, 1)   # 最初のランナーからは送れなかった分(やり直しのランナーから送る)
    b = budget(created, now, job)
    ok = b >= RETRY_MIN_BUDGET_SEC
    print(f'budget={b}')
    print(f'run={"true" if ok else "false"}')
    print(f'run_at={os.environ["LIVE_RUN_AT"]}')
    print(f'[budget] やり直しの持ち時間 {b}秒' + ('' if ok else '(足りないのでやり直さない)'), file=sys.stderr)
    if not ok:
        send('skipped', job, 2)
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
