<?php

namespace App\Http\Controllers;

use App\Models\AutomationCycle;
use App\Models\Client;
use App\Services\Automation\AutomationEngine;
use App\Services\Automation\WeeklyWindowSelector;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/** Step 32: Automation Settings (administrators only; the route group enforces it). */
class AutomationController extends Controller
{
    public function __construct(private AutomationEngine $engine) {}

    public function show(Request $request)
    {
        $s = $this->engine->settings();
        $next = $this->engine->nextSlot($s);
        $cycles = AutomationCycle::query()->with(['client:id,name', 'analysisRun:id,status'])->latest('id')->paginate(10)->withQueryString();
        $clients = Client::query()->with('gscConnection')->where('status', Client::STATUS_ACTIVE)->orderBy('name')->get();
        $latest = AutomationCycle::query()->whereIn('client_id', $clients->pluck('id'))->latest('id')->get()->unique('client_id')->keyBy('client_id');

        return view('settings.automation', [
            's' => $s, 'health' => $this->engine->health($s), 'next' => $next, 'nextPeriods' => WeeklyWindowSelector::periodsFor($next, $s->comparison_method),
            'cycles' => $cycles, 'clients' => $clients, 'latest' => $latest, 'timezones' => DateTimeZone::listIdentifiers(),
            'cronCommand' => '/usr/local/bin/php '.base_path('artisan').' schedule:run >> /dev/null 2>&1',
            'interval' => (int) config('automation.cron_interval_minutes'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'enabled' => ['required', 'boolean'],
            'run_day' => ['required', Rule::in(config('automation.days'))],
            'run_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'timezone' => ['required', Rule::in(DateTimeZone::listIdentifiers())],
            'comparison_method' => ['required', Rule::in(array_keys(config('automation.methods')))],
            'task_cap' => ['required', 'integer', 'between:1,'.config('analysis.hard_task_cap')],
            'retry_enabled' => ['required', 'boolean'],
            'retry_attempts' => ['required', 'integer', 'between:1,3'],
            'retry_interval_minutes' => ['required', 'integer', 'between:5,1440'],
        ], ['run_time.regex' => 'Enter the time as HH:MM (24-hour).']);
        $d['enabled'] = (bool) $d['enabled'];
        $d['retry_enabled'] = (bool) $d['retry_enabled'];

        $this->engine->saveSettings($d, $request->user());

        return back()->with('status', 'Automation settings saved.'.($d['enabled'] ? ' The next run is '.$this->engine->nextSlot($this->engine->settings())->format('D j M Y H:i T').'.' : ' Automation is switched off.'));
    }

    public function runNow(Request $request): RedirectResponse
    {
        $r = $this->engine->runNow($request->user());
        $p = $r['periods'];
        $msg = "Run Now: {$r['created']} new cycle(s) for {$p->currentStart} – {$p->currentEnd} vs {$p->previousStart} – {$p->previousEnd}".($r['existing'] ? "; {$r['existing']} already existed (never duplicated)" : '').". {$r['worked']} cycle(s) worked on in this request; anything unfinished continues on the next scheduler tick, so it needs the cron job (see below).";

        return back()->with('status', $msg);
    }

    public function testScheduler(Request $request): RedirectResponse
    {
        $this->engine->tick('test', false);

        return back()->with('status', 'Test trigger executed: the tick code ran and recorded a "test" heartbeat at '.now()->format('H:i:s').'. This does NOT prove cron is configured; health below only turns Healthy from real cron heartbeats.');
    }

    public function retry(Request $request, AutomationCycle $cycle): RedirectResponse
    {
        try {
            $c = $this->engine->retryCycle($cycle, $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with($c->status === 'failed' ? 'error' : 'status', "Cycle #{$c->id}: {$c->label()}".($c->reason ? ' — '.$c->reason : '.'));
    }
}
