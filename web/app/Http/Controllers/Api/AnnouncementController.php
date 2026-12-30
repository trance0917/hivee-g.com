<?php

namespace App\Http\Controllers\Api;

use App\Models\Announcement;
use Illuminate\Http\Request;

final class AnnouncementController
{
    public function __invoke(Request $request)
    {
        $request->validate(['page' => 'sometimes|integer|min:1|max:1000000']);
        // 公開前の記事は本文・件数とも返さない。日時が重なる場合も新しいIDを優先する。
        $page = Announcement::where('published_at', '<=', now())
            ->orderByDesc('published_at')->orderByDesc('id')
            ->simplePaginate(5, ['id', 'category', 'title', 'body', 'published_at']);

        return response()->json([
            'items' => $page->getCollection()->map(fn (Announcement $post) => [
                'id' => $post->id, 'category' => Announcement::CATEGORIES[$post->category],
                'title' => $post->title, 'body' => $post->body,
                'published_at' => $post->published_at->toIso8601String(),
            ]),
            'has_more' => $page->hasMorePages(),
        ])->header('Cache-Control', 'no-store');
    }
}
