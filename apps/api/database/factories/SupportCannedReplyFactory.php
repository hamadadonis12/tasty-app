<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\SupportCannedReply;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SupportCannedReply> */
class SupportCannedReplyFactory extends Factory
{
    protected $model = SupportCannedReply::class;

    public function definition(): array
    {
        return ['title' => 'Late order', 'body_en' => 'Sorry for the wait.', 'body_fr' => 'Désolé pour l’attente.', 'active' => true];
    }
}
