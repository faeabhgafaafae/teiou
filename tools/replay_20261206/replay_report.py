# -*- coding: utf-8 -*-
"""
replay_report.py — 再現成績の集計・本番の実績との比べ合わせ・差の原因・管理画面への送信データ(2026-12-06)。読み取り専用。

  python replay_report.py <settled.csv> <models.json> <export_dir> <lr_dir> <out_dir>

  settled.csv  replay_settle.php の出力
  models.json  replay_model.py の出力(月ごとの学習期間・日数・レース数)
  export_dir   export_odds_payouts_v3.php の出力(strategies_*.csv = 本番の買い目と清算、v3wpred_*.csv = 本番の v3w の予測確率)
  lr_dir       export_lr_data_v3.php?all_entries=1 の出力(全艇。差の原因の診断で、本番の v3w の定数で予測し直すのに使う)
出力: report.txt(表)と upload.json(replay_save.php に送る日別・戦略別の集計と、比べ合わせの表)

除外(本番の成績とそろえる): 場の取り違え(出力側で除外済み)、欠損期間 11-19〜11-29、中止・不成立(公式の3連単の払戻が無い)。
返還は払戻に含める。本番の実績は公開の成績と同じ範囲(リーク込み期間・場の取り違えを除く、締切前に作られた買い目)。

差の原因の診断(本番の v3w の予測が締切前に保存されているレース):
  本番の確率と、本番 v3w の定数で予測し直した確率を比べる。特徴量のグループを1つずつ空(学習データの中央値)にして予測し直し、
  本番の確率に一番近いもので分ける: 「同じ」= 何も空にしないのが一番近い / 「展示なし」= 展示タイム・展示ST を空にしたのが一番近い
  (本番が最後に予測した時点で展示がまだ取り込まれていなかった)/「その他」= 当地成績・直近10走・コース別・モーター・期別のどれか。
区間: 日単位のブロック・ブートストラップ(2,000回、seed 7)。同じレース集合での回収率の差。
"""
import glob
import json
import os
import sys

import numpy as np
import pandas as pd

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
import replay_model as RM  # noqa: E402

GAP = ("2026-11-19", "2026-11-29")
TYPES = ["的中特化", "バランス", "一撃重視", "絞り込み"]
V3W_FROM = "2026-09-29"
ICHI_V2_FROM = "2026-10-08"     # 本番の一撃重視は 10-08 から v2
DIAG_GROUPS = {"同じ": [], "展示なし": ["exhibit_time_rel", "start_timing"], "当地成績": ["local_win_rate"],
               "直近10走": ["recent10_avg_rank", "recent10_win_rate", "recent10_st_mean"],
               "コース別": ["course_count", "course_rank1", "course_rank2"], "モーター": ["motor_2rate_rel"],
               "期別": ["global_win_rate", "grade_period", "avg_st"]}


def agg(d):
    g = d.groupby("strategy_type").agg(n=("is_hit", "size"), hits=("is_hit", "sum"), cost=("cost", "sum"), payout=("payout", "sum"))
    g = g.reindex(TYPES).fillna(0)
    g.loc["合計"] = g.sum()
    g["hit_rate"] = (g["hits"] / g["n"].where(g["n"] > 0) * 100).round(2)
    g["roi"] = (g["payout"] / g["cost"].where(g["cost"] > 0) * 100).round(2)
    return g


def rec(g, t):
    return {"n": int(g.loc[t, "n"]), "hit_rate": None if pd.isna(g.loc[t, "hit_rate"]) else float(g.loc[t, "hit_rate"]),
            "roi": None if pd.isna(g.loc[t, "roi"]) else float(g.loc[t, "roi"])}


def boot_diff(a, b, nb=2000, seed=7):
    """同じレース集合の a(本番)と b(再現)の回収率の差 b − a と 95% 区間(日単位のブロック・ブートストラップ)"""
    days = np.array(sorted(set(a["date"]) | set(b["date"])))
    ix = {d: i for i, d in enumerate(days)}
    C = np.zeros((2, len(days))); P = np.zeros((2, len(days)))
    for j, d in enumerate((a, b)):
        np.add.at(C[j], d["date"].map(ix).values, d["cost"].values)
        np.add.at(P[j], d["date"].map(ix).values, d["payout"].values)
    cnt = np.random.default_rng(seed).multinomial(len(days), np.full(len(days), 1 / len(days)), size=nb)
    r = (cnt @ P[1]) / (cnt @ C[1]) - (cnt @ P[0]) / (cnt @ C[0])
    pt = P[1].sum() / C[1].sum() - P[0].sum() / C[0].sum()
    return [round(pt * 100, 1), round(float(np.percentile(r, 2.5)) * 100, 1), round(float(np.percentile(r, 97.5)) * 100, 1)]


def diagnose(ex_dir, lr_dir, races):
    """本番の予測確率に一番近い「空にした特徴量のグループ」をレースごとに返す(締切前に保存された予測があるレースだけ)"""
    pp = pd.concat([pd.read_csv(f) for f in sorted(glob.glob(os.path.join(ex_dir, "v3wpred_*.csv")))])
    pp = pp[pp["race_id"].isin(races)]
    pre = pp.groupby("race_id").apply(lambda g: (pd.to_datetime(g["saved_at"]) <= pd.to_datetime(g["deadline"])).all())
    pp = pp[pp["race_id"].isin(set(pre.index[pre]))]
    df = RM.load_dir(lr_dir)
    df = df[df["race_id"].isin(set(pp["race_id"]))]
    RM.use(RM.PROD)
    res = {}
    for k, cols in DIAG_GROUPS.items():
        d = df.copy()
        for c in cols:
            d[c] = "" if c == "grade_period" else np.nan
        pr = pd.DataFrame(RM.predict(d), columns=["race_id", "date", "lane", "prob"])
        x = pp.merge(pr, on=["race_id", "lane"], suffixes=("_p", "_r"))
        res[k] = (x["prob_p"] - x["prob_r"]).abs().groupby(x["race_id"]).max()
    D = pd.DataFrame(res)
    best = D.idxmin(axis=1)
    return best.where(best.isin(["同じ", "展示なし"]), "その他")


def main(settled, models_json, ex_dir, lr_dir, out_dir):
    s = pd.read_csv(settled)
    s = s[(s["date"] >= "2026-07-01") & ~s["date"].between(*GAP)]
    p = pd.concat([pd.read_csv(f) for f in sorted(glob.glob(os.path.join(ex_dir, "strategies_*.csv")))])
    p = p[(p["pre_deadline"] == 1) & (p["public"] == 1) & (p["settled"] == 1) & ~p["date"].between(*GAP)]
    models = json.load(open(models_json, encoding="utf-8"))
    out = []

    def V(variant, logic):
        return s[(s["variant"] == variant) & (s["logic"] == logic)]

    def tbl(cols, title):
        lines = [f"### {title}", "| 戦略 | " + " | ".join(f"{k} 的中率 | {k} 回収率" for k in cols) + " |", "|---|" + "---|---|" * len(cols)]
        for t in TYPES + ["合計"]:
            lines.append(f"| {t} | " + " | ".join(f"{g.loc[t, 'hit_rate']:.2f}% | {g.loc[t, 'roi']:.2f}%" for g in cols.values()) + " |")
        lines.append("レース数: " + " / ".join(f"{k} {int(g.loc[TYPES[0], 'n']):,}R" for k, g in cols.items()))
        return "\n".join(lines) + "\n"

    main_r = V("wf", "cur")
    out.append("## 再現成績(本体: ウォークフォワード・現行の買い目ロジック)\n")
    for name, (f, t) in {"全期間 07-01〜12-05": ("2026-07-01", "2026-12-31"), "9/29〜": (V3W_FROM, "2026-12-31"),
                         "11/5〜12/1": ("2026-11-05", "2026-12-01")}.items():
        out.append(tbl({"再現": agg(main_r[main_r["date"].between(f, t)])}, name))
    out.append("### 月別(再現・本体)\n| 月 | 学習(日数・R) | " + " | ".join(f"{t} 的中率 / 回収率" for t in TYPES) + " |\n|---|---|" + "---|" * 4)
    for mth, d in main_r.groupby(main_r["date"].str[:7]):
        g = agg(d)
        mm = models.get(mth, {})
        tr = f"{mm.get('train_from', '')}〜{mm.get('train_to', '')} {mm.get('train_days', 0)}日 {mm.get('train_races', 0):,}R"
        out.append(f"| {mth} | {tr} | " + " | ".join(f"{g.loc[t, 'hit_rate']:.1f}% / {g.loc[t, 'roi']:.1f}%" for t in TYPES) + " |")
    out.append("")

    # 9/29〜 本番の実績と比べる(同じレース集合 = 本番の公開の成績に入っているレース)
    pv = p[p["date"] >= V3W_FROM]
    races = set(pv["race_id"])
    variants = {"再現(本体)": ("wf", "cur"), "再現・当時のロジック": ("wf", "asof"), "v3w の定数・当時のロジック": ("v3w", "asof"),
                "再現・展示なし": ("wf_noex", "cur")}
    cols = {"本番の実績": agg(pv)}
    for label, (v, l) in variants.items():
        x = V(v, l)
        cols[label] = agg(x[x["race_id"].isin(races)])
    out.append("## 9/29〜 本番の実績との比べ合わせ(本番の公開の成績に入っている同じレース)\n")
    out.append(tbl(cols, "全戦略(一撃重視は本番が 10/8 から v2。下の表で分ける)"))
    check = {"races": len(races), "from": V3W_FROM, "to": str(pv["date"].max()), "rows": [], "ichigeki": [], "cause": []}
    out.append("| 戦略 | 的中率の差(再現 − 本番) | 回収率の差(再現 − 本番) [95%] | v3w の定数・当時のロジック − 本番 [95%] |\n|---|---|---|---|")
    for t in TYPES + ["合計"]:
        a, b = cols["本番の実績"], cols["再現(本体)"]
        pa = pv if t == "合計" else pv[pv["strategy_type"] == t]
        wb = V("wf", "cur"); wb = wb[wb["race_id"].isin(races)]
        vb = V("v3w", "asof"); vb = vb[vb["race_id"].isin(races)]
        if t != "合計":
            wb, vb = wb[wb["strategy_type"] == t], vb[vb["strategy_type"] == t]
        ci_w, ci_v = boot_diff(pa, wb), boot_diff(pa, vb)
        out.append(f"| {t} | {b.loc[t, 'hit_rate'] - a.loc[t, 'hit_rate']:+.2f}pt | {ci_w[0]:+.1f}pt [{ci_w[1]:+.1f}, {ci_w[2]:+.1f}] |"
                   f" {ci_v[0]:+.1f}pt [{ci_v[1]:+.1f}, {ci_v[2]:+.1f}] |")
        check["rows"].append({"type": t, "actual": rec(a, t), "replay": rec(b, t), "v3w_asof": rec(cols["v3w の定数・当時のロジック"], t),
                              "replay_noex": rec(cols["再現・展示なし"], t), "roi_diff_ci": ci_w})
    out.append("")
    for name, (f, t) in {"9/29〜10/7(本番も v3w)": (V3W_FROM, "2026-10-07"), "10/8〜(本番は v2。参考)": (ICHI_V2_FROM, "2026-12-31")}.items():
        pi = pv[(pv["strategy_type"] == "一撃重視") & pv["date"].between(f, t)]
        c = {"本番の実績": agg(pi)}
        for label, (v, l) in {"再現(本体)": ("wf", "cur"), "v3w の定数・当時のロジック": ("v3w", "asof")}.items():
            x = V(v, l)
            c[label] = agg(x[(x["strategy_type"] == "一撃重視") & x["race_id"].isin(set(pi["race_id"]))])
        lines = [f"### 一撃重視 {name}", "| | レース数 | 的中率 | 回収率 |", "|---|---|---|---|"]
        for k, g in c.items():
            lines.append(f"| {k} | {int(g.loc['一撃重視', 'n']):,} | {g.loc['一撃重視', 'hit_rate']:.2f}% | {g.loc['一撃重視', 'roi']:.2f}% |")
        out.append("\n".join(lines) + "\n")
        check["ichigeki"].append({"period": name, "actual": rec(c["本番の実績"], "一撃重視"), "replay": rec(c["再現(本体)"], "一撃重視"),
                                  "v3w_asof": rec(c["v3w の定数・当時のロジック"], "一撃重視")})

    # 差の原因
    best = diagnose(ex_dir, lr_dir, races)
    x = V("v3w", "asof")
    out.append(f"## 差の原因(本番の v3w の予測が締切前に保存されている {len(best):,}R。v3w の定数・当時のロジックで再現した値と比べる)\n")
    out.append("| 本番の予測確率に一番近いもの | レース数 | 戦略 | 本番 的中率 / 回収率 | 再現 的中率 / 回収率 | 回収率の差 [95%] |\n|---|---|---|---|---|---|")
    for cls in ["同じ", "展示なし", "その他"]:
        ids = set(best.index[best == cls])
        a_all, b_all = pv[pv["race_id"].isin(ids)], x[x["race_id"].isin(ids)]
        a, b = agg(a_all), agg(b_all)
        for t in TYPES:
            ci = boot_diff(a_all[a_all["strategy_type"] == t], b_all[b_all["strategy_type"] == t])
            out.append(f"| {cls} | {len(ids):,} | {t} | {a.loc[t, 'hit_rate']:.1f}% / {a.loc[t, 'roi']:.1f}% |"
                       f" {b.loc[t, 'hit_rate']:.1f}% / {b.loc[t, 'roi']:.1f}% | {ci[0]:+.1f}pt [{ci[1]:+.1f}, {ci[2]:+.1f}] |")
            check["cause"].append({"group": cls, "races": len(ids), "type": t, "actual": rec(a, t), "v3w_asof": rec(b, t), "roi_diff_ci": ci})
    out.append("")

    os.makedirs(out_dir, exist_ok=True)
    with open(os.path.join(out_dir, "report.txt"), "w", encoding="utf-8") as fh:
        fh.write("\n".join(out))
    print("\n".join(out))

    rows = []
    for key, (v, l) in {"wf": ("wf", "cur"), "wf_noex": ("wf_noex", "cur")}.items():
        d = V(v, l).groupby(["date", "strategy_type"]).agg(n=("is_hit", "size"), hits=("is_hit", "sum"),
                                                          cost=("cost", "sum"), payout=("payout", "sum")).reset_index()
        rows += [{"variant": key, "date": r.date, "strategy_type": r.strategy_type, "n": int(r.n), "hits": int(r.hits),
                  "cost": int(r.cost), "payout": int(r.payout)} for r in d.itertuples()]
    meta = {"computed_at": pd.Timestamp.now(tz="Asia/Tokyo").strftime("%Y-%m-%d %H:%M"), "range": [s["date"].min(), s["date"].max()],
            "models": {m: {k: v for k, v in mm.items() if k in ("train_from", "train_to", "train_days", "train_races", "races", "note")}
                       for m, mm in models.items()},
            "check": check}
    with open(os.path.join(out_dir, "upload.json"), "w", encoding="utf-8") as fh:
        json.dump({"meta": meta, "rows": rows}, fh, ensure_ascii=False)
    print("upload rows", len(rows))


if __name__ == "__main__":
    main(*sys.argv[1:6])
