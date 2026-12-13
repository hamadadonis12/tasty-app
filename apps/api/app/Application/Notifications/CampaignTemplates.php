<?php

declare(strict_types=1);

namespace App\Application\Notifications;

use App\Models\MarketingCampaign;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Ready-made automatic campaigns (owner request, 13 Dec 2026: "make the
 * automatic push notifications work"), so turning them on is a review and a
 * click rather than writing each one from nothing.
 *
 * Each is added as a DRAFT: nothing is sent until someone with
 * admin.broadcast.send reads it on its campaign page and launches it. Once
 * added, it is an ordinary campaign: it can be edited, paused or cancelled,
 * and like every campaign it reaches only customers who agreed to offers
 * (and the consent record, when present), waits out quiet hours in each
 * customer's time zone (21:00 to 08:00) and counts towards the weekly limit
 * of marketing messages per customer (3).
 */
final class CampaignTemplates
{
    /** The time zone the lunchtime offer's hour is read in. */
    public const LUNCH_TIME_ZONE = 'Africa/Kinshasa';

    public const LUNCH_AT = '11:30';

    public function __construct(private readonly Campaigns $campaigns) {}

    /**
     * key => what the campaign is, as Campaigns::create() takes it (without send_at).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        $common = [
            'segment_id' => null,
            'channel_push' => true,
            'channel_inbox' => true,
            'channel_sms' => false,
            'respect_quiet_hours' => true,
            'quiet_start' => 21 * 60,
            'quiet_end' => 8 * 60,
            'frequency_cap' => 3,
            'deep_link_type' => 'screen',
        ];

        return [
            'cart_left' => $common + [
                'name' => 'Ready-made: bag left behind',
                'type' => 'automated',
                'trigger' => 'abandoned_bag',
                'trigger_delay' => 45,
                'deep_link_target' => 'bag',
                'variants' => [self::variant(
                    'Your bag is waiting',
                    '{first_name}, the dishes in your bag are still there. Finish your order in two taps.',
                    'Votre panier vous attend',
                    '{first_name}, les plats de votre panier sont toujours là. Terminez votre commande en deux gestes.',
                )],
            ],
            'first_order' => $common + [
                'name' => 'Ready-made: after the first order',
                'type' => 'automated',
                'trigger' => 'first_order',
                'trigger_delay' => 60,
                'deep_link_target' => 'home',
                'variants' => [self::variant(
                    'How was your first order?',
                    'Thank you for ordering with TastyLife, {first_name}! Find your next favourite among the restaurants near you.',
                    'Comment était votre première commande ?',
                    'Merci d\'avoir commandé sur TastyLife, {first_name} ! Trouvez votre prochain coup de cœur parmi les restaurants près de chez vous.',
                )],
            ],
            'gone_quiet' => $common + [
                'name' => 'Ready-made: no order for 30 days',
                'type' => 'automated',
                'trigger' => 'win_back',
                'trigger_delay' => 30,
                'deep_link_target' => 'offers',
                'variants' => [self::variant(
                    'We miss you, {first_name}',
                    'It has been a while. See what is new near you and the offers waiting for you.',
                    'Vous nous manquez, {first_name}',
                    'Cela fait un moment. Découvrez les nouveautés près de chez vous et les offres qui vous attendent.',
                )],
            ],
            'birthday' => $common + [
                'name' => 'Ready-made: birthday',
                'type' => 'automated',
                'trigger' => 'birthday',
                'trigger_delay' => null,
                'deep_link_target' => 'offers',
                'variants' => [self::variant(
                    'Happy birthday, {first_name}!',
                    'The whole TastyLife team wishes you a great day. Treat yourself to something good today.',
                    'Joyeux anniversaire, {first_name} !',
                    'Toute l\'équipe TastyLife vous souhaite une belle journée. Faites-vous plaisir aujourd\'hui.',
                )],
            ],
            'lunchtime' => $common + [
                'name' => 'Ready-made: daily lunchtime offer',
                'type' => 'recurring',
                'recurrence' => 'daily',
                'deep_link_target' => 'offers',
                'variants' => [self::variant(
                    'Lunchtime!',
                    'Hungry, {first_name}? See today\'s offers near you and get lunch delivered.',
                    'C\'est l\'heure du déjeuner !',
                    'Une petite faim, {first_name} ? Découvrez les offres du jour près de chez vous et faites-vous livrer.',
                )],
            ],
        ];
    }

    /**
     * Each ready-made campaign, and the campaign made from it if there is
     * one that is not cancelled or finished.
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $added = MarketingCampaign::query()->whereNotNull('template')
            ->whereNotIn('status', ['cancelled', 'completed'])
            ->orderByDesc('id')->get()
            ->unique(fn (MarketingCampaign $c): string => (string) $c->getAttribute('template'))
            ->keyBy(fn (MarketingCampaign $c): string => (string) $c->getAttribute('template'));

        $out = [];
        foreach (self::all() as $key => $t) {
            $campaign = $added->get($key);
            $variant = $t['variants'][0];
            $out[] = [
                'key' => $key,
                'name' => $t['name'],
                'type' => $t['type'],
                'trigger' => $t['trigger'] ?? null,
                'trigger_delay' => $t['trigger_delay'] ?? null,
                'recurrence' => $t['recurrence'] ?? null,
                'send_time' => $t['type'] === 'recurring' ? self::LUNCH_AT : null,
                'time_zone' => $t['type'] === 'recurring' ? self::LUNCH_TIME_ZONE : null,
                'title_en' => $variant['title_en'],
                'body_en' => $variant['body_en'],
                'title_fr' => $variant['title_fr'],
                'body_fr' => $variant['body_fr'],
                'campaign' => $campaign === null ? null : [
                    'id' => $campaign->getAttribute('public_id'),
                    'status' => $campaign->getAttribute('status'),
                ],
            ];
        }

        return $out;
    }

    /**
     * Add one as a draft, or return the one already added.
     *
     * @return array{campaign: MarketingCampaign, created: bool}
     */
    public function add(string $key, User $actor): array
    {
        $template = self::all()[$key] ?? null;
        if ($template === null) {
            throw new \InvalidArgumentException("Unknown campaign template {$key}.");
        }

        return DB::transaction(function () use ($key, $template, $actor): array {
            // One at a time per template, so a double click adds one.
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['marketing:template:'.$key]);

            $existing = MarketingCampaign::query()->where('template', $key)
                ->whereNotIn('status', ['cancelled', 'completed'])->latest('id')->first();
            if ($existing !== null) {
                return ['campaign' => $existing, 'created' => false];
            }

            if ($template['type'] === 'recurring') {
                $template['send_at'] = self::nextLunch()->toIso8601String();
            }

            $campaign = $this->campaigns->create($template, $actor);
            $campaign->forceFill(['template' => $key])->save();

            return ['campaign' => $campaign, 'created' => true];
        });
    }

    /** The next 11:30 in Kinshasa, as UTC. */
    public static function nextLunch(?CarbonImmutable $now = null): CarbonImmutable
    {
        $now ??= CarbonImmutable::now();
        [$hour, $minute] = array_map('intval', explode(':', self::LUNCH_AT));
        $at = $now->setTimezone(self::LUNCH_TIME_ZONE)->setTime($hour, $minute);

        return ($at->lte($now) ? $at->addDay() : $at)->utc();
    }

    /** @return array{code: string, split_percent: int, title_en: string, body_en: string, title_fr: string, body_fr: string} */
    private static function variant(string $titleEn, string $bodyEn, string $titleFr, string $bodyFr): array
    {
        return ['code' => 'A', 'split_percent' => 100, 'title_en' => $titleEn, 'body_en' => $bodyEn, 'title_fr' => $titleFr, 'body_fr' => $bodyFr];
    }
}
