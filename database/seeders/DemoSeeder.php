<?php

namespace Database\Seeders;

use App\Models\Destination;
use App\Models\Source;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $user = User::firstOrCreate(
            ['email' => 'demo@example.com'],
            ['name' => 'Demo User', 'password' => Hash::make('password')]
        );

        $workspace = Workspace::firstOrCreate(
            ['slug' => 'production'],
            ['name' => 'Production', 'owner_id' => $user->id]
        );
        $workspace->members()->syncWithoutDetaching([$user->id => ['role' => 'owner']]);

        $source = Source::firstOrCreate(
            ['workspace_id' => $workspace->id, 'name' => 'Test'],
            ['signing_secret' => 'topsecret', 'signature_header' => 'X-Hub-Signature-256']
        );

        Destination::firstOrCreate(
            ['source_id' => $source->id, 'name' => 'Echo'],
            ['target_url' => 'https://httpbin.org/post']
        );

        $this->command->info("Source ID:  {$source->id}");
        $this->command->info("Ingest URL: {$source->ingestUrl()}");
    }
}
