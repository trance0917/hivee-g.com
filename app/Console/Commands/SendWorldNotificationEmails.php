<?php

namespace App\Console\Commands;

use App\Mails\WorldNotificationMail;
use App\Models\ChatMessage;
use App\Models\Notification;
use App\Models\User;
use App\Services\ChatMutes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class SendWorldNotificationEmails extends Command
{
    protected $signature = 'world:send-notification-emails';
    protected $description = '配信時刻を迎えたお知らせと未読の個人チャットをメールで届ける';

    public function handle(): void
    {
        foreach ([ChatMessage::class, Notification::class] as $model) {
            $model::where('mail_due_at', '<=', now())->select('id')->chunkById(100, function ($rows) use ($model) {
                foreach ($rows as $row) {
                    try {
                        DB::transaction(function () use ($model, $row) {
                            // 並行起動や既読更新の際は行ロック取得後の状態で配信を決める。
                            $source = $model::where('mail_due_at', '<=', now())->lockForUpdate()->find($row->id);
                            if (! $source) {
                                return;
                            }
                            $direct = $source instanceof ChatMessage;
                            $recipient = User::find($direct ? $source->recipient_user_id : $source->user_id);
                            $key = $direct ? 'email_direct' : $source->mailPreferenceKey();
                            // 予約後のミュートも配信時に確認する。見送った未読メールは再予約しない。
                            if ($key && $recipient?->acceptsWorldMail($key)
                                && ($direct ? $source->recipient_read_at === null : $source->needsMail())
                                && (! $direct || ! ChatMutes::pair($recipient->id, $source->user_id)->exists())) {
                                $mail = $direct
                                    ? new WorldNotificationMail('未読の個人チャットがあります', '個人チャットが届いています。ワールドのチャット欄でご確認ください。')
                                    : new WorldNotificationMail($source->notification_type === Notification::TYPE_HARVEST_RETURN
                                        ? '妖精が収穫から帰着しました' : 'お知らせが届きました', $source->formatted_message);
                                Mail::to($recipient->email)->send($mail);
                            }
                            $source->newQuery()->whereKey($row->id)->toBase()->update(['mail_due_at' => null]);
                        });
                    } catch (Throwable $error) {
                        report($error);
                        $model::whereKey($row->id)->where('mail_due_at', '<=', now())
                            ->toBase()->update(['mail_due_at' => now()->addMinutes(5)]);
                    }
                }
            });
        }
    }
}
