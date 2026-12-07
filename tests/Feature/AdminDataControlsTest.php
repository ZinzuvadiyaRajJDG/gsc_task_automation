<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\AnalysisRun;
use App\Models\GscFetchRun;
use App\Models\SeoOpportunity;
use App\Models\SeoTask;
use App\Models\TaskActivityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Administrator-only task deletion and the per-client "clear data" settings tool. */
class AdminDataControlsTest extends TestCase
{
    use RefreshDatabase;

    private function taskFor(SeoOpportunity $o, string $uid = 'TSK-00001'): SeoTask
    {
        $task = SeoTask::create([
            'task_uid' => $uid, 'client_id' => $o->client_id, 'analysis_run_id' => $o->analysis_run_id, 'seo_opportunity_id' => $o->id,
            'title' => 'Recover the page', 'type' => $o->type, 'priority' => 'high', 'canonical_key' => $o->dedupe_key, 'open_key' => $o->dedupe_key,
        ]);
        TaskActivityLog::create(['seo_task_id' => $task->id, 'event' => 'created', 'description' => 'created']);
        $o->update(['status' => 'task_created', 'generation_status' => 'generated']);

        return $task;
    }

    public function test_admin_can_delete_a_task_and_its_finding_returns_to_detected(): void
    {
        $o = $this->makeOpportunity();
        $task = $this->taskFor($o);

        $this->actingAs($this->admin())->delete(route('tasks.destroy', $task))
            ->assertRedirect(route('tasks.index'))->assertSessionHas('status');

        $this->assertModelMissing($task);
        $this->assertSame(0, TaskActivityLog::count(), 'activity cascades with the task');
        $o->refresh();
        $this->assertSame('detected', $o->status);
        $this->assertNull($o->generation_status);
        $this->assertTrue(ActivityLog::where('event', 'task.deleted')->exists());
    }

    public function test_members_cannot_delete_tasks_even_on_their_own_clients(): void
    {
        $o = $this->makeOpportunity();
        $task = $this->taskFor($o);
        $member = $this->member();
        $member->clients()->attach($o->client_id);

        $this->actingAs($member)->delete(route('tasks.destroy', $task))->assertForbidden();
        $this->assertModelExists($task);
        $this->actingAs($member)->get(route('tasks.show', $task))->assertOk()->assertDontSee('Delete task');
    }

    public function test_clearing_a_client_removes_its_tasks_opportunities_and_history_only(): void
    {
        $client = $this->client(['name' => 'Acme Ltd']);
        $other = $this->client();
        $this->snapshot($client, ['https://acme.test/a' => [[1, 10, 5.0], [2, 20, 4.0]]]);
        $this->taskFor($this->makeOpportunity($client));
        $keep = $this->taskFor($this->makeOpportunity($other), 'TSK-00002');

        $this->actingAs($this->admin())->delete(route('settings.client-data.destroy'), ['client_id' => $client->id, 'confirm_name' => 'Acme Ltd', 'include_history' => '1'])
            ->assertRedirect(route('settings.client-data', ['client' => $client->id]))->assertSessionHas('status');

        $this->assertSame(0, SeoTask::where('client_id', $client->id)->count());
        $this->assertSame(0, SeoOpportunity::where('client_id', $client->id)->count());
        $this->assertSame(0, AnalysisRun::where('client_id', $client->id)->count());
        $this->assertSame(0, GscFetchRun::where('client_id', $client->id)->count());
        $this->assertSame(0, \DB::table('gsc_page_data')->where('client_id', $client->id)->count());
        $this->assertModelExists($client);
        $this->assertModelExists($keep);
        $this->assertSame(1, SeoOpportunity::where('client_id', $other->id)->count());
        $this->assertTrue(ActivityLog::where('event', 'client.data_cleared')->where('client_id', $client->id)->exists());
    }

    public function test_clearing_without_history_keeps_analyses_and_search_console_data(): void
    {
        $client = $this->client(['name' => 'Beta Co']);
        $this->snapshot($client, ['https://beta.test/a' => [[1, 10, 5.0], [2, 20, 4.0]]]);
        $this->taskFor($this->makeOpportunity($client));

        $this->actingAs($this->admin())->delete(route('settings.client-data.destroy'), ['client_id' => $client->id, 'confirm_name' => 'Beta Co', 'include_history' => '0']);

        $this->assertSame(0, SeoTask::where('client_id', $client->id)->count());
        $this->assertSame(0, SeoOpportunity::where('client_id', $client->id)->count());
        $this->assertSame(1, AnalysisRun::where('client_id', $client->id)->count());
        $this->assertSame(1, GscFetchRun::where('client_id', $client->id)->count());
    }

    public function test_clear_requires_the_exact_client_name_and_no_running_analysis(): void
    {
        $client = $this->client(['name' => 'Gamma']);
        $o = $this->makeOpportunity($client);
        $admin = $this->admin();

        $this->actingAs($admin)->delete(route('settings.client-data.destroy'), ['client_id' => $client->id, 'confirm_name' => 'gamma'])
            ->assertSessionHasErrors('confirm_name');
        $this->assertModelExists($o);

        AnalysisRun::whereKey($o->analysis_run_id)->update(['active_key' => 'client-'.$client->id]);
        $this->actingAs($admin)->delete(route('settings.client-data.destroy'), ['client_id' => $client->id, 'confirm_name' => 'Gamma'])
            ->assertSessionHas('error');
        $this->assertModelExists($o);
    }

    public function test_clear_client_data_is_administrator_only(): void
    {
        $client = $this->client(['name' => 'Delta']);
        $o = $this->makeOpportunity($client);
        $member = $this->member();
        $member->clients()->attach($client->id);

        $this->actingAs($member)->get(route('settings.client-data'))->assertForbidden();
        $this->actingAs($member)->delete(route('settings.client-data.destroy'), ['client_id' => $client->id, 'confirm_name' => 'Delta'])->assertForbidden();
        $this->assertModelExists($o);

        $this->actingAs($this->admin())->get(route('settings.client-data', ['client' => $client->id]))->assertOk()->assertSee('Type <strong>Delta</strong> to confirm', false);
    }
}
