"""
results_file_check.py — 競走成績ファイル(mbrace の K ファイル)の中身を、場ごとに確かめる(2026-12-06〜)

download_results.py が、その日の成績を送る前に使う。おかしい場があれば、その場だけ取込みを止め(成績・払戻・印を送らない)、
ほかの場は取り込む。止めた場と理由はサーバーに記録し(save_official_status.php)、ヘルスチェックの警告に出す。

止めない(正常として扱う)もの:
  - 中止のレース(払戻表に「中　止」)・途中で打ち切りの場(残りのレースが「中　止」)
  - 3連単不成立のレース(「不成立」。全艇 F・欠場などで成績の行が無く、印の行だけでもよい)
  - 結果が登録されていない場(「データは、この場の全レース終了後に登録されます。」だけの区切り)。
    開催中止の場(2026-07-30〜08-01 の津)がこうなる。pending_venues として返し、日ごとの確認で DB と比べる

場ごとに止めるもの:
  - 区切り(KBGN / KEND)が閉じていない、見出しの日付が対象日と違う、払戻表が無い・同じレースが2回ある
  - 払戻表で結果ありのレースに成績の行・3連単の払戻が無い、中止のレースに成績の行がある、払戻表に無いレースの成績の行がある
  - 成績の行が7行以上・同じ枠が2回、読めない成績の行(列のずれ)
ファイル全体の問題(STARTK / FINALK が無い = 途中で切れている、場が1つも無い)は '' のキーで返す。
このときも、区切りが閉じていて問題の無い場は取り込む(足りない場は日ごとの確認で欠けとして出る)。
"""
import re
from datetime import date

FILE = ''   # ファイル全体の問題のキー
SUMMARY_HEAD = '[払戻金]'
summary_line_pattern = re.compile(r'^\s{4,}(\d{1,2})R\s+(\S.*)$')
continuation_pattern = re.compile(r'^\s{10,}\d-\d')
venue_date_pattern = re.compile(r'^\s+第\s*\d+日\s+(\d{4})/\s*(\d{1,2})/\s*(\d{1,2})\s')
block_begin_pattern = re.compile(r'^(\d{2})KBGN$')
block_end_pattern = re.compile(r'^(\d{2})KEND$')
PENDING_TEXT = 'この場の全レース終了後に登録されます'
pending_venue_pattern = re.compile(r'^\s*ボートレース(.+?)\s*$')
# 成績表の行らしいもの(着順 01〜06 または印 K0・F・S1 など、枠、登番)。読めなければ列がずれている
result_like_pattern = re.compile(r'^\s{2}(0[1-6]|[A-Z]\d?)\s+[1-6]\s+\d{4}\s')


def split_blocks(content):
    """場の区切りごとに {'jcd', 'lines', 'closed'} のリストと、ファイルの始まり・終わりがそろっているかを返す"""
    lines = content.splitlines()
    blocks, cur = [], None
    for l in lines:
        s = l.strip()
        m = block_begin_pattern.match(s)
        if m:
            if cur is not None:
                blocks.append(cur)
            cur = {'jcd': m.group(1), 'lines': [], 'closed': False}
            continue
        if cur is not None and block_end_pattern.match(s):
            cur['closed'] = True
            blocks.append(cur)
            cur = None
            continue
        if cur is not None:
            cur['lines'].append(l)
    if cur is not None:
        blocks.append(cur)
    nonblank = [l.strip() for l in lines if l.strip()]
    complete = bool(nonblank) and nonblank[0] == 'STARTK' and nonblank[-1] == 'FINALK'
    return blocks, complete


def parse_block(block, normalize_venue, venue_pattern):
    """1つの場の区切りから venue / 見出しの日付 / 払戻表のレース / 結果が未登録か を読む"""
    venue, vdate, races, pending = None, None, [], False
    lines = block['lines']
    i = 0
    while i < len(lines):
        line = lines[i]
        if PENDING_TEXT in line:
            pending = True
            for back in range(i - 1, max(-1, i - 4), -1):
                pm = pending_venue_pattern.match(lines[back])
                if pm:
                    venue = venue or normalize_venue(pm.group(1).replace('　', '').strip())
                    break
            i += 1
            continue
        m = venue_pattern.match(line)
        if m and venue is None:
            venue = normalize_venue(m.group(1))
            i += 1
            continue
        m = venue_date_pattern.match(line)
        if m and vdate is None:
            try:
                vdate = date(int(m.group(1)), int(m.group(2)), int(m.group(3)))
            except ValueError:
                vdate = 'invalid'
        if line.strip().startswith(SUMMARY_HEAD):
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
    return venue, vdate, races, pending


def parse_official(content, normalize_venue, venue_pattern):
    """払戻表のレース [{'venue', 'race_no', 'status'}] と、結果が未登録の場 [venue] を返す"""
    races, pending = [], []
    for b in split_blocks(content)[0]:
        venue, _, rs, pend = parse_block(b, normalize_venue, venue_pattern)
        if pend and venue:
            pending.append(venue)
        races.extend(r for r in rs if r['venue'])
    return races, pending


def check_day(content, target_date, records, payouts, statuses, normalize_venue, venue_pattern,
              parse_result_line, parse_status_line):
    """問題を {場: [説明]} で返す(ファイル全体の問題は FILE='' のキー)。空ならそろっている"""
    problems = {}

    def add(k, msg):
        problems.setdefault(k, []).append(msg)

    blocks, complete = split_blocks(content)
    if not complete:
        add(FILE, 'ファイルが最後までそろっていない(STARTK / FINALK が無い)')
    if not blocks:
        add(FILE, '場の区切り(KBGN)が1つも無い')

    rows, marked = {}, set()
    for r in records:
        rows.setdefault((r['venue'], r['race_no']), []).append(r)
    for s in statuses:
        marked.add((s['venue'], s['race_no']))   # 着順の代わりに印(欠場・F など)だけの艇があるレース
    pay3 = {(p['venue'], p['race_no']) for p in payouts if p.get('bet_type') == '3連単'}

    def fmt(ns):
        return '・'.join(f'{n}R' for n in ns[:5]) + (' ほか' if len(ns) > 5 else '')

    seen_venues = set()
    for b in blocks:
        venue, vdate, races, pending = parse_block(b, normalize_venue, venue_pattern)
        key = venue or f'場コード{b["jcd"]}'
        if venue is not None and venue in seen_venues:
            add(key, '同じ場の区切りが2回ある')
        seen_venues.add(venue)
        if not b['closed']:
            add(key, '場の区切りが閉じていない(KEND が無い。途中で切れている)')
        if pending:
            continue   # 結果が未登録(開催中止など)。止めずに日ごとの確認で比べる
        if venue is None:
            add(key, '場の見出しが読めない')
            continue
        if vdate != target_date:
            add(key, f'見出しの日付が対象日と違う({vdate} / 対象日 {target_date})')
        if not races:
            add(key, '払戻表が無い')
        nos = [r['race_no'] for r in races]
        if len(nos) != len(set(nos)):
            add(key, '払戻表に同じレースが2回ある')
        missing_rows, missing_pay, cancelled_rows = [], [], []
        for r in races:
            k = (venue, r['race_no'])
            if r['status'] == 'cancelled':
                if rows.get(k):
                    cancelled_rows.append(r['race_no'])
                continue
            if not rows.get(k) and not (r['status'] == 'void' and k in marked):   # 全艇 F・欠場などの不成立は印の行だけ
                missing_rows.append(r['race_no'])
            if r['status'] == 'ok' and k not in pay3:
                missing_pay.append(r['race_no'])
        if missing_rows:
            add(key, f'払戻表にあるのに成績の行が無いレース {len(missing_rows)}件({fmt(missing_rows)})')
        if missing_pay:
            add(key, f'払戻表にあるのに 3連単の払戻金が読めないレース {len(missing_pay)}件({fmt(missing_pay)})')
        if cancelled_rows:
            add(key, f'中止なのに成績の行があるレース {len(cancelled_rows)}件({fmt(cancelled_rows)})')
        extra = sorted(n for (v, n), rs in rows.items() if v == venue and rs and n not in set(nos))
        if extra:
            add(key, f'払戻表に無いレースの成績の行 {len(extra)}件({fmt(extra)})')
        over = sorted(n for (v, n), rs in rows.items()
                      if v == venue and (len(rs) > 6 or len({x['lane'] for x in rs}) != len(rs)))
        if over:
            add(key, f'成績の行が7行以上、または同じ枠が2回あるレース {len(over)}件({fmt(over)})')
        bad = [l for l in b['lines']
               if result_like_pattern.match(l) and parse_result_line(l) is None and parse_status_line(l) is None]
        if bad:
            add(key, f'読めない成績の行 {len(bad)}行(例: {bad[0].strip()[:40]})')
    return problems
