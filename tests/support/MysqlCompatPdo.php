<?php
/**
 * テスト専用: 本番コードのMySQL方言をSQLiteで実行できるよう読み替えるPDO。
 */
final class MysqlCompatPdo extends PDO
{
    private const CONFLICT_KEYS = [
        'predictions'    => 'race_id, player_id',
        'strategies'     => 'race_id, strategy_type',
        'predictions_v2' => 'race_id, player_id',
        'odds_snapshots' => 'race_id, kind, bet_type',
        'race_lane_status' => 'race_id, lane',
        'lane_status_days' => 'date',
        'strategy_results' => 'strategy_id',
        'results'          => 'race_id, lane',
        'race_payouts'     => 'race_id, bet_type, combo',
    ];

    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        return parent::prepare($this->translate($query), $options);
    }

    #[\ReturnTypeWillChange]
    public function query($query, $fetchMode = null, ...$fetchModeArgs)
    {
        return $fetchMode === null
            ? parent::query($this->translate($query))
            : parent::query($this->translate($query), $fetchMode, ...$fetchModeArgs);
    }

    #[\ReturnTypeWillChange]
    public function exec($statement)
    {
        try {
            return parent::exec($this->translate($statement));
        } catch (PDOException $e) {
            if (stripos($e->getMessage(), 'duplicate column name') !== false) {
                // MySQL の ER_DUP_FIELDNAME(1060) と同じ形で投げ直す
                $dup = new PDOException($e->getMessage());
                $dup->errorInfo = ['42S21', 1060, $e->getMessage()];
                throw $dup;
            }
            throw $e;
        }
    }

    private function translate(string $sql): string
    {
        if (preg_match('/INSERT\s+INTO\s+(\w+)/i', $sql, $m) && isset(self::CONFLICT_KEYS[$m[1]])) {
            $sql = preg_replace('/ON\s+DUPLICATE\s+KEY\s+UPDATE/i',
                'ON CONFLICT(' . self::CONFLICT_KEYS[$m[1]] . ') DO UPDATE SET', $sql);
            $sql = preg_replace('/VALUES\((\w+)\)/i', 'excluded.$1', $sql);
        }
        // MySQL の TIMESTAMP(date, 'HH:MM') → SQLite の datetime(date || ' ' || 'HH:MM')(締切時刻。data_quality.php)
        $sql = preg_replace('/\bTIMESTAMP\(\s*([\w.]+)\s*,\s*([\w.]+)\s*\)/i', "datetime($1 || ' ' || $2)", $sql);
        // MySQL の INTEGER PRIMARY KEY AUTO_INCREMENT → SQLite の AUTOINCREMENT(schedule_sync_lib.php)
        $sql = preg_replace('/INTEGER\s+PRIMARY\s+KEY\s+AUTO_INCREMENT/i', 'INTEGER PRIMARY KEY AUTOINCREMENT', $sql);
        return str_ireplace('NOW()', 'CURRENT_TIMESTAMP', $sql);
    }
}
