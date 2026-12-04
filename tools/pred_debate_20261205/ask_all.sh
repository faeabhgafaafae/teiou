#!/bin/bash
# 使い方: ask_all.sh <往復番号>  — docs/debate/2026-12-05/r<N>_memo.md を3つのAIに別々に送る。
# Codex / Copilot はリポジトリ外の空フォルダで、ツールなし・読み取り専用。キーは環境変数から読み、出力しない。
N=$1
D=/c/Users/m1551/Desktop/teiou/docs/debate/2026-12-05
SB=/c/Users/m1551/AiDebateSandbox
NPM=/c/Users/m1551/AppData/Roaming/npm
MEMO=$D/r${N}_memo.md
LOG=$D/r${N}_log.md
GM=gemini-4-hydrogen   # 429(上限)のときだけ gemini-3.8-flash に戻す
echo "# 第${N}往復 呼び出しログ" > $LOG
echo "- 送信: $(date '+%Y-%m-%d %H:%M:%S') / メモ: r${N}_memo.md($(python -c "import sys;print(len(open(sys.argv[1],encoding='utf-8').read()))" $MEMO)字)" >> $LOG

( cd /c/Users/m1551/Desktop/teiou/tools/pred_debate_20261205 && { python gemini_call.py ask $GM $MEMO $SB/gemini_r$N.txt > $SB/gemini_r$N.status 2>&1     || { [ $? -eq 42 ] && echo "FALLBACK: $GM が 429 のため gemini-3.8-flash に戻した" > $SB/gemini_r$N.fallback &&          python gemini_call.py ask gemini-3.8-flash $MEMO $SB/gemini_r$N.txt > $SB/gemini_r$N.status 2>&1; }; } ) &
( cd $SB/codex && timeout 900 $NPM/codex exec --skip-git-repo-check --ignore-user-config --ignore-rules --ephemeral -s read-only \
    -c approval_policy='"never"' -c web_search='"disabled"' --disable shell_tool --disable apps --disable browser_use \
    --disable browser_use_external --disable computer_use --disable in_app_browser -o $SB/codex_r$N.txt - < $MEMO > $SB/codex_r$N.status 2>&1 ) &
( cd $SB/copilot && timeout 900 $NPM/copilot -p "$(cat $MEMO)" --available-tools "" --no-custom-instructions --disable-builtin-mcps \
    --deny-tool shell --deny-tool write --deny-tool read --deny-url '*' --usage-output-file $SB/copilot_usage_r$N.json -s \
    > $SB/copilot_r$N.txt 2> $SB/copilot_r$N.status ) &
wait

save() {  # save <名前> <本文ファイル> <モデル> <バージョン>
  { echo "# 第${N}往復 $1 の返事(原文)"; echo; echo "- モデル: $3 / ツール: $4 / 受信: $(date '+%Y-%m-%d %H:%M')"; echo; cat "$2"; } > $D/r${N}_$1.md
}
GV=$(grep -oE 'model=[^ ]+' $SB/gemini_r$N.status | cut -d= -f2)
[ -f $SB/gemini_r$N.fallback ] && echo "- Gemini: $(cat $SB/gemini_r$N.fallback)" >> $LOG
if [ -s $SB/gemini_r$N.txt ]; then save gemini $SB/gemini_r$N.txt "${GV:-$GM}" "Gemini API v1beta"; echo "- Gemini: 成功 model=${GV} $(grep -oE 'in=.*' $SB/gemini_r$N.status)" >> $LOG
else echo "- Gemini: **失敗** $(head -c 300 $SB/gemini_r$N.status)" >> $LOG; fi
CM=$(grep -m1 '^model:' $SB/codex_r$N.status | cut -d' ' -f2)
if [ -s $SB/codex_r$N.txt ]; then save codex $SB/codex_r$N.txt "$CM" "$($NPM/codex --version)"; echo "- Codex: 成功 model=$CM $($NPM/codex --version)" >> $LOG
else echo "- Codex: **失敗** $(grep -iE 'error|limit' $SB/codex_r$N.status | tail -2 | head -c 300)" >> $LOG; fi
PM=$(python -c "import json,sys;print(','.join(json.load(open(sys.argv[1]))['modelMetrics']))" $SB/copilot_usage_r$N.json 2>/dev/null)
if [ -s $SB/copilot_r$N.txt ]; then save copilot $SB/copilot_r$N.txt "$PM(Auto)" "$($NPM/copilot --version | head -1)"; echo "- Copilot: 成功 model=$PM(Auto) $($NPM/copilot --version | head -1)" >> $LOG
else echo "- Copilot: **失敗** $(tail -c 300 $SB/copilot_r$N.status)" >> $LOG; fi
cat $LOG
