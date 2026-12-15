<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Listing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ListingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'category' => ['sometimes', 'string', 'max:120'],
            'q' => ['sometimes', 'string', 'max:100'],
        ]);

        $listings = Listing::query()
            ->with([
                'category:id,name,slug',
                'seller:id,name,username',
            ])
            ->where('status', 'available')
            ->where('available_quantity', '>', 0)
            ->whereHas('category', fn ($category) => $category->where('is_active', true))
            ->when($filters['category'] ?? null, fn ($query, $slug) => $query->whereHas(
                'category',
                fn ($category) => $category->where('slug', $slug)->where('is_active', true),
            ))
            ->when($filters['q'] ?? null, fn ($query, $search) => $query->where(
                fn ($listing) => $listing
                    ->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($search).'%'])
                    ->orWhereRaw('LOWER(description) LIKE ?', ['%'.mb_strtolower($search).'%']),
            ))
            ->latest()
            ->limit(100)
            ->get();

        return response()->json(['data' => $listings]);
    }
}
