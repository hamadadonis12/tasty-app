<?php

declare(strict_types=1);

namespace App\Application\Integrations;

/**
 * What a menu push changes (or would change, in a dry run), grouped by
 * kind and action: categories.create, items.update, availability.disable...
 */
final class MenuPlan
{
    /** @var array<string, array<string, list<array<string, mixed>>>> */
    public array $diff = [];

    /** @var list<string> */
    public array $warnings = [];

    /** @param  array<string, mixed>  $what */
    public function add(string $kind, string $action, array $what): void
    {
        $this->diff[$kind][$action][] = $what;
    }

    /** @return array<string, int> "items.create" => 3 ... */
    public function summary(): array
    {
        $counts = [];
        foreach ($this->diff as $kind => $actions) {
            foreach ($actions as $action => $rows) {
                $counts["{$kind}.{$action}"] = count($rows);
            }
        }
        ksort($counts);

        return $counts;
    }
}
