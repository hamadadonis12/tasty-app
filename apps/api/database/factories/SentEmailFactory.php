<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\SentEmail;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test data for SentEmail (staging report, finding 1): a valid row; tests
 * set what they care about.
 *
 * @extends Factory<SentEmail>
 */
class SentEmailFactory extends Factory
{
    protected $model = SentEmail::class;

    public function definition(): array
    {
        return [
            'public_id' => (string) Str::uuid(),
            'recipient_masked' => 'd•••@example.cd',
            'recipient_hash' => hash('sha256', Str::random(16)),
            'kind' => 'AccountInvitation',
            'subject' => 'Your TastyLife account is ready',
            'status' => 'sent',
            'mailer' => 'smtp',
            'created_at' => now(),
        ];
    }
}
