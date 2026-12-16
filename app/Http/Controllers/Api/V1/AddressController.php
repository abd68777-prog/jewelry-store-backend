<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SaveAddressRequest;
use App\Http\Resources\AddressResource;
use App\Models\Address;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * The customer's saved addresses, with one default per market (FR-ACC-04, FR-CHK-01).
 */
class AddressController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $addresses = $request->user()->addresses()
            ->with(['market', 'region'])
            ->when($request->query('market'), fn ($query, string $market) => $query->whereRelation('market', 'code', strtoupper($market)))
            ->orderByDesc('is_default')
            ->latest('id')
            ->get();

        return AddressResource::collection($addresses);
    }

    public function store(SaveAddressRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $address = DB::transaction(function () use ($request, $user): Address {
            $address = new Address($request->addressAttributes());
            $address->user()->associate($user);
            $address->market_id = $request->addressAttributes()['market_id'];
            $address->save();

            $isFirstInMarket = ! $user->addresses()->where('market_id', $address->market_id)->whereKeyNot($address->id)->exists();
            $this->applyDefault($address, $request->boolean('is_default') || $isFirstInMarket);

            return $address;
        });

        return (new AddressResource($address->load(['market', 'region'])))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(SaveAddressRequest $request, Address $address): AddressResource
    {
        $this->authorizeOwner($request, $address);

        DB::transaction(function () use ($request, $address): void {
            $attributes = $request->addressAttributes($address);
            $previousMarketId = $address->market_id;
            $wasDefault = $address->is_default;
            $address->forceFill(array_intersect_key($attributes, array_flip(['market_id'])))->fill($attributes)->save();

            if ($address->market_id !== $previousMarketId) {
                $isFirstInMarket = ! Address::query()
                    ->where('user_id', $address->user_id)
                    ->where('market_id', $address->market_id)
                    ->whereKeyNot($address->id)
                    ->exists();
                $this->applyDefault($address, $request->boolean('is_default') || $isFirstInMarket);

                if ($wasDefault) {
                    $this->promoteLatest($address->user_id, $previousMarketId);
                }
            } elseif ($request->has('is_default')) {
                $this->applyDefault($address, $request->boolean('is_default'));
            }
        });

        return new AddressResource($address->refresh()->load(['market', 'region']));
    }

    public function destroy(Request $request, Address $address): Response
    {
        $this->authorizeOwner($request, $address);

        DB::transaction(function () use ($address): void {
            $address->delete();

            if ($address->is_default) {
                $this->promoteLatest($address->user_id, $address->market_id);
            }
        });

        return response()->noContent();
    }

    private function applyDefault(Address $address, bool $isDefault): void
    {
        if ($isDefault) {
            Address::query()
                ->where('user_id', $address->user_id)
                ->where('market_id', $address->market_id)
                ->whereKeyNot($address->id)
                ->update(['is_default' => false]);
        }

        $address->update(['is_default' => $isDefault]);
    }

    /**
     * Make the newest address left in a market its default, after the previous default was deleted or moved.
     */
    private function promoteLatest(int $userId, int $marketId): void
    {
        Address::query()
            ->where('user_id', $userId)
            ->where('market_id', $marketId)
            ->latest('id')
            ->first()
            ?->update(['is_default' => true]);
    }

    private function authorizeOwner(Request $request, Address $address): void
    {
        abort_unless($address->user_id === $request->user()->id, 404);
    }
}
