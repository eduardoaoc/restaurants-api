<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\SetupWizard\ApplySetupWizardAction;
use App\Actions\SetupWizard\CompleteSetupWizardAction;
use App\Actions\SetupWizard\SaveSetupWizardDraftAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SetupWizard\ApplySetupWizardRequest;
use App\Http\Requests\Api\V1\SetupWizard\UpdateSetupWizardRequest;
use App\Models\Organization;
use App\Models\Restaurant;
use App\Models\RestaurantSetupWizard;
use App\Models\User;
use App\Support\Restaurants\RestaurantScope;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * The owner's first-time setup assistant. Every endpoint is gated by RestaurantPolicy::manageFloorPlan (zones, tables and
 * the 3D layout it creates) after the organization/restaurant scope (404 outside it). Team invitations are NOT here:
 * the assistant reuses the existing /staff/invitations endpoints, which carry their own permission (manage_users).
 */
class SetupWizardController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly SaveSetupWizardDraftAction $saveDraft,
        private readonly ApplySetupWizardAction $applyPlan,
        private readonly CompleteSetupWizardAction $completeWizard,
    ) {}

    #[OA\Get(
        path: '/api/v1/restaurants/{restaurant}/setup-wizard',
        operationId: 'setupWizardShow',
        summary: "Get the restaurant's first-time setup state: draft answers, status and what already exists",
        security: [['sessionCookie' => []]],
        tags: ['Setup Wizard'],
        parameters: [new OA\Parameter(name: 'restaurant', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: '{wizard: {status, step, revision, answers, applied_result, applied_at, completed_at}, existing: {zones, tables, layout_tables, layout_revision}}')]
    )]
    public function show(Request $request, int $restaurant): JsonResponse
    {
        $restaurantModel = $this->resolve($request->user(), $restaurant);
        $this->authorize('manageFloorPlan', $restaurantModel);

        return response()->json(['data' => $this->payload($restaurantModel)]);
    }

    #[OA\Put(
        path: '/api/v1/restaurants/{restaurant}/setup-wizard',
        operationId: 'setupWizardSaveDraft',
        summary: 'Save the draft answers and step (creates nothing operational)',
        security: [['sessionCookie' => []]],
        tags: ['Setup Wizard'],
        parameters: [new OA\Parameter(name: 'restaurant', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(description: '{expected_revision, step, answers: {spaces: {interior, terrace: {enabled, name}}, groups: [{space, count, seats}], staff: [{key, role, name, email, invitation_id}]}}')),
        responses: [new OA\Response(response: 200, description: 'Saved'), new OA\Response(response: 409, description: 'SETUP_WIZARD_REVISION_CONFLICT / SETUP_WIZARD_ALREADY_APPLIED')]
    )]
    public function update(UpdateSetupWizardRequest $request, int $restaurant): JsonResponse
    {
        $restaurantModel = $this->resolve($request->user(), $restaurant);
        $this->authorize('manageFloorPlan', $restaurantModel);

        $this->saveDraft->execute($restaurantModel, $request->user(), $request->validated());

        return response()->json(['message' => 'Setup draft saved.', 'data' => $this->payload($restaurantModel)]);
    }

    #[OA\Post(
        path: '/api/v1/restaurants/{restaurant}/setup-wizard/apply',
        operationId: 'setupWizardApply',
        summary: 'Create the confirmed zones, real tables and 3D layout entries atomically; idempotent per plan',
        security: [['sessionCookie' => []]],
        tags: ['Setup Wizard'],
        parameters: [new OA\Parameter(name: 'restaurant', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(description: '{mode: initial|add, expected_layout_revision, floor: {width, depth, gridStep}, spaces: [{key: interior|terrace, name}], tables: [{space, seats, shape, rotation, position: {x, z}|null}]}')),
        responses: [
            new OA\Response(response: 201, description: 'Applied'),
            new OA\Response(response: 200, description: 'Same plan already applied: stored result, nothing created'),
            new OA\Response(response: 409, description: 'SETUP_EXISTING_CONFIGURATION / SETUP_WIZARD_ALREADY_APPLIED / SETUP_LAYOUT_REVISION_CONFLICT'),
        ]
    )]
    public function apply(ApplySetupWizardRequest $request, int $restaurant): JsonResponse
    {
        $restaurantModel = $this->resolve($request->user(), $restaurant);
        $this->authorize('manageFloorPlan', $restaurantModel);

        $outcome = $this->applyPlan->execute($restaurantModel, $request->user(), $request->validated());

        return response()->json([
            'message' => $outcome['replayed'] ? 'Setup was already applied.' : 'Setup applied.',
            'data' => [...$this->payload($restaurantModel), 'replayed' => $outcome['replayed']],
        ], $outcome['replayed'] ? 200 : 201);
    }

    #[OA\Post(
        path: '/api/v1/restaurants/{restaurant}/setup-wizard/complete',
        operationId: 'setupWizardComplete',
        summary: 'Close the assistant (idempotent). Never opens the operational day',
        security: [['sessionCookie' => []]],
        tags: ['Setup Wizard'],
        parameters: [new OA\Parameter(name: 'restaurant', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'Completed'), new OA\Response(response: 409, description: 'SETUP_NOT_READY_TO_COMPLETE')]
    )]
    public function complete(Request $request, int $restaurant): JsonResponse
    {
        $restaurantModel = $this->resolve($request->user(), $restaurant);
        $this->authorize('manageFloorPlan', $restaurantModel);

        $this->completeWizard->execute($restaurantModel, $request->user());

        return response()->json(['message' => 'Setup completed.', 'data' => $this->payload($restaurantModel)]);
    }

    /** @return array<string, mixed> */
    private function payload(Restaurant $restaurant): array
    {
        $wizard = RestaurantSetupWizard::query()->where('restaurant_id', $restaurant->id)->first();
        $layout = $restaurant->floorLayout()->first();

        return [
            'wizard' => [
                'status' => $wizard?->status ?? RestaurantSetupWizard::STATUS_DRAFT,
                'step' => $wizard?->step ?? 'welcome',
                'revision' => (int) ($wizard?->revision ?? 0),
                'answers' => $wizard?->answers ?? RestaurantSetupWizard::emptyAnswers(),
                'applied_result' => $wizard?->applied_result,
                'applied_at' => $wizard?->applied_at?->toIso8601String(),
                'completed_at' => $wizard?->completed_at?->toIso8601String(),
            ],
            'existing' => [
                'zones' => $restaurant->zones()->count(),
                'tables' => $restaurant->tables()->count(),
                'layout_tables' => count((array) ($layout?->layout['tables'] ?? [])),
                'layout_revision' => (int) ($layout?->revision ?? 0),
            ],
        ];
    }

    private function resolve(User $requester, int $restaurantId): Restaurant
    {
        $organization = Organization::query()->findOrFail($this->tenantContext->getOrganizationId());
        $accessible = RestaurantScope::accessibleRestaurantIds($requester, $organization);

        /** @var Builder<Restaurant> $query */
        $query = Restaurant::query()->where('organization_id', $organization->id);
        if ($accessible !== null) {
            $query->whereIn('id', $accessible);
        }

        return $query->findOrFail($restaurantId);
    }
}
