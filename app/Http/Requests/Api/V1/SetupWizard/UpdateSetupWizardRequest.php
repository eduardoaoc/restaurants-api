<?php

namespace App\Http\Requests\Api\V1\SetupWizard;

use App\Http\Requests\Api\V1\FloorLayout\ReplaceRestaurantFloorLayoutRequest;
use App\Http\Requests\Api\V1\Staff\StoreStaffRequest;
use App\Models\RestaurantSetupWizard;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Saves the owner's DRAFT answers. Lenient on purpose (a half-filled form is a valid draft); the strict checks run
 * when the plan is applied. Nothing operational is created here.
 */
class UpdateSetupWizardRequest extends FormRequest
{
    public const MAX_TABLES_PER_GROUP = 50;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'expected_revision' => ['required', 'integer', 'min:0'],
            'step' => ['required', Rule::in(RestaurantSetupWizard::STEPS)],
            'answers' => ['required', 'array:spaces,groups,staff'],
            'answers.spaces' => ['required', 'array:interior,terrace'],
            'answers.spaces.*' => ['array:enabled,name'],
            'answers.spaces.*.enabled' => ['required', 'boolean'],
            'answers.spaces.*.name' => ['nullable', 'string', 'max:60'],
            'answers.groups' => ['present', 'array', 'max:40'],
            'answers.groups.*.space' => ['required', Rule::in(RestaurantSetupWizard::SPACES)],
            'answers.groups.*.count' => ['required', 'integer', 'between:1,'.self::MAX_TABLES_PER_GROUP],
            'answers.groups.*.seats' => ['required', 'integer', 'between:1,'.ReplaceRestaurantFloorLayoutRequest::MAX_SEATS],
            'answers.staff' => ['present', 'array', 'max:12'],
            'answers.staff.*.key' => ['required', 'string', 'max:40'],
            'answers.staff.*.role' => ['required', 'string', Rule::in(StoreStaffRequest::ALLOWED_ROLES)],
            'answers.staff.*.name' => ['nullable', 'string', 'max:255'],
            'answers.staff.*.email' => ['nullable', 'string', 'max:255'],
            'answers.staff.*.invitation_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $spaces = (array) $this->input('answers.spaces');
            $total = 0;
            foreach ((array) $this->input('answers.groups', []) as $index => $group) {
                $total += (int) $group['count'];
                if (! ($spaces[$group['space']]['enabled'] ?? false)) {
                    $validator->errors()->add("answers.groups.{$index}.space", 'The space of a table group must be enabled.');
                }
            }
            if ($total > ReplaceRestaurantFloorLayoutRequest::MAX_TABLES) {
                $validator->errors()->add('answers.groups', 'Too many tables.');
            }
        });
    }
}
