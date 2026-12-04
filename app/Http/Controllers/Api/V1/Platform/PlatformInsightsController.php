<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Controller;
use App\Models\Restaurant;
use App\Support\Platform\PlatformInsights;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * Read-only cross-tenant metrics for the platform admin dashboard. Gated by
 * the restaurant-view platform permission: the figures are a roll-up of what
 * that permission already lets the admin see restaurant by restaurant.
 */
class PlatformInsightsController extends Controller
{
    public function __construct(private readonly PlatformInsights $insights) {}

    #[OA\Get(
        path: '/api/v1/platform/overview',
        operationId: 'platformOverview',
        summary: 'Platform-wide totals, live numbers, 14-day order series and restaurants needing attention',
        security: [['sessionCookie' => []]],
        tags: ['Platform Admin'],
        responses: [
            new OA\Response(response: 200, description: 'The platform overview'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Platform administrator access required'),
        ]
    )]
    public function overview(): JsonResponse
    {
        $this->authorize('platform.restaurants.view');

        return response()->json(['data' => $this->insights->overview()]);
    }

    #[OA\Get(
        path: '/api/v1/platform/restaurants/{restaurant}/insights',
        operationId: 'platformRestaurantInsights',
        summary: 'One restaurant in depth: owner, full roster with shifts and last session activity, 14-day orders',
        security: [['sessionCookie' => []]],
        tags: ['Platform Admin'],
        parameters: [
            new OA\Parameter(name: 'restaurant', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The restaurant detail'),
            new OA\Response(response: 401, description: 'Unauthenticated'),
            new OA\Response(response: 403, description: 'Platform administrator access required'),
            new OA\Response(response: 404, description: 'Restaurant not found'),
        ]
    )]
    public function restaurant(int $restaurant): JsonResponse
    {
        $this->authorize('platform.restaurants.view');

        return response()->json(['data' => $this->insights->detail(Restaurant::query()->findOrFail($restaurant))]);
    }
}
