<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Help answers that match the app (TL-031, TL-049).
 *
 * The first answers said mobile money was "in demo mode" and that an order on
 * its way could be found in Orders before the app showed it there. This
 * rewrites those two answers - only while they still read as they were
 * first written, so an administrator's own edit is kept - and adds the
 * questions customers ask most: paying, cancelling, refunds, a problem with
 * an order, collecting it, ordering for later and the account. An answer an
 * administrator already wrote under the same name is left alone.
 */
return new class extends Migration
{
    /** The text the first two answers were written with. */
    private const FIRST = [
        'track-my-order' => ['How do I track my order?', 'Open Orders and tap the order on its way. Its status updates live as the restaurant and the driver move it along.'],
        'mobile-money' => ['Which mobile-money services work?', 'M-Pesa, Orange Money and Airtel Money are offered at checkout. Payment is in demo mode for now: nothing is charged.'],
    ];

    private const FIRST_FR = [
        'track-my-order' => ['Comment suivre ma commande ?', 'Ouvrez Commandes et touchez la commande en cours. Son statut se met à jour en direct à mesure que le restaurant et le livreur avancent.'],
        'mobile-money' => ['Quels services de mobile money fonctionnent ?', 'M-Pesa, Orange Money et Airtel Money sont proposés au paiement. Le paiement est en mode démo pour l’instant : rien n’est débité.'],
    ];

    public function up(): void
    {
        $now = now();
        $position = (int) DB::table('help_articles')->max('position');

        foreach ($this->articles() as [$slug, $category, $titleEn, $titleFr, $bodyEn, $bodyFr]) {
            $row = DB::table('help_articles')->where('slug', $slug)->first();

            if ($row === null) {
                DB::table('help_articles')->insert(['public_id' => (string) Str::uuid(), 'slug' => $slug, 'category' => $category,
                    'title_en' => $titleEn, 'title_fr' => $titleFr, 'body_en' => $bodyEn, 'body_fr' => $bodyFr,
                    'published' => true, 'position' => ++$position, 'created_at' => $now, 'updated_at' => $now]);

                continue;
            }

            if (isset(self::FIRST[$slug]) && $row->body_en === self::FIRST[$slug][1]) {
                DB::table('help_articles')->where('slug', $slug)->update([
                    'title_en' => $titleEn, 'title_fr' => $titleFr, 'body_en' => $bodyEn, 'body_fr' => $bodyFr, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        $articles = $this->articles();

        foreach ($articles as [$slug, , $titleEn, , $bodyEn]) {
            $row = DB::table('help_articles')->where('slug', $slug)->first();
            if ($row === null || $row->body_en !== $bodyEn) {
                continue;
            }

            if (isset(self::FIRST[$slug])) {
                DB::table('help_articles')->where('slug', $slug)->update([
                    'title_en' => self::FIRST[$slug][0], 'body_en' => self::FIRST[$slug][1],
                    'title_fr' => self::FIRST_FR[$slug][0], 'body_fr' => self::FIRST_FR[$slug][1], 'updated_at' => now(),
                ]);
            } elseif ($slug !== 'handover-code') {
                DB::table('help_articles')->where('slug', $slug)->delete();
            }
        }
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}> */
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
};
