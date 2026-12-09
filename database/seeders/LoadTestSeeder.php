<?php

namespace Database\Seeders;

use App\Models\Destination;
use App\Models\Source;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Two signed sources for load testing: one without destinations (measures ingestion
 * alone) and one that delivers to the local "sink" container (measures the whole
 * pipeline). Safe to run more than once.
 */
class LoadTestSeeder extends Seeder
{
    public const SECRET = 'loadtest-secret-123';

    public function run(): void
    {
        $user = User::firstOrCreate(
            ['email' => 'loadtest@example.com'],
            ['name' => 'Load test', 'password' => Hash::make(Str::random(40))]
        );

        $workspace = Workspace::firstOrCreate(
            ['slug' => 'load-test'],
            ['name' => 'Load test', 'owner_id' => $user->id]
        );

        $signing = ['signing_secret' => self::SECRET, 'signature_header' => 'X-Hub-Signature-256'];

        $ingestOnly = Source::firstOrCreate(
            ['workspace_id' => $workspace->id, 'name' => 'Ingest only'],
            $signing
        );

        $withDelivery = Source::firstOrCreate(
            ['workspace_id' => $workspace->id, 'name' => 'With delivery'],
            $signing
        );

        Destination::firstOrCreate(
            ['source_id' => $withDelivery->id, 'name' => 'Sink'],
            ['target_url' => 'http://sink/', 'max_retries' => 0]
        );

        $this->command->info('Ingest only    : ' . $ingestOnly->id);
        $this->command->info('With delivery  : ' . $withDelivery->id);
        $this->command->info('Signing secret : ' . self::SECRET);
    }
}
