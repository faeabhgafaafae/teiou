"""
check_export_csv.py — 夜に書き出す戦略シミュレーション用 CSV(data/*_日付.csv)の確認(2026-12-06〜)

boatrace.yml の「戦略シミュレーション用CSVをエクスポート」が、curl で取った 4つの CSV と HTTP ステータスを渡す。
1つでもおかしければ 4つとも消して(その日の分はコミットしない)、理由を出して失敗で終える。

  python check_export_csv.py DATE DIR STATUS_FILE
    STATUS_FILE: 「ファイル名 HTTPステータス」の行(curl -w で書いたもの)

確かめること:
  - HTTP ステータスが 200
  - 1行目の列名が決まったとおり、各行の列の数が同じ
  - race_id がその日のレース(data_completeness.php?ids=1。学習・検証から外すレースを除く)だけ。lr_v3 は date 列も対象日
  - 行の数: payouts のレース数 = DB の 3連単の払戻のあるレース数、finish のレース数 = 1〜3着の成績のあるレース数、
            odds は 1レース 120組以下、lr_v3 は 1レース 6行以下、finish は 1レース 1〜3着(同着で増える分は 6行まで)。
            その日のレースが学習・検証から外されていなければ、どれも0行ではいけない
"""
import csv
import os
import sys

import requests
import api_retry

API_KEY = os.environ.get('API_KEY', '')
BASE = os.environ.get('API_BASE', 'https://2410049.moo.jp')

HEADERS = {
    'odds':    ['race_id', 'combo', 'odds'],
    'payouts': ['race_id', 'combo', 'amount'],
    'finish':  ['race_id', 'rank', 'lane'],
    'lr_v3':   None,   # 列が多いので、先頭の race_id,date,venue,lane,player_id だけ確かめる
}
LR_V3_HEAD = ['race_id', 'date', 'venue', 'lane', 'player_id']


def check(date, files, statuses, expected):
    """files: {kind: path}、statuses: {basename: code}、expected: data_completeness.php?ids=1 の応答。問題の一覧を返す"""
    problems = []
    ids = set(expected['race_ids'])
    races = {}
    for kind, path in files.items():
        name = os.path.basename(path)
        code = statuses.get(name)
        if code != '200':
            problems.append(f'{name}: HTTP {code}')
            continue
        if not os.path.exists(path) or os.path.getsize(path) == 0:
            problems.append(f'{name}: 空の応答')
            continue
        with open(path, encoding='utf-8', newline='') as f:
            rows = list(csv.reader(f))
        head = rows[0] if rows else []
        want = HEADERS[kind]
        if (want is not None and head != want) or (want is None and head[:len(LR_V3_HEAD)] != LR_V3_HEAD):
            problems.append(f'{name}: 列名が違う({",".join(head)[:80]})')
            continue
        body = rows[1:]
        bad = [i for i, r in enumerate(body, 2) if len(r) != len(head)]
        if bad:
            problems.append(f'{name}: 列の数が違う行 {len(bad)}行(例: {bad[0]}行目)')
            continue
        per = {}
        for r in body:
            per.setdefault(r[0], []).append(r)
        other = [rid for rid in per if not rid.isdigit() or int(rid) not in ids]
        if other:
            problems.append(f'{name}: 対象日のレースでない race_id {len(other)}件(例: {other[0]})')
        if kind == 'lr_v3':
            wrong = [r for r in body if r[1] != date]
            if wrong:
                problems.append(f'{name}: date 列が対象日でない行 {len(wrong)}行(例: {wrong[0][1]})')
        limit = {'odds': 120, 'lr_v3': 6, 'finish': 6, 'payouts': 6}[kind]
        over = [rid for rid, rs in per.items() if len(rs) > limit]
        if over:
            problems.append(f'{name}: 1レースの行が {limit} を超える race_id {len(over)}件(例: {over[0]})')
        races[kind] = len(per)
        if not body and ids:
            problems.append(f'{name}: 0行(その日のレース {len(ids)}R)')

    if 'payouts' in races and races['payouts'] != expected['with_payouts']:
        problems.append(f'payouts のレース数 {races["payouts"]} が DB の 3連単の払戻のあるレース数 {expected["with_payouts"]} と違う')
    if 'finish' in races and races['finish'] != expected['with_results']:
        problems.append(f'finish のレース数 {races["finish"]} が DB の成績のあるレース数 {expected["with_results"]} と違う')
    return problems


def main():
    date, d, status_file = sys.argv[1], sys.argv[2], sys.argv[3]
    files = {k: os.path.join(d, f'{k}_{date}.csv') for k in HEADERS}
    statuses = {}
    with open(status_file, encoding='utf-8') as f:
        for line in f:
            parts = line.split()
            if len(parts) == 2:
                statuses[parts[0]] = parts[1]   # 接続できなかったときは curl が 000 を書く
    try:
        res = api_retry.request('GET', f'{BASE}/data_completeness.php', label='data_completeness.php', params={'api_key': API_KEY, 'date': date, 'ids': '1'}, timeout=60)
        res.raise_for_status()
        expected = res.json()
        problems = check(date, files, statuses, expected)
    except Exception as e:
        problems = [f'その日のレースの一覧を取れない({type(e).__name__})']

    if not problems:
        print(f'[{date}] CSV の確認: 問題なし')
        return 0
    for p in files.values():
        if os.path.exists(p):
            os.remove(p)
    print(f'::error::[{date}] 戦略シミュレーション用 CSV に問題があるため、この日の CSV はコミットしません')
    for p in problems:
        print(f'  - {p}')
    summary = os.environ.get('GITHUB_STEP_SUMMARY')
    if summary:
        with open(summary, 'a', encoding='utf-8') as f:
            f.write(f'## ⚠️ 戦略シミュレーション用 CSV({date})をコミットしませんでした\n\n' + ''.join(f'- {p}\n' for p in problems))
    return 1


if __name__ == '__main__':
    sys.exit(main())
