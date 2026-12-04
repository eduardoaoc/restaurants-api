<?php

namespace App\Http\Requests\Api\V1\SetupWizard;

use App\Http\Requests\Api\V1\FloorLayout\ReplaceRestaurantFloorLayoutRequest;
use App\Models\RestaurantFloorLayout;
use App\Models\RestaurantSetupWizard;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The plan the owner confirmed: spaces to create and the tables of each, in numbering order. Interior tables carry the
 * position the client's placement produced (the same algorithm and validations as the 3D editor); terrace tables are
 * operational tables only (`position` null): the 3D layout has no terrace area. Strict: this is what gets created.
 */
class ApplySetupWizardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // initial: the restaurant must be empty. add: explicitly add tables to what exists (never replaces).
            'mode' => ['required', Rule::in(['initial', 'add'])],
            'expected_layout_revision' => ['required', 'integer', 'min:0'],
            'floor' => ['required', 'array:width,depth,gridStep'],
            'floor.width' => ['required', 'numeric', 'between:4,100'],
            'floor.depth' => ['required', 'numeric', 'between:4,100'],
            'floor.gridStep' => ['required', 'numeric', 'between:0.05,1'],
            'spaces' => ['required', 'array', 'min:1', 'max:2'],
            'spaces.*.key' => ['required', Rule::in(RestaurantSetupWizard::SPACES), 'distinct'],
            'spaces.*.name' => ['required', 'string', 'max:60'],
            'tables' => ['required', 'array', 'min:1', 'max:'.ReplaceRestaurantFloorLayoutRequest::MAX_TABLES],
            'tables.*.space' => ['required', Rule::in(RestaurantSetupWizard::SPACES)],
            'tables.*.seats' => ['required', 'integer', 'between:1,'.ReplaceRestaurantFloorLayoutRequest::MAX_SEATS],
            'tables.*.shape' => ['required', Rule::in(RestaurantFloorLayout::SHAPES)],
            'tables.*.rotation' => ['required', 'numeric', 'min:0', 'lt:360'],
            'tables.*.position' => ['nullable', 'array:x,z'],
            'tables.*.position.x' => ['required_with:tables.*.position', 'numeric', 'between:-50,50'],
            'tables.*.position.z' => ['required_with:tables.*.position', 'numeric', 'between:-50,50'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $spaces = $this->input('spaces');
        if (is_array($spaces)) {
            $this->merge(['spaces' => array_map(
                static fn ($space) => is_array($space) && is_string($space['name'] ?? null) ? [...$space, 'name' => trim($space['name'])] : $space,
                $spaces,
            )]);
        }
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $keys = array_column((array) $this->input('spaces'), 'key');
            $names = array_map(static fn ($n) => mb_strtolower((string) $n), array_column((array) $this->input('spaces'), 'name'));
            if (count(array_unique($names)) !== count($names) || in_array('', $names, true)) {
                $validator->errors()->add('spaces', 'Each space needs its own name.');
            }
            $halfWidth = (float) $this->input('floor.width') / 2;
            $halfDepth = (float) $this->input('floor.depth') / 2;
            foreach ((array) $this->input('tables') as $index => $table) {
                if (! in_array($table['space'], $keys, true)) {
                    $validator->errors()->add("tables.{$index}.space", 'The table space was not confirmed.');
                }
                $position = $table['position'] ?? null;
                if ($table['space'] === 'interior' && $position === null) {
                    $validator->errors()->add("tables.{$index}.position", 'An interior table needs a position in the floor layout.');
                }
                if ($table['space'] !== 'interior' && $position !== null) {
                    $validator->errors()->add("tables.{$index}.position", 'Only interior tables are placed in the floor layout.');
                }
                if ($position !== null && (abs((float) $position['x']) > $halfWidth || abs((float) $position['z']) > $halfDepth)) {
                    $validator->errors()->add("tables.{$index}.position", 'The table must be inside the floor.');
                }
            }
        });
    }
}
