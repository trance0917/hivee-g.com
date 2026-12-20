<?php

namespace App\Services;

use App\Models\Character;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Format;
use Intervention\Image\ImageManager;
use RuntimeException;

final class UserService
{
    public static function saveSocialAvatar(User $user, string $url, string $provider): void
    {
        $hosts = match ($provider) {
            'google' => ['googleusercontent.com'],
            'twitter-oauth-2' => ['pbs.twimg.com'],
            'line' => ['line-scdn.net', 'line-apps.com'],
            default => [],
        };
        $host = strtolower(parse_url($url, PHP_URL_HOST) ?: '');
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_PORT)
            || ! array_any($hosts, fn ($suffix) => $host === $suffix || str_ends_with($host, '.'.$suffix))) {
            return;
        }
        try {
            $url = match ($provider) {
                'google' => preg_replace('/=s\d+(-c)?$/', '=s400-c', $url),
                'twitter-oauth-2' => str_replace('_normal', '_400x400', $url),
                default => $url,
            };
            $context = stream_context_create(['http' => ['timeout' => 3, 'follow_location' => 0]]);
            $data = file_get_contents($url, false, $context, 0, 4194305);
            if (! $data || strlen($data) > 4194304) {
                return;
            }
            $size = getimagesizefromstring($data);
            if (! $size || $size[0] * $size[1] > 12000000) {
                return;
            }
            self::replaceAvatar($user->id, $data);
        } catch (\Throwable $exception) {
            Log::warning('SNSプロフィール画像を取り込めませんでした。', ['user_id' => $user->id]);
        }
    }

    /** 本人・妖精のどちらも元画像は保存せず、再エンコードしたPNGを新しいファイル名で置く。 */
    public static function replaceAvatar(int $userId, ?string $image, ?int $characterId = null): void
    {
        $disk = Storage::disk('public');
        $directory = $characterId === null ? "users/$userId/" : Character::avatarDirectory($userId, $characterId);
        $filename = null;
        if ($image !== null) {
            $square = ImageManager::usingDriver(Driver::class)->decodeBinary($image)->cover(256, 256);
            $filename = 'avatar-'.Str::uuid().'.png';
            if (! $disk->put($directory.$filename, (string) $square->encodeUsingFormat(Format::PNG), 'public')) {
                throw new RuntimeException('画像を保存できませんでした。');
            }
        }
        try {
            DB::transaction(function () use ($userId, $characterId, $filename, $directory, $disk) {
                $user = User::lockForUpdate()->findOrFail($userId);
                // 所有者とお迎え済みであることを保存時にも検証し、ロック後に読んだ旧画像だけを削除する。
                $target = $characterId === null ? $user : $user->characters()->lockForUpdate()->findOrFail($characterId);
                $old = $target->avatar;
                $target->forceFill(['avatar' => $filename])->save();
                if ($old && basename($old) === $old) {
                    DB::afterCommit(function () use ($disk, $directory, $old) {
                        try {
                            $disk->delete($directory.$old);
                        } catch (\Throwable $exception) {
                            report($exception);
                        }
                    });
                }
            }, 5);
        } catch (\Throwable $exception) {
            if ($filename) {
                $disk->delete($directory.$filename);
            }
            throw $exception;
        }
    }
}
