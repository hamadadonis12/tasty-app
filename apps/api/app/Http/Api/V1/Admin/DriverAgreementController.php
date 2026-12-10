<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Drivers\DriverAgreements;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverAgreement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The driver agreement's versions (tracker G-121): written as drafts,
 * published by an administrator holding admin.driver.agreement.manage.
 */
final class DriverAgreementController extends Controller
{
    use RequiresPermission;

    public function __construct(private readonly DriverAgreements $agreements) {}

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDriverView);

        $inForce = $this->agreements->inForce();
        $drivers = (int) Driver::query()->count();

        $versions = DriverAgreement::query()->withCount('acceptances')
            ->orderByRaw('published_at is null desc')->orderByDesc('published_at')->orderByDesc('id')
            ->get()
            ->map(fn (DriverAgreement $a): array => self::present($a, $inForce) + [
                'accepted_count' => (int) $a->getAttribute('acceptances_count'),
            ])->all();

        return ApiResponse::data($versions, [
            'version_in_force' => $inForce?->version,
            'drivers' => $drivers,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDriverAgreementManage);

        $validated = $request->validate([
            'version' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9._-]+$/'],
            'title' => ['required', 'string', 'max:160'],
            'body' => ['required', 'string', 'min:20', 'max:100000'],
            'language' => ['nullable', Rule::in(['fr', 'en', 'ln'])],
        ]);

        $agreement = $this->agreements->draft(
            $request->user(),
            $validated['version'],
            $validated['title'],
            $validated['body'],
            $validated['language'] ?? 'fr',
        );

        return ApiResponse::data(self::present($agreement, $this->agreements->inForce()), status: 201);
    }

    /** Put a draft in force: every driver must accept it before going online. */
    public function publish(Request $request, string $agreement): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDriverAgreementManage);

        $model = DriverAgreement::query()->where('public_id', $agreement)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $published = $this->agreements->publish($model, $request->user());

        return ApiResponse::data(self::present($published, $published));
    }

    /** @return array<string, mixed> */
    private static function present(DriverAgreement $a, ?DriverAgreement $inForce): array
    {
        return [
            'id' => $a->public_id,
            'version' => $a->version,
            'title' => $a->title,
            'body' => $a->body,
            'language' => $a->language,
            'status' => match (true) {
                $inForce !== null && $a->is($inForce) => 'in_force',
                $a->isPublished() => 'superseded',
                default => 'draft',
            },
            'published_at' => $a->published_at?->toIso8601String(),
            'created_at' => $a->created_at?->toIso8601String(),
        ];
    }
}
