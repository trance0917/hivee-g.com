<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\HarvestCollection;
use Illuminate\Http\Request;

final class HarvestCollectionController extends Controller
{
    public function __invoke(Request $request)
    {
        $owner = $request->user()->id;
        return response()->json(['terrain' => HarvestCollection::terrainSlots($owner), 'village' => HarvestCollection::villageItems($owner)])
            ->header('Cache-Control', 'private, no-store');
    }
}
