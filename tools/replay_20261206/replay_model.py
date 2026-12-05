# -*- coding: utf-8 -*-
"""
replay_model.py — 再現成績(現行の予想方式 v3w の作り方で 6/29 から計算し直した参考値)の予測確率を作る。2026-12-06。
読み取り専用 / DB接続なし / 本番のモデル・予想・買い目・成績は変えない。手順は docs/replay_v3w_20261206.md。

  python replay_model.py check <lr_data_v3_full.csv>
      学習の手順が本番 v3w の定数(predict_v3_core.php)を再現するか確かめる(同じ CSV で学習し直して比べる)
  python replay_model.py run <lr_dir> <lr_all_dir> <out_dir>
      ウォークフォワード: 各月のレースを「その月より前のデータだけ」で学習したモデルで予測する。
      lr_dir     = export_lr_data_v3.php の既定の出力(成績のある艇だけ。v3w の学習データと同じ形)→ 学習に使う
      lr_all_dir = 同じ出力の all_entries=1(成績の行が無い艇も含む全艇)→ 予測に使う。
                   既定の出力で予測すると、フライング・転覆・失格などでゴールしなかった艇が候補から消え、結果を先取りする
                   (2026-12-06 の確かめで見つけた。docs/replay_v3w_20261206.md)。
      場の取り違えはどちらも出力側で除外済み。
      出力: probs.csv(variant, race_id, date, lane, prob)と models.json(月ごとの学習期間・日数・レース数・定数)
        variant wf  = ウォークフォワードで学習し直したモデル(再現成績の本体)
        variant v3w = 本番 v3w の定数そのまま(再現の手順の確かめ用。9/29〜の本番の実績と比べる)
        variant wf_noex = wf と同じモデルで、展示タイム・展示ST を空(学習データの中央値)にして予測(参考。
                  本番は締切前の最後の予測の時点で展示が入っていないレースが約3割あったため、その下限の目安)

学習(run_lr_v3.py --alpha 0.55 と同じ。v3w の作り方):
  - 展示タイム・展示ST が欠けた艇の行を除く → 枠・級別の one-hot、期別ST のレース内順位(欠損は 3.5)
  - コース別成績の平滑化(k=10、事前値は学習データの枠別1着率・2着内率)、中央値で欠損補完(学習データから)
  - 22項目を標準化 → ロジスティック回帰(C=1.0、class_weight=balanced、lbfgs)
  - 重み付き学習: 1着の行に (1 / 枠別1着率)^0.55(上限 12)
予測(predict_v3_core.php の score_race と同じ計算。sim_v3w_midterm.v3w_score を月ごとの定数で使う):
  - 風速・波高は、締切前の値が残っていない(成績の取込みでレース時点の値に上書きされている)ため、
    学習データの中央値で埋める(docs/predict_experiment_20261205.md で、v3w の log loss の差は −0.0001、1位予測は同じ)
  - 確率は本番と同じく小数4桁に丸める
除外: 欠損期間 11-19〜11-29(展示・オッズなし)は学習にも予測にも使わない。6-29・6-30 は学習データが無いので予測しない。
"""
import glob
import json
import os
import sys
import warnings

import numpy as np
import pandas as pd
from sklearn.linear_model import LogisticRegression
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import StandardScaler

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(os.path.dirname(HERE))
sys.path.insert(0, ROOT)
import sim_v3w_midterm as V  # noqa: E402  (v3w_score = predict_v3_core.php の移植。定数は本番と同じ)

warnings.filterwarnings("ignore")

SMOOTH_K = 10
C_REG = 1.0
WEIGHT_CAP = 12.0
ALPHA = 0.55
GAP = ("2026-11-19", "2026-11-29")
START = "2026-06-29"
LANE_OH = [f"lane_{l}" for l in range(2, 7)]
FEATS = LANE_OH + ["global_win_rate", "local_win_rate", "exhibit_time_rel", "start_timing", "motor_2rate_rel",
                   "wind_speed", "wave_height", "avg_st", "avg_st_rank", "course_win_rate_sm", "course_in2_sm",
                   "recent10_avg_rank", "recent10_win_rate", "recent10_st_mean", "grade_A1", "grade_A2", "grade_B1"]
assert len(FEATS) == 22


def prep_train(df):
    """run_lr_v3.py の前処理と同じ"""
    df = df.dropna(subset=["exhibit_time_rel", "start_timing"]).copy()
    for l in range(2, 7):
        df[f"lane_{l}"] = (df["lane"] == l).astype(float)
    for g in ["A1", "A2", "B1"]:
        df[f"grade_{g}"] = (df["grade_period"] == g).astype(float)
    df["avg_st_rank"] = df.groupby("race_id")["avg_st"].rank(method="min", ascending=True).fillna(3.5)
    return df


def train(raw):
    """v3w と同じ作り方で学習し、predict_v3_core.php と同じ形の定数を返す"""
    d = prep_train(raw)
    prior1 = d.groupby("lane")["is_winner"].mean()
    prior2 = d.groupby("lane").apply(lambda g: g["course_rank2"].sum() / max(1, g["course_count"].sum()))
    d["course_win_rate_sm"] = (d["course_rank1"] + SMOOTH_K * d["lane"].map(prior1)) / (d["course_count"] + SMOOTH_K)
    d["course_in2_sm"] = (d["course_rank2"] + SMOOTH_K * d["lane"].map(prior2)) / (d["course_count"] + SMOOTH_K)
    med = d[FEATS].median()
    X = d[FEATS].fillna(med).values
    y = d["is_winner"].values
    w = np.ones(len(d))
    win = y == 1
    pri = d["lane"].map(prior1).values
    w[win] = np.minimum(WEIGHT_CAP, (1.0 / np.maximum(pri[win], 1e-3)) ** ALPHA)
    pipe = Pipeline([("scaler", StandardScaler()),
                     ("lr", LogisticRegression(C=C_REG, max_iter=2000, solver="lbfgs", class_weight="balanced", random_state=42))])
    pipe.fit(X, y, lr__sample_weight=w)
    sc, lr = pipe.named_steps["scaler"], pipe.named_steps["lr"]
    return {
        "intercept": float(lr.intercept_[0]), "means": [float(v) for v in sc.mean_], "scales": [float(v) for v in sc.scale_],
        "coefs": [float(v) for v in lr.coef_[0]], "medians": [float(v) for v in med.values],
        "prior1": [float(prior1.get(l, 0.1)) for l in range(1, 7)], "prior2": [float(prior2.get(l, 0.2)) for l in range(1, 7)],
        "train_rows": int(len(d)), "train_races": int(d["race_id"].nunique()), "train_days": int(d["date"].nunique()),
        "train_from": str(d["date"].min()), "train_to": str(d["date"].max()),
    }


PROD = {"intercept": V.V3_INTERCEPT, "means": list(V.V3_MEANS), "scales": list(V.V3_SCALES), "coefs": list(V.V3_COEFS),
        "medians": list(V.V3_MEDIANS), "prior1": list(V.COURSE_PRIOR1), "prior2": list(V.COURSE_PRIOR2)}


def use(c):
    """sim_v3w_midterm の定数を差し替える(v3w_score が読むモジュールの値)"""
    V.V3_INTERCEPT = c["intercept"]
    V.V3_MEANS, V.V3_SCALES, V.V3_COEFS, V.V3_MEDIANS = c["means"], c["scales"], c["coefs"], c["medians"]
    V.COURSE_PRIOR1, V.COURSE_PRIOR2 = c["prior1"], c["prior2"]


def predict(df):
    """レースごとに v3w_score。風速・波高は空(=学習データの中央値)。確率は小数4桁"""
    out = []
    recs = df.sort_values(["race_id", "lane"]).to_dict("records")
    i = 0
    while i < len(recs):
        j = i
        while j < len(recs) and recs[j]["race_id"] == recs[i]["race_id"]:
            j += 1
        rows = []
        for r in recs[i:j]:
            r = {k: ("" if (isinstance(v, float) and np.isnan(v)) else v) for k, v in r.items()}
            r["wind_speed"], r["wave_height"] = "", ""
            rows.append(r)
        p, _ = V.v3w_score(rows)
        for r in rows:
            out.append((int(r["race_id"]), r["date"], int(r["lane"]), round(p[int(r["lane"])], 4)))
        i = j
    return out


def load_dir(lr_dir):
    df = pd.concat([pd.read_csv(f, low_memory=False) for f in sorted(glob.glob(os.path.join(lr_dir, "lr*.csv")))])
    df = df.drop(columns=["score_total_current", "model_version", "cwr"], errors="ignore")
    df = df.drop_duplicates(["race_id", "lane"])
    df = df[~((df["date"] >= GAP[0]) & (df["date"] <= GAP[1]))]
    return df.sort_values(["date", "race_id", "lane"]).reset_index(drop=True)


def check(csv):
    c = train(pd.read_csv(csv, low_memory=False))
    print(f"学習: {c['train_from']}〜{c['train_to']} {c['train_races']}R {c['train_rows']}行")
    for k in ("means", "scales", "coefs", "medians", "prior1", "prior2"):
        print(f"  {k:8s} 本番との差の最大 {max(abs(a - b) for a, b in zip(c[k], PROD[k])):.6f}")
    print(f"  intercept 本番 {PROD['intercept']:.6f} / 再学習 {c['intercept']:.6f}")


def run(lr_dir, lr_all_dir, out_dir):
    df = load_dir(lr_dir)
    alldf = load_dir(lr_all_dir)
    assert "has_result" in alldf.columns, "lr_all_dir は all_entries=1 の出力"
    os.makedirs(out_dir, exist_ok=True)
    months = sorted(alldf["date"].str[:7].unique())
    models, rows = {}, []
    for m in months:
        first = m + "-01"
        target = alldf[(alldf["date"].str[:7] == m) & (alldf["date"] >= START)]
        hist = df[df["date"] < first]
        if hist.empty:
            models[m] = {"note": "学習データなし(予測しない)", "races": int(target["race_id"].nunique())}
            print(m, "学習データなし")
            continue
        c = train(hist)
        use(c)
        rows += [("wf",) + t for t in predict(target)]
        rows += [("wf_noex",) + t for t in predict(target.assign(exhibit_time_rel=np.nan, start_timing=np.nan))]
        models[m] = {k: v for k, v in c.items()} | {"races": int(target["race_id"].nunique())}
        print(f"{m}: 学習 {c['train_from']}〜{c['train_to']} {c['train_days']}日 {c['train_races']}R → 予測 {models[m]['races']}R")
    use(PROD)
    tgt = alldf[alldf["date"] >= "2026-07-01"]
    rows += [("v3w",) + t for t in predict(tgt)]
    pd.DataFrame(rows, columns=["variant", "race_id", "date", "lane", "prob"]).to_csv(os.path.join(out_dir, "probs.csv"), index=False)
    with open(os.path.join(out_dir, "models.json"), "w", encoding="utf-8") as fh:
        json.dump(models, fh, ensure_ascii=False, indent=1)
    print("saved", len(rows))


if __name__ == "__main__":
    if sys.argv[1] == "check":
        check(sys.argv[2])
    else:
        run(sys.argv[2], sys.argv[3], sys.argv[4])
