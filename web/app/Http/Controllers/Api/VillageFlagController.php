<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use App\Models\Village;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Format;
use Intervention\Image\ImageManager;
use RuntimeException;

final class VillageFlagController
{
    public function __invoke(Request $request, Village $village): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->village_id === $village->id, 403, '所属村の村旗だけを設定できます。');
        $remove = $request->isMethod('delete');
        $input = $request->validate([
            'version' => ['present', 'nullable', 'string', 'max:100'],
            'flag' => $remove ? ['prohibited'] : ['bail', 'required', 'file', 'max:1024', 'mimetypes:image/png', 'dimensions:width=256,height=256'],
        ]);
        $filename = null;
        $dir = 'villages/'.$village->id.'/';
        $disk = Storage::disk('public');
        if (! $remove) {
            $image = ImageManager::usingDriver(Driver::class)->decodeBinary($request->file('flag')->get());
            $filename = Str::uuid().'.png';
            if (! $disk->put($dir.$filename, (string) $image->encodeUsingFormat(Format::PNG), 'public')) {
                throw new RuntimeException('村旗を保存できませんでした。');
            }
        }

        try {
            $target = DB::transaction(function () use ($user, $village, $input, $filename, $dir, $disk) {
                $resident = User::lockForUpdate()->findOrFail($user->id);
                abort_unless($resident->village_id === $village->id, 403, '所属村が変わりました。');
                $target = Village::lockForUpdate()->findOrFail($village->id);
                $old = $target->flag_filename;
                abort_if($old !== $input['version'], 409, '村旗が更新されました。最新の画像を確認してください。');
                $target->flag_filename = $filename;
                $target->save();
                if ($old && basename($old) === $old) {
                    DB::afterCommit(function () use ($disk, $dir, $old) {
                        try {
                            $disk->delete($dir.$old);
                        } catch (\Throwable $exception) {
                            report($exception);
                        }
                    });
                }
                return $target;
            }, 3);
        } catch (\Throwable $exception) {
            if ($filename !== null) {
                $disk->delete($dir.$filename);
            }
            throw $exception;
        }
        return response()->json(['flag_url' => $target->flagUrl(), 'flag_version' => $filename])->header('Cache-Control', 'private, no-store');
    }
}
