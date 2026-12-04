<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The owner's first-time setup assistant of a restaurant (one row per restaurant).
 * `answers` is a draft only; see the migration for the status lifecycle.
 */
#[Fillable(['restaurant_id', 'status', 'step', 'revision', 'answers', 'applied_plan_hash', 'applied_result', 'applied_at', 'completed_at', 'updated_by_user_id'])]
class RestaurantSetupWizard extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_COMPLETED = 'completed';

    public const STEPS = ['welcome', 'spaces', 'tables', 'preview', 'team', 'review'];

    public const SPACES = ['interior', 'terrace'];

    protected function casts(): array
    {
        return [
            'answers' => 'array',
            'applied_result' => 'array',
            'applied_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Restaurant, $this> */
    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    /** The empty draft every restaurant starts from. @return array<string, mixed> */
    public static function emptyAnswers(): array
    {
        return [
            'spaces' => ['interior' => ['enabled' => false, 'name' => null], 'terrace' => ['enabled' => false, 'name' => null]],
            'groups' => [],
            'staff' => [],
        ];
    }
}
