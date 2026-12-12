<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Application\Notifications\CampaignAudience;
use App\Domain\Providers\SmsSender;
use App\Models\MarketingMessage;
use App\Models\MarketingVariant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * The SMS copy of one campaign message (close-out: marketing and push).
 *
 * Only when the campaign asked for SMS, MARKETING_SMS_ENABLED is on and an
 * SMS provider is set up. Sent once: sms_sent_at is set when the provider
 * took it. The customer's agreement to offers is asked again first.
 */
final class SendCampaignSms implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [30, 120];

    public function __construct(public readonly int $messageId) {}

    public function handle(SmsSender $sms, CampaignAudience $audience): void
    {
        $message = MarketingMessage::query()->find($this->messageId);
        if ($message === null || $message->getAttribute('sms_sent_at') !== null || ! config('marketing.sms_enabled') || ! $sms->isConfigured()) {
            return;
        }

        $userId = (int) $message->getAttribute('user_id');
        if (! $message->getAttribute('is_test') && $audience->stillReachable([$userId]) === []) {
            return;
        }

        $phone = $audience->profiles([$userId])[$userId]['phone'] ?? null;
        $variant = MarketingVariant::query()->find($message->getAttribute('variant_id'));
        if ($phone === null || $variant === null) {
            return;
        }

        [$title, $body] = $variant->textFor((string) $message->getAttribute('locale'));
        $result = $sms->send($phone, mb_substr($title.': '.$body, 0, 300));

        if ($result['delivered']) {
            $message->forceFill(['sms_sent_at' => now()])->save();
        } else {
            Log::warning('A campaign SMS was not sent.', ['message' => $message->getAttribute('public_id'), 'provider' => $result['provider']]);
        }
    }
}
