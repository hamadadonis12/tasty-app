<?php

declare(strict_types=1);

namespace App\Application\Notifications;

use App\Application\Audit\AuditLogger;
use App\Domain\Providers\SmsSender;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Jobs\SendCampaignBatch;
use App\Models\MarketingCampaign;
use App\Models\MarketingMessage;
use App\Models\MarketingRun;
use App\Models\MarketingSegment;
use App\Models\User;
use App\Support\Localized;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Marketing campaigns: writing, launching, pausing and stopping them, and
 * the clock that starts their sendings (close-out: marketing and push).
 *
 * Kinds:
 * - one_off: sent once, now or at a chosen time;
 * - recurring: sent every day or every week at the chosen time, until an
 *   optional end date;
 * - automated: sent to each customer when something happens - a bag left
 *   behind for X minutes, a first order delivered, no order for N days, a
 *   birthday. Checked every five minutes (`marketing:triggers`).
 *
 * Statuses: draft → scheduled (waiting for its time) → running → completed;
 * paused and cancelled from scheduled or running. Only a draft, scheduled or
 * paused campaign can be edited; a sending in progress keeps its text.
 *
 * Every change is on the audit trail. Launching additionally needs the
 * "send messages to many people" permission (the controller checks).
 */
final class Campaigns
{
    public const TYPES = ['one_off', 'recurring', 'automated'];

    public const TRIGGERS = ['abandoned_bag', 'first_order', 'win_back', 'birthday'];

    public const SCREENS = ['home', 'offers', 'bag', 'orders', 'loyalty', 'favourites', 'search'];

    public function __construct(
        private readonly CampaignAudience $audience,
        private readonly CampaignDelivery $delivery,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{people: int, with_app: int} */
    public function preview(array $rules): array
    {
        return $this->audience->count(SegmentRules::normalise($rules));
    }

    /**
     * @param  array<string, mixed>  $data  validated by the controller
     */
    public function create(array $data, User $actor): MarketingCampaign
    {
        $attributes = $this->attributes($data);

        return DB::transaction(function () use ($attributes, $data, $actor): MarketingCampaign {
            $campaign = MarketingCampaign::create($attributes + ['status' => 'draft', 'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey()]);
            $this->writeVariants($campaign, $data['variants']);

            $this->audit->record('marketing.campaign_created', $campaign, $actor, after: $this->summary($campaign));

            return $campaign->load('variants');
        });
    }

    /**
     * A campaign that is no longer a draft was approved by someone allowed
     * to message many people; only such a person ($mayChangeLaunched) may
     * change it.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(MarketingCampaign $campaign, array $data, User $actor, bool $mayChangeLaunched = false): MarketingCampaign
    {
        return DB::transaction(function () use ($campaign, $data, $actor, $mayChangeLaunched): MarketingCampaign {
            $campaign = MarketingCampaign::query()->whereKey($campaign->getKey())->lockForUpdate()->firstOrFail();

            // Checked again on the locked row: launched in the meantime, it
            // needs the right to send to many people (security review).
            if (! $mayChangeLaunched && $campaign->getAttribute('status') !== 'draft') {
                throw DomainException::of(ErrorCode::Forbidden);
            }

            if (! in_array($campaign->getAttribute('status'), ['draft', 'scheduled', 'paused'], true)) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'hint' => __('Only a draft, scheduled or paused campaign can be changed.'),
                ]);
            }

            $before = $this->summary($campaign);
            $attributes = $this->attributes($data, $campaign);
            if ($campaign->getAttribute('status') === 'scheduled' && $attributes['type'] !== 'automated') {
                $attributes['next_run_at'] = $this->firstRunAt($attributes);
            }

            $campaign->forceFill($attributes + ['updated_by' => $actor->getKey()])->save();
            $campaign->variants()->delete();
            $this->writeVariants($campaign, $data['variants']);

            $this->audit->record('marketing.campaign_updated', $campaign, $actor, before: $before, after: $this->summary($campaign));

            return $campaign->load('variants');
        });
    }

    /**
     * Start it: a one-off now, or wait for its time; a recurring one waits
     * for its first time; an automated one starts watching.
     */
    public function launch(MarketingCampaign $campaign, User $actor): MarketingCampaign
    {
        return DB::transaction(function () use ($campaign, $actor): MarketingCampaign {
            $campaign = MarketingCampaign::query()->whereKey($campaign->getKey())->lockForUpdate()->firstOrFail();

            if ($campaign->getAttribute('status') !== 'draft') {
                throw DomainException::of(ErrorCode::InvalidStageTransition, ['hint' => __('Only a draft campaign can be launched.')]);
            }

            if ($campaign->getAttribute('type') !== 'automated') {
                $reach = $this->audience->count(CampaignDelivery::rulesOf($campaign));
                if ($reach['people'] === 0) {
                    throw DomainException::of(ErrorCode::ValidationFailed, [
                        'segment_id' => [__('Nobody would receive this campaign. Choose another segment.')],
                    ]);
                }
            }

            $type = (string) $campaign->getAttribute('type');
            $firstRun = $type === 'automated' ? null : $this->firstRunAt($campaign->getAttributes());
            $campaign->forceFill([
                'status' => $type === 'automated' ? 'running' : 'scheduled',
                'next_run_at' => $firstRun,
                'launched_by' => $actor->getKey(),
                'launched_at' => now(),
            ])->save();

            $this->audit->record('marketing.campaign_launched', $campaign, $actor, after: $this->summary($campaign) + [
                'first_run_at' => $firstRun?->toIso8601String(),
            ]);

            // "Send now": the first sending starts at once.
            if ($firstRun !== null && $firstRun->lte(now())) {
                $this->startRun($campaign);
            }

            return $campaign;
        });
    }

    public function pause(MarketingCampaign $campaign, User $actor): MarketingCampaign
    {
        return $this->move($campaign, ['scheduled', 'running'], 'paused', 'marketing.campaign_paused', $actor);
    }

    /**
     * Carry on: back to waiting for its next time, or running; a sending
     * that was cut short by the pause carries on from where it stopped.
     */
    public function resume(MarketingCampaign $campaign, User $actor): MarketingCampaign
    {
        return DB::transaction(function () use ($campaign, $actor): MarketingCampaign {
            $campaign = MarketingCampaign::query()->whereKey($campaign->getKey())->lockForUpdate()->firstOrFail();
            if ($campaign->getAttribute('status') !== 'paused') {
                throw DomainException::of(ErrorCode::InvalidStageTransition, ['hint' => __('Only a paused campaign can be resumed.')]);
            }

            $unfinished = MarketingRun::query()->where('campaign_id', $campaign->getKey())->whereIn('status', ['queued', 'sending', 'failed'])->latest('id')->first();
            $to = $campaign->getAttribute('type') === 'automated' || $unfinished !== null ? 'running' : 'scheduled';
            $campaign->forceFill(['status' => $to])->save();

            if ($unfinished !== null) {
                $generation = (int) $unfinished->getAttribute('generation') + 1;
                $unfinished->forceFill(['status' => 'sending', 'finished_at' => null, 'generation' => $generation, 'progress_at' => now()])->save();
                $id = (int) $unfinished->getKey();
                DB::afterCommit(fn () => SendCampaignBatch::dispatch($id, $generation));
            }

            $this->audit->record('marketing.campaign_resumed', $campaign, $actor, before: ['status' => 'paused'], after: ['status' => $to]);

            return $campaign;
        });
    }

    /** Stop for good. Messages held back by quiet hours are dropped. */
    public function cancel(MarketingCampaign $campaign, User $actor): MarketingCampaign
    {
        return DB::transaction(function () use ($campaign, $actor): MarketingCampaign {
            $campaign = $this->move($campaign, ['draft', 'scheduled', 'running', 'paused'], 'cancelled', 'marketing.campaign_cancelled', $actor);
            $campaign->forceFill(['next_run_at' => null])->save();
            MarketingRun::query()->where('campaign_id', $campaign->getKey())->whereIn('status', ['queued', 'sending', 'failed'])
                ->update(['status' => 'cancelled', 'finished_at' => now(), 'updated_at' => now()]);
            MarketingMessage::query()->where('campaign_id', $campaign->getKey())->where('status', 'deferred')
                ->update(['status' => 'skipped', 'skip_reason' => 'campaign_stopped']);

            return $campaign;
        });
    }

    /**
     * Send the campaign to staff accounts on the test list, now, whatever
     * their settings. Never counted in results.
     *
     * @param  list<int>  $userIds  already checked against the test list
     */
    public function test(MarketingCampaign $campaign, array $userIds, User $actor): int
    {
        $campaign->loadMissing('variants');
        $sent = $this->delivery->sendTest($campaign, $userIds);

        $this->audit->record('marketing.campaign_test_sent', $campaign, $actor, after: ['recipients' => count($userIds)]);

        return $sent;
    }

    /**
     * The clock (`marketing:tick`, every minute): start the sendings that
     * are due, then release messages whose quiet hours are over.
     *
     * @return array{runs: int, released: int}
     */
    public function tick(): array
    {
        $runs = 0;
        $due = MarketingCampaign::query()
            ->whereIn('status', ['scheduled', 'running'])
            ->whereIn('type', ['one_off', 'recurring'])
            ->whereNotNull('next_run_at')
            ->where('next_run_at', '<=', now())
            ->orderBy('next_run_at')
            ->limit(50)
            ->pluck('id');

        foreach ($due as $id) {
            DB::transaction(function () use ($id, &$runs): void {
                $campaign = MarketingCampaign::query()->whereKey($id)->lockForUpdate()->first();
                if ($campaign !== null && in_array($campaign->getAttribute('status'), ['scheduled', 'running'], true)
                    && $campaign->getAttribute('next_run_at')?->lte(now())) {
                    $this->startRun($campaign);
                    $runs++;
                }
            });
        }

        $released = $this->delivery->releaseDeferred();

        return ['runs' => $runs, 'released' => $released['sent']];
    }

    /**
     * Automated campaigns (`marketing:triggers`, every five minutes).
     *
     * @return int messages handled
     */
    public function runTriggers(): int
    {
        $handled = 0;
        $limit = max(1, (int) config('marketing.trigger_round_limit', 1000));

        $campaigns = MarketingCampaign::query()->where('type', 'automated')->where('status', 'running')
            ->with(['variants', 'segment'])->get();

        foreach ($campaigns as $campaign) {
            $people = $this->audience->triggered(
                (string) $campaign->getAttribute('trigger'),
                (int) ($campaign->getAttribute('trigger_delay') ?? self::defaultDelay((string) $campaign->getAttribute('trigger'))),
                CampaignDelivery::rulesOf($campaign),
                $limit,
            );
            $handled += $this->delivery->sendTriggered($campaign, $people);
        }

        return $handled;
    }

    /** Minutes for a bag or a first order, days for win-back; unused for birthdays. */
    public static function defaultDelay(string $trigger): int
    {
        return match ($trigger) {
            'abandoned_bag' => 45,
            'first_order' => 60,
            'win_back' => 30,
            default => 0,
        };
    }

    /** Starts one sending. Inside the caller's transaction, holding the campaign's lock. */
    private function startRun(MarketingCampaign $campaign): void
    {
        $run = MarketingRun::create([
            'campaign_id' => $campaign->getKey(),
            'status' => 'queued',
            'audience' => $this->audience->count(CampaignDelivery::rulesOf($campaign))['people'],
            'progress_at' => now(),
        ]);

        $next = null;
        if ($campaign->getAttribute('type') === 'recurring') {
            $next = CarbonImmutable::instance($campaign->getAttribute('next_run_at') ?? now());
            $step = $campaign->getAttribute('recurrence') === 'weekly' ? 7 : 1;
            do {
                $next = $next->addDays($step);
            } while ($next->lte(now()));
            $ends = $campaign->getAttribute('recurrence_ends_at');
            if ($ends !== null && $next->gt($ends)) {
                $next = null;
            }
        }

        $campaign->forceFill(['status' => 'running', 'next_run_at' => $next])->save();

        $id = (int) $run->getKey();
        DB::afterCommit(fn () => SendCampaignBatch::dispatch($id));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function firstRunAt(array $attributes): CarbonImmutable
    {
        $at = $attributes['send_at'] ?? null;
        if ($at === null) {
            return CarbonImmutable::now();
        }

        $at = CarbonImmutable::parse($at);

        if ($at->gte(now())) {
            return $at;
        }

        /*
         * A daily or weekly campaign whose first time has passed (launched
         * after it, or resumed from a draft written days ago) keeps its time
         * of day: the next 11:30, not "now". Starting it now made every later
         * sending follow at the launch time, so a lunchtime offer launched at
         * 15:00 went out at 15:00 every day.
         */
        if (($attributes['type'] ?? null) === 'recurring') {
            $step = ($attributes['recurrence'] ?? null) === 'weekly' ? 7 : 1;
            while ($at->lt(now())) {
                $at = $at->addDays($step);
            }

            return $at;
        }

        return CarbonImmutable::now();
    }

    /**
     * @param  list<string>  $from
     */
    private function move(MarketingCampaign $campaign, array $from, string $to, string $action, User $actor): MarketingCampaign
    {
        return DB::transaction(function () use ($campaign, $from, $to, $action, $actor): MarketingCampaign {
            $campaign = MarketingCampaign::query()->whereKey($campaign->getKey())->lockForUpdate()->firstOrFail();
            $status = (string) $campaign->getAttribute('status');

            if (! in_array($status, $from, true)) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, ['from' => $status, 'to' => $to]);
            }

            $campaign->forceFill(['status' => $to])->save();
            $this->audit->record($action, $campaign, $actor, before: ['status' => $status], after: ['status' => $to]);

            return $campaign;
        });
    }

    /**
     * The campaign's own columns from the request, with the rules that hold
     * across fields.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data, ?MarketingCampaign $existing = null): array
    {
        $type = (string) $data['type'];
        $errors = [];

        $variants = array_values((array) $data['variants']);
        $codes = array_map(fn (array $v): string => (string) $v['code'], $variants);
        if (count(array_unique($codes)) !== count($codes)) {
            $errors['variants'] = [__('Each variant needs its own letter.')];
        }
        if (array_sum(array_map(fn (array $v): int => (int) $v['split_percent'], $variants)) !== 100) {
            $errors['variants'] = [__('The variants\' shares must add up to 100%.')];
        }

        if ($type === 'automated' && ! in_array($data['trigger'] ?? null, self::TRIGGERS, true)) {
            $errors['trigger'] = [__('Choose what starts this campaign.')];
        }
        if ($type === 'recurring' && ! in_array($data['recurrence'] ?? null, ['daily', 'weekly'], true)) {
            $errors['recurrence'] = [__('Choose how often it is sent.')];
        }
        // A daily or weekly campaign's first time may have passed: it keeps
        // its time of day and starts at the next one (firstRunAt).
        if (($data['send_at'] ?? null) !== null && $type === 'one_off' && CarbonImmutable::parse($data['send_at'])->lt(now()->subMinutes(5))) {
            $errors['send_at'] = [__('The sending time is in the past.')];
        }

        $channels = [
            'channel_push' => (bool) ($data['channel_push'] ?? true),
            'channel_inbox' => (bool) ($data['channel_inbox'] ?? true),
            'channel_sms' => (bool) ($data['channel_sms'] ?? false),
        ];
        if (! in_array(true, $channels, true)) {
            $errors['channel_push'] = [__('Choose at least one way to send it.')];
        }
        if ($channels['channel_sms'] && (! config('marketing.sms_enabled') || ! app(SmsSender::class)->isConfigured())) {
            $errors['channel_sms'] = [__('SMS is not set up for marketing.')];
        }

        $linkType = $data['deep_link_type'] ?? null;
        $linkTarget = isset($data['deep_link_target']) ? trim((string) $data['deep_link_target']) : null;
        if ($linkType !== null && ($linkTarget === null || $linkTarget === '')) {
            $errors['deep_link_target'] = [__('Say where the link opens.')];
        }
        if ($linkType === 'screen' && $linkTarget !== null && ! in_array($linkTarget, self::SCREENS, true)) {
            $errors['deep_link_target'] = [__('That screen does not exist in the app.')];
        }
        if (in_array($linkType, ['restaurant', 'dish'], true) && $linkTarget !== null && preg_match('/^[0-9a-f-]{36}$/i', $linkTarget) !== 1) {
            $errors['deep_link_target'] = [__('A restaurant or dish link needs its id.')];
        }

        $segmentId = null;
        if (($data['segment_id'] ?? null) !== null) {
            $segmentId = MarketingSegment::query()->where('public_id', $data['segment_id'])->whereNull('archived_at')->value('id');
            if ($segmentId === null) {
                $errors['segment_id'] = [__('That segment does not exist.')];
            }
        }

        if ($errors !== []) {
            throw DomainException::of(ErrorCode::ValidationFailed, $errors);
        }

        return [
            'name' => trim((string) $data['name']),
            'type' => $type,
            'trigger' => $type === 'automated' ? $data['trigger'] : null,
            'trigger_delay' => $type === 'automated' && ($data['trigger_delay'] ?? null) !== null ? (int) $data['trigger_delay'] : null,
            'segment_id' => $segmentId,
            'image_url' => ($data['image_url'] ?? null) ?: null,
            'deep_link_type' => $linkType,
            'deep_link_target' => $linkType === null ? null : $linkTarget,
            'send_at' => $type === 'automated' ? null : ($data['send_at'] ?? null),
            'recurrence' => $type === 'recurring' ? $data['recurrence'] : null,
            'recurrence_ends_at' => $type === 'recurring' ? ($data['recurrence_ends_at'] ?? null) : null,
            'respect_quiet_hours' => (bool) ($data['respect_quiet_hours'] ?? true),
            'quiet_start' => (int) ($data['quiet_start'] ?? $existing?->getAttribute('quiet_start') ?? 21 * 60),
            'quiet_end' => (int) ($data['quiet_end'] ?? $existing?->getAttribute('quiet_end') ?? 8 * 60),
            'frequency_cap' => (int) ($data['frequency_cap'] ?? $existing?->getAttribute('frequency_cap') ?? 3),
        ] + $channels;
    }

    /**
     * @param  array<int, array<string, mixed>>  $variants
     */
    private function writeVariants(MarketingCampaign $campaign, array $variants): void
    {
        foreach ($variants as $variant) {
            $campaign->variants()->create([
                'code' => (string) $variant['code'],
                'split_percent' => (int) $variant['split_percent'],
                'title_en' => trim((string) $variant['title_en']),
                'body_en' => trim((string) $variant['body_en']),
                'title_fr' => trim((string) $variant['title_fr']),
                'body_fr' => trim((string) $variant['body_fr']),
                ...Localized::values($variant, ['title', 'body']),
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function summary(MarketingCampaign $campaign): array
    {
        return [
            'name' => $campaign->getAttribute('name'),
            'type' => $campaign->getAttribute('type'),
            'trigger' => $campaign->getAttribute('trigger'),
            'status' => $campaign->getAttribute('status'),
            'segment_id' => $campaign->getAttribute('segment_id'),
            'channels' => array_keys(array_filter([
                'push' => (bool) $campaign->getAttribute('channel_push'),
                'inbox' => (bool) $campaign->getAttribute('channel_inbox'),
                'sms' => (bool) $campaign->getAttribute('channel_sms'),
            ])),
            'send_at' => $campaign->getAttribute('send_at')?->toIso8601String(),
            'frequency_cap' => (int) $campaign->getAttribute('frequency_cap'),
        ];
    }
}
