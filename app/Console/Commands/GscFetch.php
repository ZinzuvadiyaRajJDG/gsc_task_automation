<?php

namespace App\Console\Commands;

use App\Exceptions\GscException;
use App\Models\Client;
use App\Services\Gsc\ComparisonPeriods;
use App\Services\Gsc\GscCollector;
use Illuminate\Console\Command;

class GscFetch extends Command
{
    protected $signature = 'gsc:fetch {client : Client ID}
        {--current-start=} {--current-end=} {--previous-start=} {--previous-end=}
        {--search-type=web} {--query-pages : Also collect query x page associations}';

    protected $description = 'Collect Search Console data for a client (defaults to the latest complete weeks)';

    public function handle(GscCollector $collector): int
    {
        $client = Client::with('gscConnection')->find($this->argument('client'));
        if (! $client) {
            $this->error('Client not found.');

            return self::FAILURE;
        }

        $periods = $this->option('current-start')
            ? new ComparisonPeriods((string) $this->option('current-start'), (string) $this->option('current-end'), (string) $this->option('previous-start'), (string) $this->option('previous-end'))
            : ComparisonPeriods::latestComplete();

        $this->line("Fetching {$client->name}: {$periods->currentStart}..{$periods->currentEnd} vs {$periods->previousStart}..{$periods->previousEnd}");

        try {
            $run = $collector->collect($client, $periods, $this->option('search-type'), null, 'cli', $this->option('query-pages'));
        } catch (GscException|\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Run #{$run->id}: {$run->status}");
        foreach ($run->data_gaps ?? [] as $g) {
            $this->warn(" - [{$g['type']}] {$g['message']}");
        }

        return $run->hasUsableData() ? self::SUCCESS : self::FAILURE;
    }
}
