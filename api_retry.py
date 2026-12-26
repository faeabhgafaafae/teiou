"""
api_retry.py — GitHub Actions からこちらのサーバー(2410049.moo.jp)の API を呼ぶときの送り直し(2026-12-15〜)。

サーバーの 500 は、ロリポップの共有の DB サーバーの接続数の上限(ほかの利用者も含む)によるもので、こちらでは止められない
(docs/server_500_20261215.md)。混雑は数秒〜数分で引くので、5xx・接続の失敗・応答の遅れのときは、待ち時間を伸ばしながら
送り直す(5秒・15秒・30秒。計4回)。ジョブの時間の上限に収まるよう、呼び出し元は until(time.monotonic() の期限)や
keep_going(締切前か、など)で送り直しを打ち切れる。
4xx(API キー・引数の誤り)は送り直しても直らないので、そのまま返す。

ログ(12/16 以降の数え方):
  [api_retry] <label> が失敗(...)。N秒待って送り直す(k/3)  … 送り直した
  [api_retry] <label> は k回目の送り直しで成功                … 送り直しで救えた
  [api_retry] <label> は送り直しても失敗(...)                … 救えなかった

送り直しで同じデータが2回届いても重複しないこと(2026-12-15 に確かめた。docs/server_500_20261215.md):
  取り込み(結果・払戻・印・オッズ・出走表・直前情報)は上書き(ON DUPLICATE KEY UPDATE / UPDATE)、締切の反映は同じ値なら何もしない、
  予想・買い目の生成は作り直し(締切前の定時の作り直しと同じ)、scrape_blocks とヘルスチェックの記録は send_id で2回目を無視する。
"""
import os
import time
import uuid

import requests

RETRY_WAITS_SEC = (5, 15, 30)
RETRY_EXCEPTIONS = (requests.ConnectionError, requests.Timeout, requests.exceptions.ChunkedEncodingError)

# [2026-12-27] 送り直しても、こちらのサーバーに繋がらなかった(接続の時間切れ・接続を作れない)ときの終了コード。
# 12/16 に2回、1つのランナーだけがこちらのサーバーに繋がらず(ConnectTimeout)、その回の処理が抜けた(同じ時刻のほかの
# ジョブは繋がっていた。docs/server_500_20261215.md・docs/after_20261220.md の 1)。live.yml のジョブ(UNREACHABLE_EXIT=1)は、
# 403(終了コード 2)と同じく、すぐ終えて別のランナーで1回やり直す。応答が遅い(読み取りの時間切れ)・5xx はサーバー側の
# 混雑なので、ランナーを替えても直らない。ここには入れない。
UNREACHABLE_EXIT_CODE = 3


def is_unreachable(e: BaseException) -> bool:
    """こちらのサーバーに繋がらなかった(接続を作れなかった)例外か。読み取りの時間切れ・途中で切れた応答は含めない"""
    if isinstance(e, requests.ConnectTimeout):
        return True
    if isinstance(e, requests.ConnectionError) and not isinstance(e, requests.Timeout):
        text = str(e)
        return any(k in text for k in ('NewConnectionError', 'Failed to establish a new connection',
                                       'NameResolutionError', 'Name or service not known', 'Connection refused'))
    return False


def new_send_id() -> str:
    """送り直しても同じ記録と分かるための印(scrape_blocks・ヘルスチェックの記録)"""
    return uuid.uuid4().hex


def _is_json(res: requests.Response) -> bool:
    try:
        res.json()
        return True
    except ValueError:
        return False


def request(method: str, url: str, *, waits=RETRY_WAITS_SEC, label: str = '', until: float | None = None,
            keep_going=None, need_json: bool = False, exit_on_unreachable: bool = True, **kw) -> requests.Response:
    """5xx・接続の失敗・応答の遅れなら waits の秒数だけ待って送り直す。最後の応答を返す(最後が例外ならそれを投げる)。
    until: time.monotonic() の期限。待つと過ぎるなら送り直さない
    keep_going: 送り直す前に呼ぶ。False なら送り直さない(締切を過ぎた、など)
    need_json: 200 台でも JSON でない応答(サーバーのエラーページ)を失敗として送り直す
    exit_on_unreachable: 環境変数 UNREACHABLE_EXIT=1(live.yml)のとき、最後まで繋がらなければ終了コード 3 で終える。
                         記録の送信(scrape_block_report.send)は False(記録が送れないだけで、ジョブは止めない)"""
    send = getattr(requests, method.lower())   # requests.post / requests.get
    name = label or url.split('?')[0]
    last, err, why = None, None, ''
    for i in range(len(waits) + 1):
        try:
            res = send(url, **kw)
            bad_json = need_json and res.status_code < 400 and not _is_json(res)
            if res.status_code < 500 and not bad_json:
                if i:
                    print(f'  [api_retry] {name} は {i}回目の送り直しで成功', flush=True)
                return res
            last, err = res, None
            why = f'{res.status_code} {(res.text or "")[:200]}' + (' (JSON でない応答)' if bad_json else '')
        except RETRY_EXCEPTIONS as e:
            last, err, why = None, e, f'{type(e).__name__}: {str(e)[:200]}'
        if i == len(waits):
            break
        wait = waits[i]
        if until is not None and time.monotonic() + wait > until:
            print(f'  [api_retry] {name} が失敗({why})。時間が足りないので送り直さない', flush=True)
            break
        if keep_going is not None and not keep_going():
            print(f'  [api_retry] {name} が失敗({why})。送り直しの条件を外れたので送り直さない', flush=True)
            break
        print(f'  [api_retry] {name} が失敗({why})。{wait:.0f}秒待って送り直す({i + 1}/{len(waits)})', flush=True)
        time.sleep(wait)
    print(f'  [api_retry] {name} は送り直しても失敗({why})', flush=True)
    if err is not None and exit_on_unreachable and is_unreachable(err) and os.environ.get('UNREACHABLE_EXIT') == '1':
        print(f'[unreachable] このランナーはこちらのサーバーに繋がらない。すぐ終えて別のランナーでやり直す: {name}', flush=True)
        raise SystemExit(UNREACHABLE_EXIT_CODE)
    if err is not None:
        raise err
    return last
