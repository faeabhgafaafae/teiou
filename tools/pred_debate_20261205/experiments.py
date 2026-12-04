# -*- coding: utf-8 -*-
"""
experiments.py — 改善案の比較(手順は docs/predict_experiment_20261205.md §1 で固定)。読み取り専用 / DB接続なし。

  python experiments.py tune   → T1 で設定を選び、T1・T2 の表と試行記録を出す(最終確認用期間は読まない)
                                   選んだ設定は t1_params_output.txt に保存
  python experiments.py final  → 最終確認(1回だけ)。学習+T1+T2 で学習し直し、12-01〜 で評価
"""
import glob
import json
import os
import sys
import warnings

import numpy as np
import pandas as pd
from scipy.optimize import minimize

from evalkit import (HERE, ROOT, TRAIN, TUNE, FINAL, V3W_OOS, GAP, CA, load, open_final, v3w_probs, mask, harville,
                     metrics, summarize, compare, boot_w, ece, holm, lane1_hit)

sys.path.insert(0, ROOT)
from sim_ev_model_20261112 import add_features, BinLR, GBT  # noqa: E402

warnings.filterwarnings("ignore")
T1 = ("2026-10-08", "2026-10-31")
T2 = ("2026-11-01", "2026-11-30")
PARAMS_FILE = os.path.join(HERE, "t1_params_output.txt")
TRIALS = []          # 試行記録 (案, 設定, T1 log loss)

BASE = ["lane_2", "lane_3", "lane_4", "lane_5", "lane_6", "global_win_rate", "local_win_rate", "exhibit_time_rel",
        "start_timing", "motor_2rate_rel", "avg_st", "avg_st_rank", "course_win_rate_sm", "course_in2_sm",
        "recent10_avg_rank", "recent10_win_rate", "recent10_st_mean", "grade_A1", "grade_A2", "grade_B1"]
EXTRA = ["ex_diff", "ex_rank", "st_diff", "st_flying", "mo_diff", "global_2rate", "local_win_sm",
         "l1_gwr", "l1_A1", "l1_B", "l1_exrel", "l1_avgst_rank"]        # 風速・波高の交互作用は使わない
SETSU = ["setsu_n", "setsu_win", "setsu_top3"]
GBT_FEATS = BASE + EXTRA[:7] + ["lane"]
LAMS = (1e-4, 1e-3, 3e-3, 1e-2, 3e-2)


# ── データ ──────────────────────────────────────────────────────────────
def history(final):
    """今節成績・2・3着の学習用: 欠損期間も含めた全レースの着順(最終確認用期間は final のときだけ)"""
    fs = [os.path.join(ROOT, "lr_data_v3_full.csv")] + sorted(glob.glob(os.path.join(ROOT, "data", "lr_v3_*.csv")))
    h = pd.concat([pd.read_csv(f, usecols=["race_id", "date", "venue", "lane", "player_id", "is_winner"]) for f in fs])
    if not final:
        h = h[h["date"] <= TUNE[1]]
    h = h.drop_duplicates(["race_id", "lane"])
    ff = sorted(glob.glob(os.path.join(ROOT, "finish_2026-*.csv"))) + sorted(glob.glob(os.path.join(ROOT, "data", "finish_*.csv")))
    fin = pd.concat([pd.read_csv(f) for f in ff]).drop_duplicates(["race_id", "rank"])
    return h, fin


def add_setsu(d, h, fin):
    """同じ場・同じ選手の、レース日の前日までの7日以内の出走数・1着率・3着内率(当日は含まない)"""
    top3 = fin[fin["rank"] <= 3][["race_id", "lane"]].assign(t3=1.0)
    known = set(fin["race_id"].unique())
    x = h.merge(top3, on=["race_id", "lane"], how="left")
    x["t3"] = np.where(x["race_id"].isin(known), x["t3"].fillna(0.0), np.nan)
    x["t3n"] = x["t3"].notna().astype(float)
    x["dt"] = pd.to_datetime(x["date"])
    g = x.groupby(["player_id", "venue", "dt"]).agg(n=("is_winner", "size"), w=("is_winner", "sum"),
                                                     t3=("t3", "sum"), t3n=("t3n", "sum")).reset_index()
    out = d[["player_id", "venue", "date"]].copy()
    out["dt"] = pd.to_datetime(out["date"])
    acc = np.zeros((len(out), 4))
    for k in range(1, 8):
        gg = g.copy()
        gg["dt"] = gg["dt"] + pd.Timedelta(days=k)
        m = out.merge(gg, on=["player_id", "venue", "dt"], how="left")[["n", "w", "t3", "t3n"]].fillna(0).values
        acc += m
    d = d.copy()
    d["setsu_n"] = acc[:, 0]
    d["setsu_win"] = np.where(acc[:, 0] > 0, acc[:, 1] / np.maximum(acc[:, 0], 1), np.nan)
    d["setsu_top3"] = np.where(acc[:, 3] > 0, acc[:, 2] / np.maximum(acc[:, 3], 1), np.nan)
    return d


def order23(R, fin):
    """各レースの2着・3着の枠(0始まり。不明は -1)"""
    f = fin.pivot_table(index="race_id", columns="rank", values="lane", aggfunc="first")
    s2 = f.get(2).reindex(R["race_id"]).fillna(0).astype(int).values - 1
    s3 = f.get(3).reindex(R["race_id"]).fillna(0).astype(int).values - 1
    return s2, s3


def prep_train(d):
    bad = d["exhibit_time_rel"].isna() | d["start_timing"].isna()
    return d[~bad.groupby(d["race_id"]).transform("any")]


def per(d, p):
    return d[(d["date"] >= p[0]) & (d["date"] <= p[1])]


# ── モデル ──────────────────────────────────────────────────────────────
def softmax(s):
    s = s - s.max(-1, keepdims=True)
    e = np.exp(s)
    return e / e.sum(-1, keepdims=True)


class CL:
    """条件付きロジット(レース内6艇のソフトマックス、L2、レースごとの重み可)"""
    def __init__(self, feats, lam=1e-3, half_life=None):
        self.feats, self.lam, self.half_life = feats, lam, half_life

    def _x(self, d):
        return ((d[self.feats].fillna(self.med).values - self.mu) / self.sd).reshape(-1, 6, len(self.feats))

    def fit(self, d):
        self.med = d[self.feats].median()
        X0 = d[self.feats].fillna(self.med).values
        self.mu, self.sd = X0.mean(0), X0.std(0) + 1e-9
        X = self._x(d)
        y = d["is_winner"].values.reshape(-1, 6).argmax(1)
        Y = np.eye(6)[y]
        if self.half_life:
            dt = pd.to_datetime(d["date"].values[::6])
            age = (dt.max() - dt).days.values
            w = 0.5 ** (age / self.half_life)
        else:
            w = np.ones(len(y))
        w = w / w.sum()

        def f(b):
            p = softmax(X @ b)
            loss = -(w * np.log(p[np.arange(len(y)), y])).sum() + 0.5 * self.lam * b @ b
            grad = np.einsum("rlf,rl->f", X, (p - Y) * w[:, None]) + self.lam * b
            return loss, grad
        self.w = minimize(f, np.zeros(len(self.feats)), jac=True, method="L-BFGS-B").x
        return self

    def predict(self, d):
        return softmax(self._x(d) @ self.w)


class SoftGBM:
    """LightGBM をレース単位のソフトマックス損失で学習(自作の損失関数)"""
    def __init__(self, feats):
        self.feats = feats

    def fit(self, d):
        import lightgbm as lgb
        y = d["is_winner"].values.reshape(-1, 6).argmax(1)
        Y = np.eye(6)[y].ravel()

        def obj(preds, data):
            p = softmax(preds.reshape(-1, 6)).ravel()
            return p - Y, np.maximum(p * (1 - p), 1e-6)
        ds = lgb.Dataset(d[self.feats].values.astype(float), free_raw_data=False)
        prm = dict(objective=obj, learning_rate=0.04, num_leaves=15, min_data_in_leaf=80, lambda_l2=1.0,
                   verbose=-1, seed=0, deterministic=True, force_row_wise=True)
        self.m = lgb.train(prm, ds, num_boost_round=300)
        return self

    def predict(self, d):
        return softmax(self.m.predict(d[self.feats].values.astype(float), raw_score=True).reshape(-1, 6))


def power_cal(P, t):
    L = t[0] * np.log(np.clip(P, 1e-12, None)) + (np.concatenate([[0.0], t[1:]]) if len(t) > 1 else 0.0)
    return softmax(L)


def fit_cal(P, y, lane=True):
    n = 6 if lane else 1
    f = lambda t: -np.log(np.clip(power_cal(P, t)[np.arange(len(y)), y], 1e-12, None)).mean()
    return minimize(f, np.r_[1.0, np.zeros(n - 1)], method="L-BFGS-B").x


def venue_table(dtr, K):
    glob_rate = dtr.groupby("lane")["is_winner"].mean()
    t = dtr.groupby(["venue", "lane"])["is_winner"].agg(["sum", "count"]).reset_index()
    pr = t["lane"].map(glob_rate)
    r = (t["sum"] + K * pr) / (t["count"] + K)
    t["venue_lane_logit"] = np.log(r / (1 - r)) - np.log(pr / (1 - pr))
    return t[["venue", "lane", "venue_lane_logit"]]


def with_venue(d, tab):
    return d.drop(columns=["venue_lane_logit"], errors="ignore").merge(tab, on=["venue", "lane"], how="left") \
        .fillna({"venue_lane_logit": 0.0})


# ── 2・3着 ──────────────────────────────────────────────────────────────
def harville_d(P, d2, d3):
    P2, P3 = P ** d2, P ** d3
    a, b, c = CA[:, 0], CA[:, 1], CA[:, 2]
    s2 = P2.sum(1, keepdims=True) - P2[:, a]
    s3 = P3.sum(1, keepdims=True) - P3[:, a] - P3[:, b]
    return P[:, a] * P2[:, b] / np.clip(s2, 1e-12, None) * P3[:, c] / np.clip(s3, 1e-12, None)


class Stage23:
    """着順別の条件付きロジット。2着: 1着艇を除く5艇、3着: 1・2着を除く4艇のソフトマックス。係数は着順ごと。
    位置の項: 2着 = [1着艇より内, 1着艇のすぐ外, 1着が1号艇×枠2〜6, 1着が1号艇以外×1号艇]
              3着 = [1着艇より内, 1着艇のすぐ外, 2着艇より内, 2着艇のすぐ外, 1号艇が1・2着以外×1号艇]"""
    def __init__(self, lam):
        self.lam = lam

    @staticmethod
    def pos2(a):
        L = np.arange(6)
        f = [(L < a).astype(float), (L == a + 1).astype(float)]
        f += [((a == 0) & (L == k)).astype(float) for k in range(1, 6)]
        f += [((a != 0) & (L == 0)).astype(float)]
        return np.stack(f, -1)                      # (6, 8)

    @staticmethod
    def pos3(a, b):
        L = np.arange(6)
        f = [(L < a), (L == a + 1), (L < b), (L == b + 1), ((a != 0) & (b != 0) & (L == 0))]
        return np.stack([x.astype(float) for x in f], -1)   # (6, 5)

    def _base(self, d):
        return ((d[BASE].fillna(self.med).values - self.mu) / self.sd).reshape(-1, 6, len(BASE))

    def fit(self, d, w1, s2, s3):
        self.med = d[BASE].median()
        X0 = d[BASE].fillna(self.med).values
        self.mu, self.sd = X0.mean(0), X0.std(0) + 1e-9
        ok = (s2 >= 0) & (s3 >= 0)
        Xb, a, b, c = self._base(d)[ok], w1[ok], s2[ok], s3[ok]
        n = len(a)
        X2 = np.concatenate([Xb, np.stack([self.pos2(x) for x in a])], -1)
        X3 = np.concatenate([Xb, np.stack([self.pos3(x, y) for x, y in zip(a, b)])], -1)
        m2 = np.ones((n, 6), bool); m2[np.arange(n), a] = False
        m3 = m2.copy(); m3[np.arange(n), b] = False
        self.w2 = self._fit(X2, m2, b)
        self.w3 = self._fit(X3, m3, c)
        return self

    def _fit(self, X, m, y):
        n = len(y)
        Y = np.eye(6)[y]

        def f(w):
            s = np.where(m, X @ w, -1e9)
            p = softmax(s)
            loss = -np.log(np.clip(p[np.arange(n), y], 1e-12, None)).mean() + 0.5 * self.lam * w @ w
            grad = np.einsum("rlf,rl->f", X, p - Y) / n + self.lam * w
            return loss, grad
        return minimize(f, np.zeros(X.shape[-1]), jac=True, method="L-BFGS-B").x

    def trifecta(self, d, P1):
        """(R,120) の3連単確率 = P1(a) × P2(b|a) × P3(c|a,b)"""
        Xb = self._base(d)
        R = len(Xb)
        S2b = Xb @ self.w2[:len(BASE)]
        S3b = Xb @ self.w3[:len(BASE)]
        P2 = np.zeros((R, 6, 6))
        P3 = np.zeros((R, 6, 6, 6))
        for a in range(6):
            s = S2b + self.pos2(a) @ self.w2[len(BASE):]
            s[:, a] = -1e9
            P2[:, a] = softmax(s)
            for b in range(6):
                if b == a:
                    continue
                s3 = S3b + self.pos3(a, b) @ self.w3[len(BASE):]
                s3[:, [a, b]] = -1e9
                P3[:, a, b] = softmax(s3)
        A, B, C = CA[:, 0], CA[:, 1], CA[:, 2]
        return P1[:, A] * P2[:, A, B] * P3[:, A, B, C]


# ── 実行 ────────────────────────────────────────────────────────────────
def build(final):
    if final:
        df, R = open_final()
    else:
        df, R = load()
    h, fin = history(final)
    D = add_setsu(add_features(df), h, fin)
    s2, s3 = order23(R, fin)
    return df, R, D, s2, s3


def lane_rate(dtr, n):
    r = dtr.groupby("lane")["is_winner"].mean().values
    return np.tile(r / r.sum(), (n, 1))


def ll_of(P, y):
    return -np.log(np.clip(P[np.arange(len(y)), y], 1e-12, None)).mean()


def choose(name, grid, make_pred, yT1):
    """grid の各設定で T1 の log loss を測り、最良を返す。すべて試行記録に残す"""
    best = None
    for g in grid:
        P = make_pred(g)
        ll = ll_of(P, yT1)
        TRIALS.append((name, json.dumps(g, ensure_ascii=False), ll))
        if best is None or ll < best[1]:
            best = (g, ll)
    return best[0]


def run_models(df, R, D, s2, s3, train_end, evals, params=None):
    """train_end までで学習し、evals(期間名→mask)で評価する確率を作る。params=None なら T1 で設定を選ぶ"""
    tr = prep_train(D[D["date"] <= train_end])
    tr = tr[~((tr["date"] >= GAP[0]) & (tr["date"] <= GAP[1]))]
    allm = np.zeros(len(R), bool)
    for m in evals.values():
        allm |= m
    te = D[np.repeat(allm, 6)]
    y_all = R["winner"].values
    pick = lambda m: m[allm]        # evals の mask → te の行
    tuning = params is None
    params = params or {}
    mT1 = pick(evals["T1"]) if tuning else None
    yT1 = y_all[allm][mT1] if tuning else None
    out = {}

    # 基準
    out["v3w"] = v3w_probs(df[np.repeat(allm, 6)])
    out["v3w-nw"] = v3w_probs(df[np.repeat(allm, 6)], weather_median=True)
    out["枠率"] = lane_rate(tr, allm.sum())
    # A: v3w-nw の較正(T1・T2 用は 09-09〜10-07、最終確認用は 09-09〜11-30)
    cal_end = V3W_OOS[1] if tuning else TUNE[1]
    mc = (R["date"] >= V3W_OOS[0]) & (R["date"] <= cal_end)
    mc = mc.values
    Pc = v3w_probs(df[np.repeat(mc, 6)], weather_median=True)
    tA = fit_cal(Pc, y_all[mc])
    params["A_cal"] = list(map(float, tA))
    out["A 較正済み v3w"] = power_cal(out["v3w-nw"], tA)
    # 対照
    out["B1a"] = BinLR(BASE, weighted=True).fit(prep_train(D[D["date"] <= TRAIN[0].replace("06-29", "09-02")])).predict(te) \
        if False else BinLR(BASE, weighted=True).fit(prep_train(D[D["date"] <= "2026-09-02"])).predict(te)
    out["B1b"] = BinLR(BASE, weighted=True).fit(tr).predict(te)
    out["B2"] = BinLR(BASE).fit(tr).predict(te)
    # B1b+cal: 学習期間外の B1b の予測で較正(T1・T2 用は T1、最終確認用は T1+T2 の 〜10-07 学習の B1b)
    if tuning:
        tB = fit_cal(out["B1b"][mT1], yT1)
    else:
        trb = prep_train(D[D["date"] <= TRAIN[1]])
        mtt = mask(R, TUNE)
        Pb = BinLR(BASE, weighted=True).fit(trb).predict(D[np.repeat(mtt, 6)])
        tB = fit_cal(Pb, y_all[mtt])
    params["B1b_cal"] = list(map(float, tB))
    out["B1b+cal"] = power_cal(out["B1b"], tB)

    # B: C1
    if tuning:
        params["B_lam"] = choose("B 条件付きロジット", [{"lam": l} for l in LAMS],
                                 lambda g: CL(BASE, g["lam"]).fit(tr).predict(te[np.repeat(mT1, 6)]), yT1)["lam"]
    lam = params["B_lam"]
    out["B 条件付きロジット"] = CL(BASE, lam).fit(tr).predict(te)
    # C
    if tuning:
        params["C_lam"] = choose("C +追加特徴量", [{"lam": l} for l in LAMS],
                                 lambda g: CL(BASE + EXTRA, g["lam"]).fit(tr).predict(te[np.repeat(mT1, 6)]), yT1)["lam"]
    out["C +追加特徴量"] = CL(BASE + EXTRA, params["C_lam"]).fit(tr).predict(te)
    # E
    if tuning:
        params["E_half"] = choose("E 時間減衰", [{"half_life": h} for h in (30, 60, 90, 180)],
                                  lambda g: CL(BASE, lam, g["half_life"]).fit(tr).predict(te[np.repeat(mT1, 6)]), yT1)["half_life"]
    out["E 時間減衰"] = CL(BASE, lam, params["E_half"]).fit(tr).predict(te)
    # H
    def h_pred(K, rows):
        tab = venue_table(tr, K)
        return CL(BASE + ["venue_lane_logit"], lam).fit(with_venue(tr, tab)).predict(with_venue(rows, tab))
    if tuning:
        params["H_K"] = choose("H 場×枠", [{"K": k} for k in (30, 60, 120)],
                               lambda g: h_pred(g["K"], te[np.repeat(mT1, 6)]), yT1)["K"]
    out["H 場×枠"] = h_pred(params["H_K"], te)
    # J
    if tuning:
        params["J_lam"] = choose("J 今節成績", [{"lam": l} for l in LAMS],
                                 lambda g: CL(BASE + SETSU, g["lam"]).fit(tr).predict(te[np.repeat(mT1, 6)]), yT1)["lam"]
    out["J 今節成績"] = CL(BASE + SETSU, params["J_lam"]).fit(tr).predict(te)
    # D / D2: 温度補正(T1 で推定。最終確認でも T1 の値)と混合の割合
    PB = out["B 条件付きロジット"]
    for key, mk in (("D", lambda: GBT(GBT_FEATS)), ("D2", lambda: SoftGBM(GBT_FEATS))):
        PG = mk().fit(tr).predict(te)
        if tuning:
            params[key + "_temp"] = float(fit_cal(PG[mT1], yT1, lane=False)[0])
            TRIALS.append((key + " 温度", json.dumps({"t": params[key + "_temp"]}), ll_of(power_cal(PG[mT1], [params[key + "_temp"]]), yT1)))
        PGc = power_cal(PG, [params[key + "_temp"]])
        if tuning:
            params[key + "_w"] = choose(key + " 勾配ブースティングとの平均", [{"w_B": w} for w in (0.25, 0.5, 0.75)],
                                        lambda g: g["w_B"] * PB[mT1] + (1 - g["w_B"]) * PGc[mT1], yT1)["w_B"]
        name = "D 2値GBTとの平均" if key == "D" else "D2 ソフトマックスGBTとの平均"
        out[name] = params[key + "_w"] * PB + (1 - params[key + "_w"]) * PGc
    return out, params, allm, tr, te


def table(out, R, m_eval, allm, refs=("v3w-nw", "B1b", "B1b+cal"), title=""):
    Rm = R[m_eval].reset_index(drop=True)
    sel = m_eval[allm]
    W = boot_w(Rm)
    l1 = lane1_hit(Rm)
    M = {k: metrics(P[sel], Rm) for k, P in out.items()}
    lines = [f"\n### {title}({len(Rm):,}R、{Rm['date'].nunique()}日)\n",
             "| 案 | log loss | ECE | 1位の1着率 | 1号艇を1位 | 的中特化 的中率 | 回収率 | log loss 差 vs v3w-nw [95%] | vs B1b | vs B1b+cal | 1着率差 vs v3w-nw pt [95%] | 1着率 − 1号艇決め打ち pt [95%] | 的中率差 pt [95%] | 回収率差 pt [95%] |",
             "|---|---|---|---|---|---|---|---|---|---|---|---|---|---|"]
    res = {}
    for k, m in M.items():
        s = summarize(m)
        cs = {r: compare(m, M[r], W) for r in refs}
        c0 = cs["v3w-nw"]
        dl1 = W @ (m["top1"] - l1) / W.sum(1) * 100
        q = lambda c, key, f="{:+.4f}": (f + " [" + f + ", " + f + "]").format(*c[key][:3])
        lines.append(f"| {k} | {s['ll']:.4f} | {ece(out[k][sel], Rm):.1f} | {s['top1']:.1f}% | {s['l1top']:.1f}% | {s['tokka_hit']:.1f}% | {s['tokka_roi']:.1f}% | "
                     + " | ".join("─" if k == r else q(cs[r], "ll") for r in refs)
                     + f" | {'─' if k == 'v3w-nw' else q(c0, 'top1', '{:+.1f}')} | {(m['top1'] - l1).mean()*100:+.1f} [{np.percentile(dl1, 2.5):+.1f}, {np.percentile(dl1, 97.5):+.1f}]"
                     + f" | {'─' if k == 'v3w-nw' else q(c0, 'th', '{:+.1f}')} | {'─' if k == 'v3w-nw' else q(c0, 'roi', '{:+.1f}')} |")
        res[k] = dict(s=s, c=cs)
    lines.append(f"| 1号艇決め打ち | ─ | ─ | {l1.mean()*100:.1f}% | 100% | ─ | ─ | ─ | ─ | ─ | ─ | ─ | ─ | ─ |")
    return "\n".join(lines), res, M


def lane_calib(out, R, m_eval, allm, keys):
    Rm = R[m_eval]
    sel = m_eval[allm]
    act = np.bincount(Rm["winner"].values, minlength=6) / len(Rm) * 100
    lines = ["\n| 枠 | 実際の1着率 | " + " | ".join(keys) + " |", "|---" * (len(keys) + 2) + "|"]
    for l in range(6):
        lines.append(f"| {l+1} | {act[l]:.1f}% | " + " | ".join(f"{out[k][sel][:, l].mean()*100:.1f}%" for k in keys) + " |")
    return "\n".join(lines)


def stage23_eval(D, R, s2, s3, base_name, out, tr, te, allm, evals, params, tuning):
    """2・3着: Harville / F / I を同じ1着確率の上で比較"""
    P1 = out[base_name]
    y_all = R["winner"].values
    rid_tr = tr["race_id"].values[::6]
    pos = pd.Series(np.arange(len(R)), index=R["race_id"].values)
    idx = pos.reindex(rid_tr).values
    okr = ~np.isnan(idx)
    trI = tr[np.repeat(okr, 6)]
    idx = idx[okr].astype(int)
    w1, b2, b3 = y_all[idx], s2[idx], s3[idx]
    lines = []
    if tuning:
        mT1 = evals["T1"][allm]
        RT1 = R[evals["T1"]].reset_index(drop=True)
        f = lambda t: -np.log(np.clip(harville_d(P1[mT1], t[0], t[1])[np.arange(len(RT1)), RT1["win_ci"].values], 1e-12, None)).mean()
        params["F_d"] = list(map(float, minimize(f, [1.0, 1.0], method="Nelder-Mead").x))
        TRIALS.append(("F 割引つきHarville", json.dumps({"d2": params["F_d"][0], "d3": params["F_d"][1]}), f(params["F_d"])))
        best = None
        for l in LAMS:
            H = Stage23(l).fit(trI, w1, b2, b3).trifecta(te[np.repeat(mT1, 6)], P1[mT1])
            v = -np.log(np.clip(H[np.arange(len(RT1)), RT1["win_ci"].values], 1e-12, None)).mean()
            TRIALS.append(("I 着順別条件付きロジット", json.dumps({"lam": l}), v))
            if best is None or v < best[1]:
                best = (l, v)
        params["I_lam"] = best[0]
    HS = {"Harville": harville(P1), "F 割引つきHarville": harville_d(P1, *params["F_d"]),
          "I 着順別条件付きロジット": Stage23(params["I_lam"]).fit(trI, w1, b2, b3).trifecta(te, P1)}
    return HS


def odds_matrix(R):
    """参考表示用: 保存オッズ(ほぼ確定オッズ)の (R,120)。選定・判断には使わない"""
    from evalkit import CIDX
    fs = sorted(glob.glob(os.path.join(ROOT, "odds_2026-*.csv"))) + sorted(glob.glob(os.path.join(ROOT, "data", "odds_*.csv")))
    od = pd.concat([pd.read_csv(f) for f in fs])
    od = od[od["race_id"].isin(set(R["race_id"])) & (od["odds"] > 0)]
    od["ci"] = od["combo"].map(CIDX)
    od = od.dropna(subset=["ci"])
    pos = pd.Series(np.arange(len(R)), index=R["race_id"].values)
    O = np.full((len(R), 120), np.nan)
    O[pos[od["race_id"]].values, od["ci"].astype(int).values] = od["odds"].values
    return O


def picked_odds(P1, H, O, pool=5, points=15):
    n = len(P1)
    rank = np.argsort(-P1, 1)
    top = np.zeros((n, 6), bool)
    top[np.arange(n)[:, None], rank[:, :pool]] = True
    inpool = top[:, CA[:, 0]] & top[:, CA[:, 1]] & top[:, CA[:, 2]]
    sel = np.argsort(-np.where(inpool, H, -1), 1)[:, :points]
    return float(np.nanmean(O[np.arange(n)[:, None], sel]))


def stage23_table(HS, P1, R, m_eval, allm, title):
    Rm = R[m_eval].reset_index(drop=True)
    sel = m_eval[allm]
    O = odds_matrix(Rm)
    W = boot_w(Rm)
    M = {k: metrics(P1[sel], Rm, H=H[sel]) for k, H in HS.items()}
    lines = [f"\n### {title}({len(Rm):,}R)\n", "| 3連単の作り方 | 3連単 log loss | 的中特化 的中率 | 回収率 | 選んだ15点の確定オッズ平均(参考) | 3連単 log loss 差 vs Harville [95%] | 的中率差 pt [95%] | 回収率差 pt [95%] |",
             "|---|---|---|---|---|---|---|---|"]
    res = {}
    for k, m in M.items():
        s = summarize(m)
        c = compare(m, M["Harville"], W)
        res[k] = dict(s=s, c=c)
        lines.append(f"| {k} | {s['t3']:.4f} | {s['tokka_hit']:.1f}% | {s['tokka_roi']:.1f}% | {picked_odds(P1[sel], HS[k][sel], O):.1f}倍 | "
                     + ("─ | ─ | ─ |" if k == "Harville" else
                        f"{c['t3'][0]:+.4f} [{c['t3'][1]:+.4f}, {c['t3'][2]:+.4f}] | {c['th'][0]:+.1f} [{c['th'][1]:+.1f}, {c['th'][2]:+.1f}] | {c['roi'][0]:+.1f} [{c['roi'][1]:+.1f}, {c['roi'][2]:+.1f}] |"))
    return "\n".join(lines), res


CANDS = ["A 較正済み v3w", "B 条件付きロジット", "C +追加特徴量", "D 2値GBTとの平均", "D2 ソフトマックスGBTとの平均",
         "E 時間減衰", "H 場×枠", "J 今節成績"]
REFS = ("v3w-nw", "B1b", "B1b+cal")


def main_tune():
    df, R, D, s2, s3 = build(final=False)
    evals = {"T1": mask(R, T1), "T2": mask(R, T2)}
    out, params, allm, tr, te = run_models(df, R, D, s2, s3, TRAIN[1], evals)
    print(f"# 調整(T1・T2)の結果\n\n学習 {TRAIN[0]}〜{TRAIN[1]}: {tr['race_id'].nunique():,}R(展示・展示ST欠けのレースを除く)")
    print(f"除外: 欠損期間 {GAP[0]}〜{GAP[1]}。評価レースは 6艇そろい・払戻あり・同着返還なし")
    t1, r1, _ = table(out, R, evals["T1"], allm, REFS, "T1 10-08〜10-31(設定を選んだ期間。区間は参考)")
    t2, r2, _ = table(out, R, evals["T2"], allm, REFS, "T2 11-01〜11-30(選抜用)")
    print(t1)
    print(t2)
    print("\n枠別の予測平均(T2)" + lane_calib(out, R, evals["T2"], allm, ["v3w-nw", "A 較正済み v3w", "B1b+cal", "B 条件付きロジット", "J 今節成績"]))
    # 選抜
    passed = [k for k in CANDS if all(r2[k]["c"][r]["ll"][2] < 0 for r in REFS)]
    finalists = sorted(passed, key=lambda k: r2[k]["s"]["ll"])[:3]
    print(f"\n### 選抜(T2 で v3w-nw・B1b・B1b+cal のすべてに log loss の 95% 区間 < 0)\n- 条件を満たした案: {passed}\n- 最終確認に出す1着モデル(T2 の log loss 順に最大3案): {finalists}")
    base = finalists[0] if finalists else "B 条件付きロジット"
    HS = stage23_eval(D, R, s2, s3, base, out, tr, te, allm, evals, params, True)
    st1, _ = stage23_table(HS, out[base], R, evals["T1"], allm, f"2・3着 T1(1着確率 = {base})")
    st2, sr2 = stage23_table(HS, out[base], R, evals["T2"], allm, f"2・3着 T2(1着確率 = {base})")
    print(st1)
    print(st2)
    p23 = [k for k in ("F 割引つきHarville", "I 着順別条件付きロジット") if sr2[k]["c"]["t3"][2] < 0]
    pick23 = min(p23, key=lambda k: sr2[k]["s"]["t3"]) if p23 else None
    print(f"\n- 2・3着で最終確認に出すもの: {pick23 or 'なし'}")
    params.update(finalists=finalists, base23=base, pick23=pick23)
    with open(PARAMS_FILE, "w", encoding="utf-8") as fh:
        json.dump(params, fh, ensure_ascii=False, indent=1)
    print(f"\n### 試行記録(T1 の log loss。2・3着は3連単の log loss)— 計 {len(TRIALS)} 設定\n| 案 | 設定 | T1 log loss |\n|---|---|---|")
    for n, g, v in TRIALS:
        print(f"| {n} | {g} | {v:.4f} |")
    print(f"\n選んだ設定: {json.dumps({k: v for k, v in params.items()}, ensure_ascii=False)}")


def main_final():
    with open(PARAMS_FILE, encoding="utf-8") as fh:
        params = json.load(fh)
    df, R, D, s2, s3 = build(final=True)
    mF = (R["date"] >= FINAL[0]).values
    out, params2, allm, tr, te = run_models(df, R, D, s2, s3, TUNE[1], {"F": mF}, params=dict(params))
    print(f"# 最終確認の結果(1回だけ)\n\n学習 {TRAIN[0]}〜{TUNE[1]}(欠損期間を除く): {tr['race_id'].nunique():,}R / "
          f"評価 {R['date'][mF].min()}〜{R['date'][mF].max()}")
    print(f"設定(T1 で選んだ値): {json.dumps(params, ensure_ascii=False)}")
    print(f"最終確認用に推定し直した較正: A {params2['A_cal']} / B1b+cal {params2['B1b_cal']}")
    t, res, _ = table(out, R, mF, allm, REFS, "最終確認 12-01〜")
    print(t)
    print("\n枠別の予测平均".replace("测", "測") + lane_calib(out, R, mF, allm, ["v3w-nw", "A 較正済み v3w", "B1b+cal"] + params["finalists"]))
    pv = {f"{k} vs {r}": res[k]["c"][r]["ll_p"] for k in params["finalists"] for r in REFS}
    hz = holm(pv)
    print("\n### 採用候補の判定(log loss、片側、Holm 補正、検定数 %d)\n| 検定 | log loss 差 [95%%] | 片側 p | Holm で有意 |\n|---|---|---|---|" % len(pv))
    for k in params["finalists"]:
        for r in REFS:
            c = res[k]["c"][r]["ll"]
            print(f"| {k} vs {r} | {c[0]:+.4f} [{c[1]:+.4f}, {c[2]:+.4f}] | {res[k]['c'][r]['ll_p']:.4f} | {'はい' if hz[f'{k} vs {r}'] else 'いいえ'} |")
    adopt = [k for k in params["finalists"] if all(hz[f"{k} vs {r}"] for r in REFS)]
    print(f"\n- 採用候補(3つの比較相手すべてに Holm で有意): {adopt or 'なし'}")
    if params.get("pick23"):
        HS = stage23_eval(D, R, s2, s3, params["base23"], out, tr, te, allm, {"F": mF}, params, False)
        HS = {k: v for k, v in HS.items() if k in ("Harville", params["pick23"])}
        st, sr = stage23_table(HS, out[params["base23"]], R, mF, allm, f"2・3着 最終確認(1着確率 = {params['base23']})")
        print(st)
        p = sr[params["pick23"]]["c"]["t3_p"]
        print(f"\n- {params['pick23']} vs Harville: 片側 p = {p:.4f} → {'採用候補' if p <= 0.05 else '採用候補にしない'}")


if __name__ == "__main__":
    {"tune": main_tune, "final": main_final}[sys.argv[1]]()
