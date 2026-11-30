<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLES = [
        'cache' => 'LaravelのDBキャッシュ。キーごとに値と期限を保持する。',
        'cache_locks' => 'LaravelのDBキャッシュを使った排他ロック。',
        'characters' => 'ユーザーが所有する妖精。滞在村・得意分野・成長を管理する。',
        'chat_bans' => 'ユーザー単位のチャット送信制限。',
        'chat_messages' => 'ユーザー主体のチャット履歴。種別によって範囲やDM宛先を持つ。',
        'failed_jobs' => 'Laravelキューで失敗として記録されたジョブ。',
        'job_batches' => 'Laravelキューのジョブバッチと進行状況。',
        'jobs' => 'LaravelのDBキューに登録されたジョブ。',
        'migrations' => 'Laravelが適用したマイグレーションの履歴。',
        'notifications' => 'ユーザー宛てのゲーム内通知と既読状態。',
        'password_reset_tokens' => 'Laravelのパスワード再設定トークン。',
        'personal_access_tokens' => 'Laravel Sanctumの個人アクセストークンと権限。',
        'prefectures' => '都道府県マスタ。村の地域分類と管理画面の選択肢に使う。',
        'sessions' => 'LaravelのDBセッション。認証や一時的な画面状態を保持する。',
        'telescope_entries' => 'Laravel Telescopeのリクエスト・ジョブ等の監視記録。',
        'telescope_entries_tags' => 'Telescopeの監視記録に付いたタグ。',
        'telescope_monitoring' => 'Telescopeが監視対象として登録したタグ。',
        'terrains' => '地形種別マスタ。描画色や移動・入村の既定値を保持する。',
        'user_social_accounts' => 'Hiveeのユーザーと外部SNSのログイン識別子の対応。',
        'users' => 'Hiveeのユーザーアカウント。表示名・公開ID・所属村を管理する。',
        'village_neighbors' => '登録済みH3セル間の有向隣接ペア。',
        'villages' => '地図上の登録済みH3セル。地形・入村可否・精霊樹の成長を管理する。',
    ];

    private const COLUMNS = [
        'cache' => [
            'key' => 'キャッシュキー。',
            'value' => 'シリアライズしたキャッシュ値。',
            'expiration' => 'キャッシュの有効期限。Unix時刻の秒。',
        ],
        'cache_locks' => [
            'key' => 'ロックの識別キー。',
            'owner' => 'ロックの所有者を識別するトークン。',
            'expiration' => 'ロックの有効期限。Unix時刻の秒。',
        ],
        'failed_jobs' => [
            'id' => '失敗ジョブの内部ID。',
            'uuid' => 'ジョブを識別するUUID。',
            'connection' => 'ジョブが使用したキュー接続名。',
            'queue' => 'ジョブが登録されたキュー名。',
            'payload' => 'ジョブの実行に使うシリアライズ済みデータ。',
            'exception' => '失敗時の例外情報。',
            'failed_at' => '失敗を記録した日時。',
        ],
        'job_batches' => [
            'id' => 'ジョブバッチの識別子。',
            'name' => 'ジョブバッチの表示名。',
            'total_jobs' => 'バッチに登録したジョブの総数。',
            'pending_jobs' => 'バッチの未完了ジョブ数。',
            'failed_jobs' => 'バッチ内で失敗したジョブ数。',
            'failed_job_ids' => '失敗したジョブの識別子一覧。',
            'options' => 'バッチのシリアライズ済み設定。',
            'cancelled_at' => 'キャンセル日時。Unix時刻の秒。NULLは未キャンセル。',
            'created_at' => 'バッチ作成日時。Unix時刻の秒。',
            'finished_at' => 'バッチ完了日時。Unix時刻の秒。NULLは未完了。',
        ],
        'jobs' => [
            'id' => 'キュー内のジョブID。',
            'queue' => 'ジョブが登録されたキュー名。',
            'payload' => 'ジョブの実行に使うシリアライズ済みデータ。',
            'attempts' => 'ジョブの実行試行回数。',
            'reserved_at' => 'ワーカーが確保した日時。Unix時刻の秒。NULLは未確保。',
            'available_at' => 'ジョブを実行可能になる日時。Unix時刻の秒。',
            'created_at' => 'ジョブの登録日時。Unix時刻の秒。',
        ],
        'migrations' => [
            'id' => 'マイグレーション履歴の内部ID。',
            'migration' => '適用済みのマイグレーション名。拡張子は含まない。',
            'batch' => '同じ実行回に適用されたマイグレーションのバッチ番号。',
        ],
        'notifications' => [
            'user_id' => '通知を受け取るユーザーのID（users.id）。',
            'related_type' => '通知の関連先モデルの種別。関連先がなければNULL。',
            'related_id' => 'related_typeが示すモデルのレコードID。関連先がなければNULL。',
            'created_at' => 'レコード作成日時。',
            'updated_at' => 'レコード更新日時。',
        ],
        'password_reset_tokens' => [
            'email' => 'パスワード再設定を要求したアカウントのメールアドレス。',
            'token' => '再設定トークンのハッシュ。',
            'created_at' => '再設定トークンを発行した日時。',
        ],
        'personal_access_tokens' => [
            'id' => 'アクセストークンの内部ID。',
            'tokenable_type' => 'トークン所有者のモデル種別。',
            'tokenable_id' => 'tokenable_typeが示す所有者のレコードID。',
            'name' => 'アクセストークンを識別する表示名。',
            'token' => 'アクセストークンのSHA-256ハッシュ。',
            'abilities' => 'トークンに付与した操作権限の一覧。',
            'last_used_at' => '最後にトークンを使用した日時。',
            'expires_at' => '個別トークンに設定した有効期限。NULLなら個別期限なし。',
            'created_at' => 'トークンの作成日時。',
            'updated_at' => 'トークンの更新日時。',
        ],
        'prefectures' => [
            'id' => '都道府県マスタの内部ID。',
            'name' => '都道府県名。',
            'view_name' => '都道府県の表示用名称。',
            'furigana' => '都道府県名の読み。',
            'code' => '都道府県を表すコード。',
            'order_sort' => '一覧の並び順。小さい値を先に表示する。',
            'created_at' => 'レコード作成日時。',
            'updated_at' => 'レコード更新日時。',
            'deleted_at' => '論理削除日時。NULLは有効。',
        ],
        'sessions' => [
            'id' => 'DBセッションの識別子。',
            'user_id' => '認証済みユーザーのID。ゲスト等ではNULL。',
            'ip_address' => 'セッションを使用した接続元IPアドレス。',
            'user_agent' => 'セッションを使用したクライアントのUser-Agent。',
            'payload' => 'エンコード済みのセッションデータ。',
            'last_activity' => '最後の活動日時。Unix時刻の秒。',
        ],
        'telescope_entries' => [
            'sequence' => '監視記録の連番。',
            'uuid' => '監視記録のUUID。',
            'batch_id' => '同じ処理で記録されたエントリーをまとめるUUID。',
            'family_hash' => '関連する監視記録をまとめるハッシュ。',
            'should_display_on_index' => 'Telescopeの一覧に表示するかを示すフラグ。',
            'type' => '監視記録の種別。',
            'content' => '種別ごとの監視記録の内容。',
            'created_at' => '監視記録の作成日時。',
        ],
        'telescope_entries_tags' => [
            'entry_uuid' => 'タグが付く監視記録のUUID（telescope_entries.uuid）。',
            'tag' => '監視記録を検索・分類するタグ。',
        ],
        'telescope_monitoring' => [
            'tag' => 'Telescopeで監視対象として指定したタグ。',
        ],
        'terrains' => [
            'code' => '地形種別のキー。villages.terrain_codeが参照する。',
            'name' => '地形の表示名。名前が未設定の村にも表示する。',
            'movement_cost' => '地形の基本移動コスト係数。',
            'can_pass' => '村単位の指定がない場合の通過可否。1で通過可、0で不可。',
            'is_developable' => '村単位の指定がない場合の入村可否。1で入村可、0またはNULLで不可。',
            'default_resources' => '地形の既定資源データを保持するJSON。NULLなら未設定。',
            'color' => '地図のセルに使う地形色。#RRGGBB形式。',
            'sort_order' => '地形一覧の並び順。小さい値を先に表示する。',
            'created_at' => 'レコード作成日時。',
            'updated_at' => 'レコード更新日時。',
        ],
        'user_social_accounts' => [
            'id' => 'SNS連携レコードの内部ID。',
            'user_id' => '連携先のHiveeユーザーID（users.id）。',
            'created_at' => 'SNS連携を登録した日時。',
            'updated_at' => 'SNS連携を更新した日時。',
        ],
        'users' => [
            'id' => 'ユーザーの内部ID。各テーブルの所有者や送受信者の参照に使う。',
            'name' => 'ゲーム内の表示名。新規SNS登録で未設定の間は空文字。',
            'email' => 'アカウントのメールアドレス。SNSから取得できない場合は空文字。',
            'email_verified_at' => 'メールアドレスの確認日時。NULLは未確認。',
            'password' => '認証用パスワードのハッシュ。',
            'remember_token' => 'Laravelのログイン状態保持用トークン。',
            'created_at' => 'アカウント作成日時。',
            'updated_at' => 'アカウント更新日時。',
        ],
        'village_neighbors' => [
            'id' => '隣接関係レコードの内部ID。',
            'hex_id' => '隣接判定の起点となるセルのH3 ID（villages.hex_id）。',
            'neighbor_hex_id' => '起点に隣接するセルのH3 ID（villages.hex_id）。',
        ],
        'villages' => [
            'id' => '村の内部ID。ユーザーの所属村と妖精の滞在村が参照する。',
            'hex_id' => 'セルを一意に識別するH3 ID。地図では解像度8を使用する。',
            'name' => '村の表示名。NULLなら地形名を表示する。',
            'terrain_code' => '村の地形種別（terrains.code）。',
            'level' => '精霊樹の現在レベル。地図上の成長段階の判定に使う。',
            'exp' => '精霊樹の累計経験値。レベル判定とゲージの計算に使う。',
            'can_pass' => 'セル単位の通過可否。NULLならterrains.can_passに従う。',
            'is_developable' => 'セル単位の入村可否。NULLならterrains.is_developableに従う。実効値が真なら精霊樹を表示する。',
            'latitude' => 'H3セル中心の緯度。十進度。',
            'longitude' => 'H3セル中心の経度。十進度。',
            'prefecture_id' => 'セルの地域分類に使う都道府県ID（prefectures.id）。',
            'created_at' => '村の登録日時。',
            'updated_at' => '村の更新日時。',
        ],
    ];

    public function up(): void
    {
        $this->updateComments();
    }

    public function down(): void
    {
        $this->updateComments(rollback: true);
    }

    private function updateComments(bool $rollback = false): void
    {
        $connection = DB::connection($this->getConnection());
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return; // SQLiteには永続化されるテーブル・カラムコメントがない。
        }

        $schema = $connection->getSchemaBuilder();
        $pdo = $connection->getPdo();
        $tables = array_column($schema->getTables($connection->getDatabaseName()), 'comment', 'name');

        foreach (self::TABLES as $table => $comment) {
            $physicalName = $connection->getTablePrefix().$table;
            if (! array_key_exists($physicalName, $tables)) {
                continue;
            }

            $identifier = $connection->getQueryGrammar()->wrapTable($table);
            $clauses = [];
            if (($tables[$physicalName] ?? '') === ($rollback ? $comment : '')) {
                $clauses[] = 'COMMENT = '.$pdo->quote($rollback ? '' : $comment);
            }

            $comments = self::COLUMNS[$table] ?? [];
            if ($comments !== []) {
                $columns = array_column($schema->getColumns($table), 'comment', 'name');
                $ddl = $pdo->query("SHOW CREATE TABLE {$identifier}")->fetchColumn(1);
                foreach ($comments as $column => $description) {
                    if (! array_key_exists($column, $columns) || ($columns[$column] ?? '') !== ($rollback ? $description : '')) {
                        continue;
                    }

                    // MODIFYには列全体の定義が必要。実DBの定義を使い、型・照合順序・既定値を維持する。
                    if (! preg_match('/^\s*`'.preg_quote($column, '/').'` .+$/m', $ddl, $match)) {
                        throw new RuntimeException("{$table}.{$column} の列定義を取得できませんでした。");
                    }
                    $definition = rtrim(trim($match[0]), ',');
                    $clause = ' COMMENT '.$pdo->quote($description);
                    if ($rollback) {
                        $definition = str_replace($clause, '', $definition, $removed);
                        if ($removed !== 1) {
                            throw new RuntimeException("{$table}.{$column} のコメントを識別できませんでした。");
                        }
                    } else {
                        // MariaDBではJSONの妥当性などを列の末尾にCHECKで出力することがある。
                        $parts = preg_split('/(?= CHECK\s*\()/i', $definition, 2);
                        $definition = $parts[0].$clause.($parts[1] ?? '');
                    }
                    $clauses[] = 'MODIFY COLUMN '.$definition;
                }
            }

            if ($clauses !== []) {
                $connection->statement("ALTER TABLE {$identifier} ".implode(', ', $clauses));
            }
        }
    }
};
