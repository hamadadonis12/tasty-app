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

        ShippedTextInFiveLanguages::apply();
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

    /**
     * The same answers as the migration that last changed them
     * (2026_12_11_120000_help_articles_match_the_app, TL-049).
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>
     */
    private function articles(): array
    {
        return [
            ['track-my-order', 'orders', 'How do I track my order?',
                'Comment suivre ma commande ?',
                'While your order is on its way it is at the top of the Orders tab, and in the bar above the tabs. Tap it to follow it live as the restaurant and the driver move it along.',
                'Tant que votre commande est en cours, elle est en haut de l’onglet Commandes et dans la barre au-dessus des onglets. Touchez-la pour la suivre en direct à mesure que le restaurant et le livreur avancent.'],
            ['handover-code', 'delivery', 'What is the handover code?',
                'Qu’est-ce que le code de remise ?',
                'Once a driver has collected your order, tracking shows "Show my code". Read the code out to the driver at your door. Asking for a new one stops the old one working.',
                'Une fois votre commande récupérée par le livreur, le suivi affiche « Afficher mon code ». Lisez ce code au livreur à votre porte. En demander un nouveau désactive l’ancien.'],
            ['mobile-money', 'payments', 'How can I pay?',
                'Comment payer ?',
                'Checkout shows the ways to pay that work for your order. You can always pay in cash: to the driver when your order arrives, or at the counter when you collect it. Mobile money (M-Pesa, Orange Money, Airtel Money) is shown at checkout only where it is available; a mobile-money order goes to the restaurant once it is paid.',
                'Le paiement affiche les moyens de payer disponibles pour votre commande. Vous pouvez toujours payer en espèces : au livreur à l’arrivée de votre commande, ou au comptoir si vous la retirez vous-même. Le mobile money (M-Pesa, Orange Money, Airtel Money) n’apparaît au paiement que là où il est disponible ; une commande payée par mobile money part au restaurant une fois payée.'],
            ['cancel-order', 'orders', 'Can I cancel my order?',
                'Puis-je annuler ma commande ?',
                'Yes, from the order page, until the restaurant accepts it. An order for later can be cancelled until it is sent to the restaurant. After that, ask for help on the order from Help & support.',
                'Oui, depuis la page de la commande, tant que le restaurant ne l’a pas acceptée. Une commande programmée peut être annulée tant qu’elle n’a pas été envoyée au restaurant. Ensuite, demandez de l’aide sur la commande depuis Aide et assistance.'],
            ['refunds', 'payments', 'How do refunds work?',
                'Comment fonctionnent les remboursements ?',
                'If an order is cancelled before it reaches you, you do not pay for it. Paid in cash: there is nothing to refund. Paid by mobile money: the refund starts automatically and goes back to the number that paid. Points you used are given back. If a refund has not arrived after 7 days, send us a message with your order reference.',
                'Si une commande est annulée avant de vous parvenir, vous ne la payez pas. Payée en espèces : il n’y a rien à rembourser. Payée par mobile money : le remboursement part automatiquement vers le numéro qui a payé. Les points utilisés vous sont rendus. Si un remboursement n’est pas arrivé après 7 jours, écrivez-nous avec la référence de la commande.'],
            ['order-problem', 'orders', 'Something is wrong with my order',
                'Il y a un problème avec ma commande',
                'Open Help & support and tap Send us a message. Choose the order, say what went wrong and send. You get a request reference, and our answer appears under My requests and as a notification.',
                'Ouvrez Aide et assistance et touchez Nous écrire. Choisissez la commande, décrivez le problème et envoyez. Vous recevez une référence de demande, et notre réponse apparaît dans Mes demandes et en notification.'],
            ['pick-up', 'delivery', 'Can I collect my order myself?',
                'Puis-je retirer ma commande moi-même ?',
                'Yes, where the restaurant offers it: choose Pick up at checkout. There is no delivery fee. You are told when it is ready; show your order reference at the counter.',
                'Oui, si le restaurant le propose : choisissez À emporter au paiement. Il n’y a pas de frais de livraison. Vous êtes prévenu quand elle est prête ; montrez la référence de la commande au comptoir.'],
            ['order-for-later', 'orders', 'Can I order for later?',
                'Puis-je commander pour plus tard ?',
                'Yes: at checkout choose Schedule for later and pick a time. The order is sent to the restaurant shortly before that time, and you can cancel it until then.',
                'Oui : au paiement, choisissez Programmer pour plus tard et choisissez une heure. La commande est envoyée au restaurant peu avant cette heure, et vous pouvez l’annuler jusque-là.'],
            ['my-account', 'account', 'How do I change my details or delete my account?',
                'Comment modifier mes informations ou supprimer mon compte ?',
                'Open Profile, then Personal information to change your name and email. Your phone number is how you sign in, so send us a message to change it. Delete my account is at the end of Profile and in Settings.',
                'Ouvrez Profil, puis Informations personnelles pour modifier votre nom et votre e-mail. Votre numéro de téléphone sert à vous connecter : écrivez-nous pour le changer. Supprimer mon compte se trouve en bas de Profil et dans Réglages.'],
        ];
    }
}
