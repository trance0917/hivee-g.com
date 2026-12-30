<?php

namespace App\Console\Commands;

use App\Services\ReleaseWorldMap;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/** リリース前のテストプレイ専用。通常のデプロイやスケジューラーからは実行しない。 */
final class ResetPlayData extends Command
{
    protected $signature = 'world:reset-play
        {--production : 本番環境のプレイデータを初期化する}
        {--sync-map : 本番で転送した地形・マスを追加・更新する。既存行は削除しない}
        {--database= : 適用時に実DB名を照合する。接続先の指定ではない}
        {--skip-backup : ローカルのテストデータに限りDBバックアップを省略する}
        {--apply : メンテナンス中の対話実行のみ。省略時は確認のみ}';

    protected $description = 'リリース前の全アカウント・全プレイ記録を初期化する（既定は確認のみ）';

    // 外部キーは常に有効。子から順に削除し、古いキュー等とのID衝突を防ぐため採番は巻き戻さない。
    private const CLEAR = [
        // 発言とアカウントの子テーブルも同じ初期化・バックアップの対象とする。
        'chat_message_reactions', 'boss_message_reactions', 'chat_room_reads', 'chat_display_preferences',
        'chat_normal_readers', 'chat_messages', 'chat_locations', 'chat_bans',
        'user_reports', 'user_mutes', 'user_follows', 'notifications',
        'boss_messages', 'boss_payouts', 'boss_rounds', 'boss_sorties',
        'boss_events', 'character_exp_awards', 'character_harvests', 'character_items',
        // ユーザーを参照する配布・履歴を先に解除。宝箱の候補は運営設定として保持する。
        // 宛先を含まないプレゼントのテンプレートは残す。
        'user_honors', 'player_reward_claims', 'operator_gift_deliveries', 'operator_gift_items', 'operator_gifts', 'treasure_finds',
        'equipment_instances', 'character_equipment', 'harvest_expedition_members', 'characters',
        'harvest_expeditions', 'gps_harvest_states', 'craft_receipts', 'inventory_discards',
        'inventory_grants', 'inventory_uses', 'user_items', 'user_inventory_expansions',
        'user_harvest_collection', 'user_hunting_masteries', 'village_hunting_masteries', 'village_mastery_contributions',
        // 累計は村ではなくユーザーに属す。報酬マスタは残す。
        'user_blessings', 'spirit_tree_events', 'spirit_tree_progress', 'spirit_tree_preferences', 'login_bonus_claims',
        // 購入に従属する期限・消費記録から順番に処理する。
        'login_bonus_visits', 'shop_coin_allocations', 'shop_coin_lots', 'shop_coin_entries', 'shop_orders', 'user_social_accounts',
        'personal_access_tokens', 'password_reset_tokens', 'sessions', 'village_gps_drop_items',
        'village_special_drop_items', 'village_gps_drop_tables', 'village_special_drop_tables', 'users',
    ];

    private const BLANK = [
        // 再開村に以前の廃村予定を引き継がない。
        'name' => null, 'name_changed_at' => null, 'flag_filename' => null, 'founded_at' => null, 'disbands_at' => null,
        // 村長が記入した募集文もプレイ情報として初期化する。
        'recruitment_message' => null, 'recruitment_updated_at' => null,
        // 以前の村民向けの方針も初期化する。
        'policy_message' => null, 'policy_updated_at' => null,
        'center_village_id' => null, 'mayor_user_id' => null, 'has_had_residents' => false,
        'level' => 1, 'exp' => 0,
    ];

    public function handle(): int
    {
        try {
            $production = (bool) $this->option('production');
            $apply = (bool) $this->option('apply');
            // 初期化だけなら両環境で地図を保持。地図の反映は本番で明示した場合に限る。
            $sync = (bool) $this->option('sync-map');
            if ($sync && ! $production) {
                throw new RuntimeException('--sync-map は本番への地図転送時だけ指定できます。');
            }
            $db = DB::connection();
            $db->useWriteConnectionWhenReading();
            // 手元の .env.production を読み替える操作は禁止。起動したアプリの実際の環境とURLを照合する。
            $host = parse_url(config('app.url'), PHP_URL_HOST);
            $local = app()->environment('local') && $host === 'local.hivee-g.com'
                && $db->getConfig('host') === 'host.docker.internal';
            // 本番には省略を許可しない。ローカルでも明示した回だけバックアップを省略する。
            $skipBackup = (bool) $this->option('skip-backup');
            if ($skipBackup && ($production || ! $local)) {
                throw new RuntimeException('--skip-backup はローカルのテスト環境専用です。');
            }
            $live = app()->environment('production') && in_array($host, ['hivee-g.com', 'www.hivee-g.com'], true)
                && $db->getConfig('host') !== 'host.docker.internal';
            if (! ($production ? $live : $local) || ! in_array($db->getDriverName(), ['mysql', 'mariadb'], true)
                || $db->getTablePrefix() !== '' || ! is_string($db->getConfig('host'))) {
                throw new RuntimeException('環境名・APP_URL・DB接続先が対象と一致しません。');
            }

            $target = $db->selectOne('SELECT DATABASE() AS db_name, @@hostname AS server_name, @@foreign_key_checks AS fk');
            $this->info(app()->environment().' / '.$host.' / '.$target->server_name.' / '.$target->db_name);
            if (! $target->fk || $target->db_name !== 'hivee'
                || (($apply || $this->option('database') !== null) && $target->db_name !== $this->option('database'))) {
                throw new RuntimeException('DB名または外部キー設定を確認してください。');
            }
            $this->checkTables($db);
            $db->statement("SET time_zone = '+00:00'");
            $map = null;
            $digest = '';
            if ($sync) {
                $path = storage_path('app/private/world-map.json');
                if (! is_file($path)) {
                    throw new RuntimeException('ローカルから storage/app/private/world-map.json を転送してください。');
                }
                $json = file_get_contents($path);
                $digest = hash('sha256', $json);
                $map = new ReleaseWorldMap($json, $db->table('prefectures')->pluck('name', 'id')->all());
                unset($json);
                $this->info('取込ファイル SHA256 '.$digest);
                $this->info(sprintf('取込予定 地形 %d / マス %d / 隣接 %d', ...$map->counts()));
            }
            $this->warn('退会済み・一般ユーザーを含む全員のアカウント、購入履歴、全プレイ記録、村独自設定が対象です。');
            $counts = $this->counts($db);
            foreach ($counts as $table => $count) {
                // 明細の削除と、マスに記録したゲーム進行の初期化をはっきり区別する。
                $label = match (true) {
                    in_array($table, self::CLEAR, true) => '全件削除',
                    $table === 'villages' => $sync ? 'マス保持・進行初期化・地図反映' : 'マス保持・進行のみ初期化',
                    $sync && $table === 'terrains' => '保持・追加更新',
                    $sync && $table === 'village_neighbors' => '保持・追加',
                    default => '保持',
                };
                $this->line('['.$label.'] '.$table.' '.$count.' 件');
            }
            $this->line('開村済み '.$db->table('villages')->whereColumn('center_village_id', 'id')->count().' 村');
            // 開村数だけでは周囲マスの所属や残ったEXPを検知できない。完了判定と同じ9項目で照合する。
            $blank = $db->table('villages')->where(self::BLANK)->count();
            $this->line('初期状態（未開村・Lv1・EXP 0） '.$blank.' / '.$counts['villages'].' マス');
            $this->checkPayments($db);
            if (! $apply) {
                $this->info('確認のみ。削除・取込は行っていません。');

                return self::SUCCESS;
            }
            if (! app()->isDownForMaintenance() || ! $this->input->isInteractive()) {
                throw new RuntimeException('スケジューラーとワーカーを止め、php artisan down 後に対話実行してください。');
            }
            $phrase = 'RESET '.app()->environment().' '.$target->db_name.' '.$counts['users'];
            if ($skipBackup) {
                $this->warn('今回はDBバックアップを作成しません。削除後に今回の操作からは復元できません。');
            }
            if ($sync) {
                $phrase .= ' '.substr($digest, 0, 12);
            }
            if ($this->ask('対象・件数・地図の照合後、実行する場合だけ入力してください → '.$phrase) !== $phrase) {
                throw new RuntimeException('確認が一致しないため中止しました。');
            }
            if (! $skipBackup) {
                $this->info('DB全体をバックアップして検査します。完了するまで削除は開始しません。');
                $this->backup($db);
            }
            $this->info('地図を保持してプレイ記録と村の進行を初期化しています。');
            $db->transaction(function () use ($db, $map, $counts) {
                if (! app()->isDownForMaintenance() || $this->counts($db) !== $counts) {
                    throw new RuntimeException('保守状態または対象件数が変わりました。');
                }
                $this->checkPayments($db);
                // マスの自己参照と村長を先に解除。ローカルはマス、地形上書き、隣接をそのまま保持する。
                // 保護対象の識別子を保存し、消失や別マスへの付け替えがあれば全処理を取り消す。
                $ids = $db->table('villages')->pluck('id', 'hex_id')->all();
                $codes = $db->table('terrains')->pluck('code')->all();
                $db->table('villages')->update(self::BLANK);
                foreach (self::CLEAR as $table) {
                    if ($db->table($table)->delete() !== $counts[$table]) {
                        throw new RuntimeException($table.' の削除件数が一致しません。');
                    }
                }
                $map?->merge($db);
                $after = $db->table('villages')->pluck('id', 'hex_id')->all();
                if (array_diff_assoc($ids, $after) || array_diff($codes, $db->table('terrains')->pluck('code')->all())
                    || $db->table('village_neighbors')->count() < $counts['village_neighbors']) {
                    throw new RuntimeException('既存の地形・マス・隣接関係を維持できないため中止しました。');
                }
                if (array_sum(array_intersect_key($this->counts($db), array_flip(self::CLEAR))) !== 0
                    || $db->table('villages')->where(self::BLANK)->count() !== $db->table('villages')->count()
                    || $db->table('terrain_harvest_items')->count() !== $counts['terrain_harvest_items']) {
                    throw new RuntimeException('初期化結果が一致しません。');
                }
            });
            $this->info('初期化完了。ユーザー0件、開村0件。全マスがLv1・EXP 0。地図 '.$db->table('villages')->count().' マス。保守モードは継続中です。');

            return self::SUCCESS;
        } catch (Throwable $error) {
            // 認証情報やSQLのバインド値を含む例外をコンソールへ丸ごと出さない。
            $this->error(get_class($error) === RuntimeException::class ? $error->getMessage()
                : '完了を確認できません。接続先・地図・DB定義・バックアップ環境を確認してください。'.get_class($error));

            return self::FAILURE;
        }
    }

    private function counts(Connection $db): array
    {
        $counts = [];
        foreach ([...self::CLEAR, 'villages', 'village_neighbors', 'terrains', 'terrain_harvest_items'] as $table) {
            $counts[$table] = $db->table($table)->count();
        }

        return $counts;
    }

    private function checkPayments(Connection $db): void
    {
        // 実決済導入後にこのコマンドが誤用されても、外部決済の履歴を消さない。
        if ($db->table('shop_orders')->whereNotIn('provider', ['mock', 'wallet'])->exists()) {
            throw new RuntimeException('テスト決済以外の注文があります。');
        }
    }

    private function checkTables(Connection $db): void
    {
        $affected = [...self::CLEAR, 'villages', 'village_neighbors', 'terrains'];
        $engines = $db->table('information_schema.tables')->where('table_schema', $db->getDatabaseName())
            ->whereIn('table_name', $affected)->where('engine', 'InnoDB')->count();
        if ($engines !== count($affected)) {
            throw new RuntimeException('必要なテーブルが揃っていないか、トランザクション非対応です。');
        }
        // 追加された外部キーで、対象外テーブルのデータが連鎖削除されるのを防ぐ。
        $refs = $db->table('information_schema.key_column_usage')
            ->where('referenced_table_schema', $db->getDatabaseName())
            ->whereIn('referenced_table_name', [...self::CLEAR, 'villages', 'village_neighbors'])
            ->where(fn ($q) => $q->where('table_schema', '<>', $db->getDatabaseName())
                ->orWhereNotIn('table_name', [...self::CLEAR, 'villages']));
        if ($refs->exists()) {
            throw new RuntimeException('初期化対象外のテーブルから参照されています。');
        }
    }

    private function backup(Connection $db): void
    {
        // DB全体を同じ接続設定で退避する。パスワードは引数や画面に出さない。
        $finder = new ExecutableFinder();
        $tool = $finder->find('mysqldump') ?? $finder->find('mariadb-dump');
        if (! $tool || $db->getConfig('read') || $db->getConfig('write')) {
            throw new RuntimeException('単一の書込先と mysqldump または mariadb-dump が必要です。');
        }
        $dir = storage_path('app/private/play-backups');
        if (! is_dir($dir) && ! mkdir($dir, 0700, true)) {
            throw new RuntimeException('バックアップ先を準備できません。');
        }
        $file = $dir.'/hivee-'.date('Ymd-His').'-'.bin2hex(random_bytes(6)).'.sql';
        $args = [$tool, '--no-defaults', '--single-transaction', '--quick', '--hex-blob', '--no-tablespaces',
            '--user='.$db->getConfig('username'), '--host='.$db->getConfig('host'),
            '--port='.$db->getConfig('port'), '--result-file='.$file];
        if ($db->getConfig('unix_socket')) {
            $args[] = '--socket='.$db->getConfig('unix_socket');
        }
        if ($db->getConfig('options')[\Pdo\Mysql::ATTR_SSL_CA] ?? null) {
            $args[] = '--ssl-ca='.$db->getConfig('options')[\Pdo\Mysql::ATTR_SSL_CA];
        }
        $args[] = $db->getDatabaseName();
        $mask = umask(0077);
        try {
            $process = new Process($args, null, ['MYSQL_PWD' => (string) $db->getConfig('password')]);
            $process->setTimeout(900);
            $process->disableOutput();
            if ($process->run() !== 0 || ! is_file($file) || ! filesize($file)) {
                throw new RuntimeException('DBバックアップに失敗したため、削除を中止しました。');
            }
            // データがない表も含め、対象のDDLとダンプ末尾を確認してから削除を許可する。
            $missing = array_fill_keys([...self::CLEAR, 'villages', 'village_neighbors', 'terrains'], true);
            $completed = false;
            foreach (new \SplFileObject($file) as $line) {
                if (preg_match('/^CREATE TABLE `([a-z_]+)`/', (string) $line, $matches)) {
                    unset($missing[$matches[1]]);
                }
                if (str_starts_with((string) $line, '-- Dump completed')) {
                    $completed = true;
                }
            }
            if ($missing || ! $completed) {
                throw new RuntimeException('バックアップの対象テーブル・完了を確認できません。');
            }
            $this->info('バックアップ保存先 '.$file);
        } finally {
            umask($mask);
        }
    }
}
