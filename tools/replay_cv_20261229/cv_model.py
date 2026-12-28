# -*- coding: utf-8 -*-
"""
cv_model.py — 現行モデルの再現成績(2026-06-29〜)の予測確率を、月ごとの交差検証で作る。2026-12-29。
読み取り専用 / DB接続なし。手順と決まりは docs/replay_cv_20261229.md。

  python cv_model.py <lr_dir> <lr_all_dir> <out_dir>

lr_dir / lr_all_dir は export_lr_data_v3.php の出力(既定 = 成績のある艇だけ → 学習用 / all_entries=1 = 全艇 → 予測用)。

variant(出力 probs_<variant>.csv: race_id,date,lane,prob):
  cv … 的中特化・バランス・絞り込み用。計算する月 m を外して v3w と同じ作り方で学習し、較正(γ と枠別の係数)も m を外して推定する。
       較正の推定に使う月 k の予想は、m と k の両方を外したモデルで作る(入れ子。m のデータが較正に入らない)。
  wf … 確かめ用(8/1〜12/05)。m より前のデータだけで学習・較正する。較正に使う予想は、m より前の月 k を1つずつ外して作る。
       8月は前の月が1つ(6/29〜7/31)しかないので、その期間を日付で3つに分けて同じことをする。
  v2 … 一撃重視用。6/29〜7/31 は、その月を外して学習し直した定数。8月以降は本番の定数(学習期間 6/29〜7/27 の外)。
月: 6/29〜7/31 は1つにまとめる。12月は 12/01〜12/27 を1つの月として外す(12/28〜 は公開した買い目を使うので計算しない)。
風速・波高・気温: DB に残っている値は成績の取込みでレース時点の値に上書きされているため、予測では学習データの代表値で埋める
  (v3w は中央値。較正の本番の条件 V3W_CAL_WEATHER と同じ。v2 は平均)。
"""
import json
import os
import re
import sys

import numpy as np
import pandas as pd
from scipy.optimize import minimize
from sklearn.linear_model import LogisticRegression
from sklearn.preprocessing import StandardScaler

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(os.path.dirname(HERE))
sys.path.insert(0, os.path.join(ROOT, "tools", "replay_20261206"))
import replay_model as RM  # noqa: E402  (train = v3w の学習手順。check で本番の定数と一致することを確かめてある)

LAST = "2026-12-27"
K = RM.SMOOTH_K
V2_FEATS = ["lane", "global_win_rate", "global_2rate", "local_win_rate", "local_2rate", "exhibit_time_rel", "start_timing",
            "motor_2rate_rel", "wind_speed", "wave_height", "temperature"]


def block_of(date):
    return np.where(date <= "2026-07-31", "2026-07", date.str[:7])


def v3w_prob(d, c):
    """predict_v3_core.php の score_race と同じ計算(replay_model.predict をまとめて行う版)。風速・波高は中央値。小数4桁"""
    M, lane = c["medians"], d["lane"].values.astype(int)
    st = d["avg_st"].where(d["avg_st"] > 0.001)
    rank = st.groupby(d["race_id"].values).rank(method="min").fillna(3.5).values
    cnt = d["course_count"].fillna(0).clip(lower=0).values
    p1, p2 = np.array(c["prior1"])[lane - 1], np.array(c["prior2"])[lane - 1]
    fill = lambda col, i: d[col].fillna(M[i]).values
    X = np.column_stack([lane == l for l in range(2, 7)] + [
        fill("global_win_rate", 5), fill("local_win_rate", 6), fill("exhibit_time_rel", 7), fill("start_timing", 8),
        fill("motor_2rate_rel", 9), np.full(len(d), M[10]), np.full(len(d), M[11]), st.fillna(M[12]).values, rank,
        (d["course_rank1"].fillna(0).values + K * p1) / (cnt + K), (d["course_rank2"].fillna(0).values + K * p2) / (cnt + K),
        fill("recent10_avg_rank", 16), fill("recent10_win_rate", 17), fill("recent10_st_mean", 18)]
        + [d["grade_period"].values == g for g in ("A1", "A2", "B1")]).astype(float)
    return normalize(d, 1 / (1 + np.exp(-(c["intercept"] + ((X - c["means"]) / np.array(c["scales"])) @ np.array(c["coefs"])))))


def normalize(d, raw):
    s = pd.Series(raw).groupby(d["race_id"].values).transform("sum").values
    return np.round(raw / s, 4)


def fit_cal(base, d):
    """tools/pred_debate_20261205/experiments.py の fit_cal と同じ: [γ, c2..c6]。6艇そろって完走し1着が1艇のレースだけ
    (本番の較正の推定と同じ条件。base は学習用データ d の並び)"""
    g = d.groupby("race_id")
    ok = ((g["lane"].transform("size") == 6) & (g["is_winner"].transform("sum") == 1)).values
    e = d[ok]
    L = np.log(np.clip(base[ok], 1e-12, None)).reshape(-1, 6)
    y = e["is_winner"].values.reshape(-1, 6).argmax(1)
    assert (e["lane"].values.reshape(-1, 6) == np.arange(1, 7)).all()

    def f(t):
        z = t[0] * L + np.r_[0.0, t[1:]]
        z = z - z.max(1, keepdims=True)
        return -(z[np.arange(len(y)), y] - np.log(np.exp(z).sum(1))).mean()
    return minimize(f, np.r_[1.0, np.zeros(5)], method="L-BFGS-B").x, len(y)


def apply_cal(d, base, t):
    z = t[0] * np.log(np.clip(base, 1e-12, None)) + np.r_[0.0, t[1:]][d["lane"].values.astype(int) - 1]
    z -= pd.Series(z).groupby(d["race_id"].values).transform("max").values
    e = np.exp(z)
    return e / pd.Series(e).groupby(d["race_id"].values).transform("sum").values


def fold(tr, blocks, target):
    """tr(学習用データ。target のデータは入っていないこと)で学習し、blocks(tr の行ごとの区切り)で較正を推定して target を予測"""
    model = RM.train(tr)
    parts, base = [], []
    for k in sorted(set(blocks)):
        parts.append(tr[blocks == k])
        base.append(v3w_prob(parts[-1], RM.train(tr[blocks != k])))
    t, n_cal = fit_cal(np.concatenate(base), pd.concat(parts))
    p = apply_cal(target, v3w_prob(target, model), t)
    info = {k: model[k] for k in ("train_from", "train_to", "train_days", "train_races")}
    return p, info | {"cal": [float(v) for v in t], "cal_races": n_cal, "races": int(target["race_id"].nunique())}


def v2_prod():
    src = open(os.path.join(ROOT, "predict_v2_core.php"), encoding="utf-8").read()
    arr = lambda n: np.array([float(v) for v in re.search(rf"const {n}\s*= \[([^\]]+)\]", src).group(1).split(",")])
    return {"intercept": float(re.search(r"const INTERCEPT = ([-\d.]+)", src).group(1)), "means": arr("MEANS"), "scales": arr("SCALES"), "coefs": arr("COEFS")}


def v2_train(d):
    """run_lr.py と同じ学習(展示の欠けた行を除く・中央値で補完・標準化・C=1.0・balanced)。特徴量はリーク修正後の書き出し"""
    d = d.dropna(subset=["exhibit_time_rel", "start_timing"])
    X = d[V2_FEATS].fillna(d[V2_FEATS].median())
    sc = StandardScaler().fit(X.values)
    lr = LogisticRegression(C=1.0, max_iter=1000, solver="lbfgs", class_weight="balanced", random_state=42).fit(sc.transform(X.values), d["is_winner"].values)
    return {"intercept": float(lr.intercept_[0]), "means": sc.mean_, "scales": sc.scale_, "coefs": lr.coef_[0],
            "train_from": d["date"].min(), "train_to": d["date"].max(), "train_races": int(d["race_id"].nunique())}


def v2_prob(d, c):
    """PredictV2::score_race と同じ(期別成績の欠損は 0、当地・展示ST の欠損は学習の平均、展示・モーターの欠損は 0.5)"""
    M = c["means"]
    has = d["local_race_cnt"].fillna(0) > 0
    X = np.column_stack([d["lane"], d["global_win_rate"].fillna(0), d["global_2rate"].fillna(0),
                         d["local_win_rate"].where(has).fillna(M[3]), d["local_2rate"].where(has).fillna(M[4]),
                         d["exhibit_time_rel"].fillna(0.5), d["start_timing"].fillna(M[6]), d["motor_2rate_rel"].fillna(0.5),
                         np.full(len(d), M[8]), np.full(len(d), M[9]), np.full(len(d), M[10])]).astype(float)
    return normalize(d, 1 / (1 + np.exp(-(c["intercept"] + ((X - M) / c["scales"]) @ c["coefs"]))))


def main(lr_dir, all_dir, out):
    os.makedirs(out, exist_ok=True)
    tr, al = RM.load_dir(lr_dir), RM.load_dir(all_dir)      # 欠損期間 11/19〜11/29 はどちらも外れる
    tr, al = (x[x["date"] <= LAST].sort_values(["date", "race_id", "lane"]).reset_index(drop=True) for x in (tr, al))
    btr, bal = block_of(tr["date"]), block_of(al["date"])
    # まとめて計算する版が、本番の移植(replay_model.predict)と同じ値を出すことを毎回確かめる
    smp = al[al["race_id"].isin(np.random.default_rng(0).choice(al["race_id"].unique(), 400, replace=False))].reset_index(drop=True)
    c = RM.train(tr[btr == "2026-10"]); RM.use(c)
    ref = pd.DataFrame(RM.predict(smp), columns=["race_id", "date", "lane", "p"]).sort_values(["race_id", "lane"])["p"].values
    mine = smp.assign(p=v3w_prob(smp, c)).sort_values(["race_id", "lane"])["p"].values
    print("v3w の計算の一致: 最大差", np.abs(ref - mine).max()); assert np.abs(ref - mine).max() < 1.01e-4
    info, res = {"cv": {}, "wf": {}, "v2": {}}, {"cv": [], "wf": [], "v2": []}
    cols = ["race_id", "date", "lane"]
    for m in sorted(set(bal)):
        tgt = al[bal == m].reset_index(drop=True)
        mk = btr != m
        p, info["cv"][m] = fold(tr[mk], btr[mk], tgt)
        res["cv"].append(tgt[cols].assign(prob=p))
        c2 = v2_train(tr[mk]) if m == "2026-07" else v2_prod()
        info["v2"][m] = {k: (v.tolist() if isinstance(v, np.ndarray) else v) for k, v in c2.items()} | {"src": "学習し直し" if m == "2026-07" else "本番の定数"}
        res["v2"].append(tgt[cols].assign(prob=v2_prob(tgt, c2)))
        if m > "2026-07":
            h = tr[btr < m]
            bl = btr[btr < m]
            if len(set(bl)) == 1:
                days = np.array(sorted(h["date"].unique()))
                part = {d: str(i) for i, ds in enumerate(np.array_split(days, 3)) for d in ds}
                bl = h["date"].map(part).values
            t5 = tgt[tgt["date"] <= "2026-12-05"].reset_index(drop=True)
            p, info["wf"][m] = fold(h, bl, t5)
            res["wf"].append(t5[cols].assign(prob=p))
        for v in ("cv", "wf"):
            if m in info[v]:
                i = info[v][m]
                print(v, m, i["train_from"], i["train_to"], i["train_races"], "R 較正", i["cal_races"], "R", np.round(i["cal"], 3), "予測", i["races"], "R", flush=True)
    for v, x in res.items():
        pd.concat(x).to_csv(os.path.join(out, f"probs_{v}.csv"), index=False)
    json.dump(info, open(os.path.join(out, "models.json"), "w", encoding="utf-8"), ensure_ascii=False, indent=1)


if __name__ == "__main__":
    main(*sys.argv[1:4])
