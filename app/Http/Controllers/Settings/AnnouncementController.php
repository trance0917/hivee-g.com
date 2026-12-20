<?php

namespace App\Http\Controllers\Settings;

use App\Models\Announcement;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class AnnouncementController
{
    public function index()
    {
        // 下書きや予約も編集したものから探せるよう、管理一覧は更新順。
        $posts = Announcement::orderByDesc('updated_at')->orderByDesc('id')
            ->paginate(20, ['id', 'title', 'category', 'published_at']);

        return view('settings.announcements.index', compact('posts') + ['categories' => Announcement::CATEGORIES]);
    }

    public function create()
    {
        return $this->edit(new Announcement);
    }

    public function edit(Announcement $announcement)
    {
        return view('settings.announcements.form', ['post' => $announcement, 'categories' => Announcement::CATEGORIES]);
    }

    public function store(Request $request)
    {
        return $this->update($request, new Announcement);
    }

    public function update(Request $request, Announcement $announcement)
    {
        $data = $request->validate([
            'title' => 'required|string|max:100',
            'body' => 'required|string|max:5000',
            'category' => ['required', 'string', Rule::in(array_keys(Announcement::CATEGORIES))],
            'action' => 'required|in:draft,publish',
            'published_at' => 'exclude_if:action,draft|nullable|date_format:Y-m-d\TH:i|after_or_equal:1000-01-01',
        ], [
            'title.required' => 'タイトルを入力してください。',
            'title.max' => 'タイトルは100文字以内で入力してください。',
            'body.required' => '本文を入力してください。',
            'body.max' => '本文は5,000文字以内で入力してください。',
            'category.in' => '種類を選んでください。',
            'action.in' => '保存方法を選んでください。',
            'published_at.*' => '正しい公開日時を指定してください。',
        ]);

        // 編集フォームは分単位。本文だけを直したときには元の秒と掲載順を維持する。
        $publishedAt = $data['published_at'] ?? now();
        if ($announcement->published_at?->format('Y-m-d\TH:i') === $publishedAt) {
            $publishedAt = $announcement->published_at;
        }

        // 日時を入力していても、明示的に公開を選んだときだけ公開対象にする。
        $announcement->fill([
            'title' => $data['title'], 'body' => $data['body'], 'category' => $data['category'],
            'published_at' => $data['action'] === 'publish' ? $publishedAt : null,
        ])->save();

        return redirect()->route('settings.announcements.index')
            ->with('message', '「'.$announcement->title.'」を保存しました（'.$announcement->status().'）。');
    }
}
