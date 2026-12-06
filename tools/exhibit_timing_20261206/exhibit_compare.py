# -*- coding: utf-8 -*-
"""
exhibit_compare.py — 展示(展示タイム・展示ST)が入る前に買い目が固まったレースと、入った後に固まったレースで、
本番の的中率・回収率を戦略別に比べる(docs/replay_v3w_20261206.md §3.2 の続き。2026-12-06)。読み取り専用。

  python exhibit_compare.py <settled.csv> <export_dir> <lr_dir> <out.txt>

  settled.csv / export_dir / lr_dir は tools/replay_20261206 と同じ(再現成績の計算の入出力)。

分け方(replay_report.diagnose と同じ): 本番 v3w の予測確率(締切前に保存された最後のもの)を、本番 v3w の定数で予測し直した
確率と比べ、展示タイム・展示ST を空にしたときが一番近いレースを「展示なし」、何も空にしないときが一番近いレースを「展示あり」とする。

出すもの:
  1. 本番の実績(公開の成績と同じ範囲)を、展示なし / 展示ありで戦略別に。差の区間は日単位のブロック・ブートストラップ
     (同じ日の組を引き直し、それぞれの組で回収率を計算)。レースの集合が違うので、差は展示だけの効果ではない(参考)。
  2. 同じレース集合で、再現(現行の買い目ロジック)を「展示を使う」「展示を使わない(wf_noex)」で比べる = 展示の効果。
  3. 本番が最後に v3w の予測を保存した時刻(締切の何分前か)の分布。
一撃重視は 10/8 から本番が v2(predictions)なので、v3w の分け方は当てはまらない(参考として表に残す)。
"""
import glob
import os
import sys

import numpy as np
import pandas as pd

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(HERE, "..", "replay_20261206"))
import replay_report as RR  # noqa: E402

TYPES = RR.TYPES


def roi(d):
    return d["payout"].sum() / d["cost"].sum() * 100 if d["cost"].sum() > 0 else float("nan")


def boot_two(a, b, nb=2000, seed=7):
    """別々のレース集合 a, b の回収率の差 b − a と 95% 区間(日をまとめて引き直す)"""
    days = np.array(sorted(set(a["date"]) | set(b["date"])))
    ix = {d: i for i, d in enumerate(days)}
    C = np.zeros((2, len(days))); P = np.zeros((2, len(days)))
    for j, d in enumerate((a, b)):
        np.add.at(C[j], d["date"].map(ix).values, d["cost"].values)
        np.add.at(P[j], d["date"].map(ix).values, d["payout"].values)
    cnt = np.random.default_rng(seed).multinomial(len(days), np.full(len(days), 1 / len(days)), size=nb)
    r = (cnt @ P[1]) / (cnt @ C[1]) - (cnt @ P[0]) / (cnt @ C[0])
    pt = P[1].sum() / C[1].sum() - P[0].sum() / C[0].sum()
    return pt * 100, np.percentile(r, 2.5) * 100, np.percentile(r, 97.5) * 100


def line(d):
    return f"{d['is_hit'].mean() * 100:.1f}% / {roi(d):.1f}%"


def main(settled, ex_dir, lr_dir, out_txt):
    s = pd.read_csv(settled)
    p = pd.concat([pd.read_csv(f) for f in sorted(glob.glob(os.path.join(ex_dir, "strategies_*.csv")))])
    p = p[(p["pre_deadline"] == 1) & (p["public"] == 1) & (p["settled"] == 1) & ~p["date"].between(*RR.GAP)
          & (p["date"] >= RR.V3W_FROM)]
    best = RR.diagnose(ex_dir, lr_dir, set(p["race_id"]))
    cls = best.map({"同じ": "展示あり", "展示なし": "展示なし"}).dropna()
    out = [f"対象: 9/29〜、本番の v3w の予測が締切前に保存され、公開の成績に入っているレース {len(best):,}R",
           f"展示あり {int((cls == '展示あり').sum()):,}R / 展示なし {int((cls == '展示なし').sum()):,}R / "
           f"その他(当地成績など別の入力が違った) {int(len(best) - len(cls)):,}R(比べない)", ""]

    out += ["## 1. 本番の実績(展示なし − 展示あり。レースの集合が違うので参考)",
            "| 戦略 | 展示あり 的中率 / 回収率 | 展示なし 的中率 / 回収率 | 回収率の差 [95%] |", "|---|---|---|---|"]
    rows1 = []
    for t in TYPES + ["合計"]:
        pt = p if t == "合計" else p[p["strategy_type"] == t]
        a = pt[pt["race_id"].isin(cls.index[cls == "展示あり"])]
        b = pt[pt["race_id"].isin(cls.index[cls == "展示なし"])]
        d, lo, hi = boot_two(a, b)
        note = "(10/8〜 本番は v2。参考)" if t == "一撃重視" else ""
        out.append(f"| {t}{note} | {line(a)}({len(a):,}R) | {line(b)}({len(b):,}R) | {d:+.1f}pt [{lo:+.1f}, {hi:+.1f}] |")
        rows1.append((t, a, b))
    out.append("")

    out += ["## 2. 展示の効果(同じレースで、再現の予測に展示を使う − 使わない。現行の買い目ロジック)",
            "| レース | 戦略 | 展示を使う 的中率 / 回収率 | 展示を使わない 的中率 / 回収率 | 回収率の差 [95%] |", "|---|---|---|---|---|"]
    wf = s[(s["variant"] == "wf") & (s["logic"] == "cur")]
    nx = s[(s["variant"] == "wf_noex") & (s["logic"] == "cur")]
    for name, ids in [("展示なしだったレース", set(cls.index[cls == "展示なし"])), ("展示ありだったレース", set(cls.index[cls == "展示あり"])),
                      ("9/29〜の全レース(再現)", set(wf[wf["date"] >= RR.V3W_FROM]["race_id"]))]:
        for t in TYPES + ["合計"]:
            a = nx[nx["race_id"].isin(ids)]; b = wf[wf["race_id"].isin(ids)]
            if t != "合計":
                a, b = a[a["strategy_type"] == t], b[b["strategy_type"] == t]
            d, lo, hi = RR.boot_diff(a, b)
            out.append(f"| {name}({len(set(b['race_id'])):,}R) | {t} | {line(b)} | {line(a)} | {d:+.1f}pt [{lo:+.1f}, {hi:+.1f}] |")
    out.append("")

    pp = pd.concat([pd.read_csv(f) for f in sorted(glob.glob(os.path.join(ex_dir, "v3wpred_*.csv")))])
    pp = pp.groupby("race_id").agg(saved_at=("saved_at", "max"), deadline=("deadline", "first"))
    pp["min_before"] = (pd.to_datetime(pp["deadline"]) - pd.to_datetime(pp["saved_at"])).dt.total_seconds() / 60
    pp = pp.join(cls.rename("cls"), how="inner")
    out += ["## 3. 本番が最後に v3w の予測を保存した時刻(締切の何分前)",
            "| | レース数 | 中央値 | 25% | 75% | 0〜5分前 | 5〜10分前 | 10〜15分前 | 15分より前 |", "|---|---|---|---|---|---|---|---|---|"]
    for c in ["展示あり", "展示なし"]:
        m = pp[pp["cls"] == c]["min_before"]
        bins = [((m >= lo) & (m < hi)).mean() * 100 for lo, hi in [(0, 5), (5, 10), (10, 15), (15, 1e9)]]
        out.append(f"| {c} | {len(m):,} | {m.median():.1f}分 | {m.quantile(.25):.1f} | {m.quantile(.75):.1f} | "
                   + " | ".join(f"{b:.0f}%" for b in bins) + " |")
    out.append("")
    out.append("展示なしの割合(保存時刻の帯ごと): " + " / ".join(
        f"{lo}〜{hi}分前 {(pp[(pp['min_before'] >= lo) & (pp['min_before'] < hi)]['cls'] == '展示なし').mean() * 100:.0f}%"
        f"({((pp['min_before'] >= lo) & (pp['min_before'] < hi)).sum():,}R)" for lo, hi in [(0, 5), (5, 10), (10, 15), (15, 60)]))

    txt = "\n".join(out)
    with open(out_txt, "w", encoding="utf-8") as fh:
        fh.write(txt + "\n")
    print(txt)


if __name__ == "__main__":
    main(*sys.argv[1:5])
