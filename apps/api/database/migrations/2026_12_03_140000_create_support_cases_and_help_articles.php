<?php

declare(strict_types=1);

use App\Support\Migrations\RefuseToDropData;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * Support teams, cases with response and resolution targets, and help
 * articles (audit G-129).
 *
 * A driver's "I need help" and a customer's "Get help" each open a case. A
 * case belongs to a team, can be assigned to one person, and carries the time
 * by which it must be answered and resolved; a scheduled job flags the ones
 * that missed. Help articles are written by administrators in English and
 * French and shown in the customer app.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_teams', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('code', 40)->unique();
            $table->string('name', 80);
            $table->foreignId('city_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('active')->default(true);
            $table->timestampsTz();

            $table->index('city_id');
        });

        Schema::create('support_team_members', function (Blueprint $table): void {
            $table->foreignId('support_team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestampTz('created_at')->nullable();
            $table->primary(['support_team_id', 'user_id']);
            $table->index('user_id');
        });

        // Minutes to first answer and to resolution, by priority.
        Schema::create('support_sla_targets', function (Blueprint $table): void {
            $table->id();
            $table->string('priority', 16)->unique();
            $table->unsignedInteger('response_minutes');
            $table->unsignedInteger('resolution_minutes');
            $table->timestampsTz();
        });
        DB::statement('alter table support_sla_targets add constraint support_sla_targets_order check (response_minutes > 0 and resolution_minutes >= response_minutes)');

        $now = now();
        foreach ([['urgent', 5, 60], ['high', 15, 240], ['normal', 60, 1440], ['low', 240, 4320]] as [$priority, $response, $resolution]) {
            DB::table('support_sla_targets')->insert(['priority' => $priority, 'response_minutes' => $response,
                'resolution_minutes' => $resolution, 'created_at' => $now, 'updated_at' => $now]);
        }

        $kinshasa = DB::table('cities')->where('is_default', true)->value('id');
        foreach ([['operations', 'Operations'], ['customer-care', 'Customer care'], ['restaurant-success', 'Restaurant success']] as [$code, $name]) {
            DB::table('support_teams')->insert(['public_id' => (string) Str::uuid(), 'code' => $code, 'name' => $name,
                'city_id' => $kinshasa, 'created_at' => $now, 'updated_at' => $now]);
        }

        Schema::create('support_cases', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('reference', 16)->unique();
            // driver_help | customer | dispute
            $table->string('source', 24);
            $table->string('topic_code', 40);
            // The requester's own words, stored as written.
            $table->text('message')->nullable();
            $table->string('priority', 16);
            // open | acknowledged | resolved
            $table->string('status', 16)->default('open');
            $table->foreignId('support_team_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('requester_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('city_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('delivery_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('dispute_id')->nullable()->constrained()->nullOnDelete();
            $table->timestampTz('opened_at');
            $table->timestampTz('respond_by');
            $table->timestampTz('resolve_by');
            $table->timestampTz('first_response_at')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampTz('response_breached_at')->nullable();
            $table->timestampTz('resolution_breached_at')->nullable();
            $table->string('resolution_code', 40)->nullable();
            $table->timestampsTz();

            $table->index(['status', 'respond_by']);
            $table->index('support_team_id');
            $table->index('assigned_to');
            $table->index('requester_id');
            $table->index('city_id');
            $table->index('order_id');
            $table->index('delivery_id');
            $table->index('dispute_id');
        });
        DB::statement("alter table support_cases add constraint support_cases_status_known check (status in ('open', 'acknowledged', 'resolved'))");
        DB::statement("alter table support_cases add constraint support_cases_priority_known check (priority in ('urgent', 'high', 'normal', 'low'))");
        // A delivery's help request is one case, however often it is sent.
        DB::statement("create unique index support_cases_one_open_per_delivery on support_cases (delivery_id) where source = 'driver_help' and status <> 'resolved'");

        Schema::create('support_case_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('support_case_id')->constrained()->cascadeOnDelete();
            $table->string('action', 40);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();
            $table->timestampTz('occurred_at');

            $table->index(['support_case_id', 'occurred_at']);
            $table->index('actor_id');
        });

        Schema::create('help_articles', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('slug', 80)->unique();
            $table->string('category', 40);
            $table->string('title_en', 160);
            $table->string('title_fr', 160);
            $table->text('body_en');
            $table->text('body_fr');
            $table->boolean('published')->default(false);
            $table->unsignedSmallInteger('position')->default(0);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['published', 'position']);
            $table->index('updated_by');
        });

        // The three answers the app carried in its code, now editable.
        foreach ([
            ['track-my-order', 'orders', 'How do I track my order?', 'Comment suivre ma commande ?',
                'Open Orders and tap the order on its way. Its status updates live as the restaurant and the driver move it along.',
                'Ouvrez Commandes et touchez la commande en cours. Son statut se met à jour en direct à mesure que le restaurant et le livreur avancent.'],
            ['handover-code', 'delivery', 'What is the handover code?', 'Qu’est-ce que le code de remise ?',
                'Once a driver has collected your order, tracking shows "Show my code". Read the code out to the driver at your door. Asking for a new one stops the old one working.',
                'Une fois votre commande récupérée par le livreur, le suivi affiche « Afficher mon code ». Lisez ce code au livreur à votre porte. En demander un nouveau désactive l’ancien.'],
            ['mobile-money', 'payments', 'Which mobile-money services work?', 'Quels services de mobile money fonctionnent ?',
                'M-Pesa, Orange Money and Airtel Money are offered at checkout. Payment is in demo mode for now: nothing is charged.',
                'M-Pesa, Orange Money et Airtel Money sont proposés au paiement. Le paiement est en mode démo pour l’instant : rien n’est débité.'],
        ] as $i => [$slug, $category, $titleEn, $titleFr, $bodyEn, $bodyFr]) {
            DB::table('help_articles')->insert(['public_id' => (string) Str::uuid(), 'slug' => $slug, 'category' => $category,
                'title_en' => $titleEn, 'title_fr' => $titleFr, 'body_en' => $bodyEn, 'body_fr' => $bodyFr,
                'published' => true, 'position' => $i, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        RefuseToDropData::unlessEmpty('support_cases', 'support_case_events');

        Schema::dropIfExists('help_articles');
        Schema::dropIfExists('support_case_events');
        Schema::dropIfExists('support_cases');
        Schema::dropIfExists('support_sla_targets');
        Schema::dropIfExists('support_team_members');
        Schema::dropIfExists('support_teams');
    }
};
