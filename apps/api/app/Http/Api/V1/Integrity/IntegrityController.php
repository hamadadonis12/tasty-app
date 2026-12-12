<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Integrity;

use App\Application\Risk\Integrity\AppIntegrity;
use App\Application\Risk\Integrity\IntegrityVerdict;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * App integrity checks from the apps (enterprise gaps B4;
 * docs/security/app-integrity.md). Open before sign-in, because the check is
 * made at sign-in; a signed-in app's token is used when sent, to note whose
 * phone it was.
 */
final class IntegrityController extends Controller
{
    public function __construct(private readonly AppIntegrity $integrity) {}

    /** Is a check wanted for this phone, and its one-time challenge. */
    public function challenge(Request $request): JsonResponse
    {
        $validated = $request->validate(self::phoneRules() + [
            'platform' => ['required', Rule::in(['android', 'ios', 'huawei'])],
        ]);

        return ApiResponse::data($this->integrity->challenge($validated['install_id'], $validated['app'], $validated['platform']));
    }

    /** iPhone, once per install: register the App Attest key. */
    public function attest(Request $request): JsonResponse
    {
        $validated = $request->validate(self::phoneRules() + [
            'challenge' => ['required', 'string', 'max:128'],
            'key_id' => ['required', 'string', 'max:64'],
            // The attestation object, base64.
            'attestation' => ['required', 'string', 'max:20000'],
        ]);

        $attestation = base64_decode($validated['attestation'], true);

        $verdict = $this->integrity->attest(
            $validated['install_id'], $validated['app'], $validated['key_id'],
            $attestation === false ? '' : $attestation, $validated['challenge'], self::userId(),
        );

        return ApiResponse::data(self::present($verdict));
    }

    /** The Play Integrity token, the App Attest assertion, or a DeviceCheck token. */
    public function verify(Request $request): JsonResponse
    {
        $validated = $request->validate(self::phoneRules() + [
            'platform' => ['required', Rule::in(['android', 'ios'])],
            'method' => ['required', Rule::in(['play_integrity', 'app_attest', 'device_check'])],
            'challenge' => ['required', 'string', 'max:128'],
            'token' => ['required_unless:method,app_attest', 'nullable', 'string', 'max:20000'],
            'key_id' => ['required_if:method,app_attest', 'nullable', 'string', 'max:64'],
            'assertion' => ['required_if:method,app_attest', 'nullable', 'string', 'max:20000'],
        ]);

        $verdict = $this->integrity->verify($validated['install_id'], $validated['app'], $validated['platform'], [
            'method' => $validated['method'],
            'challenge' => $validated['challenge'],
            'token' => $validated['token'] ?? null,
            'key_id' => $validated['key_id'] ?? null,
            'assertion' => $validated['assertion'] ?? null,
        ], self::userId());

        return ApiResponse::data(self::present($verdict));
    }

    /** @return array<string, array<int, mixed>> */
    private static function phoneRules(): array
    {
        return [
            'install_id' => ['required', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'app' => ['required', Rule::in(AppIntegrity::APPS)],
        ];
    }

    private static function userId(): ?int
    {
        $user = auth('sanctum')->user();

        return $user === null ? null : (int) $user->getAuthIdentifier();
    }

    /** @return array{passed: bool, method: string, reasons: list<string>} */
    private static function present(IntegrityVerdict $verdict): array
    {
        return ['passed' => $verdict->passed, 'method' => $verdict->method, 'reasons' => $verdict->reasons];
    }
}
