<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Accounts\OtpService;
use App\Application\Customers\CatalogueCache;
use App\Application\Customers\OrderUpdateSettings;
use App\Application\Customers\ReviewerShortNames;
use App\Application\Deliveries\DeliveryCalls;
use App\Application\Deliveries\OrderDeliveryEstimates;
use App\Application\Devices\PushDevicesPersonalData;
use App\Application\Devices\PushResultHandler;
use App\Application\Disputes\DisputeMoneyGivenBack;
use App\Application\Drivers\CustomerFacingDrivers;
use App\Application\Drivers\Fleets;
use App\Application\Growth\LiveRestaurantCodes;
use App\Application\Integrations\CurrentStoreControls;
use App\Application\Integrations\PosEndpointRules;
use App\Application\Integrations\PosEventFanout;
use App\Application\Integrations\StoreControls;
use App\Application\Monitoring\SentEmails;
use App\Application\Notifications\BroadcastAudience;
use App\Application\Notifications\CampaignAttribution;
use App\Application\Notifications\CampaignAudience;
use App\Application\Notifications\NotificationsPersonalData;
use App\Application\Orders\CustomerDeliveredOrders;
use App\Application\Orders\OrderContactDirectory;
use App\Application\Orders\OrderDropoffs;
use App\Application\Orders\OrderedDishes;
use App\Application\Partners\DedicatedEndpoints;
use App\Application\Partners\WebhookFanout;
use App\Application\Payments\PaymentOptions;
use App\Application\Payments\PlusPayments;
use App\Application\Pricing\StorefrontFeeQuote;
use App\Application\Privacy\PersonalData;
use App\Application\Ratings\RatingsPersonalData;
use App\Application\Realtime\StaffBranches;
use App\Application\Reporting\BroadcastRecipients;
use App\Application\Reporting\CampaignOrders;
use App\Application\Reporting\CampaignRecipients;
use App\Application\Reporting\DriverPayoutDestinations;
use App\Application\Reporting\SupportChatCustomers;
use App\Application\Restaurants\RestaurantAccess;
use App\Application\Restaurants\StorefrontFees;
use App\Application\Settlements\CommissionCoverage;
use App\Application\Settlements\DriverAdjustmentLedger;
use App\Application\Settlements\DriverCashLedger;
use App\Application\Settlements\DriverPayoutCalendar;
use App\Application\Settlements\PayoutDestinations;
use App\Application\Support\ChatCustomerDirectory;
use App\Application\Support\SupportPersonalData;
use App\Domain\Accounts\LoginIdentifier;
use App\Domain\Accounts\Role;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Customers\PlusCharges;
use App\Domain\Deliveries\DriverAdjustments;
use App\Domain\Deliveries\DriverCash;
use App\Domain\Deliveries\DriverPayouts;
use App\Domain\Deliveries\DropoffPoints;
use App\Domain\Disputes\MoneyGivenBack;
use App\Domain\Drivers\DriverCards;
use App\Domain\Drivers\FleetRoster;
use App\Domain\Growth\DeliveredOrders;
use App\Domain\Menus\PopularDishes;
use App\Domain\Notifications\OrderUpdatePreferences;
use App\Domain\Orders\DeliveryEstimates;
use App\Domain\Orders\DriverCallWindow;
use App\Domain\Orders\OrderContacts;
use App\Domain\Orders\PaymentMethodAvailability;
use App\Domain\Payments\CardGateway;
use App\Domain\Payments\PaymentGateway;
use App\Domain\Promotions\RestaurantDiscountCodes;
use App\Domain\Providers\EventPublisher;
use App\Domain\Providers\H3Index;
use App\Domain\Providers\HostResolver;
use App\Domain\Providers\PhoneMasker;
use App\Domain\Providers\PushGateway;
use App\Domain\Providers\PushSender;
use App\Domain\Providers\RealtimeTransport;
use App\Domain\Providers\RouteEstimator;
use App\Domain\Providers\SmsSender;
use App\Domain\Ratings\ReviewerNames;
use App\Domain\Restaurants\CommissionInForce;
use App\Infrastructure\Dispatch\FfiH3Index;
use App\Infrastructure\Dispatch\H3GridRouteEstimator;
use App\Infrastructure\Dispatch\UnavailableH3Index;
use App\Infrastructure\Kafka\KafkaEventPublisher;
use App\Infrastructure\Kafka\KafkaProducer;
use App\Infrastructure\Kafka\UnconfiguredEventPublisher;
use App\Infrastructure\Partners\DnsHostResolver;
use App\Infrastructure\Payments\SimulatedCardGateway;
use App\Infrastructure\Payments\SimulatedPaymentGateway;
use App\Infrastructure\Payments\UnconfiguredCardGateway;
use App\Infrastructure\Payments\UnconfiguredPaymentGateway;
use App\Infrastructure\Providers\NullPhoneMasker;
use App\Infrastructure\Push\DirectPushGateway;
use App\Infrastructure\Push\FcmPushSender;
use App\Infrastructure\Push\KafkaPushGateway;
use App\Infrastructure\Push\LoggingPushSender;
use App\Infrastructure\Realtime\RedisRealtimeTransport;
use App\Infrastructure\Realtime\ReverbRealtimeTransport;
use App\Infrastructure\Sms\AfricasTalkingSmsSender;
use App\Infrastructure\Sms\LoggingSmsSender;
use App\Infrastructure\Sms\UnconfiguredSmsSender;
use App\Infrastructure\Translation\FallbackJsonLoader;
use App\Models\Branch;
use App\Models\BranchClosure;
use App\Models\BranchHour;
use App\Models\BranchMenuItem;
use App\Models\DeliveryFeeRule;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneCell;
use App\Models\DiscountCode;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemModifier;
use App\Models\MenuItemModifierGroup;
use App\Models\PersonalAccessToken;
use App\Models\Promotion;
use App\Models\Restaurant;
use App\Models\User;
use App\Support\Tracing\Trace;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Response as OpenApiResponse;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\NotPwnedVerifier;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Who a message to many people reaches (G-127, #51): Notifications
        // asks through its own port; Reporting, which may read customers and
        // drivers, answers. See BroadcastAudience.
        $this->app->bind(BroadcastAudience::class, BroadcastRecipients::class);
        // Marketing campaigns: who they reach and what followed (close-out).
        $this->app->bind(CampaignAudience::class, CampaignRecipients::class);
        // Support chat's view of a customer and their orders (close-out).
        $this->app->bind(ChatCustomerDirectory::class, SupportChatCustomers::class);
        $this->app->bind(CampaignAttribution::class, CampaignOrders::class);

        // Which branches' realtime feeds a restaurant member may join
        // (G-181): the feed asks through its own port; Catalogue answers.
        $this->app->bind(StaffBranches::class, RestaurantAccess::class);
        // The restaurant page's fees come from Ordering's pricing (QA TL-029).
        $this->app->bind(StorefrontFees::class, StorefrontFeeQuote::class);
        // The advertised discount codes on restaurant rows and the Offers
        // screen come from Ordering's pricing too (customer app "Deals").

        // POS integrations (docs/integrations/pos-api.md): the partner
        // webhook sender asks the POS module about its connections' endpoints,
        // and hands it the outbox events it reads; both through Partners' own
        // ports. Store changes go through StoreControls, today on the
        // branch's own fields (to be pointed at Catalogue's busy-mode service
        // once the restaurant operations work provides one).
        $this->app->bind(DedicatedEndpoints::class, PosEndpointRules::class);
        $this->app->bind(StoreControls::class, CurrentStoreControls::class);
        $this->app->tag([PosEventFanout::class], 'partners.outbox_listeners');
        $this->app->when(WebhookFanout::class)->needs('$listeners')->giveTagged('partners.outbox_listeners');

        // "Download my data" (staging QA Q2): each module that keeps
        // something about a person gives its own part of the export.
        $this->app->tag([
            NotificationsPersonalData::class,
            PushDevicesPersonalData::class,
            SupportPersonalData::class,
            RatingsPersonalData::class,
        ], PersonalData::TAG);
        $this->app->when(PersonalData::class)->needs('$sections')->giveTagged(PersonalData::TAG);

        // Where a driver's statement is paid (G-121): Payments asks through
        // its own port; Reporting answers from the Drivers module.
        $this->app->bind(PayoutDestinations::class, DriverPayoutDestinations::class);

        /*
         * Lingala and Kikongo fall back to French, not English. See the class.
         *
         * extend() rather than a fresh binding: the translation provider is
         * deferred and binds its own loader when first needed, which would
         * silently replace one bound here.
         */
        $this->app->extend('translation.loader', fn ($loader, $app) => new FallbackJsonLoader(
            $app['files'],
            [base_path('vendor/laravel/framework/src/Illuminate/Translation/lang'), $app['path.lang']],
        ));

        // Partner webhooks resolve a host once and connect to the checked address (G-126).
        $this->app->singleton(HostResolver::class, DnsHostResolver::class);

        $this->app->singleton(H3Index::class, function (): H3Index {
            $h3 = new FfiH3Index(
                (int) config('dispatch.h3.resolution'),
                config('dispatch.h3.library_path'),
            );

            // Resolved once at boot. If the library is missing, every dispatch
            // call fails loudly rather than quietly degrading to a circular
            // radius that would still be described as H3.
            return $h3->isConfigured() ? $h3 : new UnavailableH3Index;
        });

        /*
         * No road-routing provider is configured for the demo, so ETAs come
         * from H3 grid distance. Every estimate it returns is flagged
         * simulated, so nothing downstream can present it as real routing.
         */
        $this->app->singleton(
            RouteEstimator::class,
            fn ($app): RouteEstimator => new H3GridRouteEstimator($app->make(H3Index::class)),
        );

        /*
         * No masking provider for the demo. NullPhoneMasker returns no number
         * rather than the real one, so a restaurant is never quietly handed a
         * driver's personal phone when the proxy is unavailable.
         */
        $this->app->singleton(PhoneMasker::class, fn (): PhoneMasker => new NullPhoneMasker);

        /*
         * Push, through FCM when a service account is configured. Without one
         * notifications are logged rather than sent - in every environment,
         * because unlike a sign-in code nothing depends on a push arriving:
         * the realtime feed carries the same events.
         */
        /*
         * Payments, chosen like SMS: the simulated gateway only in local and
         * testing, and anywhere else a refusal until a real one is added.
         */
        $this->app->singleton(PaymentGateway::class, function (): PaymentGateway {
            if (config('payments.gateway') === 'simulated' && app()->environment(['local', 'testing'])) {
                return SimulatedPaymentGateway::fromConfig();
            }

            return new UnconfiguredPaymentGateway;
        });

        // The card provider for saved cards and wallet top-ups (docs/ops/
        // wallet.md). None is connected yet; "simulated" only locally.
        $this->app->singleton(CardGateway::class, function (): CardGateway {
            if (config('wallet.card_gateway') === 'simulated' && app()->environment(['local', 'testing'])) {
                return SimulatedCardGateway::fromConfig();
            }

            return new UnconfiguredCardGateway;
        });

        /*
         * Questions one module asks and another answers, where the asker may
         * not call the answerer (docs/architecture/service-boundaries.md):
         * placement asks Payments whether a way to pay can be taken, and the
         * driver earnings screen asks Payments for the driver's adjustments.
         */
        $this->app->bind(PaymentMethodAvailability::class, PaymentOptions::class);
        // A TastyLife Plus membership is paid through the payments module:
        // Customers asks, Payments answers (docs/ops/tastylife-plus.md).
        $this->app->bind(PlusCharges::class, PlusPayments::class);
        $this->app->bind(DriverAdjustments::class, DriverAdjustmentLedger::class);
        // A restaurant goes live only with a commission rule (QA S2):
        // Catalogue asks, Payments answers.
        $this->app->bind(CommissionInForce::class, CommissionCoverage::class);
        // A menu's "Popular" dishes are ranked from the orders (plan R4), and
        // "Your driver is close" needs the order's drop-off point (plan D1):
        // Catalogue and Fulfilment ask, Ordering answers.
        $this->app->bind(PopularDishes::class, OrderedDishes::class);
        $this->app->bind(DeliveredOrders::class, CustomerDeliveredOrders::class);
        $this->app->bind(DropoffPoints::class, OrderDropoffs::class);
        // A restaurant's offer labels come from the discount codes tied to
        // it, and a review names its writer "Amani K." (plan F4, R6):
        // Catalogue asks, Customers answers.
        $this->app->bind(RestaurantDiscountCodes::class, LiveRestaurantCodes::class);
        $this->app->bind(ReviewerNames::class, ReviewerShortNames::class);
        // A case update reaches a locked phone only if the customer left
        // order updates on (plan S3): Notifications asks, Customers answers.
        $this->app->bind(OrderUpdatePreferences::class, OrderUpdateSettings::class);
        // When a late order may be cancelled for a refund (plan S4) depends
        // on its delivery's arrival estimate: Ordering asks, Fulfilment answers.
        $this->app->bind(DeliveryEstimates::class, OrderDeliveryEstimates::class);
        // Before a whole payment goes back from a support chat, what was
        // already given back on the order's reports (security review):
        // Payments asks, Support answers.
        $this->app->bind(MoneyGivenBack::class, DisputeMoneyGivenBack::class);
        // The cash a driver holds: Fulfilment records and shows it, Payments
        // keeps the ledger (review F4).
        $this->app->bind(DriverCash::class, DriverCashLedger::class);
        // Which drivers work for a fleet partner, for Payments when a fleet
        // takes cash from its drivers: Drivers answers (docs/fleet/README.md).
        $this->app->bind(FleetRoster::class, Fleets::class);
        // Until when the customer may call the driver, on the customer's
        // order and tracking: Ordering asks, Fulfilment answers with the rule
        // its call endpoint applies (docs/ops/in-app-calls.md).
        $this->app->bind(DriverCallWindow::class, DeliveryCalls::class);
        // Fulfilment asks Ordering for an order's people (restaurant chat and calls).
        $this->app->bind(OrderContacts::class, OrderContactDirectory::class);
        // When the driver is next paid (enterprise gaps B2): the same join.
        $this->app->bind(DriverPayouts::class, DriverPayoutCalendar::class);
        // Who is bringing an order, as the customer may see it: Notifications
        // asks (Live Activity, order push), Drivers answers.
        $this->app->bind(DriverCards::class, CustomerFacingDrivers::class);

        $this->app->singleton(PushSender::class, function (): PushSender {
            $fcm = FcmPushSender::fromConfig();

            return $fcm->isConfigured() ? $fcm : new LoggingPushSender;
        });

        /*
         * Where notifications go: Kafka and the Push Notification Service
         * when KAFKA_BROKERS is set, otherwise straight from the API.
         */
        $this->app->singleton(PushGateway::class, function ($app): PushGateway {
            if (self::kafkaConfigured()) {
                return new KafkaPushGateway(
                    $app->make(KafkaProducer::class),
                    (string) config('services.kafka.notifications_topic'),
                );
            }

            return new DirectPushGateway($app->make(PushSender::class), $app->make(PushResultHandler::class));
        });

        /*
         * One Kafka producer per process, shared by push notifications and
         * the outbox relay. Used only when KAFKA_BROKERS is set.
         */
        $this->app->singleton(KafkaProducer::class, fn (): KafkaProducer => new KafkaProducer(
            (array) config('services.kafka.brokers', []),
            (string) config('services.kafka.client_id'),
            (int) config('services.kafka.timeout_ms'),
            (string) config('services.kafka.library'),
        ));

        /*
         * Where the outbox relay publishes domain events (audit G-87). The
         * relay does not run without KAFKA_BROKERS; the refusal only says so
         * if something calls it anyway.
         */
        $this->app->singleton(EventPublisher::class, fn ($app): EventPublisher => self::kafkaConfigured()
            ? new KafkaEventPublisher($app->make(KafkaProducer::class))
            : new UnconfiguredEventPublisher);

        /*
         * Redis pub/sub for latency; the durable realtime_events rows are
         * what make the polling fallback complete on its own.
         */
        $this->app->singleton(RealtimeTransport::class, fn (): RealtimeTransport => match (config('realtime.transport')) {
            // Pushes to WebSocket clients. Requires the reverb service.
            'reverb' => new ReverbRealtimeTransport,
            default => new RedisRealtimeTransport,
        });

        /*
         * SMS, chosen by environment rather than by configuration.
         *
         * Local, testing and staging get LoggingSmsSender, which reports
         * delivered: false so nothing claims a message was sent that never
         * was. Anywhere else gets UnconfiguredSmsSender, which throws.
         * Staging holds demo data only and has no SMS provider; without this
         * nobody could sign in to it with a phone number at all.
         *
         * The simulated sender is unreachable in production by construction -
         * not by a flag, because a flag is exactly what gets copied between
         * environments by accident. A production deployment
         * with no real provider therefore refuses to issue codes at all,
         * which is loud and recoverable; the alternative is issuing codes
         * nobody receives, which is neither.
         *
         * A real provider is chosen with SMS_DRIVER and takes precedence in
         * every environment; credentials live in apps/api/.env - see
         * docs/demo/sms-provider.md. A driver named but missing credentials
         * falls through to the same refusal as no driver at all.
         */
        $this->app->singleton(SmsSender::class, function (): SmsSender {
            if (config('services.sms.driver') === 'africastalking') {
                $sender = AfricasTalkingSmsSender::fromConfig();

                if ($sender->isConfigured()) {
                    return $sender;
                }
            }

            // Demo sign-in (config/otp.php) has no way to deliver a code and
            // does not need one; it is the one other place a code may go
            // unsent without that being a fault.
            if (app()->environment(['local', 'testing', 'staging']) || OtpService::demoModeAllowed()) {
                return new LoggingSmsSender;
            }

            return new UnconfiguredSmsSender;
        });
    }

    public function boot(): void
    {
        // migrate:fresh, migrate:reset and db:wipe refuse to run on a
        // production server, even with --force: each drops every table.
        DB::prohibitDestructiveCommands($this->app->isProduction());

        // Sign-in codes are never shown or skipped in production (QA TL-059).
        OtpService::refuseUnsafeProductionSettings();

        // Sign-in tokens come from the cache on most requests (audit G-90).
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // A queued job's error reports carry the id of the request that
        // queued it, like its log lines do (audits G-73, G-23).
        Context::hydrated(fn (Repository $context) => Trace::restored($context));

        // Every email leaves a row in the console's "Emails sent" log
        // (staging report, finding 1).
        Event::listen(MessageSent::class, [SentEmails::class, 'handleSent']);

        // One module telling another (G-181, G-97): see ModuleListeners.
        ModuleListeners::register();

        $this->limitQueryTime();
        $this->routeJobsToTheirQueues();
        $this->configurePasswordRules();
        $this->invalidateCatalogueOnChange();
        $this->configureRateLimiting();
        $this->configureApiDocumentation();
    }

    /**
     * Each job on its own queue (audit NF-070); see config/queue.php.
     */
    private function routeJobsToTheirQueues(): void
    {
        /** @var array<class-string, string> $routes */
        $routes = (array) config('queue.routes', []);

        if ($routes !== []) {
            Queue::route($routes);
        }
    }

    /**
     * Time limits on every database session (audit NF-053).
     *
     * With none, one slow report or a migration waiting on a lock could hold
     * connections and freeze checkout and dispatch for everyone. Web requests
     * get a short limit, workers and commands a longer one, and migrations no
     * statement limit (an index build may be long) but a short wait for locks,
     * so a release fails fast instead of queueing every request behind it.
     */
    private function limitQueryTime(): void
    {
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            if ($event->connection->getDriverName() !== 'pgsql') {
                return;
            }

            $command = (string) ($_SERVER['argv'][1] ?? '');
            $migrating = $this->app->runningInConsole() && str_starts_with($command, 'migrate');

            [$statement, $lock] = match (true) {
                $migrating => [0, (int) config('database.limits.migration_lock_ms', 10000)],
                $this->app->runningInConsole() => [(int) config('database.limits.worker_statement_ms', 300000), (int) config('database.limits.lock_ms', 5000)],
                default => [(int) config('database.limits.web_statement_ms', 15000), (int) config('database.limits.lock_ms', 5000)],
            };

            $event->connection->statement("set statement_timeout = {$statement}");
            $event->connection->statement("set lock_timeout = {$lock}");
        });
    }

    /**
     * One password rule for every account that has a password (audit NF-017).
     *
     * Drivers needed 10 characters of any kind and staff 10 with letters and
     * numbers. Now everyone needs 12 with letters and numbers, and on a live
     * server the password is also checked against the public list of leaked
     * passwords (only the first five characters of its fingerprint leave the
     * server; if that service cannot be reached the check is skipped).
     */
    private function configurePasswordRules(): void
    {
        // Three seconds, not the default thirty: a slow outside service must
        // not hold a sign-up or reset open.
        $this->app->singleton(UncompromisedVerifier::class, fn ($app): NotPwnedVerifier => new NotPwnedVerifier($app->make(HttpFactory::class), 3));

        Password::defaults(function (): Password {
            $rule = Password::min(12)->letters()->numbers()->max(128);

            return $this->app->isProduction() ? $rule->uncompromised() : $rule;
        });
    }

    /**
     * Any write to something a guest browses makes cached answers stale.
     *
     * Listed by model rather than at each write site, so a new endpoint that
     * edits a price cannot forget to invalidate - it would have to forget to
     * use the model.
     */
    private function invalidateCatalogueOnChange(): void
    {
        // After the save is final (audit NF-029). Clearing the cache inside an
        // open transaction let a request in between store the old menu again
        // for five minutes. Outside a transaction this runs at once.
        $bump = fn () => DB::afterCommit(fn () => app(CatalogueCache::class)->bump());

        foreach ([
            Restaurant::class,
            Branch::class,
            BranchHour::class,
            BranchClosure::class,
            BranchMenuItem::class,
            MenuCategory::class,
            MenuItem::class,
            MenuItemModifierGroup::class,
            MenuItemModifier::class,
            Promotion::class,
            DeliveryZone::class,
            DeliveryZoneCell::class,
            // The fee and the advertised codes on each restaurant row
            // (customer app "Browse & menu", "Deals").
            DeliveryFeeRule::class,
            DiscountCode::class,
        ] as $model) {
            $model::saved($bump);
            $model::deleted($bump);
        }
    }

    /**
     * The OpenAPI document describes the production surface.
     *
     * Demo routes are registered only in local and testing. Without this
     * filter, generating the document on a developer machine - which is where
     * it is generated - would advertise an endpoint that hands out customer
     * handover codes, in a file that is committed, published and handed to
     * integrators. Excluding them by path means the document says the same
     * thing wherever it was produced.
     */
    private function configureApiDocumentation(): void
    {
        Scramble::configure()
            ->routes(fn (Route $route): bool => str_starts_with($route->uri, 'api/v1')
                && ! str_contains($route->uri, '/demo/'))

            /*
             * Say how authentication works, in the document rather than only
             * in its prose. An integrator reading a generated client should
             * not have to be told separately that these endpoints need a
             * token.
             */
            ->withDocumentTransformers(function (OpenApi $document): void {
                $document->secure(SecurityScheme::http('bearer'));
            })

            /*
             * Describe idempotency and the guest routes from the routes
             * themselves.
             *
             * Derived rather than annotated: a route that gains or loses the
             * middleware changes the document on the next export, so the two
             * cannot drift the way hand-written annotations do.
             */
            ->withOperationTransformers(function (Operation $operation, RouteInfo $info): void {
                $middleware = $info->route->gatherMiddleware();

                $idempotency = collect($middleware)
                    ->first(fn ($m): bool => is_string($m) && str_starts_with($m, 'idempotency'));

                if ($idempotency !== null) {
                    $required = $idempotency === 'idempotency:required';

                    $operation->addParameters([
                        Parameter::make('Idempotency-Key', 'header')
                            ->setSchema(Schema::fromType(new StringType))
                            ->required($required)
                            ->description($required
                                ? 'Required. A repeat with the same key and the same request replays the original '
                                    .'response; the same key with a different request is rejected as '
                                    .'IDEMPOTENCY_KEY_REUSED.'
                                : 'Optional. Makes this write safe to retry.'),
                    ]);

                    $operation->addResponse(
                        OpenApiResponse::make(409)->description(
                            'IDEMPOTENCY_KEY_REUSED - this key was already used for a different request.'
                        )
                    );
                }

                // The guest routes, marked as needing no credential rather
                // than inheriting the document-wide requirement.
                if (! collect($middleware)->contains('auth:sanctum')) {
                    $operation->addSecurity([]);
                }

                /*
                 * The refusals every route can give, listed in the document
                 * (audit G-161), each only where it can actually happen.
                 */
                $has = fn (int $code): bool => collect($operation->responses ?? [])
                    ->contains(fn ($r): bool => (int) ($r->code ?? 0) === $code);
                $add = function (int $code, string $text) use ($operation, $has): void {
                    if (! $has($code)) {
                        $operation->addResponse(OpenApiResponse::make($code)->description($text));
                    }
                };

                if (collect($middleware)->contains('auth:sanctum')) {
                    $add(401, 'UNAUTHENTICATED or SESSION_EXPIRED - sign in again.');
                    $add(403, 'FORBIDDEN - this account may not do this.');
                }
                if (str_contains($info->route->uri, '{')) {
                    $add(404, 'NOT_FOUND - nothing with that id, or not yours.');
                }
                if (collect($middleware)->contains(fn ($m): bool => is_string($m) && str_starts_with($m, 'throttle'))) {
                    $add(429, 'RATE_LIMITED - too many requests; wait for the Retry-After header.');
                }
            });
    }

    private function configureRateLimiting(): void
    {
        /*
         * Keyed on the identifier and the IP together. Keying on the
         * identifier alone would let anyone lock a known driver out of their
         * own account by submitting bad passwords for their phone number.
         */
        RateLimiter::for('login', fn (Request $request) => [
            // Keyed on the account as the controller finds it, not the text
            // as typed (audit M1): "089 123 4567" and "+243891234567" are one
            // account and now share one counter.
            Limit::perMinute(5)->by('login:'.self::loginKey($request).'|'.$request->ip()),
            Limit::perMinute(20)->by($request->ip()),
            /*
             * The per-account limits across addresses - per network, the
             * progressive delay, the hourly ceiling - are LoginController's
             * (LoginLimits): they depend on whether the device or address is
             * one the account signed in from, which only the controller
             * knows. The per-network limit used to be here, where it applied
             * to the person's own device too, so a stranger on the same
             * carrier network could lock them out (tracker NF-150).
             */
        ]);

        /*
         * Asking for a code.
         *
         * Keyed on the phone number and the IP separately: the first stops one
         * number being spammed with messages it did not ask for, the second
         * stops one host walking a range of numbers. Three a minute is
         * generous for a person and useless for a script.
         */
        RateLimiter::for('otp-request', fn (Request $request) => [
            Limit::perMinute(3)->by('phone:'.self::phoneKey($request)),
            Limit::perMinute(10)->by('ip:'.$request->ip()),

            /*
             * The bill's guard. A script that stays under the per-minute
             * limits all day still pays for every message it triggers.
             *
             * Per number *and address*, and per kind of code (audit NF-001).
             * Keyed on the number alone, about ten requests from anyone used
             * up the real person's allowance for the day, across sign-in,
             * sign-up and driver sign-up at once. The wider per-number ceiling
             * that caps the bill from a script hopping addresses is in
             * OtpService: a few codes every few hours, which never counts the
             * phone or address that signed in with the number (review L3,
             * PR #60 review).
             */
            Limit::perDay((int) config('otp.daily_per_phone'))
                ->by('phone-day:'.self::phoneKey($request).'|'.$request->ip().'|'.$request->path()),
            Limit::perDay((int) config('otp.daily_per_ip'))->by('ip-day:'.$request->ip()),
        ]);

        /*
         * Submitting one. Stricter than the per-code attempt limit, which
         * stops guessing at a single code; this stops a host working through
         * many numbers.
         */
        RateLimiter::for('otp-verify', fn (Request $request) => [
            // Per number and address (PR #53 review, finding 2): keyed on the
            // number alone, a stranger sending ten codes a minute kept its
            // owner from entering theirs. Guessing at one number is bounded
            // by the code's own five tries and the daily ceiling on codes.
            Limit::perMinute(10)->by('phone:'.self::phoneKey($request).'|'.$request->ip()),
            Limit::perMinute(30)->by('ip:'.$request->ip()),
        ]);

        RateLimiter::for('otp', fn (Request $request) => Limit::perMinute(3)
            ->by(self::phoneKey($request).'|'.$request->ip()));

        /*
         * Browsing, open to guests.
         *
         * Higher than the review's suggested 60 on purpose. Mobile networks in
         * Kinshasa put many subscribers behind one carrier-grade NAT address,
         * so a per-IP limit is really a per-neighbourhood limit; the menu and
         * restaurant list are cached, so a generous ceiling costs little while
         * still stopping a scraper.
         */
        RateLimiter::for('discovery', fn (Request $request) => Limit::perMinute(
            (int) config('services.rate_limits.discovery_per_minute', 120)
        )->by('discovery:'.$request->ip()));

        /*
         * Forgot and reset password.
         *
         * Per address and per IP: the first stops one inbox being flooded, the
         * second stops one host guessing reset tokens across many accounts.
         */
        RateLimiter::for('password', fn (Request $request) => [
            Limit::perMinute(5)->by('email:'.mb_strtolower(self::text($request, 'email'))),
            Limit::perMinute(20)->by('ip:'.$request->ip()),
        ]);

        /*
         * Checking the account's password from inside a session (turning
         * two-factor on or off). Without its own limit, a stolen token could
         * test about 170,000 passwords a day against its own account under
         * the general limit (review L2). Five a minute and twenty an hour
         * are plenty for someone mistyping.
         */
        RateLimiter::for('password-check', fn (Request $request) => [
            Limit::perMinute(5)->by('password-check:'.($request->user()?->id ?: $request->ip())),
            Limit::perHour(20)->by('password-check-hour:'.($request->user()?->id ?: $request->ip())),
        ]);

        // Uploads and irreversible account actions, per signed-in person.
        // Downloading whole lists (G-129): a handful a minute is plenty for a
        // person, and stops a script pulling every customer in a loop.
        RateLimiter::for('exports', fn (Request $request) => Limit::perMinute(5)
            ->by('user:'.($request->user()?->id ?: $request->ip())));

        // Messages to many people (G-127, #51), on top of the daily limit
        // per audience: a few per administrator per hour.
        RateLimiter::for('broadcasts', fn (Request $request) => Limit::perHour(5)
            ->by('user:'.($request->user()?->id ?: $request->ip())));

        RateLimiter::for('account-actions', fn (Request $request) => Limit::perMinute(10)
            ->by('user:'.($request->user()?->id ?: $request->ip())));

        // Providers retry in bursts; this only stops a flood from one source.
        RateLimiter::for('payment-webhooks', fn (Request $request) => Limit::perMinute(300)
            ->by('ip:'.$request->ip()));

        RateLimiter::for('location', fn (Request $request) => Limit::perMinute(60)
            ->by($request->user()?->id ?: $request->ip()));

        /*
         * Handover verification, keyed on the driver.
         *
         * A second line of defence behind the per-delivery attempt limit:
         * that limit stops guessing at one delivery, this stops a device
         * working through many.
         */
        RateLimiter::for('handover', fn (Request $request) => Limit::perMinute(10)
            ->by($request->user()?->id ?: $request->ip()));

        /*
         * Cart pricing, open to guests.
         *
         * Generous, because a customer editing quantities legitimately calls
         * it repeatedly, but bounded: it is an unauthenticated endpoint that
         * runs a menu query and an H3 lookup per call.
         */
        RateLimiter::for('cart', fn (Request $request) => Limit::perMinute(60)
            ->by(self::who($request)));

        /*
         * Asking for a handover code.
         *
         * Each call rotates it, so an unbounded loop could invalidate the code
         * a driver was just read out, over and over. Generous enough for a
         * customer whose app restarted, tight enough that it cannot be used
         * to keep a delivery from ever completing.
         */
        RateLimiter::for('handover-issue', fn (Request $request) => Limit::perMinute(5)
            ->by($request->user()?->id ?: $request->ip()));

        /*
         * The partner API (tracker G-126). This runs before the key is
         * checked, so each limit counts after the answer (NF-161):
         *
         * - requests whose key was refused, per address: guessing keys, or
         *   calling with another partner's key prefix, is stopped here;
         * - the partner's own budget, per key: counted only for requests
         *   whose key was verified, so knowing a key's public prefix is not
         *   enough to use up that partner's limit.
         */
        RateLimiter::for('partner', function (Request $request): array {
            $limits = [
                Limit::perMinute(max(1, (int) config('partners.api.failed_per_minute', 30)))
                    ->by('partner-refused:'.$request->ip())
                    ->after(fn (SymfonyResponse $response): bool => $response->getStatusCode() === 401),
            ];
            $prefix = self::partnerPrefix($request);

            if ($prefix !== null) {
                $limits[] = Limit::perMinute(max(1, (int) config('partners.api.per_minute', 120)))
                    ->by('partner:'.$prefix)
                    ->after(fn (SymfonyResponse $response): bool => $response->getStatusCode() !== 401);
            }

            return $limits;
        });

        /*
         * The POS API (docs/integrations/pos-api.md): the same two limits as
         * the partner API - refused keys per address, then each verified
         * key's own budget - with the POS's budget; and menu pushes, which
         * are heavy, per location per hour.
         */
        RateLimiter::for('pos', function (Request $request): array {
            $limits = [
                Limit::perMinute(max(1, (int) config('partners.api.failed_per_minute', 30)))
                    ->by('pos-refused:'.$request->ip())
                    ->after(fn (SymfonyResponse $response): bool => $response->getStatusCode() === 401),
            ];
            $prefix = self::partnerPrefix($request);

            if ($prefix !== null) {
                $limits[] = Limit::perMinute(max(1, (int) config('pos.api.per_minute', 300)))
                    ->by('pos:'.$prefix)
                    ->after(fn (SymfonyResponse $response): bool => $response->getStatusCode() !== 401);
            }

            return $limits;
        });
        RateLimiter::for('pos-menu', fn (Request $request) => Limit::perHour(max(1, (int) config('pos.api.menu_pushes_per_hour', 30)))
            ->by('pos-menu:'.(string) $request->route('location')));

        // Every API request, per account or per IP for guests. Configurable so
        // a staging target can be load-tested from one machine.
        /*
         * In-app calls (docs/ops/in-app-calls.md). Starting one: a few a
         * minute and a ceiling per hour, so "Call" cannot become a way to
         * pester someone. Connecting one: the two phones swap messages and
         * read the call about once a second for its first seconds.
         */
        RateLimiter::for('calls-start', fn (Request $request) => [
            Limit::perMinute(4)->by('calls-start:'.self::who($request)),
            Limit::perHour(30)->by('calls-start-hour:'.self::who($request)),
        ]);
        RateLimiter::for('calls-signal', fn (Request $request) => Limit::perMinute(150)
            ->by('calls-signal:'.self::who($request)));

        /*
         * Chat between customer and driver (docs/ops/order-chat.md): enough
         * to write freely, not enough to flood the other phone; reading,
         * read ticks and "typing" more often.
         */
        RateLimiter::for('chat-send', fn (Request $request) => [
            Limit::perMinute(20)->by('chat-send:'.self::who($request)),
            Limit::perHour(200)->by('chat-send-hour:'.self::who($request)),
        ]);
        RateLimiter::for('chat-read', fn (Request $request) => Limit::perMinute(120)
            ->by('chat-read:'.self::who($request)));

        /*
         * Banners seen and tapped (owner request, ads). The app sends them in
         * batches every half minute or so; this stops one phone or script
         * from inflating the counts.
         */
        RateLimiter::for('ad-events', fn (Request $request) => Limit::perMinute(12)
            ->by('ad-events:'.self::who($request)));

        /*
         * Signed-in staff - administrators, restaurant owners and their
         * staff - get a bigger allowance (staging report, finding 7). Each
         * portal page asks the API for several things at once (the account,
         * the menu's badges, the page's own lists), so 10 to 15 quick clicks
         * used up 120 a minute and every page said "Could not load". Their
         * accounts are known and every action they take is audited; the
         * lower limit stays for customers, drivers and anonymous callers.
         */
        RateLimiter::for('api', function (Request $request): Limit {
            $who = self::who($request);
            $staff = self::isPortalStaff($request);

            return Limit::perMinute((int) config($staff ? 'services.rate_limits.staff_per_minute' : 'services.rate_limits.api_per_minute'))
                ->by(($staff ? 'staff:' : '').$who);
        });
    }

    /** Whether the request is signed in as someone who uses a portal. */
    private static function isPortalStaff(Request $request): bool
    {
        $user = $request->user();

        if ($user === null && $request->bearerToken() !== null) {
            $user = auth('sanctum')->user();
        }

        return $user instanceof User
            && $user->hasAnyRole([Role::TastyLifeAdmin->value, Role::RestaurantOwner->value, Role::RestaurantStaff->value, Role::FleetManager->value]);
    }

    /** The public prefix of a partner key, from either header the partner API accepts. */
    private static function partnerPrefix(Request $request): ?string
    {
        $token = (string) ($request->bearerToken() ?? $request->header('X-Api-Key', ''));

        return preg_match('/^tlp_([a-z0-9]{8,16})_/', $token, $m) === 1 ? $m[1] : null;
    }

    private static function kafkaConfigured(): bool
    {
        return (array) config('services.kafka.brokers', []) !== [];
    }

    /**
     * Who a limit counts against: the account when the request carries a
     * valid token, otherwise the network address (audit NF-012).
     *
     * These limits run before the route resolves its user, so a signed-in
     * customer on a guest route was counted by address. In Kinshasa many
     * customers share one carrier address, and so shared one limit and got
     * "too many requests" at checkout. The token is read here instead.
     */
    private static function who(Request $request): string
    {
        $user = $request->user();

        if ($user === null && $request->bearerToken() !== null) {
            $user = auth('sanctum')->user();
        }

        return $user !== null ? 'user:'.$user->getAuthIdentifier() : 'ip:'.$request->ip();
    }

    /**
     * The phone number a request is about, written one way.
     *
     * Keyed on the raw input, "+243 812 345 678", "0812345678" and
     * "+243812345678" were three different numbers to the limiter and one
     * number to the SMS provider - so formatting a number three ways tripled
     * the allowance. Unparseable input keeps its raw form: the request will be
     * refused by validation anyway, and it must still count against something.
     */
    private static function phoneKey(Request $request): string
    {
        $raw = self::text($request, 'phone');

        try {
            return PhoneNumber::parse($raw)->e164;
        } catch (\Throwable) {
            return 'raw:'.$raw;
        }
    }

    /** The account a sign-in is about, written the way LoginController matches it. */
    private static function loginKey(Request $request): string
    {
        return LoginIdentifier::normalise(self::text($request, 'identifier'));
    }

    /**
     * A request value used as a rate-limit key, as text.
     *
     * Sending a field as a list instead of text used to crash the request
     * with a server error before validation could answer (audit G-167).
     */
    private static function text(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) || is_int($value) ? (string) $value : '';
    }
}
