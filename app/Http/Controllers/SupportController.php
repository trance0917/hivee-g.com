<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class SupportController
{
    public const CATEGORIES = ['account' => 'ログイン・アカウント', 'payment' => 'コイン・購入', 'game' => 'ゲームの不具合', 'other' => 'その他'];

    public function store(Request $request)
    {
        // ログインできない人も連絡できる。入力した取引番号だけで購入者本人とみなさない。
        $data = $request->validate(['category' => ['required', Rule::in(array_keys(self::CATEGORIES))],
            'email' => 'required|email:rfc|max:254', 'reference' => 'nullable|string|max:100', 'body' => 'required|string|max:3000']);
        $id = DB::table('support_requests')->insertGetId($data + [
            'user_id' => $request->user()?->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return redirect('/contact')->with('ticket', $id);
    }
}
