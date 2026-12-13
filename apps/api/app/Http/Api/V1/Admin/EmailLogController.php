<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Monitoring\SentEmails;
use App\Domain\Accounts\Permission;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\SentEmail;
use App\Support\Security\BlindIndex;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The console's "Emails sent" page (staging report, finding 1): what the
 * platform tried to email, to whom (masked), and whether it went. With the
 * server's mail setting, so the page can warn when emails reach nobody.
 *
 * For the people who invite owners and administrators, and for auditors.
 */
final class EmailLogController extends Controller
{
    use RequiresPermission;

    public function index(Request $request): JsonResponse
    {
        $this->requireAnyPermission($request, Permission::AdminOwnerManage, Permission::AdminAdministratorManage, Permission::AdminAuditView);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in([SentEmails::SENT, SentEmails::NOT_DELIVERED, SentEmails::NOT_SENT, SentEmails::FAILED])],
            // A full address: matched by its fingerprint, never stored.
            'email' => ['nullable', 'email', 'max:190'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        $page = SentEmail::query()
            ->when(isset($validated['status']), fn ($q) => $q->where('status', $validated['status']))
            ->when(isset($validated['email']), fn ($q) => $q->whereIn(
                'recipient_hash',
                BlindIndex::candidates('email', mb_strtolower(trim((string) $validated['email']))),
            ))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(50);

        $page->through(fn (SentEmail $email): array => [
            'id' => $email->public_id,
            'to' => $email->recipient_masked,
            'kind' => $email->kind,
            'subject' => $email->subject,
            'status' => $email->status,
            'mailer' => $email->mailer,
            'error' => $email->error,
            'created_at' => $email->getAttribute('created_at')?->toIso8601String(),
        ]);

        return ApiResponse::paginated($page, ['mail' => SentEmails::mailStatus()]);
    }
}
