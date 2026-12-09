<?php

namespace Tests\Feature;

use App\Models\Source;
use App\Models\User;
use App\Models\Workspace;
use App\Support\SsrfGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\TestCase;

class GatewayConfigTest extends TestCase
{
    use RefreshDatabase;

    public function test_private_destinations_are_blocked_by_default()
    {
        $this->expectException(InvalidArgumentException::class);

        SsrfGuard::assertSafe('http://10.0.0.5/hook');
    }

    public function test_private_destinations_can_be_allowed_by_configuration()
    {
        config(['gateway.allow_private_destinations' => true]);

        SsrfGuard::assertSafe('http://10.0.0.5/hook');
        SsrfGuard::assertSafe('http://127.0.0.1/hook');

        $this->addToAssertionCount(1);
    }

    public function test_the_scheme_is_still_checked_when_private_destinations_are_allowed()
    {
        config(['gateway.allow_private_destinations' => true]);

        $this->expectException(InvalidArgumentException::class);

        SsrfGuard::assertSafe('ftp://10.0.0.5/hook');
    }

    public function test_the_ingest_rate_limit_is_configurable()
    {
        Queue::fake();
        config(['gateway.ingest_rate_limit_per_minute' => 2]);

        $owner = User::factory()->create();
        $workspace = Workspace::create(['name' => 'Production', 'slug' => 'production', 'owner_id' => $owner->id]);
        $source = Source::create(['workspace_id' => $workspace->id, 'name' => 'Stripe']);
        $url = '/api/v1/ingest/' . $source->id;

        $this->postJson($url, ['n' => 1])->assertStatus(202);
        $this->postJson($url, ['n' => 2])->assertStatus(202);
        $this->postJson($url, ['n' => 3])->assertStatus(429);
    }
}
