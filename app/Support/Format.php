<?php

namespace App\Support;

use Carbon\CarbonInterface;

/** Display-only formatting. Stored values are never rounded. */
class Format
{
    public static function int(?int $v): string
    {
        return $v === null ? '—' : number_format($v);
    }

    /** CTR is stored as a fraction (0-1) exactly as returned by the API; shown as a percentage. */
    public static function ctr(?float $fraction): string
    {
        return $fraction === null ? '—' : number_format($fraction * 100, 2).'%';
    }

    public static function position(?float $v): string
    {
        return $v === null ? '—' : number_format($v, 1);
    }

    public static function date(?CarbonInterface $d, string $fmt = 'd M Y'): string
    {
        return $d ? $d->format($fmt) : '—';
    }

    public static function dateTime(?CarbonInterface $d): string
    {
        return $d ? $d->format('d M Y, H:i') : '—';
    }

    public static function ago(?CarbonInterface $d): string
    {
        return $d ? $d->diffForHumans() : 'Never';
    }

    /** @return array{0:string,1:string} [tone, label] */
    public static function gscStatus(string $status): array
    {
        return match ($status) {
            'connected' => ['success', 'Connected'],
            'error' => ['danger', 'Error'],
            'revoked' => ['danger', 'Access revoked'],
            default => ['neutral', 'Not connected'],
        };
    }

    public static function clientStatus(string $status): array
    {
        return $status === 'active' ? ['success', 'Active'] : ['neutral', 'Inactive'];
    }

    public static function runStatus(string $status): array
    {
        return match ($status) {
            'completed' => ['success', 'Completed'],
            'partial' => ['warning', 'Partial'],
            'failed' => ['danger', 'Failed'],
            'running' => ['primary', 'Running'],
            default => ['neutral', ucfirst($status)],
        };
    }

    /** Percentage change; null when there is no valid previous value (never infinite/misleading). */
    public static function pctChange(?float $current, ?float $previous): ?float
    {
        if ($current === null || $previous === null || $previous == 0.0) {
            return null;
        }

        return ($current - $previous) / $previous * 100;
    }

    /** @return array{0:string,1:string} */
    public static function priority(?string $p): array
    {
        return match ($p) {
            'high' => ['danger', 'High'],
            'medium' => ['warning', 'Medium'],
            'low' => ['neutral', 'Low'],
            default => ['neutral', '—'],
        };
    }

    public static function typeLabel(?string $type): string
    {
        return config("seo.categories.{$type}") ?? ucfirst(str_replace('_', ' ', (string) $type));
    }

    /** Short label used in dense tables. */
    public static function typeShort(?string $type): string
    {
        return ['indexing_issue' => 'Not indexed / blocked', 'markup_issue' => 'Structured data errors', 'ranking_opportunity' => 'Keyword to page 1', 'page_decline' => 'Page decline', 'click_decline' => 'Click decline', 'low_ctr' => 'Low CTR', 'growing_impressions' => 'Growing impressions'][$type] ?? ucfirst(str_replace('_', ' ', (string) $type));
    }

    /** Opportunity task-generation status. */
    public static function generation(?string $oppStatus, ?string $gen): array
    {
        return match (true) {
            $oppStatus === 'task_created' => ['success', 'Task created'],
            $oppStatus === 'covered' => ['primary', 'Covered by open task'],
            $oppStatus === 'skipped' => ['neutral', 'Not selected'],
            $gen === 'failed' => ['danger', 'Generation failed'],
            $gen === 'pending' => ['warning', 'Generation pending'],
            default => ['neutral', 'Detected'],
        };
    }

    public static function reviewStatus(?string $s): array
    {
        return match ($s) {
            'pending' => ['warning', 'Pending review'],
            'accepted' => ['success', 'Accepted'],
            'edited' => ['primary', 'Edited'],
            'rejected' => ['danger', 'Rejected'],
            default => ['neutral', ucfirst((string) $s)],
        };
    }

    public static function executionStatus(?string $s): array
    {
        return match ($s) {
            'not_started' => ['neutral', 'Not started'],
            'approved' => ['success', 'Approved'],
            'in_progress' => ['primary', 'In progress'],
            'completed' => ['success', 'Completed'],
            default => ['neutral', ucfirst(str_replace('_', ' ', (string) $s))],
        };
    }

    /** Combined, human-readable task state for lists. */
    public static function taskState(string $review, string $execution): array
    {
        return match (true) {
            $review === 'rejected' => ['danger', 'Rejected'],
            $execution === 'completed' => ['success', 'Completed'],
            $execution === 'in_progress' => ['primary', 'In progress'],
            $execution === 'approved' => ['success', 'Approved'],
            $review === 'edited' => ['primary', 'Edited · awaiting approval'],
            default => ['warning', 'Pending review'],
        };
    }

    /** Analysis run status incl. the real stage while running. */
    public static function analysisStatus(string $status, ?string $stage = null): array
    {
        return match ($status) {
            'completed' => ['success', 'Completed'],
            'partial' => ['warning', 'Partially completed'],
            'failed' => ['danger', 'Failed'],
            'running' => ['primary', ucfirst($stage ?? 'running')],
            default => ['neutral', 'Queued'],
        };
    }

    public static function aiStatus(?string $s): array
    {
        return match ($s) {
            'completed' => ['success', 'Completed'],
            'not_required' => ['neutral', 'Not required'],
            'partial' => ['warning', 'Partial'],
            'failed' => ['danger', 'Failed'],
            'not_ready' => ['warning', 'Not configured'],
            default => ['neutral', '—'],
        };
    }

    /** Compact numeric formatting with n/a for missing values (never 0). */
    public static function num(null|int|float $v, int $dec = 0): string
    {
        return $v === null ? '—' : number_format((float) $v, $dec);
    }

    public static function signed(null|int|float $v, int $dec = 0): string
    {
        return $v === null ? '—' : (($v > 0 ? '+' : '').number_format((float) $v, $dec));
    }

    public static function duration(?int $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }

        return $seconds >= 60 ? intdiv($seconds, 60).'m '.($seconds % 60).'s' : $seconds.'s';
    }
}
