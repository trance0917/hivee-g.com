<?php

use App\Services\VillageTravelRoutes;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('characters', 'travel_path')) {
            Schema::table('characters', function (Blueprint $table): void {
                $table->json('travel_path')->nullable()->comment('出発から到着まで順に並べたH3セルID。駐屯中はNULL');
            });
        }

        // 導入時にすでに移動中の妖精にも、現在の通行設定で復元できる経路を付ける。
        $trips = DB::table('characters')->whereNotNull('destination_village_id')->whereNull('travel_path')
            ->where('arrives_at', '>', now())->get(['id', 'village_id', 'destination_village_id', 'arrives_at']);
        foreach ($trips->groupBy('destination_village_id') as $destination => $group) {
            $routes = app(VillageTravelRoutes::class)->toDestination((int) $destination, $group->pluck('village_id')->unique()->all());
            foreach ($group as $trip) {
                $path = $routes[$trip->village_id]['path'] ?? null;
                if ($path !== null) {
                    DB::table('characters')->where('id', $trip->id)->where('destination_village_id', $destination)
                        ->where('arrives_at', $trip->arrives_at)->whereNull('travel_path')
                        ->update(['travel_path' => json_encode($path, JSON_THROW_ON_ERROR)]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('characters', fn (Blueprint $table) => $table->dropColumn('travel_path'));
    }
};
