"""
results_file_check.py — 競走成績ファイル(mbrace の K ファイル)の中身を確かめる(2026-12-06〜)

download_results.py が、その日の成績を送る前に使う。おかしければその日の取込みを止めて記録する。
  - ファイルが最後までそろっている(STARTK … FINALK、場ごとの KBGN / KEND の数が合う)
  - 各場の見出しの日付が対象日と同じ
  - 各場の払戻表([払戻金])に並ぶレースと、成績の行・払戻金がそろっている
      結果あり(ok)       … 成績の行と 3連単の払戻がある
      3連単不成立(void)  … 成績の行か印の行がある(払戻は無くてよい)
      中止(cancelled)    … 成績の行・払戻が無い
  - 成績表の行で読めないもの(列がずれた行)が無い

結果がまだ登録されていない場(「データは、この場の全レース終了後に登録されます。」だけの区切り。7/31 の津など、
過去日でも登録されないまま残ることがある)は、止めずに pending_venues として返し、日ごとの確認で欠けとして出す。

公式のレースの一覧(場・R・状態)は save_official_status.php で保存し、日ごとのそろい具合の確認
(day_completeness_lib.php)で DB と比べる。
"""
import re
from datetime import date

SUMMARY_HEAD = '[払戻金]'
summary_line_pattern = re.compile(r'^\s{4,}(\d{1,2})R\s+(\S.*)$')
continuation_pattern = re.compile(r'^\s{10,}\d-\d')
venue_date_pattern = re.compile(r'^\s+第\s*\d+日\s+(\d{4})/\s*(\d{1,2})/\s*(\d{1,2})\s')
# 成績表の行らしいもの(着順 01〜06 または印 K0・F・S1 など、枠、登番)。読めなければ列がずれている
PENDING_TEXT = 'この場の全レース終了後に登録されます'
pending_venue_pattern = re.compile(r'^\s*ボートレース(.+?)\s*$')
result_like_pattern = re.compile(r'^\s{2}(0[1-6]|[A-Z]\d?)\s+[1-6]\s+\d{4}\s')


def parse_official(content, normalize_venue, venue_pattern):
    """払戻表から [{'venue', 'race_no', 'status'}]、場ごとの見出しの日付 {venue: date}、結果が未登録の場 [venue] を返す"""
    lines = content.splitlines()
    races, venue_dates, pending = [], {}, []
    venue = None
    i = 0
    while i < len(lines):
        line = lines[i]
        if PENDING_TEXT in line:
            for back in range(i - 1, max(-1, i - 4), -1):
                pm = pending_venue_pattern.match(lines[back])
                if pm:
                    pending.append(normalize_venue(pm.group(1).replace('\u3000', '').strip()))
                    break
            i += 1
            continue
        m = venue_pattern.match(line)
        if m:
            venue = normalize_venue(m.group(1))
            i += 1
            continue
        m = venue_date_pattern.match(line)
        if m and venue and venue not in venue_dates:
            try:
                venue_dates[venue] = date(int(m.group(1)), int(m.group(2)), int(m.group(3)))
            except ValueError:
                venue_dates[venue] = None
        if venue and line.strip().startswith(SUMMARY_HEAD):
            i += 1
            while i < len(lines):
                if continuation_pattern.match(lines[i]):   # 同着の2行目(R番号なし)
                    i += 1
                    continue
                sm = summary_line_pattern.match(lines[i])
                if not sm:
                    break
                rest = sm.group(2)
                if rest.replace('　', '').startswith('中止'):
                    status = 'cancelled'
                elif rest.startswith('不成立'):
                    status = 'void'
                else:
                    status = 'ok'
                races.append({'venue': venue, 'race_no': int(sm.group(1)), 'status': status})
                i += 1
            continue
        i += 1
    return races, venue_dates, pending


def check_day(content, target_date, records, payouts, statuses, official, venue_dates, pending_venues,
              parse_result_line, parse_status_line):
    """問題の一覧(空ならそろっている)"""
    problems = []
    lines = [l for l in content.splitlines() if l.strip()]
    if not lines or lines[0].strip() != 'STARTK' or lines[-1].strip() != 'FINALK':
        problems.append('ファイルが最後までそろっていない(STARTK / FINALK が無い)')
    n_bgn = sum(1 for l in lines if l.strip().endswith('KBGN'))
    n_end = sum(1 for l in lines if l.strip().endswith('KEND'))
    if n_bgn != n_end:
        problems.append(f'場の始まりと終わりの数が合わない(KBGN {n_bgn} / KEND {n_end})')
    if n_bgn != len(venue_dates) + len(pending_venues):
        problems.append(f'場の数が合わない(KBGN {n_bgn} / 見出しの日付 {len(venue_dates)} / 結果が未登録 {len(pending_venues)})')
    for v, d in venue_dates.items():
        if d != target_date:
            problems.append(f'{v}: 見出しの日付が対象日と違う({d} / 対象日 {target_date})')
    if not official and not pending_venues:
        problems.append('払戻表にレースが1件も無い')

    keys = [(r['venue'], r['race_no']) for r in official]
    if len(keys) != len(set(keys)):
        problems.append('払戻表に同じレースが2回ある')
    venues_in_summary = {r['venue'] for r in official}
    for v in venue_dates:
        if v not in venues_in_summary:
            problems.append(f'{v}: 払戻表が無い')

    rows = {}
    for r in records:
        rows.setdefault((r['venue'], r['race_no']), []).append(r)
    marked = {(s['venue'], s['race_no']) for s in statuses}   # 着順の代わりに印(欠場・F など)だけの艇があるレース
    pay3 = {(p['venue'], p['race_no']) for p in payouts if p.get('bet_type') == '3連単'}

    missing_rows, missing_pay, cancelled_with_rows = [], [], []
    for r in official:
        k = (r['venue'], r['race_no'])
        if r['status'] == 'cancelled':
            if rows.get(k):
                cancelled_with_rows.append(k)
            continue
        if not rows.get(k) and not (r['status'] == 'void' and k in marked):   # 全艇が F・欠場などの不成立は印の行だけ
            missing_rows.append(k)
        if r['status'] == 'ok' and k not in pay3:
            missing_pay.append(k)
    fmt = lambda ks: '・'.join(f'{v}{n}R' for v, n in ks[:5]) + (' ほか' if len(ks) > 5 else '')
    if missing_rows:
        problems.append(f'払戻表にあるのに成績の行が無いレース {len(missing_rows)}件({fmt(missing_rows)})')
    if missing_pay:
        problems.append(f'払戻表にあるのに 3連単の払戻金が読めないレース {len(missing_pay)}件({fmt(missing_pay)})')
    if cancelled_with_rows:
        problems.append(f'中止なのに成績の行があるレース {len(cancelled_with_rows)}件({fmt(cancelled_with_rows)})')
    extra = sorted(k for k in rows if k not in set(keys) and rows[k])
    if extra:
        problems.append(f'払戻表に無いレースの成績の行 {len(extra)}件({fmt(extra)})')

    over = sorted(k for k, rs in rows.items() if len(rs) > 6 or len({x['lane'] for x in rs}) != len(rs))
    if over:
        problems.append(f'成績の行が7行以上、または同じ枠が2回あるレース {len(over)}件({fmt(over)})')

    bad = [l for l in content.splitlines()
           if result_like_pattern.match(l) and parse_result_line(l) is None and parse_status_line(l) is None]
    if bad:
        problems.append(f'読めない成績の行 {len(bad)}行(例: {bad[0].strip()[:40]})')
    return problems
