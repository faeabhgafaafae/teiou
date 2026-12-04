# -*- coding: utf-8 -*-
"""
evalkit.py — 予測ロジック改善案の共通評価(2026-12-05)。読み取り専用 / DB接続なし / 本番コードは変更しない。

期間(事前に固定。docs/predict_experiment_20261205.md §1):
  学習        2026-06-29〜2026-10-07
  調整用      2026-10-08〜2026-11-30(欠損期間 11-19〜11-29 は除外。10-22 は CSV なし)
  最終確認用  2026-12-01〜(全案の調整が終わってから 1 回だけ。FINAL_LOCK があると二度目は拒否)
  ※ v3w の学習は 06-29〜09-02。v3w の参考値は 09-09〜10-07(v3w にとって学習期間外)も出す。

ものさし: 1着確率の log loss / 予測1位の1着率 / 的中特化(上位5艇の3連単60通りから Harville 確率上位15点、1点100円均等)
         の的中率・回収率。差はレース単位の対応ありブートストラップ(2,000回)の 95% 区間。
オッズ: data/odds_*.csv はほぼ確定オッズ(締切前の保存なし)なので、特徴量にも買い目の選定にも使わない。
        回収率の払戻は確定払戻(payouts)。
特徴量: 締切前に手に入るもののみ。wind_speed / wave_height は成績取込みでレース時点の値に上書きされている
        (import_results.php の COALESCE)ため、新しい案では使わない。v3w は本番の定数どおり使う(感度は別に出す)。
        score_total_current(保存済み v2 予測)は 08-19〜09-28 にリーク込みのため使わない。
"""
import glob
import itertools
import os
import sys
from datetime import datetime

import numpy as np
import pandas as pd

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(os.path.dirname(HERE))
sys.path.insert(0, ROOT)
from sim_v3w_midterm import v3w_score, COURSE_PRIOR1, COURSE_PRIOR2, SMOOTH_K  # noqa: E402

TRAIN = ("2026-06-29", "2026-10-07")
TUNE = ("2026-10-08", "2026-11-30")
FINAL = ("2026-12-01", "2026-12-31")
V3W_OOS = ("2026-09-09", "2026-10-07")
GAP = ("2026-11-19", "2026-11-29")          # データ収集停止(design_scrape_block_20261130.md)。展示なし・オッズなし
FINAL_LOCK = os.path.join(HERE, "FINAL_LOCK_output.txt")
NB = 2000
COMBOS = list(itertools.permutations(range(1, 7), 3))
CSTR = ["-".join(map(str, c)) for c in COMBOS]
CIDX = {c: i for i, c in enumerate(CSTR)}
CA = np.array(COMBOS) - 1


def load(final=False):
    """6艇そろいのレース。final=False では最終確認用期間を読み込まない(見ないことを仕組みで担保)"""
    full = pd.read_csv(os.path.join(ROOT, "lr_data_v3_full.csv"), low_memory=False)
    daily = pd.concat([pd.read_csv(f) for f in sorted(glob.glob(os.path.join(ROOT, "data", "lr_v3_*.csv")))])
    df = pd.concat([full, daily], ignore_index=True)
    df = df.drop(columns=["score_total_current", "model_version", "cwr"], errors="ignore")
    df = df[~((df["date"] >= GAP[0]) & (df["date"] <= GAP[1]))]
    if final:
        df = df[(df["date"] <= TUNE[1]) | (df["date"] >= FINAL[0])]
    else:
        df = df[df["date"] <= TUNE[1]]
    df = df.drop_duplicates(["race_id", "lane"]).sort_values(["race_id", "lane"])
    n = df.groupby("race_id")["lane"].transform("size")
    w = df.groupby("race_id")["is_winner"].transform("sum")
    df = df[(n == 6) & (w == 1)].reset_index(drop=True)
    assert (df["lane"].values.reshape(-1, 6) == np.arange(1, 7)).all()
    pf = sorted(glob.glob(os.path.join(ROOT, "payouts_2026-*.csv"))) + sorted(glob.glob(os.path.join(ROOT, "data", "payouts_*.csv")))
    pay = pd.concat([pd.read_csv(f) for f in pf]).drop_duplicates("race_id").set_index("race_id")
    R = df.iloc[::6][["race_id", "date", "venue"]].reset_index(drop=True)
    R["winner"] = df["is_winner"].values.reshape(-1, 6).argmax(1)
    p = pay.reindex(R["race_id"])
    R["win_ci"] = p["combo"].map(CIDX).fillna(-1).astype(int).values
    R["amount"] = p["amount"].fillna(0).values
    # 払戻が無い・的中組の1着が着順と食い違う(同着・返還など)レースは全指標から外す(全案で同じレース集合)
    ok = (R["win_ci"] >= 0) & (CA[R["win_ci"].clip(0), 0] == R["winner"])
    # 学習にしか使わない 09-09 より前のレースは払戻が無くても残す(払戻 CSV は 07-27 から)
    keep = ok.values | (R["date"] < V3W_OOS[0]).values
    df = df[np.repeat(keep, 6)].reset_index(drop=True)
    R = R[keep].reset_index(drop=True)
    return df, R


def open_final():
    """最終確認用期間を 1 回だけ開く。2 回目は例外"""
    if os.path.exists(FINAL_LOCK):
        raise SystemExit("最終確認用期間は評価済み(FINAL_LOCK あり)。再評価はしない")
    with open(FINAL_LOCK, "w", encoding="utf-8") as fh:
        fh.write(datetime.now().isoformat() + "\n")
    return load(final=True)


def v3w_probs(df, weather_median=False):
    out = np.zeros((len(df) // 6, 6))
    recs = df.to_dict("records")
    for i in range(0, len(recs), 6):
        rows = []
        for r in recs[i:i + 6]:
            r = {k: ("" if (isinstance(v, float) and np.isnan(v)) else v) for k, v in r.items()}
            if weather_median:
                r["wind_speed"], r["wave_height"] = "", ""
            rows.append(r)
        p, _ = v3w_score(rows)
        out[i // 6] = [p[l] for l in range(1, 7)]
    return out


def mask(R, per):
    return ((R["date"] >= per[0]) & (R["date"] <= per[1])).values


# ── ものさし ────────────────────────────────────────────────────────────
def harville(P):
    a, b, c = CA[:, 0], CA[:, 1], CA[:, 2]
    s2 = 1 - P[:, a]
    s3 = 1 - P[:, a] - P[:, b]
    return P[:, a] * P[:, b] / np.clip(s2, 1e-12, None) * P[:, c] / np.clip(s3, 1e-12, None)


def tokka(P, R, pool=5, points=15, H=None):
    """的中特化: 予測上位 pool 艇の3連単から確率上位 points 点(H 省略時は Harville)。1点100円。(的中0/1, 払戻, 投資)"""
    n = len(P)
    H = harville(P) if H is None else H
    rank = np.argsort(-P, 1)
    top = np.zeros((n, 6), bool)
    top[np.arange(n)[:, None], rank[:, :pool]] = True
    inpool = top[:, CA[:, 0]] & top[:, CA[:, 1]] & top[:, CA[:, 2]]
    H = np.where(inpool, H, -1)
    sel = np.argsort(-H, 1)[:, :points]
    hit = (sel == R["win_ci"].values[:, None]).any(1)
    ret = np.where(hit, R["amount"].values, 0.0)
    return hit.astype(float), ret, np.full(n, points * 100.0)


def metrics(P, R, H=None):
    y = R["winner"].values
    ll = -np.log(np.clip(P[np.arange(len(y)), y], 1e-12, None))
    top1 = (P.argmax(1) == y).astype(float)
    Hh = harville(P) if H is None else H
    th, tr, tc = tokka(P, R, H=Hh)
    t3 = -np.log(np.clip(Hh[np.arange(len(y)), R["win_ci"].values], 1e-12, None))
    return dict(ll=ll, top1=top1, th=th, tr=tr, tc=tc, t3=t3, l1top=(P.argmax(1) == 0).astype(float))


def ece(P, R, bins=10):
    """艇単位の較正誤差: 予測確率の帯ごとの |予測平均 − 実際の1着率| を件数で重み付け平均"""
    p = P.ravel()
    y = np.zeros_like(P); y[np.arange(len(P)), R["winner"].values] = 1
    y = y.ravel()
    b = np.minimum((p * bins).astype(int), bins - 1)
    e = 0.0
    for k in range(bins):
        m = b == k
        if m.any():
            e += m.sum() * abs(p[m].mean() - y[m].mean())
    return e / len(p) * 100


def boot_w(R, seed=7):
    """日単位のブロック・ブートストラップの重み (NB, n)。日を重複ありで選び直し、各レースの重み = その日が選ばれた回数"""
    days, inv = np.unique(R["date"].values, return_inverse=True)
    cnt = np.random.default_rng(seed).multinomial(len(days), np.full(len(days), 1.0 / len(days)), size=NB)
    return cnt[:, inv].astype(np.float32)


def ci(x):
    return float(np.percentile(x, 2.5)), float(np.percentile(x, 97.5))


def summarize(m):
    return dict(n=len(m["ll"]), ll=m["ll"].mean(), top1=m["top1"].mean() * 100, l1top=m["l1top"].mean() * 100,
                tokka_hit=m["th"].mean() * 100, tokka_roi=m["tr"].sum() / m["tc"].sum() * 100, t3=m["t3"].mean())


def holm(pvals, alpha=0.05):
    """{名前: p} → {名前: 棄却したか}(Holm の逐次法)"""
    items = sorted(pvals.items(), key=lambda kv: kv[1])
    out, k = {}, len(items)
    stop = False
    for i, (name, p) in enumerate(items):
        ok = (not stop) and p <= alpha / (k - i)
        stop = stop or not ok
        out[name] = ok
    return out


def compare(m, m0, W):
    """m − m0(同じレース集合)。各差の点推定・95% 区間・片側 p 値(改善側でない割合)"""
    ws = W.sum(1)
    out = {}
    for k, s in (("ll", 1.0), ("top1", 100.0), ("th", 100.0), ("t3", 1.0)):
        d = m[k] - m0[k]
        bd = W @ d / ws
        out[k] = (d.mean() * s, *[v * s for v in ci(bd)])
        out[k + "_p"] = float(np.mean(bd >= 0)) if k in ("ll", "t3") else float(np.mean(bd <= 0))
    roi = (W @ m["tr"]) / (W @ m["tc"]) - (W @ m0["tr"]) / (W @ m0["tc"])
    out["roi"] = ((m["tr"].sum() / m["tc"].sum() - m0["tr"].sum() / m0["tc"].sum()) * 100, *[v * 100 for v in ci(roi)])
    return out


def lane1_hit(R):
    return (R["winner"].values == 0).astype(float)


def fmt_row(name, s, c=None, c1=None):
    t = f"| {name} | {s['n']:,} | {s['ll']:.4f} | {s['top1']:.1f}% | {s['l1top']:.1f}% | {s['tokka_hit']:.1f}% | {s['tokka_roi']:.1f}% |"
    if c is not None:
        t += (f" {c['ll'][0]:+.4f} [{c['ll'][1]:+.4f}, {c['ll'][2]:+.4f}] | {c['top1'][0]:+.1f} [{c['top1'][1]:+.1f}, {c['top1'][2]:+.1f}] |"
              f" {c['th'][0]:+.1f} [{c['th'][1]:+.1f}, {c['th'][2]:+.1f}] | {c['roi'][0]:+.1f} [{c['roi'][1]:+.1f}, {c['roi'][2]:+.1f}] |")
    else:
        t += " ─ | ─ | ─ | ─ |"
    if c1 is not None:
        t += f" {c1[0]:+.1f} [{c1[1]:+.1f}, {c1[2]:+.1f}] |"
    return t


HEADER = ("| 案 | R | log loss | 1位の1着率 | 1号艇を1位 | 的中特化 的中率 | 的中特化 回収率 | "
          "log loss 差 vs v3w [95%] | 1着率差 pt [95%] | 的中特化 的中率差 pt [95%] | 回収率差 pt [95%] | 1着率 − 1号艇決め打ち pt [95%] |\n"
          "|---|---|---|---|---|---|---|---|---|---|---|---|")
