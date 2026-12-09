<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Customers\CustomerDirectory;
use App\Application\Reporting\CustomerProfile;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Customer lookup for support (tracker G-129).
 *
 * Before this, a customer calling about their account could only be found
 * through one of their orders, and nothing showed their points, their
 * disputes or whether their login was stopped. Seeing customers goes with
 * seeing their orders (one permission, "View customers and orders").
 */
final class CustomerController extends Controller
{
    use RequiresPermission;

    public function __construct(
        private readonly CustomerDirectory $directory,
        private readonly CustomerProfile $profiles,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * By phone (exact), name or email; newest customers first. `meta.total`
     * is null. Phone numbers and emails are masked in the rows (NF-169).
     */
    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminOrderView);

        $filters = $request->validate(CustomerDirectory::rules() + [
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        // A search, or the short list of suspended accounts - never every
        // customer's phone and email page by page (review of PR #51); whole
        // lists are the audited download's job.
        if (mb_strlen(trim((string) ($filters['q'] ?? ''))) < 3 && ($filters['status'] ?? null) !== 'suspended') {
            throw ValidationException::withMessages(['q' => [__('Type at least 3 characters of a name, an email or a phone number.')]]);
        }

        // Simple pages (next / previous, no total): a total would read every
        // matching customer a second time on each search (review M3).
        $page = $this->directory->query($filters)
            ->with('user')
            ->orderByDesc('id')
            ->simplePaginate(min((int) ($filters['per_page'] ?? 25), 100));

        $page->setCollection($page->getCollection()->map(fn (Customer $c): array => CustomerProfile::row($c)));

        return ApiResponse::paginated($page);
    }

    /**
     * One customer, with their full phone number and email. Viewing them is
     * on the audit trail (NF-169): once per administrator and customer every
     * ten minutes, not on every reload of the page.
     */
    public function show(Request $request, string $customer): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminOrderView);

        // Disputes and support cases only for those who may open them (review L1).
        $user = $request->user();
        $model = $this->find($customer);

        $profile = $this->profiles->show(
            $model,
            disputes: (bool) $user?->hasPermissionTo(Permission::AdminDisputeManage->value),
            cases: (bool) $user?->hasPermissionTo(Permission::AdminSupportManage->value),
        );

        $hasContact = $model->getAttribute('phone') !== null || $model->getAttribute('email') !== null;
        if ($hasContact && Cache::add('audit:customer-contact:'.$user?->getAuthIdentifier().':'.$model->getKey(), true, now()->addMinutes(10))) {
            $this->audit->record(action: 'customer.contact_viewed', subject: $model, actor: $user);
        }

        return ApiResponse::data($profile);
    }

    /** Their points, entry by entry, with who gave what and why. */
    public function loyalty(Request $request, string $customer): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminOrderView);
        $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);

        return ApiResponse::paginated($this->profiles->ledger($this->find($customer), min((int) $request->integer('per_page', 20), 100)));
    }

    private function find(string $publicId): Customer
    {
        return Customer::query()->where('public_id', $publicId)->with('user')
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }
}
