<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Domain\Customers\DietaryPreference;
use App\Domain\Menus\Allergen;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The customer's dietary preferences and allergies (TL-005), kept with the
 * account so they hold after a restart and on a new phone. The app uses them
 * to show which dishes fit; nothing is filtered on the server.
 */
final class DietaryPreferenceController extends Controller
{
    use ResolvesCustomer;

    public function show(Request $request): JsonResponse
    {
        return ApiResponse::data($this->present($this->customer($request)));
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'dietary' => ['present', 'array', 'max:7'],
            'dietary.*' => ['string', Rule::in(DietaryPreference::codes())],
            'allergens' => ['present', 'array', 'max:14'],
            'allergens.*' => ['string', Rule::in(Allergen::codes())],
        ]);

        $customer = $this->customer($request);
        $customer->forceFill([
            'dietary_preferences' => array_values(array_unique($validated['dietary'])),
            'avoid_allergens' => array_values(array_unique($validated['allergens'])),
        ])->save();

        return ApiResponse::data($this->present($customer));
    }

    /** @return array<string, mixed> */
    private function present(Customer $customer): array
    {
        return [
            'dietary' => self::codes($customer->getAttribute('dietary_preferences')),
            'allergens' => self::codes($customer->getAttribute('avoid_allergens')),
            // The choices, in the reader's language.
            'options' => [
                'dietary' => array_map(fn (DietaryPreference $d): array => ['code' => $d->value, 'label' => $d->label()], DietaryPreference::cases()),
                'allergens' => array_map(fn (Allergen $a): array => ['code' => $a->value, 'label' => $a->label()], Allergen::cases()),
            ],
        ];
    }

    /** @return list<string> */
    public static function codes(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }
}
