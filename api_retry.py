"""
api_retry.py — こちらのサーバー(2410049.moo.jp)へ記録を送るときの、5xx の1回だけの送り直し(2026-12-15〜)。

サーバーがときどき 500 を返す(docs/server_500_20261215.md)。記録(scrape_blocks・ヘルスチェックの記録・状態の取得)は
応答を確かめ、5xx か接続の失敗なら少し待って1回だけ送り直す。それでも失敗したら呼び出し元がログに残す。
4xx(API キー・引数の誤り)は送り直しても直らないので、そのまま返す。
"""
import time

import requests

RETRY_WAIT_SEC = 5


def request(method: str, url: str, *, wait: float = RETRY_WAIT_SEC, label: str = '', **kw) -> requests.Response:
    """1回目が 5xx・接続の失敗なら wait 秒待って1回だけ送り直す。2回目の応答(または例外)をそのまま返す/投げる"""
    send = getattr(requests, method.lower())   # requests.post / requests.get
    try:
        res = send(url, **kw)
        if res.status_code < 500:
            return res
        why = f'{res.status_code} {(res.text or "")[:200]}'
    except requests.RequestException as e:
        why = str(e)[:200]
    print(f'  [api_retry] {label or url.split("?")[0]} が失敗({why})。{wait:.0f}秒待って1回だけ送り直す', flush=True)
    time.sleep(wait)
    return send(url, **kw)
