<?php

namespace Tests\Feature;

use App\Models\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_creates_a_client_with_normalised_host_and_team_assignment(): void
    {
        $m = $this->member();
        $this->actingAs($this->admin())->post('/clients', ['name' => 'Acme', 'website_url' => 'www.Acme.com', 'users' => [$m->id]])->assertRedirect();
        $c = Client::first();
        $this->assertSame('https://www.Acme.com', $c->website_url);
        $this->assertSame('acme.com', $c->website_host);
        $this->assertNull($c->gsc_property, 'property is never guessed from the URL');
        $this->assertTrue($c->isActive());
        $this->assertTrue($m->canAccessClient($c));
        $this->assertDatabaseHas('activity_logs', ['event' => 'client.created', 'client_id' => $c->id]);
    }

    public function test_invalid_and_duplicate_inputs_are_rejected(): void
    {
        $this->actingAs($this->admin());
        $this->post('/clients', ['name' => '', 'website_url' => ''])->assertSessionHasErrors(['name', 'website_url']);
        $this->post('/clients', ['name' => 'X', 'website_url' => 'not a url'])->assertSessionHasErrors('website_url');
        $this->post('/clients', ['name' => 'X', 'website_url' => 'ftp://acme.com'])->assertSessionHasErrors('website_url');
        $this->post('/clients', ['name' => 'X', 'website_url' => 'https://localhost'])->assertSessionHasErrors('website_url');

        $this->post('/clients', ['name' => 'Acme', 'website_url' => 'https://acme.com']);
        $this->post('/clients', ['name' => 'Acme', 'website_url' => 'https://other.com'])->assertSessionHasErrors('name');
        foreach (['http://acme.com/', 'https://www.acme.com/blog', 'ACME.com'] as $variant) {
            $this->post('/clients', ['name' => 'Another '.md5($variant), 'website_url' => $variant])->assertSessionHasErrors('website_url');
        }
        $this->assertSame(1, Client::count());
    }

    public function test_update_allows_keeping_own_name_and_host_but_not_taking_anothers(): void
    {
        $this->actingAs($this->admin());
        $a = $this->client(['name' => 'A', 'website_url' => 'https://a.example/', 'website_host' => 'a.example']);
        $b = $this->client(['name' => 'B', 'website_url' => 'https://b.example/', 'website_host' => 'b.example']);
        $this->put("/clients/{$a->id}", ['name' => 'A', 'website_url' => 'https://a.example/new'])->assertRedirect();
        $this->put("/clients/{$a->id}", ['name' => 'B', 'website_url' => 'https://a.example/'])->assertSessionHasErrors('name');
        $this->put("/clients/{$a->id}", ['name' => 'A2', 'website_url' => 'https://www.b.example/'])->assertSessionHasErrors('website_url');
        $this->assertSame('A', $a->fresh()->name);
    }

    public function test_deactivation_preserves_records_and_disables_automation(): void
    {
        $this->actingAs($this->admin());
        $c = $this->connectedClient(['automation_enabled' => true]);
        $this->patch("/clients/{$c->id}/status")->assertRedirect();
        $c->refresh();
        $this->assertFalse($c->isActive());
        $this->assertFalse($c->automation_enabled);
        $this->assertNotNull($c->gscConnection, 'connection record preserved');
        $this->patch("/clients/{$c->id}/automation")->assertSessionHas('error');
        $this->patch("/clients/{$c->id}/status");
        $this->assertTrue($c->fresh()->isActive());
        $this->patch("/clients/{$c->id}/automation");
        $this->assertTrue($c->fresh()->automation_enabled);
        $this->assertDatabaseHas('activity_logs', ['event' => 'client.deactivated', 'client_id' => $c->id]);
    }

    public function test_members_see_and_open_only_assigned_clients(): void
    {
        $m = $this->member();
        $mine = $this->client(['name' => 'Mine', 'website_host' => 'mine.example']);
        $other = $this->client(['name' => 'Theirs', 'website_host' => 'theirs.example']);
        $mine->users()->attach($m);

        $this->actingAs($m);
        $this->get('/clients')->assertSee('Mine')->assertDontSee('Theirs');
        $this->get("/clients/{$mine->id}")->assertOk();
        $this->get("/clients/{$other->id}")->assertForbidden();
        $this->get("/clients/{$other->id}/edit")->assertForbidden();
        $this->put("/clients/{$mine->id}", ['name' => 'Hack', 'website_url' => 'https://x.example'])->assertForbidden();
        $this->patch("/clients/{$mine->id}/status")->assertForbidden();
        $this->patch("/clients/{$mine->id}/automation")->assertForbidden();
        $this->post('/clients', ['name' => 'N', 'website_url' => 'https://n.example'])->assertForbidden();
        $this->get('/gsc?client='.$other->id)->assertOk()->assertDontSee('Theirs')->assertSee('Mine');
    }

    public function test_search_filters_and_sorting(): void
    {
        $this->actingAs($this->admin());
        $this->client(['name' => 'Alpha Co', 'website_url' => 'https://alpha.example', 'website_host' => 'alpha.example']);
        $b = $this->connectedClient(['name' => 'Beta Co', 'website_url' => 'https://beta.example', 'website_host' => 'beta.example', 'status' => 'inactive']);
        $this->get('/clients?search=alpha')->assertSee('Alpha Co')->assertDontSee('Beta Co');
        $this->get('/clients?status=inactive')->assertSee('Beta Co')->assertDontSee('Alpha Co');
        $this->get('/clients?connection=connected')->assertSee('Beta Co')->assertDontSee('Alpha Co');
        $this->get('/clients?connection=not_connected')->assertSee('Alpha Co')->assertDontSee('Beta Co');
        $this->get('/clients?automation=on')->assertDontSee('Alpha Co');
        $this->get('/clients?sort=name&dir=desc')->assertOk();
        $this->get('/clients?sort=;drop+table&dir=sideways')->assertOk();
        $this->get('/clients?search=zzzzz')->assertSee('No clients match these filters');
    }

    public function test_initial_client_seeder_is_idempotent_and_does_not_guess_the_property(): void
    {
        $this->seed(\Database\Seeders\InitialClientSeeder::class);
        $this->seed(\Database\Seeders\InitialClientSeeder::class);
        $c = Client::where('name', 'Do Better Inc.')->get();
        $this->assertCount(1, $c);
        $this->assertSame('dobetterinc.com', $c->first()->website_host);
        $this->assertNull($c->first()->gsc_property);
    }

    public function test_form_escapes_output(): void
    {
        $this->actingAs($this->admin());
        $c = $this->client(['name' => '<script>alert(1)</script>', 'website_host' => 'xss.example']);
        $this->get('/clients')->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
    }
}
