<?php

namespace App\Console\Commands;

use App\Enums\ChatMessageType;
use App\Events\ChatRoomsChanged;
use App\Models\Notification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class ResetTestVillages extends Command
{
    protected $signature = 'villages:reset-test
        {--apply : バックアップ取得・保守開始後に旧村の初期化を実行}
        {--database= : 初期化する接続先の確認用DB名（接続先自体は変更しない）}';

    protected $description = 'ローカルの旧テスト村を7マス制に向けて初期化する。既定は対象件数の確認のみ';

    public function handle(): int
    {
        // 通常のマイグレーションや本番環境では、既存村の初期化を行わない。
        if (! app()->environment('local', 'testing')) {
            $this->error('ローカル・テスト環境専用です。');

            return self::FAILURE;
        }

        try {
            $apply = (bool) $this->option('apply');
            $connection = DB::connection();
            // 読み取り用レプリカや --database で接続先を切り替えず、実際の書き込み先と照合する。
            $database = match ($connection->getDriverName()) {
                'mysql', 'mariadb' => $connection->selectOne('SELECT DATABASE() AS db_name', [], false)->db_name,
                'sqlite' => $connection->getDatabaseName(),
                default => null,
            };
            if (! $database || (($apply || $this->option('database') !== null) && $database !== $this->option('database'))) {
                $this->error('接続先を確認できません。適用時は --database に実際のDB名を指定してください。');

                return self::FAILURE;
            }
            $this->info('対象DB '.$database.($apply ? '（適用）' : '（確認のみ）'));
            $memoryTest = app()->environment('testing') && $connection->getDriverName() === 'sqlite' && $database === ':memory:';
            if ($apply && ! $memoryTest && ! app()->isDownForMaintenance()) {
                $this->error('バックアップを取得し、スケジューラーを停止して php artisan down で保守を開始してください。');

                return self::FAILURE;
            }

            $result = $connection->transaction(fn () => $this->resetLegacyVillages($apply));
            // 全件のコミットに成功して初めて、再選択できることを案内する。
            if ($apply && $result === self::SUCCESS) {
                $this->info('旧テスト村を初期化しました。次回のワールド表示で所属村を選び直せます。');
            }

            return $result;
        } catch (Throwable $error) {
            $this->error('旧村の初期化に失敗しました。7マス制のマイグレーションと接続先を確認してください。');
            report($error);

            return self::FAILURE;
        }
    }

    private function resetLegacyVillages(bool $apply): int
    {
        // 保守開始前のリクエストや別プロセスの実行にも備え、初回入村と同じくユーザーから順にロックする。
        $memberships = DB::table('users')->whereNotNull('village_id')->orderBy('id')
            ->when($apply, fn ($query) => $query->lockForUpdate())->pluck('village_id', 'id')->all();
        $land = DB::table('villages')->whereNotNull('center_village_id')->orWhereNotNull('founded_at')
            ->orderBy('id')->when($apply, fn ($query) => $query->lockForUpdate())
            ->get(['id', 'center_village_id', 'founded_at']);
        // 旧村だけが対象。無人になった新村も保護し、初期化済みなら二度目は実行できない。
        if ($land->contains(fn ($cell) => $cell->founded_at !== null || (int) $cell->center_village_id !== (int) $cell->id)) {
            $this->error('7マス制の開村済みの村または周囲の土地があるため初期化できません。');

            return self::FAILURE;
        }
        if ($land->isEmpty()) {
            $this->error('対象となる旧村がありません。');

            return self::FAILURE;
        }
        // 取り置き中の品や帰還先・報酬を守る。出発待ちの合同遠征も完了か取消を待つ。
        $busy = DB::table('characters')->whereNotNull('destination_village_id')->orWhereNotNull('arrives_at')
            ->orWhereNotNull('harvest_expedition_id')->orWhereNotNull('boss_sortie_id')
            ->when($apply, fn ($query) => $query->lockForUpdate())->exists();
        if ($busy || DB::table('harvest_expeditions')->whereNotIn('state', ['done', 'cancelled'])->exists()
            || DB::table('boss_sorties')->whereNull('settled_at')->exists()) {
            $this->error('移動・遠征・討伐中の妖精がいます。帰着または取消後に再確認してください。');

            return self::FAILURE;
        }

        // H3セル・隣接関係・地形設定・独自品の在庫・個人の理解度や完了した遠征履歴は残す。
        $ids = $land->pluck('id')->all();
        $owners = array_keys(array_intersect($memberships, $ids));
        $progress = [
            '精霊樹の履歴' => DB::table('spirit_tree_events')->whereIntegerInRaw('village_id', $ids),
            '奉納の進捗' => DB::table('spirit_tree_progress')->whereIntegerInRaw('village_id', $ids),
            '村の理解度' => DB::table('village_hunting_masteries')->whereIntegerInRaw('home_id', $ids),
            '村への貢献' => DB::table('village_mastery_contributions')->whereIntegerInRaw('home_id', $ids),
        ];
        // 交流広場も旧村に紐付くため、同じ中心での再開村に持ち越さない。
        $chat = DB::table('chat_messages')->whereIn('type', [ChatMessageType::VillageMember, ChatMessageType::Plaza])
            ->whereIntegerInRaw('target_id', $ids)->whereNull('deleted_at');
        $mail = DB::table('notifications')->whereIn('notification_type', [Notification::TYPE_VILLAGE_NAME, Notification::TYPE_VILLAGE_LEVEL])
            ->whereIntegerInRaw('related_id', $ids)->whereNotNull('mail_due_at');
        $this->line('旧村 '.count($ids).' 件、所属を解除するユーザー '.count($owners).' 人');
        foreach ($progress as $label => $query) {
            $this->line($label.'を削除 '.$query->count().' 件');
        }
        $this->line('旧村のチャットを非表示 '.$chat->count().' 件、村の通知メールを停止 '.$mail->count().' 件');
        if (! $apply) {
            $this->warn('変更はありません。適用前にDBをバックアップし、スケジューラーを停止して保守を開始してください。');

            return self::SUCCESS;
        }

        foreach ($progress as $query) {
            $query->delete();
        }
        // 同じH3セルに別の村ができても旧村の会話を表示しない。通常・全体・個人の発言は変更しない。
        $chat->update(['deleted_at' => now()]);
        $mail->update(['mail_due_at' => null]);
        // 妖精の滞在村IDは非NULLの外部キー。初回入村時に再配置するまで旧セルを保持する。
        DB::table('characters')->whereIntegerInRaw('user_id', $owners)->update(['stationed_at' => null]);
        DB::table('users')->whereIntegerInRaw('id', $owners)->update([
            'village_id' => null, 'village_joined_at' => null, 'village_naming_pending' => false,
            'village_transfer_available_at' => null, 'village_transfer_token' => null,
            // 再入村で旧移籍の経路を復元しない。
            'village_journey' => null,
        ]);
        $updated = DB::table('villages')->whereIntegerInRaw('id', $ids)->whereColumn('center_village_id', 'id')
            ->whereNull('founded_at')->update([
                // 初期化したマスの廃村予定も解除する。
                'center_village_id' => null, 'mayor_user_id' => null, 'has_had_residents' => false, 'disbands_at' => null,
                'name' => null, 'name_changed_at' => null, 'flag_filename' => null, 'level' => 1, 'exp' => 0,
                // 初期化した旧村の募集文も未設定へ戻す。
                'recruitment_message' => null, 'recruitment_updated_at' => null,
                // 以前の村民向けの方針も初期化する。
                'policy_message' => null, 'policy_updated_at' => null,
            ]);
        if ($updated !== count($ids)) {
            throw new RuntimeException('旧村の件数が変わりました。');
        }
        // 試行表示では発火せず、所属解除の確定後に開いたままのチャットも更新する。
        ChatRoomsChanged::notify(...$owners);

        return self::SUCCESS;
    }
}
