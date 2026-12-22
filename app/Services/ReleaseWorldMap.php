<?php

namespace App\Services;

use App\Models\Terrain;
use Illuminate\Database\Connection;
use RuntimeException;

/** リリース前の地図のみを取り込む。任意のテーブル名や列名を入力ファイルから受け付けない。 */
final class ReleaseWorldMap
{
    private const TERRAIN = ['code', 'name', 'movement_cost', 'can_pass', 'is_developable',
        'is_territory_eligible', 'color', 'sort_order', 'harvest_seconds', 'created_at', 'updated_at'];

    private const CELL = ['id', 'hex_id', 'terrain_code', 'latitude', 'longitude', 'prefecture_id',
        'can_pass', 'is_developable', 'is_territory_eligible', 'created_at', 'updated_at'];

    private array $terrains = [];
    private array $cells = [];
    private array $edges = [];

    public function __construct(string $json, array $prefectures)
    {
        $map = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        if (($map['format'] ?? null) !== 'hivee-map-v1' || empty($map['terrains']) || empty($map['villages'])
            || ! is_array($map['terrains']) || ! is_array($map['villages'])) {
            throw new RuntimeException('地図の形式が違うか、地形・マスが空です。');
        }
        // 旧地図をupsertすると収穫枠のない廃止地形だけが復活するため、初期化前の読込時に止める。
        // 初回の移行後に書き出されたサービスエリア入りの地図も対象にする。
        $retired = [];
        foreach (['2026_12_22_retired_terrains.json', '2026_12_22_retired_service_area.json'] as $filename) {
            $retired += json_decode(file_get_contents(database_path('data/'.$filename)), true, flags: JSON_THROW_ON_ERROR);
        }
        foreach ($map['terrains'] as $terrain) {
            $row = self::checked($terrain, self::TERRAIN);
            if (empty($row['code']) || isset($this->terrains[$row['code']])) {
                throw new RuntimeException('地形コードが空または重複しています。');
            }
            $code = strtolower(trim((string) $row['code']));
            if (isset($retired[$code]) || ($code === 'park' && $row['name'] === '公園・緑地')) {
                throw new RuntimeException('廃止前の地形を含む地図です。マイグレーション後に地図を再出力してください。');
            }
            self::checkSettlementFlags($row, false);
            $this->terrains[$row['code']] = $row;
        }
        $ids = [];
        foreach ($map['villages'] as $cell) {
            $neighbors = $cell['neighbors'] ?? null;
            $name = $cell['prefecture_name'] ?? null;
            unset($cell['prefecture_name'], $cell['neighbors']);
            $row = self::checked($cell, self::CELL);
            self::checkSettlementFlags($row, true);
            $hex = $row['hex_id'];
            $region = $row['prefecture_id'];
            if (! is_string($hex) || ! preg_match('/^88[0-9a-f]{13}$/D', $hex)
                || ! preg_match('/^[1-9][0-9]*$/D', (string) $row['id'])
                || isset($this->cells[$hex]) || isset($ids[$row['id']]) || ! isset($this->terrains[$row['terrain_code']])
                || ($region !== null && (! isset($prefectures[$region]) || $prefectures[$region] !== $name))
                || ! is_array($neighbors) || ! array_is_list($neighbors) || count($neighbors) > 6) {
                throw new RuntimeException('H3・ID・地形・都道府県・隣接情報を確認してください。');
            }
            $ids[$row['id']] = true;
            // 同じ数値IDでも環境ごとに異なるマスを指し得る。照合にはH3だけを使う。
            unset($row['id']);
            $this->cells[$hex] = $row;
            foreach ($neighbors as $other) {
                if (! is_string($other) || $hex === $other || isset($this->edges[$hex][$other])) {
                    throw new RuntimeException('隣接先が不正です。');
                }
                $this->edges[$hex][$other] = true;
            }
        }
        // 存在しないマスへの移動や片道だけの経路を持ち込まない。
        foreach ($this->edges as $hex => $neighbors) {
            foreach ($neighbors as $other => $_) {
                if (! isset($this->edges[$other][$hex])) {
                    throw new RuntimeException('隣接関係が双方向になっていません。');
                }
            }
        }
    }

    // 管理画面を経由しない取込でも、固定地形の通行不可・中心可・周囲可を初期化の前に拒否する。
    private static function checkSettlementFlags(array $row, bool $cell): void
    {
        $code = $row[$cell ? 'terrain_code' : 'code'];
        if (! Terrain::prohibitsSettlement((string) $code)) {
            return;
        }
        foreach (['can_pass' => true, 'is_developable' => false, 'is_territory_eligible' => false] as $field => $required) {
            $value = $row[$field];
            if ($cell && $value === null) {
                continue;
            }
            if (! in_array($value, [$required, (int) $required, (string) (int) $required], true)) {
                throw new RuntimeException("{$code} は通行可・中心不可・周囲不可の固定地形です。");
            }
        }
    }

    private static function checked(array $row, array $fields): array
    {
        if (count($row) !== count($fields) || array_diff($fields, array_keys($row))) {
            throw new RuntimeException('地図の列が想定と違います。');
        }
        foreach ($row as $value) {
            if ($value !== null && ! is_scalar($value)) {
                throw new RuntimeException('地図の値が不正です。');
            }
        }

        return $row;
    }

    public function counts(): array
    {
        return [count($this->terrains), count($this->cells), array_sum(array_map('count', $this->edges))];
    }

    /** 初期化のトランザクション内で、参照しているプレイデータと中心マスの参照を解除した後に呼ぶ。 */
    public function merge(Connection $db): void
    {
        if (! $db->transactionLevel()) {
            throw new RuntimeException('地図の反映にはトランザクションが必要です。');
        }
        // terrains の削除は terrain_harvest_items に連鎖する。既存の通常抽選は維持する。
        $db->table('terrains')->upsert(array_values($this->terrains), ['code'],
            array_values(array_diff(self::TERRAIN, ['code', 'created_at'])));
        // 既存のID・作成日・本番だけのマスはそのままにし、新しいマスのIDは本番DBに採番させる。
        $columns = array_values(array_diff(self::CELL, ['id', 'hex_id', 'created_at']));
        foreach (array_chunk($this->cells, 250) as $cells) {
            $db->table('villages')->upsert($cells, ['hex_id'], $columns);
        }
        // 既存の経路を残して足りない接続だけを追加する。複合一意キーで二重登録を防ぐ。
        $keys = ['hex_id', 'neighbor_hex_id'];
        $batch = [];
        foreach ($this->edges as $hex => $neighbors) {
            foreach ($neighbors as $other => $_) {
                $batch[] = ['hex_id' => (string) $hex, 'neighbor_hex_id' => (string) $other];
                if (count($batch) === 500) {
                    $db->table('village_neighbors')->upsert($batch, $keys, ['neighbor_hex_id']);
                    $batch = [];
                }
            }
        }
        if ($batch) {
            $db->table('village_neighbors')->upsert($batch, $keys, ['neighbor_hex_id']);
        }
        if (array_diff(array_keys($this->terrains), $db->table('terrains')->pluck('code')->all())
            || array_diff(array_keys($this->cells), $db->table('villages')->pluck('hex_id')->all())) {
            throw new RuntimeException('取り込めなかった地形またはマスがあります。');
        }
    }
}
