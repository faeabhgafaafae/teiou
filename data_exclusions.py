"""
学習データ・実験で使わないレース(2026-12-06〜)。本体は data_quality.php の DATA_QUALITY_ISSUES(type='mislabel')で、
これはローカルの CSV(lr_data_v3_full.csv・data/*.csv など)で実験するときの同じ条件の写し。
data_quality.php を変えたらここも直す(tests/DataExclusionTest.php が一致を確かめる)。

2026-06-18〜07-06 の下記の場は、出走表の取込みで会場コードが1つずれており、出走表・締切時刻が隣の場のもの
(07-06 15時に修正、commit 6d98807)。成績・払戻は正しいが、出走表と組み合わせる学習・実験には使わない。
"""

MISLABELED = [
    ('2026-06-18', '2026-07-06', ('丸亀', '児島', '宮島', '徳山', '下関', '若松', '芦屋', '福岡', '唐津')),
]


def is_excluded(date: str, venue: str) -> bool:
    """date は 'YYYY-MM-DD'。学習・実験から外すレースなら True"""
    return any(f <= date <= t and venue in vs for f, t, vs in MISLABELED)


def filter_df(df, date_col: str = 'date', venue_col: str = 'venue'):
    """pandas の DataFrame から除外対象の行を落とす"""
    mask = [not is_excluded(str(d)[:10], v) for d, v in zip(df[date_col], df[venue_col])]
    return df[mask]
