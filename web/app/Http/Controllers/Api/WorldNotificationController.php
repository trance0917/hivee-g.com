<?php

namespace App\Http\Controllers\Api;

use App\Models\Notification;
use Illuminate\Http\Request;

final class WorldNotificationController
{
    public function unread(Request $request): array
    {
        return ['unread_count' => Notification::where('user_id', $request->user()->id)->whereNull('read_at')->count()];
    }

    public function index(Request $request): array
    {
        $data = $request->validate(['before' => ['sometimes', 'integer', 'min:1']]);
        $rows = Notification::where('user_id', $request->user()->id)
            ->when(isset($data['before']), fn ($q) => $q->where('id', '<', $data['before']))
            ->orderByDesc('id')->limit(31)->get();

        return ['notices' => $rows->take(30)->map(fn ($notice) => $notice->worldPayload())->values(),
            'has_more' => $rows->count() > 30];
    }

    public function read(Request $request): array
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:30'], 'ids.*' => ['integer', 'distinct', 'min:1']]);
        Notification::where('user_id', $request->user()->id)->whereIntegerInRaw('id', $data['ids'])
            ->whereNull('read_at')->update(['read_at' => now()]);

        return $this->unread($request);
    }

    public function readAll(Request $request): array
    {
        $readAt = now();
        Notification::where('user_id', $request->user()->id)->whereNull('read_at')
            ->update(['read_at' => $readAt]);

        return ['read_at' => $readAt->toIso8601String()] + $this->unread($request);
    }
}
