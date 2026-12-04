<?php

namespace App\Actions\SetupWizard;

use App\Exceptions\SetupWizard\SetupWizardException;
use App\Models\Restaurant;
use App\Models\RestaurantSetupWizard;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Saves the owner's draft answers and current step. Creates nothing operational: no zone, table or layout.
 *
 * Optimistic concurrency like the floor layout: the caller states the revision it edited (0 = no draft yet); a stale
 * save throws and writes nothing. Once the plan was applied the structural answers (spaces, table groups) are frozen:
 * only the step and the staff cards can still change.
 */
class SaveSetupWizardDraftAction
{
    /**
     * @param  array{expected_revision: int, step: string, answers: array<string, mixed>}  $data
     */
    public function execute(Restaurant $restaurant, User $actor, array $data): RestaurantSetupWizard
    {
        try {
            return DB::transaction(fn () => $this->save($restaurant, $actor, $data));
        } catch (UniqueConstraintViolationException) {
            // Two first saves raced on the unique restaurant_id: the loser is a stale save.
            throw SetupWizardException::draftRevisionConflict((int) (RestaurantSetupWizard::query()->where('restaurant_id', $restaurant->id)->value('revision') ?? 0));
        }
    }

    /** @param array<string, mixed> $data */
    private function save(Restaurant $restaurant, User $actor, array $data): RestaurantSetupWizard
    {
        $wizard = RestaurantSetupWizard::query()->where('restaurant_id', $restaurant->id)->lockForUpdate()->first();
        $current = $wizard ? (int) $wizard->revision : 0;

        if ((int) $data['expected_revision'] !== $current) {
            throw SetupWizardException::draftRevisionConflict($current);
        }

        $answers = $data['answers'];

        if ($wizard && $wizard->status !== RestaurantSetupWizard::STATUS_DRAFT) {
            $stored = $wizard->answers;
            if (($answers['spaces'] ?? null) != ($stored['spaces'] ?? null) || ($answers['groups'] ?? null) != ($stored['groups'] ?? null)) {
                throw SetupWizardException::alreadyApplied();
            }
        }

        $wizard ??= new RestaurantSetupWizard(['restaurant_id' => $restaurant->id, 'status' => RestaurantSetupWizard::STATUS_DRAFT]);
        $wizard->step = $data['step'];
        $wizard->answers = $answers;
        $wizard->revision = $current + 1;
        $wizard->updated_by_user_id = $actor->id;
        $wizard->save();

        return $wizard;
    }
}
