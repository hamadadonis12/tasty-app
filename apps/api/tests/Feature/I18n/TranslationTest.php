<?php

declare(strict_types=1);

namespace Tests\Feature\I18n;

use App\Application\Accounts\OtpService;
use App\Domain\Orders\OrderStatus;
use App\Domain\Providers\SmsSender;
use App\Models\Branch;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Rows 46-50: the API answers in the customer's language.
 */
final class TranslationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // --- Guards --------------------------------------------------------------

    /**
     * Every sentence the code can produce has a French translation.
     *
     * Read from the code with PHP's own tokenizer, so a new __('...') added
     * next month fails here until fr.json has it - rather than reaching a
     * French-speaking customer in English.
     */
    #[Test]
    public function every_message_in_the_code_has_a_french_translation(): void
    {
        $french = json_decode((string) file_get_contents(lang_path('fr.json')), true);

        $missing = array_values(array_filter(
            $this->keysUsedInCode(),
            fn (string $key): bool => ! array_key_exists($key, $french),
        ));

        $this->assertSame([], $missing, 'Add these to lang/fr.json.');
    }

    #[Test]
    public function translations_keep_their_placeholders_and_plural_forms(): void
    {
        foreach (['fr', 'ln', 'sw', 'lua', 'kg'] as $locale) {
            $file = json_decode((string) file_get_contents(lang_path("{$locale}.json")), true);

            foreach ($file as $key => $value) {
                preg_match_all('/:[a-z_]+|%[sd]/', $key, $wanted);
                preg_match_all('/:[a-z_]+|%[sd]/', $value, $got);

                $this->assertEqualsCanonicalizing(
                    array_unique($wanted[0]),
                    array_unique($got[0]),
                    "{$locale}: the translation of \"{$key}\" lost or invented a placeholder.",
                );

                $this->assertSame(
                    substr_count($key, '|'),
                    substr_count($value, '|'),
                    "{$locale}: \"{$key}\" has a different number of plural forms.",
                );
            }
        }
    }

    // --- Choosing the language ---------------------------------------------

    #[Test]
    public function with_no_preference_the_answer_is_french(): void
    {
        // An empty header: the test client otherwise sends en-us by default,
        // so "no preference" would never actually be tested.
        $this->getJson('/api/v1/auth/me', ['Accept-Language' => ''])
            ->assertStatus(401)
            ->assertHeader('Content-Language', 'fr')
            ->assertJsonPath('error.message', 'Veuillez vous connecter pour continuer.');
    }

    #[Test]
    public function the_client_can_ask_for_english(): void
    {
        $this->getJson('/api/v1/auth/me', ['Accept-Language' => 'en-GB,en;q=0.9'])
            ->assertHeader('Content-Language', 'en')
            ->assertJsonPath('error.message', 'Please sign in to continue.');
    }

    #[Test]
    public function an_unsupported_language_gets_french_rather_than_a_guess(): void
    {
        $this->getJson('/api/v1/auth/me', ['Accept-Language' => 'de-DE'])
            ->assertHeader('Content-Language', 'fr');
    }

    #[Test]
    public function lingala_falls_back_to_french_not_english(): void
    {
        // Translated into Lingala.
        $this->getJson('/api/v1/auth/me', ['Accept-Language' => 'ln'])
            ->assertHeader('Content-Language', 'ln')
            ->assertJsonPath('error.message', 'Kota na compte na yo mpo na kokoba.');

        $this->getJson('/api/v1/customer/branches/00000000-0000-0000-0000-000000000000/menu?lat=1&lng=1', ['Accept-Language' => 'ln'])
            ->assertJsonPath('error.message', 'Tokoki kozwa yango te.');
    }

    #[Test]
    public function swahili_and_tshiluba_are_answered_in_their_own_words(): void
    {
        $this->getJson('/api/v1/auth/me', ['Accept-Language' => 'sw'])
            ->assertHeader('Content-Language', 'sw')
            ->assertJsonPath('error.message', 'Tafadhali ingia ili kuendelea.');

        $this->getJson('/api/v1/auth/me', ['Accept-Language' => 'lua'])
            ->assertHeader('Content-Language', 'lua')
            ->assertJsonPath('error.message', 'Tuasakidila, buela bua kutungunuka.');
    }

    /**
     * The five languages of the apps (English, French, Lingala, Swahili,
     * Tshiluba): every sentence French has, Lingala, Swahili and Tshiluba
     * have too, none of them empty.
     */
    #[Test]
    public function lingala_swahili_and_tshiluba_have_every_french_sentence(): void
    {
        $french = json_decode((string) file_get_contents(lang_path('fr.json')), true);

        foreach (['ln', 'sw', 'lua'] as $locale) {
            $file = json_decode((string) file_get_contents(lang_path("{$locale}.json")), true);
            $missing = array_values(array_filter(
                array_keys($french),
                fn (string $key): bool => trim((string) ($file[$key] ?? '')) === '',
            ));

            $this->assertSame([], $missing, "Add these to lang/{$locale}.json.");
        }
    }

    #[Test]
    public function validation_messages_are_french_with_french_field_names(): void
    {
        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'not-an-address'], ['Accept-Language' => 'fr'])
            ->assertStatus(422)
            ->assertJsonPath('error.details.email.0', 'Le champ adresse e-mail doit être une adresse e-mail valide.');
    }

    // --- Where the language reaches ----------------------------------------

    #[Test]
    public function the_sign_in_code_is_texted_in_the_language_it_was_asked_for_in(): void
    {
        $sent = [];
        $this->app->instance(SmsSender::class, new class($sent) implements SmsSender
        {
            public function __construct(public array &$sent) {}

            public function send(string $e164Phone, string $message): array
            {
                $this->sent[] = $message;

                return ['delivered' => false, 'simulated' => true, 'provider' => 'test', 'reference' => null];
            }

            public function isConfigured(): bool
            {
                return false;
            }

            public function name(): string
            {
                return 'test';
            }
        });
        $this->app->forgetInstance(OtpService::class);

        $this->postJson('/api/v1/customer/auth/login/request', ['phone' => '+243850000001'], ['Accept-Language' => 'ln'])
            ->assertOk();

        $this->assertStringStartsWith('Code na yo ya kokota na TastyLife ezali', $sent[0]);
    }

    #[Test]
    public function alerts_use_real_plural_forms(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-21 09:00:00', 'UTC'));

        $restaurant = Restaurant::factory()->create();
        $branch = Branch::factory()->create(['restaurant_id' => $restaurant->id]);
        $owner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $restaurant->id, 'user_id' => $owner->id]);

        Order::factory()->create(['branch_id' => $branch->id, 'status' => 'placed', 'placed_at' => now()->subMinutes(30)]);

        $one = $this->actingAs($owner)
            ->getJson("/api/v1/owner/branches/{$branch->public_id}/dashboard", ['Accept-Language' => 'fr'])
            ->json('data.alerts.0.message');

        Order::factory()->create(['branch_id' => $branch->id, 'status' => 'placed', 'placed_at' => now()->subMinutes(30)]);

        $two = $this->actingAs($owner)
            ->getJson("/api/v1/owner/branches/{$branch->public_id}/dashboard", ['Accept-Language' => 'fr'])
            ->json('data.alerts.0.message');

        $this->assertSame('1 commande passée il y a plus de 10 minutes et pas encore acceptée.', $one);
        $this->assertSame('2 commandes passées il y a plus de 10 minutes et pas encore acceptées.', $two);
    }

    #[Test]
    public function a_status_label_follows_the_language_too(): void
    {
        $customerFacing = OrderStatus::PickedUp;

        app()->setLocale('fr');
        $this->assertSame('En route', $customerFacing->label());

        app()->setLocale('en');
        $this->assertSame('On the way', $customerFacing->label());
    }

    /** @return array<int, string> */
    private function keysUsedInCode(): array
    {
        $keys = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path()));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $tokens = token_get_all((string) file_get_contents($file->getPathname()));

            foreach ($tokens as $i => $token) {
                if (! is_array($token) || $token[0] !== T_STRING || ! in_array($token[1], ['__', 'trans_choice', 'translatable'], true)) {
                    continue;
                }

                for ($j = $i + 1; $j < count($tokens); $j++) {
                    $next = $tokens[$j];
                    if ($next === '(' || (is_array($next) && $next[0] === T_WHITESPACE)) {
                        continue;
                    }
                    if (is_array($next) && $next[0] === T_CONSTANT_ENCAPSED_STRING) {
                        $keys[] = stripcslashes(substr($next[1], 1, -1));
                    }
                    break;
                }
            }
        }

        foreach (glob(resource_path('views/mail/*.blade.php')) as $template) {
            preg_match_all("/__\\('((?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents($template), $matches);
            array_push($keys, ...array_map('stripcslashes', $matches[1]));
        }

        return array_values(array_unique($keys));
    }
}
