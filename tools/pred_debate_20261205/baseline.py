# -*- coding: utf-8 -*-
"""現行 v3w の基準値(最終確認用期間は読まない)。python baseline.py > baseline_output.txt"""
from evalkit import *

df, R = load()
P = v3w_probs(df)
Pw = v3w_probs(df, weather_median=True)
L1 = np.zeros_like(P); L1[:, 0] = 1  # 1号艇決め打ち(確率ではないので 1位の1着率だけ使う)
print(f"読み込み {len(R):,}R ({R['date'].min()}〜{R['date'].max()})、欠損期間 {GAP[0]}〜{GAP[1]} は除外")
for title, per in (("v3w の学習期間外・新案の学習期間内 09-09〜10-07", V3W_OOS), ("調整用 10-08〜11-30(欠損期間除く)", TUNE)):
    mk = mask(R, per); Rm = R[mk].reset_index(drop=True)
    W = boot_w(Rm)
    m0 = metrics(P[mk], Rm); mw = metrics(Pw[mk], Rm)
    l1 = lane1_hit(Rm)
    d = W @ (m0["top1"] - l1) / W.sum(1) * 100
    print(f"\n## {title}\n{HEADER}")
    print(fmt_row("v3w(本番の定数)", summarize(m0), c1=((m0['top1'] - l1).mean() * 100, *ci(d))).replace(" ─ | ─ | ─ | ─ |", " ─ | ─ | ─ | ─ |"))
    print(f"| 1号艇決め打ち | {mk.sum():,} | ─ | {l1.mean()*100:.1f}% | 100% | ─ | ─ | ─ | ─ | ─ | ─ | ─ |")
    print(fmt_row("(感度)v3w の風速・波高を中央値に", summarize(mw), compare(mw, m0, W)))
    # 月別
    for mo in sorted(Rm["date"].str[:7].unique()):
        k = (Rm["date"].str[:7] == mo).values
        s = summarize({kk: v[k] for kk, v in m0.items()})
        print(f"  {mo}: {s['n']}R  ll {s['ll']:.4f}  1着率 {s['top1']:.1f}%  1号艇1着 {l1[k].mean()*100:.1f}%  的中特化 {s['tokka_hit']:.1f}% / {s['tokka_roi']:.1f}%")
