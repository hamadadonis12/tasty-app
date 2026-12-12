<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Restaurant KYC, contract and payout account (close-out A5), on the model of
 * the drivers' documents, agreement and payout accounts (tracker G-121).
 *
 * - restaurant_documents: the papers a restaurant sends before it may go
 *   live (RCCM, Id.Nat, NIF, the owner's identity document, and a health
 *   permit when it has one). The file is stored encrypted on the private
 *   documents disk; its path is encrypted here too. An administrator
 *   approves or refuses each one, with a reason. Files are deleted a set
 *   time after the decision (config/retention.php); the row stays.
 * - restaurant_document_notices: which expiry reminder went out for which
 *   document, so each one is sent once.
 * - restaurant_contracts: the contract restaurants work under, one row per
 *   version: commission rate and payout terms included. For every
 *   restaurant, or for one restaurant when its terms were negotiated. A
 *   draft until an administrator publishes it.
 * - restaurant_contract_acceptances: which version a restaurant accepted,
 *   who clicked, when, and from which address.
 * - restaurant_payout_accounts: where a restaurant is paid - mobile money or
 *   bank. The number is encrypted by the application; only a masked label is
 *   stored in the clear. Each change is a new row, verified by an
 *   administrator and usable 24 hours after it was made at the earliest.
 *
 * New, empty tables: created with their constraints directly. User ids
 * (uploader, reviewer, the owner who accepted) are kept without a foreign
 * key: Identity owns users (docs/architecture/service-boundaries.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restaurant_documents', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('restaurant_id')->constrained('restaurants')->cascadeOnDelete();
            $table->string('type', 30);
            // Encrypted by the application. Null once the file is deleted.
            $table->text('file_path')->nullable();
            // The number printed on the paper (RCCM number, NIF...), as typed.
            $table->string('reference', 80)->nullable();
            $table->string('status', 20)->default('pending');
            // A calendar day in Kinshasa.
            $table->date('expires_on')->nullable();
            $table->unsignedBigInteger('uploaded_by_user_id')->nullable();
            $table->unsignedBigInteger('reviewed_by_user_id')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            // Why it was refused, shown to the owner.
            $table->string('review_note', 500)->nullable();
            $table->timestampTz('file_removed_at')->nullable();
            $table->timestampsTz();
            $table->index(['restaurant_id', 'type', 'status']);
            $table->index(['status', 'created_at']);
        });

        DB::statement("alter table restaurant_documents add constraint restaurant_documents_type check (type in ('rccm', 'id_nat', 'nif', 'owner_id', 'health_permit'))");
        DB::statement("alter table restaurant_documents add constraint restaurant_documents_status check (status in ('pending', 'approved', 'rejected', 'superseded'))");
        // One document of each type waiting for review: a new upload replaces it.
        DB::statement("create unique index restaurant_documents_one_pending on restaurant_documents (restaurant_id, type) where status = 'pending'");

        Schema::create('restaurant_document_notices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_document_id')->constrained('restaurant_documents')->cascadeOnDelete();
            $table->string('notice', 20);
            $table->timestampTz('sent_at');
            $table->unique(['restaurant_document_id', 'notice']);
        });

        Schema::create('restaurant_contracts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            // Null: for every restaurant. Set: negotiated with this one.
            $table->foreignId('restaurant_id')->nullable()->constrained('restaurants')->cascadeOnDelete();
            $table->string('version', 40)->unique();
            $table->string('title', 160);
            $table->text('body');
            // TastyLife's commission, in basis points (1500 = 15%).
            $table->unsignedInteger('commission_bps');
            $table->text('payout_terms');
            $table->string('language', 5)->default('fr');
            $table->timestampTz('published_at')->nullable();
            $table->unsignedBigInteger('published_by_user_id')->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestampsTz();
            $table->index(['restaurant_id', 'published_at']);
        });

        DB::statement('alter table restaurant_contracts add constraint restaurant_contracts_commission check (commission_bps <= 10000)');

        Schema::create('restaurant_contract_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('restaurant_id')->constrained('restaurants')->cascadeOnDelete();
            $table->foreignId('restaurant_contract_id')->constrained('restaurant_contracts')->restrictOnDelete();
            $table->unsignedBigInteger('accepted_by_user_id');
            $table->timestampTz('accepted_at');
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestampsTz();
            $table->unique(['restaurant_id', 'restaurant_contract_id']);
            $table->index('restaurant_contract_id');
        });

        Schema::create('restaurant_payout_accounts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('restaurant_id')->constrained('restaurants')->cascadeOnDelete();
            $table->string('method', 20);
            // mobile money: mpesa, orange_money, airtel_money, afrimoney
            $table->string('network', 30)->nullable();
            // Encrypted by the application (number, holder, bank name...).
            $table->text('details');
            // Shown everywhere else: never the whole number.
            $table->string('label', 80);
            $table->string('status', 20)->default('pending');
            $table->unsignedBigInteger('submitted_by_user_id')->nullable();
            $table->timestampTz('submitted_at');
            $table->timestampTz('verified_at')->nullable();
            $table->unsignedBigInteger('verified_by_user_id')->nullable();
            $table->timestampTz('rejected_at')->nullable();
            $table->unsignedBigInteger('rejected_by_user_id')->nullable();
            $table->string('rejection_reason', 255)->nullable();
            // Not used for a payout before this moment (24 h after the change).
            $table->timestampTz('usable_from');
            $table->timestampsTz();
            $table->index(['restaurant_id', 'status']);
            $table->index('status');
        });

        DB::statement("alter table restaurant_payout_accounts add constraint restaurant_payout_accounts_method check (method in ('mobile_money', 'bank'))");
        DB::statement("alter table restaurant_payout_accounts add constraint restaurant_payout_accounts_status check (status in ('pending', 'verified', 'rejected', 'withdrawn'))");
        DB::statement("alter table restaurant_payout_accounts add constraint restaurant_payout_accounts_network check ((method = 'mobile_money') = (network is not null))");
        DB::statement("create unique index restaurant_payout_accounts_one_pending on restaurant_payout_accounts (restaurant_id) where status = 'pending'");
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_payout_accounts');
        Schema::dropIfExists('restaurant_contract_acceptances');
        Schema::dropIfExists('restaurant_contracts');
        Schema::dropIfExists('restaurant_document_notices');
        Schema::dropIfExists('restaurant_documents');
    }
};
