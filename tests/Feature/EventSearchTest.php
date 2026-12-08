<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Source;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EventSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Workspace $workspace;
    private Source $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->workspace = Workspace::create(['name' => 'Production', 'slug' => 'production', 'owner_id' => $this->user->id]);
        $this->source = Source::create(['workspace_id' => $this->workspace->id, 'name' => 'Stripe']);
    }

    private function eventWith(array $payload, array $overrides = [], ?Source $source = null): Event
    {
        return Event::create(array_merge([
            'source_id' => ($source ?? $this->source)->id,
            'headers'   => [],
            'payload'   => $payload,
            'raw_body'  => json_encode($payload),
        ], $overrides));
    }

    private function search(string $q, string $extra = '')
    {
        $url = route('workspaces.events.index', $this->workspace) . '?' . http_build_query(['q' => $q]) . $extra;

        return $this->actingAs($this->user)->get($url);
    }

    public function test_a_top_level_field_can_be_searched()
    {
        $match = $this->eventWith(['type' => 'invoice.paid']);
        $this->eventWith(['type' => 'invoice.failed']);

        $this->search('type=invoice.paid')
            ->assertInertia(fn (Assert $page) => $page
                ->has('events', 1)
                ->where('events.0.id', $match->id)
                ->where('filters.q', 'type=invoice.paid')
            );
    }

    public function test_dots_walk_into_nested_objects()
    {
        $match = $this->eventWith(['data' => ['object' => ['id' => 'cus_1', 'plan' => 'pro']]]);
        $this->eventWith(['data' => ['object' => ['id' => 'cus_2']]]);

        $this->search('data.object.id=cus_1')
            ->assertInertia(fn (Assert $page) => $page
                ->has('events', 1)
                ->where('events.0.id', $match->id)
            );
    }

    public function test_several_fields_must_all_match()
    {
        $match = $this->eventWith(['type' => 'invoice.paid', 'currency' => 'usd']);
        $this->eventWith(['type' => 'invoice.paid', 'currency' => 'eur']);
        $this->eventWith(['type' => 'invoice.failed', 'currency' => 'usd']);

        $this->search('type=invoice.paid currency=usd')
            ->assertInertia(fn (Assert $page) => $page
                ->has('events', 1)
                ->where('events.0.id', $match->id)
            );
    }

    public function test_a_number_matches_both_the_number_and_the_string()
    {
        $this->eventWith(['amount' => 100]);
        $this->eventWith(['amount' => '100']);
        $this->eventWith(['amount' => 200]);

        $this->search('amount=100')
            ->assertInertia(fn (Assert $page) => $page->has('events', 2));
    }

    public function test_a_quoted_value_only_matches_strings()
    {
        $this->eventWith(['amount' => 100]);
        $string = $this->eventWith(['amount' => '100']);

        $this->search('amount="100"')
            ->assertInertia(fn (Assert $page) => $page
                ->has('events', 1)
                ->where('events.0.id', $string->id)
            );
    }

    public function test_booleans_can_be_searched()
    {
        $match = $this->eventWith(['livemode' => true]);
        $this->eventWith(['livemode' => false]);

        $this->search('livemode=true')
            ->assertInertia(fn (Assert $page) => $page
                ->has('events', 1)
                ->where('events.0.id', $match->id)
            );
    }

    public function test_quotes_keep_spaces_in_a_value()
    {
        $match = $this->eventWith(['name' => 'John Smith']);
        $this->eventWith(['name' => 'John']);

        $this->search('name="John Smith"')
            ->assertInertia(fn (Assert $page) => $page
                ->has('events', 1)
                ->where('events.0.id', $match->id)
            );
    }

    public function test_a_raw_json_fragment_is_matched_by_containment()
    {
        $match = $this->eventWith(['data' => ['object' => ['id' => 'cus_1', 'status' => 'active']], 'extra' => 1]);
        $this->eventWith(['data' => ['object' => ['id' => 'cus_1', 'status' => 'canceled']]]);

        $this->search('{"data":{"object":{"status":"active"}}}')
            ->assertInertia(fn (Assert $page) => $page
                ->has('events', 1)
                ->where('events.0.id', $match->id)
            );
    }

    public function test_plain_text_matches_an_idempotency_key_exactly()
    {
        $match = $this->eventWith(['a' => 1], ['idempotency_key' => 'evt_123']);
        $this->eventWith(['a' => 2], ['idempotency_key' => 'evt_1234']);

        $this->search('evt_123')
            ->assertInertia(fn (Assert $page) => $page
                ->has('events', 1)
                ->where('events.0.id', $match->id)
            );
    }

    public function test_plain_text_matches_an_event_id()
    {
        $match = $this->eventWith(['a' => 1]);
        $this->eventWith(['a' => 2]);

        $this->search($match->id)
            ->assertInertia(fn (Assert $page) => $page
                ->has('events', 1)
                ->where('events.0.id', $match->id)
            );
    }

    public function test_a_search_without_matches_returns_an_empty_list()
    {
        $this->eventWith(['type' => 'invoice.paid']);

        $this->search('type=nothing.like.this')
            ->assertInertia(fn (Assert $page) => $page->has('events', 0));
    }

    public function test_search_never_leaves_the_workspace()
    {
        $this->eventWith(['type' => 'invoice.paid']);

        $other = User::factory()->create();
        $otherWorkspace = Workspace::create(['name' => 'Other', 'slug' => 'other', 'owner_id' => $other->id]);
        $otherSource = Source::create(['workspace_id' => $otherWorkspace->id, 'name' => 'Theirs']);
        $this->eventWith(['type' => 'invoice.paid'], [], $otherSource);

        $this->search('type=invoice.paid')
            ->assertInertia(fn (Assert $page) => $page->has('events', 1));
    }

    public function test_search_combines_with_the_status_filter()
    {
        $this->eventWith(['type' => 'invoice.paid'], ['status' => 'failed']);
        $this->eventWith(['type' => 'invoice.paid'], ['status' => 'pending']);

        $this->search('type=invoice.paid', '&status=failed')
            ->assertInertia(fn (Assert $page) => $page
                ->has('events', 1)
                ->where('events.0.status', 'failed')
            );
    }

    public function test_invalid_input_is_rejected_with_a_message()
    {
        $this->search('{oops')->assertSessionHasErrors('q');
        $this->search('{}')->assertSessionHasErrors('q');
        $this->search('type=invoice.paid nonsense')->assertSessionHasErrors('q');
        $this->search('=value')->assertSessionHasErrors('q');
        $this->search('a.=1')->assertSessionHasErrors('q');
    }

    public function test_too_many_fields_or_too_long_input_is_rejected()
    {
        $this->search('a=1 b=2 c=3 d=4 e=5 f=6')->assertSessionHasErrors('q');
        $this->search(Str::repeat('a', 501))->assertSessionHasErrors('q');
    }
}
