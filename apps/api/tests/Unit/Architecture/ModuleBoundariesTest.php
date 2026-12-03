<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Which module may call which (tracker G-84, G-85, G-182, G-183, G-179,
 * G-180, N-09, G-98, G-99; docs/architecture/service-boundaries.md).
 *
 * Reads the `use` statements under app/Application and app/Domain. A module
 * may call its own code, the platform (audit log, domain events, realtime
 * feed, feature flags, monitoring), the modules listed as its dependencies,
 * and any module's Domain value types (statuses, phone numbers: the shared
 * language). Anything else must be in KNOWN_EXCEPTIONS: today's cross-module
 * calls, each with the plan that removes it. A new forbidden import fails
 * here; so does an exception that is no longer needed, so the list only
 * shrinks.
 */
final class ModuleBoundariesTest extends TestCase
{
    /** Namespaces under App\Application, grouped into the future services. */
    private const MODULES = [
        'Accounts' => 'Identity',
        'Customers' => 'Customers',
        'Restaurants' => 'Catalogue',
        'Menus' => 'Catalogue',
        'Promotions' => 'Catalogue',
        'Orders' => 'Ordering',
        'Payments' => 'Payments',
        'Deliveries' => 'Fulfilment',
        'Dispatch' => 'Fulfilment',
        'Handover' => 'Fulfilment',
        'Earnings' => 'Fulfilment',
        'Drivers' => 'Drivers',
        'Devices' => 'Notifications',
        'Notifications' => 'Notifications',
        'Reporting' => 'Reporting',
        // Growth (referrals, loyalty tiers, discount codes) is customer
        // marketing on top of the loyalty ledger (audit G-127).
        'Growth' => 'Customers',
        'Ratings' => 'Catalogue',
        'Settlements' => 'Payments',
        'Support' => 'Support',
        'Disputes' => 'Support',
        // Delivery fees, minimum orders and tax: how an order is priced (G-115).
        'Pricing' => 'Ordering',
        // Fraud and risk flags, consulted before dispatch (G-118).
        'Risk' => 'Risk',
        // The platform every module may use.
        'Audit' => 'Platform',
        'Events' => 'Platform',
        'Realtime' => 'Platform',
        'Features' => 'Platform',
        'Monitoring' => 'Platform',
        // Reference data and money arithmetic every module reads (G-117, NF-050).
        'Cities' => 'Platform',
        'Money' => 'Platform',
        // Settings an administrator changes at runtime (G-118 thresholds).
        'Settings' => 'Platform',
    ];

    /** Files whose namespace is not (yet) their module's. */
    private const FILE_MODULE = [
        'Customers/OrderPlacement.php' => 'Ordering',
        'Customers/CartValidator.php' => 'Ordering',
        'Customers/CatalogueCache.php' => 'Catalogue',
        'Customers/ServiceabilityService.php' => 'Catalogue',
        // The locked checkout quote (G-119) is part of placing an order.
        'Customers/QuoteBook.php' => 'Ordering',
    ];

    /** Module => the modules it may call directly. */
    private const ALLOWED = [
        'Identity' => [],
        // Approving a restaurant application invites its owner (G-120).
        'Catalogue' => ['Identity'],
        'Customers' => ['Identity'],
        'Ordering' => ['Customers', 'Catalogue', 'Risk'],
        'Payments' => ['Ordering'],
        'Fulfilment' => ['Drivers', 'Catalogue', 'Risk'],
        'Drivers' => ['Identity'],
        'Notifications' => [],
        'Support' => [],
        // Asked by placement, handover and cancellation; calls no module.
        'Risk' => [],
        'Reporting' => ['Identity', 'Customers', 'Catalogue', 'Ordering', 'Payments', 'Fulfilment', 'Drivers', 'Notifications', 'Support', 'Risk'],
        'Platform' => [],
    ];

    /**
     * Today's cross-module calls, "file => imported class". Each one's plan
     * is in docs/architecture/service-boundaries.md under the same name.
     */
    private const KNOWN_EXCEPTIONS = [
        // Ordering -> Payments: a cancelled order stops or refunds its payment.
        'Orders/OrderStateMachine.php => App\Application\Payments\PaymentService',
        // Fulfilment -> Ordering: delivery stages move the order.
        'Deliveries/DeliveryStateMachine.php => App\Application\Orders\OrderStateMachine',
        'Dispatch/OfferAcceptance.php => App\Application\Orders\OrderStateMachine',
        'Dispatch/OfferSweeper.php => App\Application\Orders\OrderStateMachine',
        // ...and a failed delivery cancels its order (G-131).
        'Deliveries/FailedDeliveries.php => App\Application\Orders\OrderStateMachine',
        // Fulfilment -> Customers: loyalty points and the referral reward on delivery.
        'Deliveries/DeliveryStateMachine.php => App\Application\Customers\LoyaltyLedger',
        'Deliveries/DeliveryStateMachine.php => App\Application\Growth\Referrals',
        // Drivers -> Fulfilment: a suspended driver's delivery is reassigned.
        'Drivers/KycService.php => App\Application\Deliveries\DeliveryStateMachine',
        // Drivers -> Customers: driver sign-up uses the customers' code sender.
        'Drivers/DriverSignup.php => App\Application\Customers\OtpService',
        // Platform -> modules: the realtime feed pushes and checks audiences.
        'Realtime/EventBus.php => App\Application\Notifications\PushNotifier',
        'Realtime/RealtimeAudiences.php => App\Application\Restaurants\RestaurantAccess',
    ];

    /** Domain code depends on nothing but other Domain code. */
    private const DOMAIN_EXCEPTIONS = [
        // The gateway contract names the model it charges for.
        'Payments/PaymentGateway.php => App\Models\Payment',
    ];

    /** @return array<string, list<string>> relative file => imported App classes */
    private static function imports(string $layer): array
    {
        $root = dirname(__DIR__, 3)."/app/{$layer}";
        $found = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($root) + 1);
            preg_match_all('/^use (App\\\\[A-Za-z0-9_\\\\]+)(?: as \w+)?;/m', (string) file_get_contents($file->getPathname()), $m);
            $found[$relative] = $m[1];
        }

        ksort($found);

        return $found;
    }

    private static function moduleOf(string $relative): string
    {
        return self::FILE_MODULE[$relative] ?? self::MODULES[explode('/', $relative)[0]] ?? 'unknown:'.explode('/', $relative)[0];
    }

    /** @return list<string> the cross-module imports that are not allowed */
    private static function violations(): array
    {
        $found = [];
        $byClass = [];
        foreach (self::imports('Application') as $relative => $imports) {
            $byClass['App\\Application\\'.str_replace(['/', '.php'], ['\\', ''], $relative)] = $relative;
        }

        foreach (self::imports('Application') as $relative => $imports) {
            $from = self::moduleOf($relative);

            foreach ($imports as $class) {
                if (! str_starts_with($class, 'App\\Application\\')) {
                    continue;
                }

                $target = $byClass[$class] ?? null;
                $to = $target === null ? 'unknown' : self::moduleOf($target);

                if ($to === $from || $to === 'Platform' || in_array($to, self::ALLOWED[$from] ?? [], true)) {
                    continue;
                }

                $found[] = "{$relative} => {$class}";
            }
        }

        return $found;
    }

    #[Test]
    public function every_application_namespace_belongs_to_a_module(): void
    {
        foreach (array_keys(self::imports('Application')) as $relative) {
            $this->assertStringStartsNotWith('unknown', self::moduleOf($relative), "{$relative}: add its namespace to MODULES.");
        }
    }

    #[Test]
    public function no_module_calls_one_it_may_not(): void
    {
        $new = array_values(array_diff(self::violations(), self::KNOWN_EXCEPTIONS));

        $this->assertSame([], $new, "New cross-module calls. Publish or consume a domain event instead, or - if the call is right - change ALLOWED and docs/architecture/service-boundaries.md together:\n".implode("\n", $new));
    }

    #[Test]
    public function every_known_exception_still_exists(): void
    {
        $gone = array_values(array_diff(self::KNOWN_EXCEPTIONS, self::violations()));

        $this->assertSame([], $gone, "These calls are gone: remove them from KNOWN_EXCEPTIONS and the boundaries document.\n".implode("\n", $gone));
    }

    #[Test]
    public function domain_code_depends_only_on_domain_code(): void
    {
        $found = [];
        foreach (self::imports('Domain') as $relative => $imports) {
            foreach ($imports as $class) {
                if (! str_starts_with($class, 'App\\Domain\\')) {
                    $found[] = "{$relative} => {$class}";
                }
            }
        }

        $this->assertSame(self::DOMAIN_EXCEPTIONS, $found);
    }

    #[Test]
    public function application_code_never_reaches_into_http(): void
    {
        $found = [];
        foreach (self::imports('Application') as $relative => $imports) {
            foreach ($imports as $class) {
                if (str_starts_with($class, 'App\\Http\\')) {
                    $found[] = "{$relative} => {$class}";
                }
            }
        }

        $this->assertSame([], $found);
    }

    #[Test]
    public function the_document_lists_every_exception(): void
    {
        $doc = (string) file_get_contents(dirname(__DIR__, 5).'/docs/architecture/service-boundaries.md');

        foreach (self::KNOWN_EXCEPTIONS as $exception) {
            [$file, $class] = explode(' => ', $exception);
            $this->assertStringContainsString(basename($file, '.php').' → '.substr((string) strrchr($class, '\\'), 1), $doc, "Document {$exception} in service-boundaries.md.");
        }
    }

    #[Test]
    public function a_new_forbidden_call_is_caught(): void
    {
        // The check itself: the menus calling the order state machine.
        $probe = dirname(__DIR__, 3).'/app/Application/Menus/BoundaryProbe'.getmypid().'.php';
        file_put_contents($probe, "<?php\nnamespace App\\Application\\Menus;\nuse App\\Application\\Orders\\OrderStateMachine;\n");

        try {
            $this->assertContains('Menus/'.basename($probe).' => App\\Application\\Orders\\OrderStateMachine', self::violations());
        } finally {
            unlink($probe);
        }
    }
}
