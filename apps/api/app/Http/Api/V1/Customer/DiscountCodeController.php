<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Growth\DiscountCodes;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\DiscountCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "My codes" (plan A2): the discount codes this customer can use now.
 *
 * The advertised codes still within their dates and limits, and the codes
 * given to this customer, each already checked by the rule checkout uses
 * (DiscountCodes::availableTo), so a code shown here is one checkout takes
 * unless the basket is under its minimum or from another restaurant. Tapping
 * one in the app puts it in checkout's code field; checkout prices it again.
 */
final class DiscountCodeController extends Controller
{
    use ResolvesCustomer;

    public function __construct(private readonly DiscountCodes $codes) {}

    /**
     * `branch_id`: the branch of the customer's bag, when it has one. Each
     * code then says whether it works there (`applies_to_bag`) and, when it
     * does not, why (`bag_reason`, `bag_message`).
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['nullable', 'uuid'],
        ]);

        $customer = $this->customer($request);
        $found = $this->codes->availableTo($customer, $validated['branch_id'] ?? null);

        $rows = [];
        foreach ($found as $row) {
            $rows[] = $this->present($row['code'], $row['for_you'], $row['applies_to_bag'], $row['bag_reason'], $row['bag_message']);
        }

        return ApiResponse::data($rows);
    }

    /**
     * One code as the customer's list shows it.
     *
     * @param  bool|null  $appliesToBag  null when no branch was sent
     * @return array<string, mixed>
     */
    private function present(DiscountCode $code, bool $forYou, ?bool $appliesToBag, ?string $bagReason, ?string $bagMessage): array
    {
        $restaurant = $code->getRelationValue('restaurant');
        $cap = $code->getAttribute('max_discount_minor');

        return [
            'code' => (string) $code->getAttribute('code'),
            // "20% off", "5 000 FC off", in the reader's language.
            'label' => self::label($code),
            /** @var 'percent'|'fixed' */
            'kind' => (string) $code->getAttribute('kind'),
            // For a percentage: 1500 is 15%.
            'percent_bps' => (int) $code->getAttribute('percent_bps'),
            // For a fixed amount, in the code's currency.
            'amount_minor' => (int) $code->getAttribute('amount_minor'),
            // The most a percentage takes off; null for no cap.
            'max_discount_minor' => $cap === null ? null : (int) $cap,
            /** @var 'CDF'|'USD' */
            'currency' => (string) $code->getAttribute('currency'),
            'conditions' => [
                // In the code's currency; 0 when there is no minimum.
                'min_subtotal_minor' => (int) $code->getAttribute('min_subtotal_minor'),
                // When it stops working; null for no end.
                'ends_at' => $code->getAttribute('ends_at')?->toIso8601String(),
                'first_order_only' => (bool) $code->getAttribute('first_order_only'),
                // Only at this restaurant; null for any.
                'restaurant' => $restaurant === null ? null : [
                    'id' => (string) $restaurant->getAttribute('public_id'),
                    'name' => (string) $restaurant->getAttribute('name'),
                ],
                // Only in this city; null for any.
                'city' => $code->getRelationValue('city')?->getAttribute('name'),
            ],
            // Given to this customer by TastyLife, rather than advertised to all.
            'for_you' => $forYou,
            // Whether it works for the bag's restaurant; null when no branch_id was sent.
            'applies_to_bag' => $appliesToBag,
            /**
             * Why it does not work for the bag: `wrong_restaurant` or
             * `wrong_city`. Null when it does, or when no branch was sent.
             *
             * @var 'wrong_restaurant'|'wrong_city'|null
             */
            'bag_reason' => $bagReason,
            // The same, as checkout would say it, in the reader's language.
            'bag_message' => $bagMessage,
        ];
    }

    /** What the code takes off, as a few words. */
    private static function label(DiscountCode $code): string
    {
        $currency = (string) $code->getAttribute('currency');
        $cap = $code->getAttribute('max_discount_minor');

        if ($code->getAttribute('kind') === 'percent') {
            $percent = rtrim(rtrim(number_format((int) $code->getAttribute('percent_bps') / 100, 2, '.', ''), '0'), '.');

            return $cap === null
                ? __(':percent% off', ['percent' => $percent])
                : __(':percent% off, up to :amount', ['percent' => $percent, 'amount' => self::money((int) $cap, $currency)]);
        }

        return __(':amount off', ['amount' => self::money((int) $code->getAttribute('amount_minor'), $currency)]);
    }

    /** Francs as whole francs ("5 000 FC"), dollars with their cents. */
    private static function money(int $minor, string $currency): string
    {
        return $currency === 'USD'
            ? number_format($minor / 100, 2, '.', ' ').' USD'
            : number_format(intdiv($minor, 100), 0, ',', ' ').' FC';
    }
}
