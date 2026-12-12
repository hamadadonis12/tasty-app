<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Reporting\Exports\AdminExports;
use App\Application\Reporting\Exports\CsvFile;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Controllers\Controller;
use App\Http\Middleware\UseReadReplica;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Downloading an admin list as a spreadsheet file (tracker G-129).
 *
 * Needs two permissions: the one that shows the list on screen, and
 * "download lists" - taking every customer's phone number away in one file
 * is a bigger step than looking them up one at a time. Customers' phone
 * numbers and emails are left out unless the download asks for them
 * (`contacts=1`), which needs a third, admin.customer.contact.export
 * (NF-169). Every download is on the audit trail with its filters and
 * whether it held contact details, before the first row is written.
 *
 * Streamed from the read replica when there is one (audit G-81). The
 * read-replica middleware cannot be used here: it hands the connection back
 * when the controller returns, before a streamed body is written, and the
 * audit entry must go to the main database.
 */
final class ExportController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    private const VIEW = [
        'orders' => Permission::AdminOrderView,
        'customers' => Permission::AdminOrderView,
        'deliveries' => Permission::AdminDeliveryView,
        'drivers' => Permission::AdminDriverView,
        'restaurants' => Permission::AdminRestaurantManage,
    ];

    public function __construct(
        private readonly AdminExports $exports,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * The list as CSV (UTF-8 with a byte order mark; comma or semicolon).
     *
     * Orders and deliveries need a period of at most 92 days (`from`, `to`);
     * customers may give one of at most 366 days. Other filters are the
     * list page's own.
     */
    public function __invoke(Request $request, string $kind): StreamedResponse
    {
        if (! in_array($kind, AdminExports::KINDS, true)) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $this->requirePermission($request, self::VIEW[$kind]);
        $this->requirePermission($request, Permission::AdminDataExport);
        // The downloads are not split by city yet (tracker B1).
        $this->refuseWhenLimitedToCities();

        $filters = $request->validate(AdminExports::rules($kind));

        $days = AdminExports::periodDays($filters);
        $max = AdminExports::needsPeriod($kind) ? AdminExports::MAX_DAYS : AdminExports::MAX_DAYS_OPTIONAL;
        if ($days !== null && $days > $max) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'to' => [__('Choose a period of at most :days days.', ['days' => $max])],
            ]);
        }

        $contacts = (bool) ($filters['contacts'] ?? false);
        if ($contacts) {
            $this->requirePermission($request, Permission::AdminCustomerContactExport);
        }

        $separator = CsvFile::separatorFor($filters['separator'] ?? null);
        unset($filters['separator'], $filters['contacts']);

        $this->audit->record(
            action: 'export.downloaded',
            actor: $request->user(),
            after: ['list' => $kind, 'filters' => $filters, 'with_contacts' => $contacts],
        );

        $connection = UseReadReplica::configured() ? 'pgsql_read' : null;
        $name = sprintf('tastylife-%s-%s.csv', $kind, now()->format('Y-m-d-His'));

        return response()->streamDownload(
            fn () => $this->exports->write($kind, $filters, new CsvFile($separator), $connection, $contacts),
            $name,
            [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Cache-Control' => 'no-store, private',
                // Proxies (Caddy, nginx) pass rows on as they come.
                'X-Accel-Buffering' => 'no',
            ],
        );
    }
}
