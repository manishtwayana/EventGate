<?php

namespace Tests\Feature;

use App\Models\Destination;
use App\Models\Event;
use App\Models\Source;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SourceManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->workspace = Workspace::create(['name' => 'Production', 'slug' => 'production', 'owner_id' => $this->user->id]);
    }

    private function validData(array $overrides = []): array
    {
        return array_merge([
            'name'             => 'Stripe production',
            'signature_header' => 'X-Hub-Signature-256',
            'signing_secret'   => 'whsec_12345678',
            'is_active'        => true,
        ], $overrides);
    }

    private function makeSource(array $overrides = []): Source
    {
        return Source::create(array_merge([
            'workspace_id'     => $this->workspace->id,
            'name'             => 'Stripe',
            'signature_header' => 'X-Hub-Signature-256',
            'signing_secret'   => 'original-secret',
        ], $overrides));
    }

    private function update(Source $source, array $data)
    {
        return $this->actingAs($this->user)
            ->put(route('workspaces.sources.update', [$this->workspace, $source]), $data);
    }

    public function test_guests_are_redirected_to_the_login_page()
    {
        $this->get(route('workspaces.sources.index', $this->workspace))->assertRedirect(route('login'));
        $this->get('/sources')->assertRedirect(route('login'));
    }

    public function test_opening_a_workspace_remembers_it_for_the_sources_shortcut()
    {
        $second = Workspace::create(['name' => 'Staging', 'slug' => 'staging', 'owner_id' => $this->user->id]);

        $this->actingAs($this->user)
            ->get(route('workspaces.events.index', $second))
            ->assertSessionHas('current_workspace', $second->id);

        $this->actingAs($this->user)
            ->withSession(['current_workspace' => $second->id])
            ->get('/sources')
            ->assertRedirect(route('workspaces.sources.index', $second));
    }

    public function test_the_shortcut_falls_back_to_the_first_workspace_when_the_remembered_one_is_gone()
    {
        $this->actingAs($this->user)
            ->withSession(['current_workspace' => 999999])
            ->get('/sources')
            ->assertRedirect(route('workspaces.sources.index', $this->workspace));
    }

    public function test_the_list_shows_ingest_urls_but_never_secrets()
    {
        $source = $this->makeSource();

        $this->actingAs($this->user)
            ->get(route('workspaces.sources.index', $this->workspace))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sources/index')
                ->has('sources', 1)
                ->where('sources.0.has_secret', true)
                ->where('sources.0.ingest_url', url('/api/v1/ingest/' . $source->id))
                ->missing('sources.0.signing_secret')
            );
    }

    public function test_a_source_can_be_created_and_its_secret_is_encrypted_at_rest()
    {
        $response = $this->actingAs($this->user)
            ->post(route('workspaces.sources.store', $this->workspace), $this->validData());

        $source = Source::sole();
        $response->assertRedirect(route('workspaces.sources.show', [$this->workspace, $source]));

        $this->assertSame($this->workspace->id, $source->workspace_id);
        $this->assertSame('whsec_12345678', $source->signing_secret);
        $this->assertStringNotContainsString(
            'whsec_12345678',
            DB::table('sources')->value('signing_secret'),
        );
    }

    public function test_a_source_without_a_secret_is_unsigned()
    {
        $this->actingAs($this->user)
            ->post(route('workspaces.sources.store', $this->workspace), $this->validData([
                'signing_secret'   => null,
                'signature_header' => null,
            ]))
            ->assertRedirect();

        $source = Source::sole();
        $this->assertFalse($source->hasSigningSecret());
        $this->assertNull($source->signature_header);
    }

    public function test_creating_a_source_validates_its_input()
    {
        $post = fn (array $data) => $this->actingAs($this->user)
            ->post(route('workspaces.sources.store', $this->workspace), $this->validData($data));

        $post(['name' => ''])->assertSessionHasErrors('name');
        $post(['signature_header' => 'Bad Header!'])->assertSessionHasErrors('signature_header');
        $post(['signing_secret' => 'short'])->assertSessionHasErrors('signing_secret');
        $post(['is_active' => null])->assertSessionHasErrors('is_active');
        // a secret is useless without the header that carries the signature
        $post(['signature_header' => null])->assertSessionHasErrors('signature_header');

        $this->assertSame(0, Source::count());
    }

    public function test_the_detail_page_never_exposes_secrets_or_header_values()
    {
        $source = $this->makeSource();
        Destination::create([
            'source_id'      => $source->id,
            'name'           => 'Billing',
            'target_url'     => 'https://8.8.8.8/hook',
            'custom_headers' => ['X-Token' => 'super-secret-token'],
        ]);

        $response = $this->actingAs($this->user)
            ->get(route('workspaces.sources.show', [$this->workspace, $source]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sources/show')
                ->where('source.has_secret', true)
                ->where('source.signature_header', 'X-Hub-Signature-256')
                ->missing('source.signing_secret')
                ->has('destinations', 1)
                ->where('destinations.0.header_names', ['X-Token'])
                ->missing('destinations.0.custom_headers')
            );

        $this->assertStringNotContainsString('super-secret-token', $response->getContent());
        $this->assertStringNotContainsString('original-secret', $response->getContent());
    }

    public function test_settings_can_be_updated_and_a_blank_secret_keeps_the_current_one()
    {
        $source = $this->makeSource();

        $this->update($source, $this->validData([
            'name'           => 'Renamed',
            'is_active'      => false,
            'signing_secret' => '',
        ]))->assertRedirect();

        $source->refresh();
        $this->assertSame('Renamed', $source->name);
        $this->assertFalse($source->is_active);
        $this->assertSame('original-secret', $source->signing_secret);
    }

    public function test_a_new_secret_replaces_the_old_one()
    {
        $source = $this->makeSource();

        $this->update($source, $this->validData(['signing_secret' => 'a-brand-new-secret']));

        $this->assertSame('a-brand-new-secret', $source->fresh()->signing_secret);
    }

    public function test_the_secret_can_be_removed()
    {
        $source = $this->makeSource();

        $this->update($source, $this->validData(['signing_secret' => null, 'clear_secret' => true]))
            ->assertRedirect();

        $this->assertFalse($source->fresh()->hasSigningSecret());
    }

    public function test_the_signature_header_cannot_be_removed_while_a_secret_is_set()
    {
        $source = $this->makeSource();

        $this->update($source, $this->validData(['signature_header' => null, 'signing_secret' => null]))
            ->assertSessionHasErrors('signature_header');

        $this->assertSame('X-Hub-Signature-256', $source->fresh()->signature_header);
    }

    public function test_changes_apply_to_the_ingest_endpoint_immediately()
    {
        $source = $this->makeSource();
        Cache::put("source:{$source->id}", ['stale' => true], 60);

        $this->update($source, $this->validData(['is_active' => false]));

        $this->assertFalse(Cache::has("source:{$source->id}"));
    }

    public function test_deleting_a_source_needs_its_name_and_removes_its_events()
    {
        $source = $this->makeSource();
        Event::create(['source_id' => $source->id, 'headers' => [], 'payload' => ['a' => 1], 'raw_body' => '{"a":1}']);

        $delete = fn (?string $confirm) => $this->actingAs($this->user)
            ->delete(route('workspaces.sources.destroy', [$this->workspace, $source]), ['confirm' => $confirm]);

        $delete('wrong name')->assertSessionHasErrors('confirm');
        $this->assertSame(1, Source::count());

        $delete($source->name)->assertRedirect(route('workspaces.sources.index', $this->workspace));
        $this->assertSame(0, Source::count());
        $this->assertSame(0, Event::count());
    }

    public function test_the_ingest_url_stops_working_after_the_source_is_deleted()
    {
        $source = $this->makeSource(['signing_secret' => null, 'signature_header' => null]);
        $url = '/api/v1/ingest/' . $source->id;

        $this->postJson($url, ['a' => 1])->assertStatus(202);

        $this->actingAs($this->user)
            ->delete(route('workspaces.sources.destroy', [$this->workspace, $source]), ['confirm' => $source->name]);

        $this->postJson($url, ['a' => 1])->assertNotFound();
    }

    public function test_non_members_get_a_404_everywhere()
    {
        $source = $this->makeSource();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->get(route('workspaces.sources.index', $this->workspace))->assertNotFound();
        $this->actingAs($stranger)->get(route('workspaces.sources.create', $this->workspace))->assertNotFound();
        $this->actingAs($stranger)->post(route('workspaces.sources.store', $this->workspace), $this->validData())->assertNotFound();
        $this->actingAs($stranger)->get(route('workspaces.sources.show', [$this->workspace, $source]))->assertNotFound();
        $this->actingAs($stranger)->put(route('workspaces.sources.update', [$this->workspace, $source]), $this->validData())->assertNotFound();
        $this->actingAs($stranger)->delete(route('workspaces.sources.destroy', [$this->workspace, $source]), ['confirm' => $source->name])->assertNotFound();

        $this->assertSame(1, Source::count());
    }

    public function test_a_source_of_another_workspace_is_not_reachable_through_mine()
    {
        $other = User::factory()->create();
        $otherWorkspace = Workspace::create(['name' => 'Other', 'slug' => 'other', 'owner_id' => $other->id]);
        $foreign = Source::create(['workspace_id' => $otherWorkspace->id, 'name' => 'Theirs']);

        $this->actingAs($this->user)
            ->get(route('workspaces.sources.show', [$this->workspace, $foreign]))
            ->assertNotFound();
        $this->update($foreign, $this->validData())->assertNotFound();
    }

    public function test_a_malformed_source_id_is_a_404_not_a_server_error()
    {
        $this->actingAs($this->user)
            ->get("/workspaces/{$this->workspace->id}/sources/not-a-uuid")
            ->assertNotFound();
    }

    public function test_an_unknown_source_id_is_a_404()
    {
        $this->actingAs($this->user)
            ->get(route('workspaces.sources.show', [$this->workspace, (string) Str::uuid()]))
            ->assertNotFound();
    }
}
