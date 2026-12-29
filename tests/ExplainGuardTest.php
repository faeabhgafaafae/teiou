<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../explain_guard_lib.php';

/** 1号艇以外を「インコース」と書いた解説を出さない(2026-12-29〜。explain_guard_lib.php) */
final class ExplainGuardTest extends TestCase
{
    private const NAMES = [1 => '山田　太郎', 2 => '佐藤　次郎', 3 => '鈴木　三郎', 4 => '高橋　四郎', 5 => '田中　五郎', 6 => '山田　六郎'];

    public static function texts(): array
    {
        return [
            // [正しいか, 文]
            [true,  '山田太郎選手はインコースで優位。田中五郎選手は展示タイムが良く逆転を狙う。'],
            [true,  '1号艇の山田太郎選手は、インコースから優位に立つ。'],
            [true,  '田中五郎選手は、インコースの山田太郎選手を追う。'],
            [true,  '田中五郎選手はインコースの1号艇を追う。'],
            [true,  '田中五郎選手はモーター2連率が高く、アウトコースから追う。スタートラインでの安定感も強み。'],
            [true,  '１号艇の山田太郎選手はイン逃げが濃厚。'],
            [false, '田中五郎選手はインコースで優位。'],
            [false, '田中 五郎選手は、勝率が高くインコースで有利。'],
            [false, '田中選手がインコースから主導権を握る。'],
            [false, '5号艇がインから攻める。'],
            [false, '山田太郎選手より田中五郎選手がインコースで有利。'],
            [false, '山田太郎選手は勝率が高い。田中五郎選手はA1級。インコースで有利。'],
            [false, 'インコースで有利な展開になる。'],
            [false, '山田選手はインコースで優位。'],   // 1号艇と6号艇のどちらか決められない
            [false, '２号艇の佐藤次郎選手はイン側で優位。'],
        ];
    }

    /** @dataProvider texts */
    public function test_overall(bool $ok, string $text): void
    {
        $this->assertSame($ok, explain_guard($text, self::NAMES)['ok'], $text);
    }

    public function test_removes_only_wrong_sentences(): void
    {
        $g = explain_guard('田中五郎選手はインコースで優位。山田太郎選手は平均STが早い。', self::NAMES);
        $this->assertFalse($g['ok']);
        $this->assertSame('山田太郎選手は平均STが早い。', $g['text']);
        $this->assertSame('', explain_guard('田中五郎選手はインコースで優位。', self::NAMES)['text']);
        $this->assertSame('5号艇の田中五郎選手は予測1位です。', explain_fallback(5, '田中　五郎', 1));
    }

    public function test_personals_use_each_players_lane(): void
    {
        $g = explain_guard_personals([
            ['player_id' => 11, 'explanation' => 'インコースで優位。'],
            ['player_id' => 15, 'explanation' => 'インコースで有利。展示タイムが良い。'],
        ], self::NAMES, [11 => 1, 15 => 5]);
        $this->assertFalse($g['ok']);
        $this->assertSame(['インコースで優位。', '展示タイムが良い。'], array_column($g['personals'], 'explanation'));
        $this->assertTrue(explain_guard_personals([['player_id' => 11, 'explanation' => 'インコースで優位。']], self::NAMES, [11 => 1])['ok']);
    }

    public function test_applied_to_generated_and_saved_text(): void
    {
        $s = file_get_contents(__DIR__ . '/../gemini_explain.php');
        $this->assertStringContainsString("explain_guard(\$row['explanation'], \$laneNames)['ok']", $s, '保存済みの文も確かめる');
        $this->assertStringContainsString("explain_guard_personals(\$personals, \$laneNames, \$laneByPlayer)['ok']", $s);
        $this->assertSame(2, substr_count($s, 'call_groq($prompt . EXPLAIN_RETRY_NOTE, false)'), '全体・選手別とも1回だけ作り直す');
        $this->assertLessThan(strpos($s, 'SET explanation = ?'), strpos($s, '$guard = explain_guard($text, $laneNames);'), '保存の前に確かめる');
    }
}
