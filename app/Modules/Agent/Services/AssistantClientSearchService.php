<?php

namespace App\Modules\Agent\Services;

use App\Modules\Agent\Support\ArabicNameMatcher;
use App\Modules\Client\Models\Client;
use App\Modules\Settings\Models\User;
use Illuminate\Support\Facades\Gate;

class AssistantClientSearchService
{
    /** @return array{matches:list<array{clientId:int,name:string}>,suggestions:list<array{clientId:int,name:string}>} */
    public function search(User $user, string $query): array
    {
        Gate::forUser($user)->authorize('viewAny', Client::class);
        $needle = ArabicNameMatcher::normalizeArabic($query);
        if ($needle === '') {
            return ['matches' => [], 'suggestions' => []];
        }

        $matches = [];
        $suggestions = [];
        // Keep memory bounded and check policies before matching or ranking. No
        // scan cutoff: a record after the first batch must not become a false miss.
        foreach (Client::query()->select(['id', 'display_name', 'company_name', 'legal_name'])->lazyById(200) as $client) {
            if (! Gate::forUser($user)->allows('view', $client)) {
                continue;
            }
            $names = array_filter([$client->display_name, $client->company_name, $client->legal_name], fn ($name): bool => is_string($name) && $name !== '');
            $label = $client->display_name ?: ($client->company_name ?: $client->legal_name);
            if (! is_string($label) || $label === '') {
                continue;
            }
            $record = ['clientId' => (int) $client->id, 'name' => $label];
            $matched = false;
            foreach ($names as $name) {
                if (str_contains(ArabicNameMatcher::normalizeArabic($name), $needle)) {
                    $matched = true;
                    break;
                }
            }
            if ($matched) {
                $matches[] = $record;
                if (count($matches) === 11) {
                    break;
                }

                continue;
            }
            // Approximate results never compete with a real normalized match.
            if ($matches !== []) {
                continue;
            }
            $best = null;
            foreach ($names as $name) {
                $distance = ArabicNameMatcher::suggestionDistance($query, $name);
                if ($distance !== null && ($best === null || $distance < $best)) {
                    $best = $distance;
                }
            }
            if ($best !== null) {
                $suggestions[] = ['distance' => $best, 'record' => $record];
                usort($suggestions, fn (array $a, array $b): int => [$a['distance'], $a['record']['clientId']] <=> [$b['distance'], $b['record']['clientId']]);
                $suggestions = array_slice($suggestions, 0, 6);
            }
        }

        return ['matches' => $matches, 'suggestions' => $matches === [] ? array_column($suggestions, 'record') : []];
    }
}
