"""
deadline_sync.py — 締切時刻の変更に追いつく(2026-12-12〜。サーバー側は schedule_sync_lib.php)

公式の直前情報・オッズ・結果のページには、その場の全レースの「締切予定時刻」の表がある(当日の遅れも反映される)。
  - parse_deadlines(): ページからその表を読む({R番号: 'HH:MM'})。取込みの送信に添えると、サーバーが races の締切を直す。
  - note_schedule(): 取込みの応答(schedule)から、変わった締切を覚える。実行中に持っている締切(_deadline_ts)より
    こちらを優先する(before_deadline / deadline_ts)。締切前に戻ったレース(古い締切で対象から外れていたもの)は
    take_revived() で取り出して、その実行の対象に足す。
"""
import re
import time

_TIME = re.compile(r'^([01]?\d|2[0-3]):([0-5]\d)$')

OVERRIDES = {}   # (date, venue, race_no) -> 締切の時刻(このマシンの時計。time.time() と同じ基準)
_REVIVED = []
CHANGES = []     # この実行で見つけた変更(ログ・まとめ用)
REJECTED = []    # サーバーの歯止めで取り込まなかった値(今の締切から60分以上離れている・前後のレースと順番が逆)


def parse_deadlines(soup) -> dict:
    """ページの「締切予定時刻」の行を {R番号: 'HH:MM'} で返す。見つからなければ {}"""
    td = soup.find('td', string=lambda x: x and '締切予定時刻' in x)
    if not td:
        return {}
    out = {}
    for i, cell in enumerate(td.find_next_siblings('td'), 1):
        m = _TIME.match(cell.get_text(strip=True))
        if m:
            out[i] = f'{int(m.group(1)):02d}:{m.group(2)}'
    return out


def note_schedule(date: str, venue: str, schedule) -> list:
    """取込みの応答の schedule({'changes': [...], 'revived': [...]})を覚える。締切前に戻ったレースを返す"""
    if not isinstance(schedule, dict):
        return []
    now = time.time()
    for c in schedule.get('changes') or []:
        try:
            key = (date, venue, int(c['race_no']))
            OVERRIDES[key] = now + int(c['seconds_until_deadline'])
        except (KeyError, TypeError, ValueError):
            continue
        CHANGES.append((date, venue, int(c['race_no']), c.get('old'), c.get('new')))
        print(f'    [締切の変更] {venue} {c["race_no"]}R {c.get("old")} → {c.get("new")}')
    for x in schedule.get('rejected') or []:
        if not isinstance(x, dict):
            continue
        REJECTED.append((date, venue, x.get('race_no'), x.get('old'), x.get('new'), x.get('reason')))
        no = f"{x['race_no']}R " if x.get('race_no') else ''
        print(f'    [締切の取り込みを見送り] {venue} {no}{x.get("old") or ""} → {x.get("new") or ""}({x.get("reason")})')
    revived = []
    for r in schedule.get('revived') or []:
        if not isinstance(r, dict) or r.get('seconds_until_deadline') is None:
            continue
        r = {**r, '_deadline_ts': now + int(r['seconds_until_deadline']), '_revived': True}
        revived.append(r)
        _REVIVED.append(r)
        print(f'    [締切前に戻った] {r.get("venue")} {r.get("race_no")}R(新しい締切 {str(r.get("scheduled_time"))[:5]})')
    return revived


def take_revived() -> list:
    """締切前に戻ったレースを取り出す(取り出したものは消える)"""
    out = list(_REVIVED)
    _REVIVED.clear()
    return out


def deadline_ts(race):
    """このレースの締切(変更を見つけていればそちらを優先)"""
    key = (race.get('date'), race.get('venue'), int(race.get('race_no') or 0))
    return OVERRIDES.get(key, race.get('_deadline_ts'))


def reset():
    """テスト用"""
    OVERRIDES.clear()
    _REVIVED.clear()
    CHANGES.clear()
    REJECTED.clear()
