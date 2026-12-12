<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Settlements\FinanceOverview;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The finance overview (close-out): GET for the page, GET .csv for the
 * spreadsheet. Behind the finance permission; the download is audited.
 * The period defaults to the last 30 days and may be at most a year.
 */
final class FinanceOverviewController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function __construct(
        private readonly FinanceOverview $overview,
        private readonly AuditLogger $audit,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        // Platform-wide figures (tracker B1).
        $this->refuseWhenLimitedToCities();
        [$from, $to] = $this->period($request);

        return ApiResponse::data($this->overview->for($from, $to));
    }

    public function download(Request $request): StreamedResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        // Platform-wide figures (tracker B1).
        $this->refuseWhenLimitedToCities();
        [$from, $to] = $this->period($request);
        $rows = FinanceOverview::csvRows($this->overview->for($from, $to));

        $this->audit->record('finance.overview_downloaded', actor: $request->user(), after: ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()]);

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            foreach ($rows as $row) {
                // A name starting with = + - @ is not run as a formula by a spreadsheet.
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) === 1 ? "'".$v : $v, $row), escape: '');
            }
            fclose($out);
        }, 'finance-overview-'.$from->format('Ymd').'-'.$to->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function period(Request $request): array
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to'])->endOfDay() : CarbonImmutable::now();
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from'])->startOfDay() : $to->subDays(30);

        if ($from->greaterThan($to) || $from->diffInDays($to) > 366) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['from' => [__('Choose a period of at most a year, starting before it ends.')]]);
        }

        return [$from, $to];
    }
}
