<?php

namespace App\Actions\SetupWizard;

use App\Exceptions\SetupWizard\SetupWizardException;
use App\Models\AuditLog;
use App\Models\Restaurant;
use App\Models\RestaurantSetupWizard;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Closes the assistant. Idempotent. Allowed once the plan was applied, or when the restaurant already has tables and the
 * owner chose to continue with them. It never opens the operational day and never touches cash.
 */
class CompleteSetupWizardAction
{
    public function __construct(private readonly AuditLogger $auditLogger) {}

    public function execute(Restaurant $restaurant, User $actor): RestaurantSetupWizard
    {
        return DB::transaction(function () use ($restaurant, $actor) {
            $wizard = RestaurantSetupWizard::query()->where('restaurant_id', $restaurant->id)->lockForUpdate()->first();

            if ($wizard?->status === RestaurantSetupWizard::STATUS_COMPLETED) {
                return $wizard;
            }

            $hasTables = $restaurant->tables()->exists();
            if (! $hasTables && $wizard?->status !== RestaurantSetupWizard::STATUS_APPLIED) {
                throw SetupWizardException::notReadyToComplete();
            }

            $wizard ??= new RestaurantSetupWizard(['restaurant_id' => $restaurant->id, 'step' => 'review', 'revision' => 0, 'answers' => RestaurantSetupWizard::emptyAnswers()]);
            $wizard->status = RestaurantSetupWizard::STATUS_COMPLETED;
            $wizard->step = 'review';
            $wizard->revision = (int) $wizard->revision + 1;
            $wizard->completed_at = now();
            $wizard->updated_by_user_id = $actor->id;
            $wizard->save();

            $this->auditLogger->log(
                organizationId: $restaurant->organization_id,
                restaurantId: $restaurant->id,
                actorType: AuditLog::ACTOR_USER,
                actor: $actor,
                event: AuditLog::EVENT_SETUP_WIZARD_COMPLETED,
                resourceType: AuditLog::RESOURCE_RESTAURANT,
                resourceId: $restaurant->id,
            );

            return $wizard;
        });
    }
}
