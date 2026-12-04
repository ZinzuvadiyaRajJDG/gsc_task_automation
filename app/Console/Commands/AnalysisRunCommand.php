<?php

namespace App\Console\Commands;

use App\Exceptions\AnalysisBusyException;
use App\Models\Client;
use App\Services\Analysis\AnalysisPipeline;
use App\Services\Gsc\ComparisonPeriods;
use Illuminate\Console\Command;

/** Runs the SAME analysis pipeline as "Run Now" (and, on Day 3, the weekly cron) to completion. */
class AnalysisRunCommand extends Command
{
    protected $signature = 'analysis:run {client : Client ID}
        {--current-start=} {--current-end=} {--previous-start=} {--previous-end=}
        {--search-type=web} {--stored : Reuse the stored snapshot for these dates instead of fetching from Google}
        {--query-pages : Also collect query x page associations}
        {--trigger=manual : manual|scheduled}';

    protected $description = 'Fetch (or reuse) Search Console data, compare, detect opportunities and generate up to three task drafts';

    public function handle(AnalysisPipeline $pipeline): int
    {
        $client = Client::with('gscConnection')->find($this->argument('client'));
        if (! $client) {
            $this->error('Client not found.');

            return self::FAILURE;
        }
        $periods = $this->option('current-start')
            ? new ComparisonPeriods($this->option('current-start'), $this->option('current-end'), $this->option('previous-start'), $this->option('previous-end'))
            : ComparisonPeriods::latestComplete();

        try {
            $run = $pipeline->start($client, $periods, $this->option('search-type'), null, $this->option('trigger'), ['use_stored' => (bool) $this->option('stored'), 'include_query_pages' => (bool) $this->option('query-pages')]);
        } catch (AnalysisBusyException $e) {
            $this->warn($e->getMessage());

            return self::FAILURE;
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $run = $pipeline->runToCompletion($run);
        $this->line("Analysis #{$run->id}: {$run->status} - {$run->opportunities_count} opportunities, {$run->tasks_generated} tasks, {$run->duplicates_skipped} duplicates skipped (AI: {$run->ai_status}).");
        if ($run->error_summary) {
            $this->warn($run->error_summary);
        }

        return $run->status === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
