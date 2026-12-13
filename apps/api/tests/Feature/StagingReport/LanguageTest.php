<?php

declare(strict_types=1);

namespace Tests\Feature\StagingReport;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staging report, findings 11 and S18: answers follow the reader's language.
 */
final class LanguageTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function an_address_that_does_not_exist_answers_in_the_browser_s_language(): void
    {
        $english = $this->getJson('/api/v1/no-such-page', ['Accept-Language' => 'en-GB,en;q=0.9'])->assertNotFound();
        $french = $this->getJson('/api/v1/no-such-page', ['Accept-Language' => 'fr-FR,fr;q=0.9'])->assertNotFound();

        $this->assertNotSame($english->json('error.message'), $french->json('error.message'));
        $this->assertSame(__('We could not find that.', [], 'en'), $english->json('error.message'));
    }

    #[Test]
    public function a_wrong_method_answers_in_english_too(): void
    {
        $response = $this->deleteJson('/api/v1/auth/login', [], ['Accept-Language' => 'en-US,en;q=0.9']);

        $this->assertSame(405, $response->status());
        $this->assertSame(__('That action is not available here.', [], 'en'), $response->json('error.message'));
    }

    #[Test]
    public function an_export_has_english_headings_when_asked_in_english(): void
    {
        $this->seedRoles();
        $admin = User::factory()->admin()->create();

        $english = $this->actingAs($admin)->get('/api/v1/admin/exports/restaurants', ['Accept-Language' => 'en'])->assertOk()->streamedContent();
        $french = $this->actingAs($admin)->get('/api/v1/admin/exports/restaurants', ['Accept-Language' => 'fr'])->assertOk()->streamedContent();

        $this->assertStringContainsString('Name', strtok($english, "\n") ?: '');
        $this->assertStringContainsString('Nom', strtok($french, "\n") ?: '');
    }
}
