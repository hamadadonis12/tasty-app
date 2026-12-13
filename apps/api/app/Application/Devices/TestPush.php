<?php

declare(strict_types=1);

namespace App\Application\Devices;

use App\Application\Audit\AuditLogger;
use App\Application\Notifications\PushNotifier;
use App\Domain\Providers\PushGateway;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Jobs\SendPushNotification;
use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Support\Str;
use Throwable;

/**
 * "Send a test notification" on the admin Push health page: one push to
 * every phone of one customer or driver, found by phone number or email.
 *
 * Handed over at once, not queued, so the page can say straight away
 * whether the push reached the push service (or Firebase, without Kafka).
 * What each phone made of it arrives as results, shown under the form.
 * Not kept in the person's inbox, and every test is audited.
 */
final class TestPush
{
    public function __construct(
        private readonly PushGateway $gateway,
        private readonly PushMonitor $monitor,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  'customer'|'driver'  $app
     * @return array{notification_id: string, phones: int, phones_without_token: int, handed_over: bool, error: string|null, reason: string|null, results: list<array<string, mixed>>}
     */
    public function send(string $app, ?string $phone, ?string $email, User $actor): array
    {
        $user = match (true) {
            $phone !== null && $phone !== '' => User::query()->wherePhone($phone)->orderBy('id')->first(),
            $email !== null && $email !== '' => User::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first(),
            default => null,
        };

        if ($user === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['phone' => [__('No account has this phone number or email.')]]);
        }

        $phones = DeviceToken::query()->where('user_id', $user->id)->where('app', $app);
        $withToken = (clone $phones)->whereNotNull('token')->count();
        $without = (clone $phones)->whereNull('token')->count();

        if ($withToken === 0) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['phone' => [$without > 0
                ? __('This person has the app but no phone with a push token. On the phone, allow notifications for the app and open it again.')
                : __('This person has no phone signed in to this app.')]]);
        }

        $id = (string) Str::uuid();
        $job = new SendPushNotification(
            (int) $user->id,
            $app,
            PushNotifier::translatable('Test notification'),
            PushNotifier::translatable('This is a test from TastyLife. If you can read it, notifications work on this phone.'),
            [],
            ['type' => 'push.test'],
            $id,
        );

        $error = null;
        try {
            $job->handle($this->gateway);
        } catch (Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 300);
            $this->monitor->handoverFailed('test notification', $e, (int) $user->id);
        }

        $this->audit->record('push.test_sent', $user, $actor, after: ['app' => $app, 'phones' => $withToken, 'handed_over' => $error === null]);

        return [
            'notification_id' => $id,
            'phones' => $withToken,
            'phones_without_token' => $without,
            'handed_over' => $error === null,
            'error' => $error,
            'reason' => $error === null ? null : PushReasons::HANDOVER_FAILED,
            // Without Kafka the results are already here; with it they follow.
            'results' => $this->monitor->recent(20, $id),
        ];
    }
}
