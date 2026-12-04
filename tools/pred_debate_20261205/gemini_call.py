# -*- coding: utf-8 -*-
"""Gemini 呼び出し。キーは環境変数 GEMINI_API_KEY(無ければ Windows のユーザー環境変数)から読み、表示・保存しない。
使い方: python gemini_call.py models            → 使えるモデル名の一覧(名前だけ)
        python gemini_call.py ask MODEL IN OUT  → IN のテキストを送り、返事を OUT に保存"""
import json, os, sys, urllib.request, urllib.error

def key():
    k = os.environ.get("GEMINI_API_KEY")
    if not k and os.name == "nt":
        import winreg
        with winreg.OpenKey(winreg.HKEY_CURRENT_USER, "Environment") as h:
            k = winreg.QueryValueEx(h, "GEMINI_API_KEY")[0]
    if not k:
        raise SystemExit("GEMINI_API_KEY がありません")
    return k

def req(url, body=None, tries=6):
    import time
    for i in range(tries):
        try:
            return _req(url, body)
        except urllib.error.HTTPError as e:
            if e.code in (500, 503) and i < tries - 1:
                print(f"HTTP {e.code}(混雑)。{30 * (i + 1)}秒後に再試行", file=sys.stderr)
                time.sleep(30 * (i + 1))
                continue
            msg = e.read().decode(errors="replace")[:600]
            print(f"HTTP {e.code}: {msg}", file=sys.stderr)
            sys.exit(42 if e.code == 429 else 1)

def _req(url, body=None):
    r = urllib.request.Request(url, data=None if body is None else json.dumps(body).encode(),
                               headers={"Content-Type": "application/json", "x-goog-api-key": key()})
    with urllib.request.urlopen(r, timeout=300) as f:
        return json.load(f)

B = "https://generativelanguage.googleapis.com/v1beta"
if sys.argv[1] == "models":
    for m in req(B + "/models?pageSize=200")["models"]:
        if "generateContent" in m.get("supportedGenerationMethods", []):
            print(m["name"], "|", m.get("displayName", ""))
else:
    model, src, dst = sys.argv[2:5]
    text = open(src, encoding="utf-8").read()
    res = req(f"{B}/models/{model}:generateContent", {"contents": [{"role": "user", "parts": [{"text": text}]}]})
    out = "".join(p.get("text", "") for p in res["candidates"][0]["content"]["parts"])
    open(dst, "w", encoding="utf-8").write(out)
    u = res.get("usageMetadata", {})
    print(f"ok model={res.get('modelVersion', model)} in={u.get('promptTokenCount')} out={u.get('candidatesTokenCount')}")
