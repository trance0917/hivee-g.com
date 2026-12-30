<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ChatMessageUserDeletionTest extends TestCase
{
    public function test_deleting_a_user_removes_their_messages_and_received_dms(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
        });
        Schema::create('chat_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('recipient_user_id')->nullable()->constrained('users')->nullOnDelete();
        });

        $migration = require database_path('migrations/2026_11_29_000002_cascade_user_deletion_to_chat_messages.php');
        $migration->up();

        DB::table('users')->insert([['id' => 1], ['id' => 2], ['id' => 3]]);
        DB::table('chat_messages')->insert([
            ['id' => 1, 'user_id' => 1, 'recipient_user_id' => null],
            ['id' => 2, 'user_id' => 2, 'recipient_user_id' => 1],
            ['id' => 3, 'user_id' => 2, 'recipient_user_id' => 3],
        ]);

        DB::table('users')->where('id', 1)->delete();

        $this->assertSame([3], DB::table('chat_messages')->pluck('id')->all());
    }
}
