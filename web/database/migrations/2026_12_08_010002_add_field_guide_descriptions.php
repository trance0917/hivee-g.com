<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private function descriptions(): array
    {
        return json_decode(file_get_contents(database_path('data/2026_12_08_harvest_descriptions.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public function up(): void
    {
        DB::transaction(function () {
            foreach ($this->descriptions() as $code => $description) {
                DB::table('items')->where('code', $code)->whereNull('description')->update(['description' => $description]);
            }
        });
    }

    public function down(): void
    {
        // 運営が編集した説明と初期の編集内容を区別できないため、登録した本文は保持する。
    }
};
