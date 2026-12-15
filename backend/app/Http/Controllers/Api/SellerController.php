<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Listing;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class SellerController extends Controller
{
    public function activate(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $sellerRole = Role::query()->where('slug', 'seller')->firstOrFail();
        $user->roles()->syncWithoutDetaching([$sellerRole->getKey()]);

        return response()->json(['message' => 'Seller access enabled.'], 200);
    }

    public function listings(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'data' => Listing::query()
                ->with(['category:id,name,slug', 'seller:id,name,username'])
                ->where('seller_id', $user->getKey())
                ->latest()
                ->get(),
        ]);
    }

    public function deactivateListing(Request $request, int $listing): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $listing = DB::transaction(function () use ($listing, $user): Listing {
            $ownedListing = Listing::query()->lockForUpdate()->findOrFail($listing);
            abort_unless($ownedListing->seller_id === $user->getKey(), 404);

            if ($ownedListing->status === 'sold') {
                abort(409, 'Sold listings are already unavailable.');
            }

            $ownedListing->update(['status' => 'inactive']);

            return $ownedListing->refresh();
        });

        return response()->json([
            'message' => 'Listing removed from the marketplace.',
            'data' => $listing,
        ]);
    }

    public function createListing(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'name' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:5000'],
            'price' => ['required', 'numeric', 'gt:0', 'max:99999999.99'],
            'available_quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'item_condition' => ['required', 'in:new,like_new,good,fair,poor'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=4096,max_height=4096'],
        ]);

        $category = Category::query()
            ->whereKey($validated['category_id'])
            ->where('is_active', true)
            ->firstOrFail();

        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $image = $validated['image'] ?? null;
        unset($validated['image']);
        $imagePath = $image instanceof UploadedFile ? $image->store('listings', 'public') : null;

        if ($image instanceof UploadedFile && ! is_string($imagePath)) {
            return response()->json([
                'message' => 'The listing image could not be saved. Please try again.',
            ], 500);
        }

        try {
            $listing = DB::transaction(fn (): Listing => Listing::query()->create([
                ...$validated,
                'seller_id' => $user->getKey(),
                'category_id' => $category->getKey(),
                'image_path' => $imagePath,
                'status' => 'available',
            ]));
        } catch (Throwable $exception) {
            if (is_string($imagePath)) {
                Storage::disk('public')->delete($imagePath);
            }

            throw $exception;
        }

        return response()->json([
            'message' => 'Listing published.',
            'data' => $listing->load([
                'category:id,name,slug',
                'seller:id,name,username',
            ]),
        ], 201);
    }
}
