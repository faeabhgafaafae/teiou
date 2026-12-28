# -*- coding: utf-8 -*-
"""build_data.py — cv_settle.php の出力を 日×場×戦略 に集計し、公開ページが読む replay_cv_data.php を作る(6/29〜12/05)。
   python build_data.py <set_cv.csv> <set_v2.csv> <lr_all_dir> <models.json> <replay_cv_data.php>"""
import glob
import json
import sys

import pandas as pd

TO = "2026-12-05"
TYPES = ["的中特化", "バランス", "一撃重視", "絞り込み"]
cv, v2, lr_all, models, dst = sys.argv[1:6]
d = pd.concat([pd.read_csv(cv), pd.read_csv(v2)])
d = d[d["date"] <= TO]
ven = pd.concat([pd.read_csv(f, usecols=["race_id", "venue"]) for f in glob.glob(lr_all + "/lr_*.csv")]).drop_duplicates("race_id").set_index("race_id")["venue"]
d["venue"] = d["race_id"].map(ven)
assert d["venue"].notna().all() and not d.duplicated(["race_id", "strategy_type"]).any()
g = d.groupby(["date", "venue", "strategy_type"]).agg(n=("race_id", "size"), h=("is_hit", "sum"), c=("cost", "sum"), p=("payout", "sum"))
out = ["<?php", "// 現行モデルの再現成績(2026-06-29〜" + TO + ")の集計。tools/replay_cv_20261229/build_data.py が作る(手で直さない)。",
       "// 日付 => 場 => [[レース数, 的中, 投資額, 払戻額] × " + "・".join(TYPES) + "]。作り方は docs/replay_cv_20261229.md", "const REPLAY_CV_DATA = ["]
for date, x in g.groupby(level=0):
    vs = []
    for v, y in x.groupby(level=1):
        r = [[int(k) for k in y.loc[(date, v, t)]] for t in TYPES]
        vs.append(f"'{v}'=>" + json.dumps(r, separators=(",", ":")))
    out.append(f"'{date}'=>[" + ",".join(vs) + "],")
out.append("];")
m = json.load(open(models, encoding="utf-8"))
out.append("// 月ごとの学習・較正(管理画面の表示用)")
rows = {k: {"train_from": i["train_from"], "train_to": i["train_to"], "train_races": i["train_races"], "cal": [round(c, 4) for c in i["cal"]]} for k, i in m["cv"].items()}
out.append("const REPLAY_CV_MODELS = '" + json.dumps(rows, separators=(",", ":")) + "';")
open(dst, "w", encoding="utf-8", newline="\n").write("\n".join(out) + "\n")
print(len(g), "行", d["race_id"].nunique(), "R")
