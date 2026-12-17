# -*- coding: utf-8 -*-
"""
blend_eval.py — 「v3w と市場の確率を混ぜた確率で買い目を選ぶ」案の確かめ(2026-12-17)。
読み取り専用 / DB 接続なし / 本番コードは変えない。docs/blend_odds_20261217.md の数字はこの出力。

入力
  data/odds_*.csv(odds_3t。ほぼ確定オッズ)・payouts・lr_v3   … A(重みの再現)と C(確定オッズで計算した場合)
  RAW/strategies.csv    本番の買い目(export_odds_payouts_v3.php mode=strategies)
  RAW/v3w_pred.csv      本番の v3w の1着確率(mode=v3w_pred)
  RAW/odds_snapshot.csv 締切前オッズの写し(mode=odds_snapshot。kind=pred を使う)
  RAW/lane_status.csv   艇の印(返還 K・F・L)

混ぜた確率: log b = w_m·log h + w_k·log q をレース内で正規化(h = v3w の Harville、q = 1/オッズ を正規化)。
各戦略の「混ぜた版」: 候補(オッズのある組。バランスは 100 倍以下、一撃重視は 15 倍以上。本番と同じ条件)から
混ぜた確率の上位 k 点。賭け金は k×600 円を、混ぜた確率に比例(本番と同じ配分関数・最低100円)または均等。
k は「的中率が今の版以上」の中で回収率が一番高いもの。
払戻は本番の比較(shadow §5 追記3)と同じ: 公式の3連単払戻 × 賭け金 ÷ 100、K・F・L を含む組は返還。

使い方: python tools/blend_odds_20261217/blend_eval.py RAW_DIR
"""
import glob
import itertools
import json
import os
import sys

import numpy as np
import pandas as pd
from scipy.optimize import minimize

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(os.path.dirname(HERE))
sys.path.insert(0, os.path.join(ROOT, "tools", "pred_debate_20261205"))
sys.path.insert(0, ROOT)

COMBOS = ["-".join(map(str, c)) for c in itertools.permutations(range(1, 7), 3)]
CIDX = {c: i for i, c in enumerate(COMBOS)}
CA = np.array([list(map(int, c.split("-"))) for c in COMBOS])   # 1..6
STRATS = ["的中特化", "バランス", "一撃重視", "絞り込み"]
FILTER = {"バランス": ("le", 100.0), "一撃重視": ("ge", 15.0)}
UNIT, SMIN = 600, 100
KMAX = 30
FIT_A = ("2026-09-09", "2026-10-31")            # 下調べと同じ(確定オッズで重みを決めた期間)
SNAP_FIRST = ("2026-12-05", "2026-12-10")       # 締切前オッズで重みと k を決める前半
SNAP_SECOND = ("2026-12-11", "2026-12-16")      # 後半(測るだけ)
BOOT, SEED = 10000, 20261217


# ── 共通 ────────────────────────────────────────────────────────────
def harville(p):
    """p: (n,6) 1着確率 → (n,120)"""
    a, b, c = CA[:, 0] - 1, CA[:, 1] - 1, CA[:, 2] - 1
    s2 = np.clip(1 - p[:, a], 1e-12, None)
    s3 = np.clip(1 - p[:, a] - p[:, b], 1e-12, None)
    return p[:, a] * p[:, b] / s2 * p[:, c] / s3


def market(O):
    """O: (n,120) オッズ(無い組は nan)→ 1/オッズ を正規化(無い組は 0)"""
    inv = np.where(np.isfinite(O) & (O > 0), 1.0 / np.where(O > 0, O, 1), 0.0)
    return inv / inv.sum(1, keepdims=True)


def blend(H, Q, wm, wk):
    ok = (Q > 0) & (H > 0)
    lb = np.where(ok, wm * np.log(np.where(ok, H, 1)) + wk * np.log(np.where(ok, Q, 1)), -np.inf)
    lb -= lb.max(1, keepdims=True)
    B = np.exp(lb)
    return B / B.sum(1, keepdims=True)


def fit_weights(H, Q, win):
    """3連単の log loss を最小にする (w_m, w_k)"""
    ok = (Q > 0) & (H > 0)
    lh = np.log(np.where(ok, H, 1))
    lq = np.log(np.where(ok, Q, 1))
    r = np.arange(len(win))

    def f(w):
        lb = np.where(ok, w[0] * lh + w[1] * lq, -np.inf)
        m = lb.max(1, keepdims=True)
        lse = m[:, 0] + np.log(np.exp(lb - m).sum(1))
        return -(lb[r, win] - lse).mean()
    res = minimize(f, [0.2, 1.0], method="Nelder-Mead", options={"xatol": 1e-5, "fatol": 1e-8})
    return res.x, res.fun


def ll3(P, win):
    return float(-np.log(np.clip(P[np.arange(len(win)), win], 1e-12, None)).mean())


def allocate(ws, budget):
    """generate_strategies.php の _strat_allocate と同じ(最低100円・残りを largest remainder)"""
    n = len(ws)
    st = np.full(n, SMIN)
    units = (budget - n * SMIN) // 100
    if units > 0:
        w = np.asarray(ws, float)
        if w.sum() <= 1e-12:
            w = np.ones(n)
        ideal = w / w.sum() * units
        base = np.floor(ideal).astype(int)
        left = units - base.sum()
        frac = ideal - base
        order = sorted(range(n), key=lambda i: -frac[i])   # PHP usort と同じく端数の大きい順(同値は元の順)
        for i in order[:left]:
            base[i] += 1
        st = st + base * 100
    return st


def load_odds_csv(files):
    o = pd.concat([pd.read_csv(f) for f in files])
    o["odds"] = pd.to_numeric(o["odds"], errors="coerce")
    o = o[o["combo"].isin(CIDX)].drop_duplicates(["race_id", "combo"], keep="last")
    o["ci"] = o["combo"].map(CIDX)
    piv = o.pivot(index="race_id", columns="ci", values="odds").reindex(columns=range(120))
    return piv.astype(float)


# ── A. 下調べの再現(確定オッズ・オフラインの v3w)──────────────────────
def part_a(out):
    import evalkit as ek
    df, R = ek.load(final=True)          # 読み込むだけ(FINAL_LOCK は触らない)
    m = ((R["date"] >= FIT_A[0]) & (R["date"] <= "2026-12-16")).values
    df = df[np.repeat(m, 6)].reset_index(drop=True)
    R = R[m].reset_index(drop=True)
    P = ek.v3w_probs(df)
    files = [f for f in sorted(glob.glob(os.path.join(ROOT, "data", "odds_*.csv")))
             if FIT_A[0] <= os.path.basename(f)[5:15] <= "2026-12-16"]
    O = load_odds_csv(files).reindex(R["race_id"]).values
    full = (np.nan_to_num(O) > 0).sum(1) == 120
    P, R, O = P[full], R[full].reset_index(drop=True), O[full]
    H, Q = harville(P), market(O)
    win = R["win_ci"].values
    fa = ((R["date"] >= FIT_A[0]) & (R["date"] <= FIT_A[1])).values
    w, _ = fit_weights(H[fa], Q[fa], win[fa])
    B = blend(H, Q, *w)
    te = ~fa
    out.append("## A. 下調べの再現(確定オッズ・オフラインで計算した v3w。120通りそろいのレース)")
    out.append(f"重み(9/9〜10/31 で推定): w_model={w[0]:.3f} w_market={w[1]:.3f}  (下調べ: 0.106 / 1.046)")
    out.append(f"3連単 log loss 11/1〜12/16 ({te.sum()}R): 市場 {ll3(Q[te], win[te]):.3f} / v3w {ll3(H[te], win[te]):.3f} / 混ぜた {ll3(B[te], win[te]):.3f}")
    out.append(f"   9/9〜12/16 全体 ({len(win)}R): 市場 {ll3(Q, win):.3f} / v3w {ll3(H, win):.3f} / 混ぜた {ll3(B, win):.3f}")
    # 較正(確率 5〜10% の帯)
    hp = H[te][np.arange(te.sum())[:, None], np.arange(120)[None, :]]
    y = np.zeros_like(hp)
    y[np.arange(te.sum()), win[te]] = 1
    band = (hp >= 0.05) & (hp < 0.10)
    out.append(f"v3w Harville 5〜10% の帯(11/1〜): 予測の平均 {hp[band].mean()*100:.1f}% / 実際 {y[band].mean()*100:.1f}%")
    # 上位 k 点(均等100円)で今(上位5艇 Harville)と混ぜた確率を比べる
    amt = R["amount"].values[te]
    rank = np.argsort(-P[te], 1)
    top = np.zeros((te.sum(), 6), bool)
    top[np.arange(te.sum())[:, None], rank[:, :5]] = True
    inpool = top[:, CA[:, 0] - 1] & top[:, CA[:, 1] - 1] & top[:, CA[:, 2] - 1]
    Hp = np.where(inpool, H[te], -1)
    out.append("上位 k 点・均等(11/1〜12/16): k | 今(上位5艇 Harville)的中率 / 回収率 | 混ぜた確率 的中率 / 回収率")
    for k in (3, 8, 10, 15):
        for nm, S in (("now", Hp), ("bl", B[te])):
            sel = np.argsort(-S, 1)[:, :k]
            hit = (sel == win[te][:, None]).any(1)
            if nm == "now":
                a = (hit.mean(), (hit * amt).sum() / (k * 100 * len(hit)))
            else:
                b = (hit.mean(), (hit * amt).sum() / (k * 100 * len(hit)))
        out.append(f"  {k:2d} | {a[0]*100:5.1f}% / {a[1]*100:5.1f}% | {b[0]*100:5.1f}% / {b[1]*100:5.1f}%")
    out.append("")
    return w


# ── B・C. 締切前のオッズで本番の買い目と比べる ──────────────────────────
def load_snapshot_period(raw):
    st = pd.read_csv(os.path.join(raw, "strategies.csv"))
    st = st[(st["pre_deadline"] == 1) & (st["public"] == 1)]
    vp = pd.read_csv(os.path.join(raw, "v3w_pred.csv"))
    sn = pd.read_csv(os.path.join(raw, "odds_snapshot.csv"))
    ls = pd.read_csv(os.path.join(raw, "lane_status.csv"))
    pay = pd.concat([pd.read_csv(f) for f in sorted(glob.glob(os.path.join(ROOT, "data", "payouts_2026-12-*.csv")))])
    pay = pay[pay["combo"].isin(CIDX)].drop_duplicates(["race_id", "combo"])
    fin = pd.concat([pd.read_csv(f) for f in sorted(glob.glob(os.path.join(ROOT, "data", "finish_2026-12-*.csv")))])

    races = st.groupby("race_id").agg(date=("date", "first"), n=("strategy_type", "nunique")).reset_index()
    races = races[(races["n"] == 4) & (races["date"] >= SNAP_FIRST[0]) & (races["date"] <= SNAP_SECOND[1])]
    info = {"本番の4戦略が締切前にそろうレース": len(races)}

    # 公式の3連単の払戻があるレースだけ(本番の比較と同じ)
    payd = pay.groupby("race_id").apply(lambda g: dict(zip(g["combo"], g["amount"]))).to_dict()
    races = races[races["race_id"].isin(payd)]
    info["うち公式の3連単の払戻あり"] = len(races)

    # v3w の確率(6艇そろい・合計≒1)
    vp = vp.drop_duplicates(["race_id", "lane"])
    pv = vp.pivot(index="race_id", columns="lane", values="prob").reindex(columns=range(1, 7))
    snp = sn[sn["kind"] == "pred"].set_index("race_id")
    refund = ls[ls["race_id"] > 0]
    refund = refund[refund["code"].isin(["K", "F", "L"]) | refund["code"].astype(str).str.match(r"^[KFL]\d*$")]
    ref_lanes = refund.groupby("race_id")["lane"].apply(set).to_dict()

    rows = []
    skip = {"v3w の確率なし": 0, "締切前オッズ(pred)なし・100通り未満": 0}
    for r in races.itertuples():
        if r.race_id not in pv.index or not np.isfinite(pv.loc[r.race_id].values).any():
            skip["v3w の確率なし"] += 1
            continue
        if r.race_id not in snp.index or snp.loc[r.race_id, "n_combos"] < 100:
            skip["締切前オッズ(pred)なし・100通り未満"] += 1
            continue
        p = np.nan_to_num(pv.loc[r.race_id].values.astype(float))
        p = p / p.sum()
        od = json.loads(snp.loc[r.race_id, "odds_json"])
        o = np.full(120, np.nan)
        for c, v in od.items():
            if c in CIDX:
                o[CIDX[c]] = v
        rows.append(dict(race_id=r.race_id, date=r.date, p=p, o=o))
    info.update(skip)
    info["比べたレース"] = len(rows)
    return st, rows, payd, ref_lanes, info


def settle(combos, stakes, pays, refl):
    """(的中, 払戻, 賭け金)。公式の払戻 × 賭け金 ÷ 100、K・F・L を含む組は返還"""
    hit, ret = False, 0
    for c, s in zip(combos, stakes):
        if c in pays:
            hit = True
            ret += pays[c] * s // 100
        elif refl and set(map(int, c.split("-"))) & refl:
            ret += s
    return hit, ret, int(sum(stakes))


def eval_blend(rows, w, odds_key, payd, refl_map, kmax=KMAX):
    """戦略・k・配分ごとに、レースごとの (日付, 的中, 払戻, 賭け金) を返す"""
    res = {s: {k: {"prop": [], "eq": []} for k in range(1, kmax + 1)} for s in STRATS}
    for r in rows:
        o = r[odds_key]
        H = harville(r["p"][None, :])
        Q = market(o[None, :])
        B = blend(H, Q, *w)[0] if w is not None else H[0]
        pays, refl = payd[r["race_id"]], refl_map.get(r["race_id"])
        for s in STRATS:
            cand = np.isfinite(o) & (B > 0)
            if s in FILTER:
                op, th = FILTER[s]
                cand &= (o <= th) if op == "le" else (o >= th)
            idx = np.where(cand)[0]
            idx = idx[np.argsort(-B[idx], kind="stable")]
            for k in range(1, kmax + 1):
                sel = idx[:k]
                combos = [COMBOS[i] for i in sel]
                for sch in ("prop", "eq"):
                    if not combos:
                        res[s][k][sch].append((r["date"], False, 0, 0))
                        continue
                    stakes = allocate(B[sel] if sch == "prop" else np.ones(len(sel)), len(sel) * UNIT)
                    res[s][k][sch].append((r["date"],) + settle(combos, stakes, pays, refl))
    return res


def eval_current(st, rows, payd, refl_map):
    """本番の買い目(今の版)。stakes が無い行は1点100円"""
    keep = {r["race_id"]: r["date"] for r in rows}
    out = {s: [] for s in STRATS}
    out_eq = {s: [] for s in STRATS}
    for x in st[st["race_id"].isin(keep)].itertuples():
        combos = json.loads(x.combinations)
        stakes = json.loads(x.stakes) if isinstance(x.stakes, str) and x.stakes not in ("", "null") else [100] * len(combos)
        pays, refl = payd[x.race_id], refl_map.get(x.race_id)
        out[x.strategy_type].append((keep[x.race_id],) + settle(combos, stakes, pays, refl))
        eqs = allocate(np.ones(len(combos)), len(combos) * UNIT) if combos else []
        out_eq[x.strategy_type].append((keep[x.race_id],) + settle(combos, eqs, pays, refl))
    return out, out_eq


def summ(lst, days=None):
    a = [t for t in lst if days is None or days[0] <= t[0] <= days[1]]
    n = len(a)
    hit = sum(t[1] for t in a)
    ret = sum(t[2] for t in a)
    cost = sum(t[3] for t in a)
    return n, (hit / n if n else np.nan), (ret / cost if cost else np.nan)


def pick_k(res_s, cur_hit, sch, days):
    best = None
    for k, v in res_s.items():
        n, h, roi = summ(v[sch], days)
        if n and h >= cur_hit - 1e-12 and (best is None or roi > best[2]):
            best = (k, h, roi)
    return best


def boot_diff(cur, bl, seed=SEED, B=BOOT):
    """日単位ブートストラップで (回収率の差, 的中率の差) の 95% 区間。cur・bl は同じレース順"""
    d = pd.DataFrame({"date": [t[0] for t in cur], "ch": [t[1] for t in cur], "cr": [t[2] for t in cur],
                      "cc": [t[3] for t in cur], "bh": [t[1] for t in bl], "br": [t[2] for t in bl], "bc": [t[3] for t in bl]})
    g = d.groupby("date").agg(n=("ch", "size"), ch=("ch", "sum"), cr=("cr", "sum"), cc=("cc", "sum"),
                              bh=("bh", "sum"), br=("br", "sum"), bc=("bc", "sum"))
    v = g.values.astype(float)
    rng = np.random.default_rng(seed)
    ix = rng.integers(0, len(v), (B, len(v)))
    S = v[ix].sum(1)
    droi = S[:, 5] / S[:, 6] - S[:, 2] / S[:, 3]
    dhit = (S[:, 4] - S[:, 1]) / S[:, 0]
    return np.percentile(droi, [2.5, 97.5]), np.percentile(dhit, [2.5, 97.5])


def part_bc(raw, w_conf, out):
    st, rows, payd, refl, info = load_snapshot_period(raw)
    # 確定オッズ(data/odds = odds_3t)も同じレースに付ける
    files = sorted(glob.glob(os.path.join(ROOT, "data", "odds_2026-12-*.csv")))
    OC = load_odds_csv(files)
    nconf = 0
    for r in rows:
        if r["race_id"] in OC.index:
            r["oc"] = OC.loc[r["race_id"]].values.astype(float)
        else:
            r["oc"] = np.full(120, np.nan)
        nconf += np.isfinite(r["oc"]).sum() >= 100
    out.append("## B. 締切前のオッズ(odds_snapshots の pred)で、本番の買い目と同じレースで比べる")
    for k, v in info.items():
        out.append(f"- {k}: {v}")
    out.append(f"- うち確定オッズ(data/odds)も100通り以上あるレース: {nconf}")

    # v3w の確率が本番の買い目を作ったときと同じかの確かめ(的中特化を作り直して一致率を見る)
    tk = st[st["strategy_type"] == "的中特化"].set_index("race_id")["combinations"]
    same = tot = 0
    for r in rows:
        if r["race_id"] not in tk.index:
            continue
        p = r["p"]
        rk = np.argsort(-p, kind="stable")[:5] + 1
        H = harville(p[None, :])[0]
        inp = np.isin(CA, rk).all(1)
        sel = [COMBOS[i] for i in np.argsort(-np.where(inp, H, -1), kind="stable")[:15]]
        tot += 1
        same += set(sel) == set(json.loads(tk.loc[r["race_id"]]))
    out.append(f"- 的中特化を v3w_pred の確率で作り直して本番と同じ15点になるレース: {same}/{tot}"
               "(使った v3w の確率が、本番の買い目を作ったときのものと同じことの確かめ)")
    out.append("")

    cur, cur_eq = eval_current(st, rows, payd, refl)
    # 締切前オッズで重みを決め直す(前半)
    fh = [r for r in rows if SNAP_FIRST[0] <= r["date"] <= SNAP_FIRST[1]]
    H = harville(np.array([r["p"] for r in fh]))
    Q = market(np.array([r["o"] for r in fh]))
    win = []
    for r in fh:
        pc = [c for c in payd[r["race_id"]] if c in CIDX]
        win.append(CIDX[pc[0]])
    w_snap, _ = fit_weights(H, Q, np.array(win))
    out.append(f"重み: 確定オッズで決めたもの w_model={w_conf[0]:.3f} w_market={w_conf[1]:.3f} / "
               f"締切前オッズで決め直したもの(前半 {SNAP_FIRST[0]}〜{SNAP_FIRST[1]}, {len(fh)}R) "
               f"w_model={w_snap[0]:.3f} w_market={w_snap[1]:.3f}")
    # 3連単 log loss(締切前オッズ)
    allH = harville(np.array([r["p"] for r in rows]))
    allQ = market(np.array([r["o"] for r in rows]))
    allW = np.array([CIDX[[c for c in payd[r["race_id"]] if c in CIDX][0]] for r in rows])
    sec = np.array([SNAP_SECOND[0] <= r["date"] for r in rows])
    out.append(f"3連単 log loss(後半 {sec.sum()}R・締切前オッズ): 市場 {ll3(allQ[sec], allW[sec]):.3f} / v3w {ll3(allH[sec], allW[sec]):.3f} / "
               f"混ぜた(確定の重み) {ll3(blend(allH, allQ, *w_conf)[sec], allW[sec]):.3f} / "
               f"混ぜた(締切前の重み) {ll3(blend(allH, allQ, *w_snap)[sec], allW[sec]):.3f}")
    out.append("")

    R_conf = eval_blend(rows, w_conf, "o", payd, refl)
    R_snap = eval_blend(rows, w_snap, "o", payd, refl)
    R_conf_c = eval_blend([r for r in rows], w_conf, "oc", payd, refl)   # 確定オッズで計算した場合

    full = (SNAP_FIRST[0], SNAP_SECOND[1])
    out.append("### B1. 全期間(12/5〜12/16)・確定オッズで決めた重み。k は全期間で選ぶ(期間内で選んだので良く見えやすい)")
    out.append("| 戦略 | R | 今の版 的中率 / 回収率 | 今の版を均等にした回収率 | 混ぜた版 k(比例) 的中率 / 回収率 | 混ぜた版 k(均等) 的中率 / 回収率 | 確定オッズで計算(比例・同じ k) 的中率 / 回収率 |")
    out.append("|---|---|---|---|---|---|---|")
    picks = {}
    for s in STRATS:
        n, ch, cr = summ(cur[s], full)
        _, _, cre = summ(cur_eq[s], full)
        bp = pick_k(R_conf[s], ch, "prop", full)
        be = pick_k(R_conf[s], ch, "eq", full)
        picks[s] = (bp, be)
        cc = summ(R_conf_c[s][bp[0]]["prop"], full) if bp else None
        f = lambda b: f"{b[0]}点 {b[1]*100:.1f}% / {b[2]*100:.1f}%" if b else "なし"
        out.append(f"| {s} | {n} | {ch*100:.1f}% / {cr*100:.1f}% | {cre*100:.1f}% | {f(bp)} | {f(be)} | "
                   + (f"{cc[1]*100:.1f}% / {cc[2]*100:.1f}%" if cc else "") + " |")
    out.append("")
    out.append("差の 95% 区間(日単位ブートストラップ 10,000 回。混ぜた版 − 今の版)")
    for s in STRATS:
        for j, sch in ((0, "prop"), (1, "eq")):
            bp = picks[s][j]
            if not bp:
                continue
            a, b = cur[s], R_conf[s][bp[0]][sch]
            ci_r, ci_h = boot_diff(a, b)
            out.append(f"- {s}({'比例' if sch == 'prop' else '均等'}・{bp[0]}点): 回収率の差 [{ci_r[0]*100:+.1f}, {ci_r[1]*100:+.1f}]pt / "
                       f"的中率の差 [{ci_h[0]*100:+.1f}, {ci_h[1]*100:+.1f}]pt")
    out.append("")

    out.append("### B2. 確定オッズと締切前オッズで計算した値の差(同じレース・同じ k・確定オッズで決めた重み・比例配分)")
    out.append("| 戦略 | k | 締切前オッズ 的中率 / 回収率 | 確定オッズ 的中率 / 回収率 | 回収率の差(締切前 − 確定) |")
    out.append("|---|---|---|---|---|")
    for s in STRATS:
        for k in sorted({picks[s][0][0] if picks[s][0] else 3, 3, 8, 10, 15}):
            a = summ(R_conf[s][k]["prop"], full)
            b = summ(R_conf_c[s][k]["prop"], full)
            out.append(f"| {s} | {k} | {a[1]*100:.1f}% / {a[2]*100:.1f}% | {b[1]*100:.1f}% / {b[2]*100:.1f}% | {(a[2]-b[2])*100:+.1f}pt |")
    out.append("")

    out.append(f"### B3. 後半だけで測る({SNAP_SECOND[0]}〜{SNAP_SECOND[1]})。k は前半で選ぶ(今の版の前半の的中率以上で回収率最大)")
    out.append("| 戦略 | 配分 | 後半 R | 今の版 的中率 / 回収率 | 確定オッズの重み: k → 的中率 / 回収率 | 締切前オッズの重み: k → 的中率 / 回収率 |")
    out.append("|---|---|---|---|---|---|")
    for s in STRATS:
        _, ch1, _ = summ(cur[s], SNAP_FIRST)
        n2, ch2, cr2 = summ(cur[s], SNAP_SECOND)
        for sch in ("prop", "eq"):
            cells = []
            for RR in (R_conf, R_snap):
                b = pick_k(RR[s], ch1, sch, SNAP_FIRST)
                if b:
                    m = summ(RR[s][b[0]][sch], SNAP_SECOND)
                    cells.append(f"{b[0]}点 → {m[1]*100:.1f}% / {m[2]*100:.1f}%")
                else:
                    cells.append("なし")
            out.append(f"| {s} | {'比例' if sch == 'prop' else '均等'} | {n2} | {ch2*100:.1f}% / {cr2*100:.1f}% | {cells[0]} | {cells[1]} |")
    out.append("")

    out.append("### B4. 点数ごとの一覧(全期間・確定オッズで決めた重み・締切前オッズ)。的中率 / 回収率(比例) / 回収率(均等)")
    for s in STRATS:
        n, ch, cr = summ(cur[s], full)
        out.append(f"- {s}(今の版 {ch*100:.1f}% / {cr*100:.1f}%)")
        line = []
        for k in range(1, 21):
            a = summ(R_conf[s][k]["prop"], full)
            e = summ(R_conf[s][k]["eq"], full)
            line.append(f"{k}:{a[1]*100:.1f}/{a[2]*100:.1f}/{e[2]*100:.1f}")
        out.append("  " + "  ".join(line))
    out.append("")
    return w_snap


def main():
    raw = sys.argv[1]
    out = ["# blend_eval.py の出力(2026-12-17)", ""]
    w_conf = part_a(out)
    part_bc(raw, w_conf, out)
    txt = "\n".join(out)
    print(txt)
    with open(os.path.join(HERE, "blend_eval_output.txt"), "w", encoding="utf-8") as fh:
        fh.write(txt + "\n")


if __name__ == "__main__":
    main()
