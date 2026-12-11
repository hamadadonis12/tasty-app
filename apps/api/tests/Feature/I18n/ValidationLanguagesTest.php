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
 * French is complete; Lingala and Kikongo have no reviewed wording yet and
 * answer in French - never in English.
 */
final class ValidationLanguagesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, string}> */
    public static function languages(): array
    {
        return [
            'French' => ['fr', 'Le champ adresse e-mail doit être une adresse e-mail valide.'],
            'Lingala' => ['ln', 'Le champ adresse e-mail doit être une adresse e-mail valide.'],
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
    public function a_required_field_and_a_size_rule_are_french_for_lingala(): void
    {
        $this->postJson('/api/v1/auth/password/forgot', [], ['Accept-Language' => 'ln'])
            ->assertStatus(422)
            ->assertJsonPath('error.details.email.0', 'Le champ adresse e-mail est obligatoire.');
    }

    #[Test]
    public function lingala_and_kikongo_are_french_even_without_the_requests_fallback(): void
    {
        foreach (['ln', 'kg'] as $locale) {
            App::setLocale($locale);
            // As in a queued job or a command: no SetLocale, English fallback.
            app('translator')->setFallback('en');

            $errors = Validator::make(['name' => str_repeat('a', 5)], ['name' => 'max:3'])->errors();

            $this->assertSame('Le texte nom ne peut pas dépasser 3 caractères.', $errors->first('name'), $locale);
        }
    }

    #[Test]
    public function every_rule_in_french_exists_for_lingala_and_kikongo(): void
    {
        $french = require lang_path('fr/validation.php');

        foreach (['ln', 'kg'] as $locale) {
            $this->assertSame(array_keys($french), array_keys(require lang_path("{$locale}/validation.php")), $locale);
        }
    }
}
