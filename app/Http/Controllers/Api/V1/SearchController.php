<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Catalog\StorefrontCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Instant search suggestions after two characters: up to 6 products with image and price, by Arabic or English
 * name or SKU, in the visitor's market, with Arabic letters normalized (FR-SF-13..14).
 */
class SearchController extends Controller
{
    public const SUGGESTION_LIMIT = 6;

    public function __invoke(Request $request, StorefrontCatalog $catalog): AnonymousResourceCollection
    {
        $validated = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);

        $products = $catalog->filtered(['q' => $validated['q']])
            ->reorder()
            ->orderByDesc('is_featured')
            ->orderByDesc('published_at')
            ->limit(self::SUGGESTION_LIMIT)
            ->get();

        return $catalog->cards($products);
    }
}
