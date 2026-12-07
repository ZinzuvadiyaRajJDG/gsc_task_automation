<?php

namespace App\Services\Analysis;

use App\Models\Client;
use App\Models\SeoRule;
use App\Models\SeoRuleChange;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Support\Facades\DB;

/** Global defaults -> admin global values -> per-client overrides, with validation, restore and change history. */
class RuleSet
{
    public function __construct(private ActivityLogger $log) {}

    public static function definitions(): array
    {
        return config('seo.rules');
    }

    public static function defaults(): array
    {
        return array_map(fn ($d) => $d['default'], self::definitions());
    }

    /** Stored values for one scope ('global' or a client id), only the keys that are set. */
    public function stored(string $scope): array
    {
        return SeoRule::where('scope_key', $scope)->get()->mapWithKeys(fn ($r) => [$r->rule_key => $r->value])->all();
    }

    public function global(): array
    {
        return array_replace(self::defaults(), array_intersect_key($this->stored('global'), self::definitions()));
    }

    /** Effective rules for a client (or global when null). */
    public function effective(?Client $client = null): array
    {
        $rules = $this->global();
        if ($client) {
            $rules = array_replace($rules, array_intersect_key($this->stored((string) $client->id), self::definitions()));
        }

        return $this->normaliseCritical($rules);
    }

    /** Where each effective value comes from: default | global | client. */
    public function sources(?Client $client = null): array
    {
        $g = $this->stored('global');
        $c = $client ? $this->stored((string) $client->id) : [];
        $out = [];
        foreach (array_keys(self::definitions()) as $k) {
            $out[$k] = array_key_exists($k, $c) ? 'client' : (array_key_exists($k, $g) ? 'global' : 'default');
        }

        return $out;
    }

    /** Exact rule set used by a run, stored on analysis_runs.rules_snapshot. */
    public function snapshot(?Client $client): array
    {
        return ['effective' => $this->effective($client), 'sources' => $this->sources($client), 'taken_at' => now()->toIso8601String()];
    }

    /**
     * Validate raw form input. Returns [clean values, errors keyed by rule].
     *
     * @param  array<string,mixed>  $input
     * @param  array<string,mixed>  $base  already-effective values used for cross-field checks
     */
    public function validate(array $input, array $base = []): array
    {
        $clean = [];
        $errors = [];
        foreach (self::definitions() as $key => $def) {
            if (! array_key_exists($key, $input)) {
                continue;
            }
            $v = $input[$key];
            if ($def['type'] === 'array') {
                $clean[$key] = $this->validateArray($key, $v, $errors);

                continue;
            }
            if (! is_numeric($v) || (is_string($v) && trim($v) === '')) {
                $errors[$key] = "{$def['label']} must be a number.";

                continue;
            }
            $num = $def['type'] === 'int' ? (is_numeric($v) && floor((float) $v) == (float) $v ? (int) $v : null) : (float) $v;
            if ($num === null) {
                $errors[$key] = "{$def['label']} must be a whole number.";

                continue;
            }
            if ($num < $def['min'] || $num > $def['max']) {
                $errors[$key] = "{$def['label']} must be between {$def['min']} and {$def['max']}.";

                continue;
            }
            $clean[$key] = $num;
        }

        $pmin = $clean['position_min'] ?? $base['position_min'] ?? null;
        $pmax = $clean['position_max'] ?? $base['position_max'] ?? null;
        if ($pmin !== null && $pmax !== null && $pmin > $pmax) {
            $errors['position_max'] = 'The worst target position must not be better than the best target position.';
        }
        $rmin = $clean['rank_position_min'] ?? $base['rank_position_min'] ?? null;
        $rmax = $clean['rank_position_max'] ?? $base['rank_position_max'] ?? null;
        if ($rmin !== null && $rmax !== null && $rmin > $rmax) {
            $errors['rank_position_max'] = 'The worst keyword-ranking position must not be better than the best keyword-ranking position.';
        }

        return [$clean, $errors];
    }

    /**
     * Persist changed values for a scope and record history. Values equal to the inherited value are not stored
     * (so a client override exists only where it really differs).
     *
     * @return array<string,array{old:mixed,new:mixed}> the changes made
     */
    public function save(string $scope, array $values, ?User $by): array
    {
        $inherited = $scope === 'global' ? self::defaults() : $this->global();
        $changes = [];

        DB::transaction(function () use ($scope, $values, $by, $inherited, &$changes) {
            foreach ($values as $key => $new) {
                $row = SeoRule::where('scope_key', $scope)->where('rule_key', $key)->first();
                $old = $row ? $row->value : ($inherited[$key] ?? null);
                $same = $this->same($new, $inherited[$key] ?? null);

                if ($same) {
                    if ($row) {
                        $row->delete();
                        $this->history($scope, $key, $old, $new, $by, null);
                        $changes[$key] = ['old' => $old, 'new' => $new];
                    }

                    continue;
                }
                if ($row && $this->same($row->value, $new)) {
                    continue;
                }
                $row = SeoRule::updateOrCreate(
                    ['scope_key' => $scope, 'rule_key' => $key],
                    ['client_id' => $scope === 'global' ? null : (int) $scope, 'value' => $new, 'updated_by' => $by?->id],
                );
                $this->history($scope, $key, $old, $new, $by, $row->id);
                $changes[$key] = ['old' => $old, 'new' => $new];
            }
        });

        if ($changes) {
            $this->log->log('rules.updated', 'success', 'SEO rules changed ('.($scope === 'global' ? 'global' : "client {$scope}").')', ['keys' => array_keys($changes)], $scope === 'global' ? null : (int) $scope, null, $by?->id);
        }

        return $changes;
    }

    /** Remove all stored values for a scope (global -> built-in defaults; client -> inherit global). */
    public function restore(string $scope, ?User $by): int
    {
        $n = 0;
        DB::transaction(function () use ($scope, $by, &$n) {
            foreach (SeoRule::where('scope_key', $scope)->get() as $row) {
                $this->history($scope, $row->rule_key, $row->value, null, $by, null);
                $row->delete();
                $n++;
            }
        });
        if ($n) {
            $this->log->log('rules.restored', 'success', 'SEO rules restored to defaults ('.($scope === 'global' ? 'global' : "client {$scope}").')', [], $scope === 'global' ? null : (int) $scope, null, $by?->id);
        }

        return $n;
    }

    public function history(string $scope, string $key, mixed $old, mixed $new, ?User $by, ?int $ruleId): void
    {
        SeoRuleChange::create(['seo_rule_id' => $ruleId, 'scope_key' => $scope, 'rule_key' => $key, 'old_value' => $old, 'new_value' => $new, 'changed_by' => $by?->id]);
    }

    public static function isCritical(array $rules, ?string $url): bool
    {
        if (! $url) {
            return false;
        }
        $needle = self::normaliseUrl($url);

        return in_array($needle, $rules['critical_urls_normalised'] ?? [], true);
    }

    public static function normaliseUrl(string $url): string
    {
        $url = trim($url);
        $p = parse_url($url);
        if (! $p || empty($p['host'])) {
            return rtrim(strtolower($url), '/');
        }
        $path = rtrim($p['path'] ?? '', '/');

        return strtolower(($p['scheme'] ?? 'https').'://'.$p['host']).$path.(isset($p['query']) ? '?'.$p['query'] : '');
    }

    private function normaliseCritical(array $rules): array
    {
        $rules['critical_urls'] = array_values(array_filter(array_map('trim', (array) $rules['critical_urls'])));
        $rules['critical_urls_normalised'] = array_map([self::class, 'normaliseUrl'], $rules['critical_urls']);

        return $rules;
    }

    private function validateArray(string $key, mixed $v, array &$errors): array
    {
        if ($key === 'enabled_categories') {
            $list = array_values(array_unique((array) $v));
            $valid = array_keys(config('seo.categories'));
            if (array_diff($list, $valid)) {
                $errors[$key] = 'Unknown category selected.';
            }

            return array_values(array_intersect($valid, $list));
        }
        // critical_urls: textarea (string) or array
        $lines = is_array($v) ? $v : preg_split('/\R+/', (string) $v);
        $lines = array_values(array_unique(array_filter(array_map('trim', $lines))));
        if (count($lines) > config('seo.max_critical_urls')) {
            $errors[$key] = 'At most '.config('seo.max_critical_urls').' business-critical URLs are supported.';
        }
        foreach ($lines as $l) {
            if (! preg_match('#^https?://[^\s]+$#i', $l) || strlen($l) > 2000) {
                $errors[$key] = '"'.mb_substr($l, 0, 60).'" is not a valid http(s) URL.';
                break;
            }
        }

        return $lines;
    }

    private function same(mixed $a, mixed $b): bool
    {
        if (is_array($a) || is_array($b)) {
            $a = (array) $a;
            $b = (array) $b;
            sort($a);
            sort($b);

            return $a == $b;
        }

        return is_numeric($a) && is_numeric($b) ? (float) $a === (float) $b : $a === $b;
    }
}
