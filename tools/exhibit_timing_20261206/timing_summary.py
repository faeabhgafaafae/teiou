# -*- coding: utf-8 -*-
"""
timing_summary.py — 展示タイム・展示ST が公式サイトに出る時刻と、今の取り込み・予想を固める時刻をまとめる(2026-12-06。読み取り専用)。

  python timing_summary.py <timing.csv(live_log_timing.py の出力)> <poll_*.jsonl ...> [--changes schedule_changes.json]

締切が変わったレース(当日の遅れ)は、変更後の締切で「締切の何分前」を計算し直す(2026-12-12〜)。変更後の締切は
  1. 記録の official_deadline(その回に公式ページで読んだ締切)の最後の値
  2. --changes(import_schedule.php の report の応答 JSON。本番が記録した締切の変更)の最後の new_time
  3. 記録の deadline(計測を始めたときの締切)
の順に使う。

poll_*.jsonl は poll_exhibit.py の出力: レースごとに締切の約50分前から2分ごとに、公式の直前情報ページで
展示タイム・展示ST が入っている艇の数と、こちらの DB の needs_scrape(展示タイムか展示ST が空の艇がいる)を記録したもの。
"""
import json
import sys

import pandas as pd


def first_seen(g, col, full):
    """col が full 以上になった最初の記録(締切の何分前)。前の記録との間を返す"""
    g = g.sort_values('min_to_deadline', ascending=False)
    hit = g[g[col].fillna(-1) >= full]
    if hit.empty:
        return None, None
    i = g.index.get_loc(hit.index[0])
    prev = g.iloc[i - 1]['min_to_deadline'] if i > 0 else None
    return hit.iloc[0]['min_to_deadline'], prev


def final_deadlines(d, changes):
    """race_id → 変更後の締切 'HH:MM'(上の 1〜3 の順)"""
    out = {}
    for c in changes:   # detected_at の順なので、後のもので上書き
        out[int(c['race_id'])] = str(c['new_time'])[:5]
    if 'official_deadline' in d:
        for rid, g in d[d['official_deadline'].notna()].groupby('race_id'):
            out[int(rid)] = str(g['official_deadline'].iloc[-1])[:5]
    return out


def recompute_minutes(d, changes=()):
    """min_to_deadline を変更後の締切で計算し直す(記録の時刻 t から)。締切が変わったレースの数も返す"""
    d = d.copy()
    if 'date' not in d:
        d['date'] = '2026-12-06'
    d['date'] = d['date'].fillna('2026-12-06')
    fin = final_deadlines(d, changes)
    new_dl = d['race_id'].map(lambda r: fin.get(int(r)))
    changed = d['deadline'].where(new_dl.isna(), new_dl) != d['deadline']
    d['deadline_orig'] = d['deadline']
    d['deadline'] = d['deadline'].where(new_dl.isna(), new_dl)
    t = pd.to_datetime(d['date'] + ' ' + d['t'])
    dl = pd.to_datetime(d['date'] + ' ' + d['deadline'])
    d['min_to_deadline'] = ((dl - t).dt.total_seconds() / 60).round(1)
    return d, int(d.loc[changed, 'race_id'].nunique())


def poll_summary(files, changes=()):
    rows = [json.loads(l) for f in files for l in open(f, encoding='utf-8')]
    d, n_changed = recompute_minutes(pd.DataFrame(rows), changes)
    if n_changed:
        print(f'締切が変わったレース {n_changed}R は、変更後の締切で計算した')
    out = []
    for rid, g in d.groupby('race_id'):
        full = g['official_exhibit'].max()   # 欠場の艇は入らないので、そのレースで最大の艇数を「全艇」とする
        full_st = g['official_st'].max()
        ex, ex_prev = first_seen(g, 'official_exhibit', full)
        st, st_prev = first_seen(g, 'official_st', full_st)
        gg = g.sort_values('min_to_deadline', ascending=False)
        db = gg[gg['db_needs_scrape'] == False]  # noqa: E712
        out.append({'date': g['date'].iloc[0] if 'date' in g else '2026-12-06', 'race_id': rid, 'venue': g['venue'].iloc[0], 'race_no': g['race_no'].iloc[0], 'deadline': g['deadline'].iloc[0],
                    'boats': full, 'exhibit_min_before': ex, 'exhibit_prev_poll': ex_prev,
                    'st_min_before': st, 'st_prev_poll': st_prev,
                    'db_min_before': db['min_to_deadline'].iloc[0] if len(db) else None})
    return pd.DataFrame(out)


def log_summary(csv_path):
    t = pd.read_csv(csv_path)
    bi = t[t['kind'] == 'beforeinfo'].copy()
    dl = bi.groupby(['date', 'venue', 'race_no'])['deadline'].first()
    pr = t[t['kind'] == 'predict'].copy()
    pr = pr.join(dl, on=['date', 'venue', 'race_no'], rsuffix='_b')
    pr = pr[pr['deadline_b'].notna()]
    def mins(df, dcol):
        a = pd.to_datetime(df['date'] + ' ' + df['at'])
        b = pd.to_datetime(df['date'] + ' ' + df[dcol])
        return (b - a).dt.total_seconds() / 60
    pr['mb'] = mins(pr, 'deadline_b')
    bi['mb'] = mins(bi, 'deadline')
    pr = pr[pr['mb'] > 0]
    final = pr.sort_values('mb').groupby(['date', 'venue', 'race_no']).first()   # 締切前の最後の作成
    res = []
    for key, f in final.iterrows():
        b = bi[(bi['date'] == key[0]) & (bi['venue'] == key[1]) & (bi['race_no'] == key[2])]
        before = b[b['mb'] >= f['mb']]   # 最後の作成より前に取りに行った直前情報
        res.append({'date': key[0], 'venue': key[1], 'race_no': key[2], 'final_pred_min_before': f['mb'],
                    'last_fetch_min_before': before['mb'].min() if len(before) else None, 'fetches': len(b)})
    return pd.DataFrame(res)


def q(s):
    s = s.dropna()
    return f"中央値 {s.median():.1f}分 / 25% {s.quantile(.25):.1f} / 75% {s.quantile(.75):.1f} / 最小 {s.min():.1f} / 最大 {s.max():.1f}(n={len(s)})"


def main(timing_csv, *args):
    args = list(args)
    changes = []
    if '--changes' in args:
        i = args.index('--changes')
        changes = json.load(open(args[i + 1], encoding='utf-8')).get('changes', [])
        del args[i:i + 2]
    P = poll_summary(args, changes)
    print('## 公式サイトに出る時刻(締切の何分前。2分ごとに確認した、初めて全艇そろった記録)')
    print(P.to_string(index=False))
    print('展示タイム:', q(P['exhibit_min_before']))
    print('展示ST    :', q(P['st_min_before']))
    print('こちらの DB にそろった時刻:', q(P['db_min_before']))
    # 遅い側(締切に近い側): 95% のレースはこの時刻までに出ている = 締切の何分前の 5% 点
    for col, name in [('exhibit_min_before', '展示タイム'), ('st_min_before', '展示ST')]:
        x = P[col]
        print(f"遅い側 {name}: 一番遅いレース 締切 {x.min():.1f}分前 / 95%点(95%のレースはこれより前に出ている) {x.quantile(.05):.1f}分前")
    both = P[['exhibit_min_before', 'st_min_before']].min(axis=1)
    print(f"遅い側 展示タイム・ST の両方: 一番遅いレース {both.min():.1f}分前 / 95%点 {both.quantile(.05):.1f}分前(n={both.notna().sum()})")
    if 'date' in P:
        for d, g in P.groupby('date'):
            b = g[['exhibit_min_before', 'st_min_before']].min(axis=1)
            print(f"  {d}: n={len(g)} 両方そろう 中央値 {b.median():.1f} / 一番遅い {b.min():.1f} / 95%点 {b.quantile(.05):.1f}")
    L = log_summary(timing_csv)
    print('\n## 今の取り込み・予想を固めた時刻(Actions のログ。', ', '.join(sorted(L['date'].unique())), ')')
    print('最後の作成(締切前):', q(L['final_pred_min_before']))
    print('最後の作成より前に直前情報を取りに行った最後の時刻:', q(L['last_fetch_min_before']))
    print('直前情報を取りに行った回数(1レース):', q(L['fetches'].astype(float)).replace('分', '回'))
    gap = L['last_fetch_min_before'] - L['final_pred_min_before']
    print('最後の直前情報 → 最後の作成の間隔:', q(gap))
    if P['exhibit_min_before'].notna().any():
        for name, thr in [('中央値', P['exhibit_min_before'].median()), ('25%', P['exhibit_min_before'].quantile(.25))]:
            share = (L['last_fetch_min_before'] > thr).mean() * 100
            print(f'最後の直前情報が締切 {thr:.1f} 分前(公式に出る時刻の{name})より前だったレース(= その時点で展示が出ていない見込み): {share:.0f}%')
    L.to_csv(timing_csv.replace('.csv', '_per_race.csv'), index=False, encoding='utf-8')


if __name__ == '__main__':
    main(*sys.argv[1:])
