<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Fleet;

use App\Application\Drivers\Fleets;
use App\Application\Drivers\FleetShiftPlanner;
use App\Application\Reporting\FleetPortalFigures;
use App\Application\Settlements\FleetStatementDocuments;
use App\Application\Support\SupportChats;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\DriverShiftRequest;
use App\Models\FleetDriverNote;
use App\Models\FleetMember;
use App\Models\FleetPartner;
use App\Models\SupportChat;
use App\Models\SupportChatMessage;
use App\Support\Csv;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * The logistics portal's redesign (Dec 2026): the side bar, the top bar's
 * search and "Message TastyLife", the week of shifts with the drivers'
 * requests, a driver's notes, and the weekly statements with their
 * downloads and "Disagree".
 */
final class FleetPortalController extends Controller
{
    public function __construct(
        private readonly FleetPortalFigures $figures,
        private readonly FleetShiftPlanner $planner,
    ) {}

    public function sidebar(Request $request): JsonResponse
    {
        return ApiResponse::data($this->figures->sidebar($this->fleet($request)));
    }

    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate(['q' => ['required', 'string', 'max:80']]);

        return ApiResponse::data($this->figures->search($this->fleet($request), $validated['q']));
    }

    // --- Shifts -----------------------------------------------------------------

    public function week(Request $request): JsonResponse
    {
        $validated = $request->validate(['start' => ['nullable', 'date_format:Y-m-d']]);

        return ApiResponse::data($this->planner->week($this->fleet($request), $validated['start'] ?? null));
    }

    public function copyWeek(Request $request): JsonResponse
    {
        $validated = $request->validate(['start' => ['required', 'date_format:Y-m-d']]);

        return ApiResponse::data($this->planner->copyWeek($this->fleet($request), $validated['start'], $request->user()));
    }

    public function decide(Request $request, string $shiftRequest): JsonResponse
    {
        $validated = $request->validate([
            'approve' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:300'],
            'give_to' => ['nullable', 'uuid'],
        ]);
        $fleetId = (int) $request->attributes->get('fleet_id');
        $model = DriverShiftRequest::query()->where('fleet_partner_id', $fleetId)->where('public_id', $shiftRequest)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        $giveTo = isset($validated['give_to']) ? app(Fleets::class)->driverOf($fleetId, $validated['give_to']) : null;

        $decided = $this->planner->decide($model, (bool) $validated['approve'], $validated['note'] ?? null, $giveTo, $request->user());

        return ApiResponse::data($this->planner->requestRow($decided->load(['driver.user:id,name', 'shift'])));
    }

    // --- A driver ---------------------------------------------------------------

    public function driver(Request $request, string $driver): JsonResponse
    {
        $fleet = $this->fleet($request);
        $model = app(Fleets::class)->driverOf((int) $fleet->id, $driver);

        return ApiResponse::data($this->figures->driver($fleet, $model));
    }

    public function addNote(Request $request, string $driver): JsonResponse
    {
        $validated = $request->validate(['body' => ['required', 'string', 'min:2', 'max:2000']]);
        $fleet = $this->fleet($request);
        $model = app(Fleets::class)->driverOf((int) $fleet->id, $driver);

        FleetDriverNote::create([
            'fleet_partner_id' => $fleet->id,
            'driver_id' => $model->id,
            'body' => trim($validated['body']),
            'written_by' => $request->user()?->id,
        ]);

        return ApiResponse::data($this->figures->notes($fleet, $model), status: 201);
    }

    // --- Money ------------------------------------------------------------------

    public function statements(Request $request): JsonResponse
    {
        return ApiResponse::data($this->figures->statements($this->fleet($request)));
    }

    public function statement(Request $request, string $week): JsonResponse
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $week) !== 1) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return ApiResponse::data($this->figures->week($this->fleet($request), $week) ?? throw DomainException::of(ErrorCode::NotFound));
    }

    public function download(Request $request, string $week, FleetStatementDocuments $documents): Response
    {
        $validated = $request->validate(['format' => ['required', Rule::in(['pdf', 'csv'])]]);
        $fleet = $this->fleet($request);

        if ($week === 'all') {
            $out = fopen('php://temp', 'r+');
            assert($out !== false);
            Csv::row($out, ['company', 'week_start', 'week_end', 'drivers', 'deliveries', 'fees_minor', 'refunds_minor', 'net_minor', 'currency', 'status', 'paid_at']);
            foreach ($this->figures->statements($fleet) as $row) {
                Csv::row($out, [$fleet->getAttribute('name'), $row['period_start'], $row['period_end'], $row['drivers'], $row['deliveries'],
                    $row['fees_minor'], $row['refunds_minor'], $row['net_minor'], $row['currency'], $row['status'], $row['paid_at']]);
            }
            rewind($out);
            $csv = (string) stream_get_contents($out);
            fclose($out);

            return response($csv, 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="tastylife-statements.csv"']);
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $week) !== 1) {
            throw DomainException::of(ErrorCode::NotFound);
        }
        $statements = $this->figures->weekStatements($fleet, $week);
        if ($statements === []) {
            throw DomainException::of(ErrorCode::NotFound);
        }
        $name = "tastylife-week-{$week}.{$validated['format']}";

        return $validated['format'] === 'pdf'
            ? response($documents->pdf((string) $fleet->getAttribute('name'), $week, $statements), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"{$name}\""])
            : response($documents->csv((string) $fleet->getAttribute('name'), $week, $statements), 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => "attachment; filename=\"{$name}\""]);
    }

    /** "Disagree": the company's words go to TastyLife support, with the week named. */
    public function disagree(Request $request, string $week, SupportChats $chats): JsonResponse
    {
        $validated = $request->validate(['text' => ['required', 'string', 'min:5', 'max:1500']]);
        $fleet = $this->fleet($request);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $week) !== 1 || $this->figures->weekStatements($fleet, $week) === []) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $body = __('Statement for the week of :week', ['week' => $week]).' ('.$fleet->getAttribute('name')."):\n".trim($validated['text']);
        $chat = $chats->customerWrites($request->user(), $body, null, 'payment', app()->getLocale());

        return ApiResponse::data($this->chat($chat->fresh() ?? $chat), status: 201);
    }

    // --- Message TastyLife -----------------------------------------------------

    public function support(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $chat = SupportChat::query()->where('user_id', $userId)->orderByDesc('id')->first();

        return ApiResponse::data($chat === null ? null : $this->chat($chat));
    }

    public function writeSupport(Request $request, SupportChats $chats): JsonResponse
    {
        $validated = $request->validate(['body' => ['required', 'string', 'min:2', 'max:2000']]);
        $fleet = $this->fleet($request);
        $body = trim($validated['body']);
        // Support sees which company writes; the first line names it once per chat.
        $open = SupportChat::query()->where('user_id', $request->user()->id)->where('status', '!=', 'closed')->exists();
        $chat = $chats->customerWrites($request->user(), $open ? $body : '['.$fleet->getAttribute('name')."]\n".$body, null, 'account', app()->getLocale());

        return ApiResponse::data($this->chat($chat->fresh() ?? $chat), status: 201);
    }

    /** @return array<string, mixed> */
    private function chat(SupportChat $chat): array
    {
        return [
            'id' => $chat->public_id,
            'reference' => $chat->reference,
            'status' => $chat->getAttribute('status'),
            'messages' => $chat->messages()->whereIn('author', ['customer', 'agent', 'system'])->get()->map(fn (SupportChatMessage $m): array => [
                'id' => $m->public_id,
                'author' => $m->getAttribute('author'),
                'body' => $m->getAttribute('author') === 'system' ? null : $m->getAttribute('body'),
                'code' => $m->getAttribute('author') === 'system' ? $m->getAttribute('body') : null,
                'at' => $m->created_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    private function fleet(Request $request): FleetPartner
    {
        /** @var FleetMember $member */
        $member = $request->attributes->get('fleet_member');

        return $member->fleet ?? throw DomainException::of(ErrorCode::Forbidden);
    }
}
