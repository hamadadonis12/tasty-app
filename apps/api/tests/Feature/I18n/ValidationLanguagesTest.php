<?php

declare(strict_types=1);

namespace Tests\Feature\I18n;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Validation errors come back in the language asked for (tracker G-49).
 * French, Lingala, Swahili and Tshiluba are complete (the three drafts to be
 * reviewed by native speakers); Kikongo answers in French - never in English.
 */
final class ValidationLanguagesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, string}> */
    public static function languages(): array
    {
        return [
            'French' => ['fr', 'Le champ adresse e-mail doit être une adresse e-mail valide.'],
            'Lingala' => ['ln', 'Esika adresse email esengeli kozala adresse email ya solo.'],
            'Swahili' => ['sw', 'Sehemu ya barua pepe lazima iwe anwani sahihi ya barua pepe.'],
            'Tshiluba' => ['lua', 'Muaba wa adresse email udi ne bua kuikala adresse email mulelela.'],
            'Kikongo' => ['kg', 'Le champ adresse e-mail doit être une adresse e-mail valide.'],
            'English' => ['en', 'The email field must be a valid email address.'],
        ];
    }

    #[Test]
    #[DataProvider('languages')]
    public function an_api_request_gets_its_validation_errors_in_its_language(string $language, string $expected): void
    {
        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'not-an-address'], ['Accept-Language' => $language])
            ->assertStatus(422)
            ->assertHeader('Content-Language', $language)
            ->assertJsonPath('error.details.email.0', $expected);
    }

    #[Test]
    public function a_required_field_is_in_lingala_swahili_and_tshiluba(): void
    {
        foreach ([
            'ln' => 'Esika adresse email esengeli.',
            'sw' => 'Sehemu ya barua pepe inahitajika.',
            'lua' => 'Muaba wa adresse email udi ukengedibua.',
        ] as $locale => $message) {
            $this->postJson('/api/v1/auth/password/forgot', [], ['Accept-Language' => $locale])
                ->assertStatus(422)
                ->assertJsonPath('error.details.email.0', $message);
        }
    }

    #[Test]
    public function kikongo_is_french_even_without_the_requests_fallback(): void
    {
        foreach (['kg'] as $locale) {
            App::setLocale($locale);
            // As in a queued job or a command: no SetLocale, English fallback.
            app('translator')->setFallback('en');

            $errors = Validator::make(['name' => str_repeat('a', 5)], ['name' => 'max:3'])->errors();

            $this->assertSame('Le texte nom ne peut pas dépasser 3 caractères.', $errors->first('name'), $locale);
        }
    }

    #[Test]
    public function every_rule_in_french_exists_in_every_other_language(): void
    {
        $french = require lang_path('fr/validation.php');

        foreach (['ln', 'sw', 'lua', 'kg'] as $locale) {
            $this->assertSame(array_keys($french), array_keys(require lang_path("{$locale}/validation.php")), $locale);
        }
    }
}
