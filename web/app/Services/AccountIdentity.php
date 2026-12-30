<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\User;
use App\Models\UserSocialAccount;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AccountIdentity
{
    public static function normalizeEmail(?string $email): ?string
    {
        $email = strtolower(trim($email ?? ''));
        return $email !== '' && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /** 呼び出し元がメールの所有を確認した後に使用する。空のメールは統合キーにならない。 */
    public function resolveVerifiedEmail(string $email): User
    {
        $email = self::normalizeEmail($email);
        if ($email === null) {
            throw new \InvalidArgumentException('確認済みメールアドレスを指定してください。');
        }
        $existing = User::where('active_email', $email)->lockForUpdate()->first();
        if ($existing) {
            if (! $existing->email_verified_at) {
                $existing->forceFill(['email_verified_at' => now()])->save();
            }
            return $existing;
        }

        return $this->newAccount($email);
    }

    /** SNSや実在するメールに紐付けず、通常の初期通知を同じ取引で作成する。 */
    public function createTestUser(string $name, string $textId): User
    {
        return DB::transaction(fn () => $this->newAccount(null, [
            'name' => $name, 'text_id' => strtolower($textId), 'is_test_user' => true,
        ]), 3);
    }

    private function newAccount(?string $email, array $testProfile = []): User
    {
        $user = new User(['name' => '', 'email' => $email ?? '', 'password' => Str::random(64)]);
        $user->forceFill($testProfile + ['text_id' => null, 'email_verified_at' => $email ? now() : null])->save();
        Notification::create(['user_id' => $user->id, 'notification_type' => Notification::NOTIFICATION_TYPE_WELCOME]);
        return $user;
    }

    public function social(string $provider, string $id, ?string $verifiedEmail): User
    {
        $resolve = function () use ($provider, $id, $verifiedEmail) {
            $link = UserSocialAccount::where('provider', $provider)->where('provider_id', $id)->lockForUpdate()->first();
            if ($link) {
                $owner = User::lockForUpdate()->find($link->user_id);
                if ($owner) {
                    return $owner;
                }
                $link->delete();
            }
            $user = $verifiedEmail === null ? $this->newAccount(null) : $this->resolveVerifiedEmail($verifiedEmail);
            $user->user_social_accounts()->create(['provider' => $provider, 'provider_id' => $id]);
            return $user;
        };
        try {
            return DB::transaction($resolve, 5);
        } catch (UniqueConstraintViolationException) {
            return DB::transaction($resolve, 5);
        }
    }
}
