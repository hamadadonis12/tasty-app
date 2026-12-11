<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Application\Cities\CityDirectory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The reference data TastyLife starts with: Kinshasa and its communes, the
 * cuisine and tag lists, loyalty tiers, support teams and targets, and the
 * first help articles (audits G-117, G-111, G-127, G-129).
 *
 * The migrations that created these tables insert the same rows. This exists
 * so a database emptied of them (a restore without reference data, a test
 * that truncates every table) can be put back, and it is safe to run on every
 * deploy: a row is only added when its code is missing, so nothing an
 * administrator changed or switched off is ever overwritten.
 */
final class ReferenceDataSeeder extends Seeder
{
    public const COMMUNES = [
        'Bandalungwa', 'Barumbu', 'Bumbu', 'Gombe', 'Kalamu', 'Kasa-Vubu', 'Kimbanseke', 'Kinshasa',
        'Kintambo', 'Kisenso', 'Lemba', 'Limete', 'Lingwala', 'Makala', 'Maluku', 'Masina',
        'Matete', 'Mont-Ngafula', 'Ndjili', 'Ngaba', 'Ngaliema', 'Ngiri-Ngiri', 'Nsele', 'Selembao',
    ];

    public const CUISINES = [
        ['congolese', 'Congolese', 'Congolaise'], ['grill', 'Grill', 'Grillades'], ['burgers', 'Burgers', 'Burgers'],
        ['pizza', 'Pizza', 'Pizza'], ['chicken', 'Chicken', 'Poulet'], ['seafood', 'Seafood', 'Fruits de mer'],
        ['lebanese', 'Lebanese', 'Libanaise'], ['indian', 'Indian', 'Indienne'], ['chinese', 'Chinese', 'Chinoise'],
        ['breakfast', 'Breakfast', 'Petit-déjeuner'], ['desserts', 'Desserts', 'Desserts'], ['drinks', 'Drinks', 'Boissons'],
        // The app's own categories and moods match on these codes (QA
        // TL-024, TL-044): Home's Shawarma, Salads and Crêpes circles,
        // Explore's Cafés tile, Find My Craving's Italian and Asian.
        ['shawarma', 'Shawarma', 'Shawarma'], ['salads', 'Salads', 'Salades'], ['crepes', 'Crêpes & waffles', 'Crêpes et gaufres'],
        ['italian', 'Italian', 'Italienne'], ['asian', 'Asian', 'Asiatique'], ['cafe', 'Café', 'Café'],
    ];

    public const TAGS = [
        ['family-friendly', 'Family friendly', 'Familial'], ['late-night', 'Late night', 'Tard le soir'],
        ['quick-bite', 'Quick bite', 'Sur le pouce'], ['healthy', 'Healthy', 'Sain'],
        ['local-favourite', 'Local favourite', 'Incontournable local'], ['halal', 'Halal', 'Halal'],
        // Moods (QA TL-044).
        ['spicy', 'Spicy', 'Épicé'], ['comfort', 'Comfort food', 'Réconfortant'],
        ['cheap-eats', 'Cheap eats', 'Petits prix'], ['date-night', 'Date night', 'En amoureux'],
    ];

    public const TIERS = [['bronze', 'Bronze', 'Bronze', 0, 100], ['silver', 'Silver', 'Argent', 500, 125], ['gold', 'Gold', 'Or', 2000, 150]];

    public const TARGETS = [['urgent', 5, 60], ['high', 15, 240], ['normal', 60, 1440], ['low', 240, 4320]];

    public const TEAMS = [['operations', 'Operations'], ['customer-care', 'Customer care'], ['restaurant-success', 'Restaurant success']];

    public function run(): void
    {
        $now = now();
        $kinshasa = app(CityDirectory::class)->default();

        if ($kinshasa->getAttribute('code') === 'kinshasa') {
            foreach (self::COMMUNES as $i => $name) {
                $this->missing('districts', ['city_id' => $kinshasa->getKey(), 'code' => Str::slug($name)],
                    ['public_id' => (string) Str::uuid(), 'name' => $name, 'position' => $i, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        foreach (['cuisines' => self::CUISINES, 'tags' => self::TAGS] as $table => $rows) {
            foreach ($rows as $i => [$code, $en, $fr]) {
                $this->missing($table, ['code' => $code],
                    ['public_id' => (string) Str::uuid(), 'name_en' => $en, 'name_fr' => $fr, 'position' => $i, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        foreach (self::TIERS as [$code, $en, $fr, $min, $multiplier]) {
            $this->missing('loyalty_tiers', ['code' => $code], ['public_id' => (string) Str::uuid(), 'name_en' => $en, 'name_fr' => $fr,
                'min_points' => $min, 'earn_multiplier_percent' => $multiplier, 'created_at' => $now, 'updated_at' => $now]);
        }

        foreach (self::TARGETS as [$priority, $response, $resolution]) {
            $this->missing('support_sla_targets', ['priority' => $priority],
                ['response_minutes' => $response, 'resolution_minutes' => $resolution, 'created_at' => $now, 'updated_at' => $now]);
        }

        foreach (self::TEAMS as [$code, $name]) {
            $this->missing('support_teams', ['code' => $code],
                ['public_id' => (string) Str::uuid(), 'name' => $name, 'city_id' => $kinshasa->getKey(), 'created_at' => $now, 'updated_at' => $now]);
        }

        // The first articles only when there are none at all: an
        // administrator who removed them meant it.
        if (! DB::table('help_articles')->exists()) {
            foreach ($this->articles() as $i => [$slug, $category, $titleEn, $titleFr, $bodyEn, $bodyFr]) {
                DB::table('help_articles')->insert(['public_id' => (string) Str::uuid(), 'slug' => $slug, 'category' => $category,
                    'title_en' => $titleEn, 'title_fr' => $titleFr, 'body_en' => $bodyEn, 'body_fr' => $bodyFr,
                    'published' => true, 'position' => $i, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $key
     * @param  array<string, mixed>  $values
     */
    private function missing(string $table, array $key, array $values): void
    {
        if (! DB::table($table)->where($key)->exists()) {
            DB::table($table)->insert($key + $values);
        }
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}> */
    private function articles(): array
    {
        return [
            ['track-my-order', 'orders', 'How do I track my order?', 'Comment suivre ma commande ?',
                'Open Orders and tap the order on its way. Its status updates live as the restaurant and the driver move it along.',
                'Ouvrez Commandes et touchez la commande en cours. Son statut se met à jour en direct à mesure que le restaurant et le livreur avancent.'],
            ['handover-code', 'delivery', 'What is the handover code?', 'Qu’est-ce que le code de remise ?',
                'Once a driver has collected your order, tracking shows "Show my code". Read the code out to the driver at your door. Asking for a new one stops the old one working.',
                'Une fois votre commande récupérée par le livreur, le suivi affiche « Afficher mon code ». Lisez ce code au livreur à votre porte. En demander un nouveau désactive l’ancien.'],
            ['mobile-money', 'payments', 'Which mobile-money services work?', 'Quels services de mobile money fonctionnent ?',
                'M-Pesa, Orange Money and Airtel Money are offered at checkout. Payment is in demo mode for now: nothing is charged.',
                'M-Pesa, Orange Money et Airtel Money sont proposés au paiement. Le paiement est en mode démo pour l’instant : rien n’est débité.'],
        ];
    }
}
