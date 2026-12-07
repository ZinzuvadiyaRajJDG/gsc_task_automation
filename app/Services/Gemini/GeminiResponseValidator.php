<?php

namespace App\Services\Gemini;

use App\Exceptions\GeminiException;
use App\Services\Analysis\RuleSet;

/**
 * Server-side validation of Gemini's structured output. Nothing the model says is trusted:
 *  - schema/type/length checks, opportunity_id must equal the one we sent;
 *  - text is sanitised (tags stripped) and later rendered escaped;
 *  - URLs must be among the URLs we supplied; large/decimal/percent numbers in narrative fields must exist in the
 *    verified metrics we supplied (rounding tolerated); claims of live page review or competitor findings are rejected.
 * Metrics, IDs, priority, entity, dates and status are never read from the response.
 */
class GeminiResponseValidator
{
    public const LIMITS = ['task_title' => 160, 'finding' => 1500, 'opportunity_explanation' => 2000, 'verification_method' => 1000, 'data_gap_notes' => 1000, 'action' => 600];

    public const MAX_ACTIONS = 8;

    private const LIVE_REVIEW = [
        '/\b(i|we)\s+(have\s+)?(visited|checked|reviewed|crawled|opened|inspected|looked\s+at|analy[sz]ed|audited)\b/i',
        '/\b(after|upon)\s+(reviewing|inspecting|crawling|visiting|auditing)\s+the\s+(live\s+)?(page|site|website|url)\b/i',
        '/\bthe\s+(live|current)\s+page\s+(shows|contains|has|lacks|is missing)\b/i',
        '/\bpage\s+(content|source|html)\s+(shows|reveals|indicates)\b/i',
    ];

    /**
     * @param  array  $facts  the verified facts that were sent (see GeminiTaskGenerator::buildFacts)
     * @return array{task_title:string,finding:string,opportunity_explanation:string,proposed_actions:string[],verification_method:string,data_gap_notes:string}
     *
     * @throws GeminiException kind=invalid with reasons
     */
    public function validate(string $raw, array $facts): array
    {
        $data = $this->decode($raw);
        $reasons = [];

        if (! is_array($data) || array_is_list($data)) {
            $this->fail(['Response is not a JSON object.']);
        }
        foreach (['opportunity_id', 'task_title', 'finding', 'opportunity_explanation', 'proposed_actions', 'verification_method', 'data_gap_notes'] as $k) {
            if (! array_key_exists($k, $data)) {
                $reasons[] = "Missing field: {$k}.";
            }
        }
        if ($reasons) {
            $this->fail($reasons);
        }

        if (! is_int($data['opportunity_id']) && ! (is_string($data['opportunity_id']) && ctype_digit($data['opportunity_id']))) {
            $reasons[] = 'opportunity_id must be an integer.';
        } elseif ((int) $data['opportunity_id'] !== (int) $facts['opportunity']['id']) {
            $reasons[] = 'opportunity_id does not match the opportunity that was sent.';
        }

        foreach (['task_title', 'finding', 'opportunity_explanation', 'verification_method', 'data_gap_notes'] as $k) {
            if (! is_string($data[$k])) {
                $reasons[] = "{$k} must be a string.";
            }
        }
        if (! is_array($data['proposed_actions']) || ! array_is_list($data['proposed_actions'])) {
            $reasons[] = 'proposed_actions must be a list of strings.';
        }
        if ($reasons) {
            $this->fail($reasons);
        }

        $clean = [
            'task_title' => $this->text($data['task_title']),
            'finding' => $this->text($data['finding']),
            'opportunity_explanation' => $this->text($data['opportunity_explanation']),
            'verification_method' => $this->text($data['verification_method']),
            'data_gap_notes' => $this->text($data['data_gap_notes']),
            'proposed_actions' => [],
        ];
        foreach ($data['proposed_actions'] as $a) {
            if (! is_string($a)) {
                $reasons[] = 'Every proposed action must be a string.';

                continue;
            }
            if (($t = $this->text($a)) !== '') {
                $clean['proposed_actions'][] = $t;
            }
        }

        foreach (['task_title', 'finding', 'opportunity_explanation', 'verification_method'] as $k) {
            if ($clean[$k] === '') {
                $reasons[] = "{$k} is empty.";
            }
            if (mb_strlen($clean[$k]) > self::LIMITS[$k]) {
                $reasons[] = "{$k} is longer than ".self::LIMITS[$k].' characters.';
            }
        }
        if (mb_strlen($clean['data_gap_notes']) > self::LIMITS['data_gap_notes']) {
            $reasons[] = 'data_gap_notes is too long.';
        }
        if (! $clean['proposed_actions']) {
            $reasons[] = 'At least one proposed action is required.';
        }
        if (count($clean['proposed_actions']) > self::MAX_ACTIONS) {
            $reasons[] = 'Too many proposed actions (max '.self::MAX_ACTIONS.').';
        }
        foreach ($clean['proposed_actions'] as $a) {
            if (mb_strlen($a) > self::LIMITS['action']) {
                $reasons[] = 'A proposed action is too long.';
                break;
            }
        }
        if ($reasons) {
            $this->fail($reasons);
        }

        $all = implode("\n", [$clean['task_title'], $clean['finding'], $clean['opportunity_explanation'], $clean['verification_method'], $clean['data_gap_notes'], ...$clean['proposed_actions']]);
        $narrative = implode("\n", [$clean['finding'], $clean['opportunity_explanation'], $clean['data_gap_notes']]);

        foreach ($this->unsupportedUrls($all, $facts) as $u) {
            $reasons[] = 'Unsupported URL not present in the verified inputs: '.mb_substr($u, 0, 120);
        }
        foreach (self::LIVE_REVIEW as $re) {
            if (preg_match($re, $all)) {
                $reasons[] = 'Claims a live page review that did not take place.';
                break;
            }
        }
        if (preg_match('/\bcompetitors?\b/i', $narrative)) {
            $reasons[] = 'Mentions competitors in the findings, which were not supplied.';
        }
        foreach ($this->unsupportedNumbers($narrative.' '.$clean['task_title'], $facts) as $n) {
            $reasons[] = "Number \"{$n}\" is not supported by the verified metrics.";
        }
        if ($reasons) {
            $this->fail($reasons);
        }

        return $clean;
    }

    private function decode(string $raw): mixed
    {
        $raw = trim($raw);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $raw, $m)) {
            $raw = $m[1];
        }
        $data = json_decode($raw, true, 16);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->fail(['Response is not valid JSON ('.json_last_error_msg().').']);
        }

        return $data;
    }

    /** Strip markup and control characters; the result is plain text that views render escaped. */
    private function text(string $s): string
    {
        $s = strip_tags($s);
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
        $s = preg_replace('/[ \t]+/', ' ', $s);
        $s = preg_replace('/\n{3,}/', "\n\n", $s);

        return trim($s);
    }

    private function unsupportedUrls(string $text, array $facts): array
    {
        preg_match_all('#https?://[^\s<>"\'\)\]]+#i', $text, $m);
        $allowed = array_map([RuleSet::class, 'normaliseUrl'], $this->allowedUrls($facts));
        $bad = [];
        foreach ($m[0] as $u) {
            $u = rtrim($u, '.,;:');
            if (! in_array(RuleSet::normaliseUrl($u), $allowed, true)) {
                $bad[] = $u;
            }
        }

        return array_values(array_unique($bad));
    }

    private function allowedUrls(array $facts): array
    {
        $urls = array_filter([$facts['opportunity']['affected_url'] ?? null, $facts['opportunity']['related_page'] ?? null, $facts['client']['website'] ?? null,
            $facts['inspection']['url'] ?? null, $facts['inspection']['google_canonical'] ?? null, $facts['inspection']['user_canonical'] ?? null]);
        foreach ($facts['confirmed_query_pages'] ?? [] as $p) {
            $urls[] = $p['page'];
        }

        return array_values($urls);
    }

    /** Numbers that must be traceable to the supplied metrics: percentages, decimals and values of 100 or more. */
    private function unsupportedNumbers(string $text, array $facts): array
    {
        $allowed = $this->allowedNumbers($facts);
        // Remove URLs so path digits are not mistaken for metrics.
        $text = preg_replace('#https?://\S+#i', ' ', $text);
        preg_match_all('/(?<![\w.\/-])-?\d[\d,]*(?:\.\d+)?%?/', $text, $m);
        $bad = [];
        foreach ($m[0] as $tok) {
            $isPct = str_ends_with($tok, '%');
            $num = str_replace([',', '%'], '', $tok);
            $isDecimal = str_contains($num, '.');
            if (! $isPct && ! $isDecimal && abs((float) $num) < 100) {
                continue; // small whole numbers (counts, ordinals) are not treated as metric claims
            }
            if (! $this->matches((float) $num, $isDecimal ? strlen(explode('.', $num)[1]) : 0, $allowed)) {
                $bad[] = $tok;
            }
        }

        return array_values(array_unique($bad));
    }

    private function matches(float $n, int $decimals, array $allowed): bool
    {
        $tol = 0.5 * 10 ** (-$decimals) + 1e-9;
        foreach ($allowed as $v) {
            if (abs(abs($n) - abs($v)) <= $tol) {
                return true;
            }
        }

        return false;
    }

    private function allowedNumbers(array $facts): array
    {
        $out = [];
        $walk = function ($v) use (&$walk, &$out) {
            if (is_array($v)) {
                array_map($walk, $v);
            } elseif (is_int($v) || is_float($v)) {
                $out[] = (float) $v;
            } elseif (is_string($v)) {
                if (preg_match_all('/\d+(?:\.\d+)?/', $v, $m)) {
                    foreach ($m[0] as $x) {
                        $out[] = (float) $x; // dates (year/day) and similar
                    }
                }
            }
        };
        $walk(array_diff_key($facts, ['client' => 1]));

        return $out;
    }

    /** @return never */
    private function fail(array $reasons): void
    {
        throw new GeminiException('Gemini response rejected: '.implode(' ', array_slice($reasons, 0, 5)), 'invalid', null, $reasons);
    }
}
