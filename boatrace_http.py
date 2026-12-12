"""
boatrace_http.py — boatrace.jp / mbrace.or.jp への HTTP 取得の共通処理(2026-11-30〜)

[2026-11-18 障害] boatrace.jp・www1.mbrace.or.jp の前段(Akamai Bot Manager)が、python-requests の
既定ヘッダの組み合わせ(User-Agent・Accept-Encoding・Accept: */*・Connection の4つだけ)を bot と判定して
403 "Access Denied" を返すようになり、出走表・オッズ・直前情報・成績の取得が 11-18 12時頃(JST)から全滅した。
ブラウザと同じく Accept(text/html…)・Accept-Language を付けると通る(IP では弾かれていない。自宅回線でも
既定ヘッダは 403、ブラウザ相当のヘッダは 200)。11-18 夜に backfill_beforeinfo.py だけ成功していたのは、
このスクリプトだけがこれらのヘッダを送っていたため。→ 取得はすべてこのモジュールのセッションを使う。

403 を受けたら BlockedError(HTTPError の派生)を投げる。呼び出し側で「データなし」と区別できるようにし、
ジョブを失敗させて気づけるようにするため(design_scrape_block_20261130.md)。
"""
import atexit

import requests
from requests.adapters import HTTPAdapter
from urllib3.util.retry import Retry

USER_AGENT = ('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 '
              '(KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36')

BROWSER_HEADERS = {
    'User-Agent':      USER_AGENT,
    'Accept':          'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
    'Accept-Language': 'ja,en-US;q=0.9,en;q=0.8',
    'Accept-Encoding': 'gzip, deflate',
}


class BlockedError(requests.exceptions.HTTPError):
    """取得先の WAF に拒否された(403)。データなしではなく取得不能"""


def make_session(retries: int = 4, backoff: float = 1) -> requests.Session:
    s = requests.Session()
    # requests の既定ヘッダ(Accept: */*・Connection)を残すと bot 判定されるため、丸ごと置き換える
    s.headers.clear()
    s.headers.update(BROWSER_HEADERS)
    adapter = HTTPAdapter(max_retries=Retry(
        total=retries, backoff_factor=backoff,
        status_forcelist=[429, 500, 502, 503, 504],
        allowed_methods=['GET'],
        raise_on_status=False,
    ))
    s.mount('https://', adapter)
    s.mount('http://', adapter)
    return s


SESSION = make_session()

# 403 の発生数。各スクレイパーは取得エラーをレース単位で握りつぶして続行するため、終了時にこれを見て
# 「拒否されていた」ことを判定する。abort_after_blocks を設定すると、連続でその回数 403 を受けた時点で
# SystemExit(2)で打ち切る(全レース 403 のまま数十分走り続け、成功で終わるのを防ぐ)。
blocked_total = 0
blocked_consecutive = 0
abort_after_blocks: int | None = None


def check_blocked(res: requests.Response) -> None:
    global blocked_total, blocked_consecutive
    if res.status_code != 403:
        blocked_consecutive = 0
        return
    blocked_total += 1
    blocked_consecutive += 1
    msg = f'403 Forbidden(取得先の WAF に拒否されました。ヘッダ・アクセス元を確認): {res.url}'
    if abort_after_blocks and blocked_consecutive >= abort_after_blocks:
        print(f'\n[BLOCKED] 連続 {blocked_consecutive} 回 403 を受けたため中止します: {res.url}', flush=True)
        _notify_blocked(res.url)
        raise SystemExit(2)
    raise BlockedError(msg, response=res)


# 公式サイトへのリクエスト数(2026-12-06〜)。終了時に1行出す(1日のリクエスト数を Actions のログから数えるため。
# 日中の結果取り込みを足したときの増え方の確認。docs/live_results_20261206.md)。urllib3 の再試行は数に入らない
request_count = 0


def _print_request_count() -> None:
    if request_count:
        print(f'[boatrace_http] 公式サイトへのリクエスト {request_count}回', flush=True)
    # やり直しのランナーで取れたら記録する(scrape_block_report.py。SCRAPE_BLOCK_REPORT=1 のときだけ送る)
    try:
        import scrape_block_report
        if scrape_block_report.enabled():
            scrape_block_report.on_exit(blocked_total, request_count)
    except Exception:
        pass


def _notify_blocked(url: str) -> None:
    """403 で止めるとき、ログに場所を出して記録を送る(2026-12-13〜。送れなくても止めるのは変えない)"""
    try:
        import scrape_block_report
        scrape_block_report.on_blocked(url)
    except Exception as e:
        print(f'[boatrace_http] 403 の記録に失敗: {e}', flush=True)


atexit.register(_print_request_count)


def fetch(url: str, *, timeout: float = 30, session: requests.Session | None = None,
          headers: dict | None = None) -> requests.Response:
    """GET して 403 は BlockedError、その他の 4xx/5xx は HTTPError を投げる"""
    global request_count
    request_count += 1
    res = (session or SESSION).get(url, timeout=timeout, headers=headers)
    check_blocked(res)
    res.raise_for_status()
    return res
