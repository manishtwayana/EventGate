<?php

namespace Database\Seeders;

use App\Models\DeliveryAttempt;
use App\Models\Destination;
use App\Models\Event;
use App\Models\Source;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Realistic demo data for screenshots and demos: three sources, about 65 events spread over
 * three days, with delivered, retried, failed and retrying outcomes and their delivery attempts.
 *
 * It writes straight to the database (nothing is queued or sent), and creates no "pending"
 * events, because the sweeper would pick those up and try to deliver them.
 *
 *   docker compose exec app php artisan db:seed --class=ShowcaseSeeder
 *
 * Log in as demo@example.com / password. Safe to run twice: it skips a seeded workspace.
 */
class ShowcaseSeeder extends Seeder
{
    public function run(): void
    {
        mt_srand(2026);   // the same story every time

        $user = User::firstOrCreate(
            ['email' => 'demo@example.com'],
            ['name' => 'Demo User', 'password' => Hash::make('password')]
        );

        $workspace = Workspace::firstOrCreate(
            ['slug' => 'acme-production'],
            ['name' => 'Acme Production', 'owner_id' => $user->id]
        );
        $workspace->members()->syncWithoutDetaching([$user->id => ['role' => 'owner']]);

        if (Event::whereIn('source_id', $workspace->sources()->select('id'))->exists()) {
            $this->command->info('Acme Production already has events, nothing to do.');

            return;
        }

        $stripe = $this->source($workspace, 'Stripe production', [
            ['Billing service', 'https://billing.acme.example/webhooks/stripe'],
            ['Analytics pipeline', 'https://analytics.acme.example/ingest'],
        ]);
        $github = $this->source($workspace, 'GitHub', [
            ['CI trigger', 'https://ci.acme.example/hooks/github'],
        ]);
        $shopify = $this->source($workspace, 'Shopify store', [
            ['Fulfilment service', 'https://fulfilment.acme.example/shopify/orders'],
        ]);

        // chronological order, so event IDs (ULIDs) rise with the received time
        $plans = [];
        foreach ([[$stripe, 28], [$github, 22], [$shopify, 16]] as [$source, $count]) {
            for ($i = 0; $i < $count; $i++) {
                $plans[] = ['source' => $source, 'minutesAgo' => mt_rand(2, 3 * 24 * 60)];
            }
        }
        usort($plans, fn ($a, $b) => $b['minutesAgo'] <=> $a['minutesAgo']);

        foreach ($plans as $plan) {
            $this->createEvent($plan['source'], now()->subMinutes($plan['minutesAgo']));
        }

        $this->command->info('Seeded ' . count($plans) . ' events in "Acme Production".');
        $this->command->info('Log in as demo@example.com / password.');
    }

    /** @param list<array{0: string, 1: string}> $destinations */
    private function source(Workspace $workspace, string $name, array $destinations): Source
    {
        $source = Source::firstOrCreate(
            ['workspace_id' => $workspace->id, 'name' => $name],
            ['signing_secret' => Str::random(32), 'signature_header' => 'X-Hub-Signature-256']
        );

        foreach ($destinations as [$destinationName, $url]) {
            Destination::firstOrCreate(
                ['source_id' => $source->id, 'name' => $destinationName],
                ['target_url' => $url, 'max_retries' => 5]
            );
        }

        return $source;
    }

    private function createEvent(Source $source, CarbonInterface $receivedAt): void
    {
        [$payload, $headers, $idempotencyKey] = $this->content($source);

        $outcome = $this->outcome();

        $event = Event::create([
            'source_id'       => $source->id,
            'idempotency_key' => $idempotencyKey,
            'headers'         => $headers,
            'payload'         => $payload,
            'raw_body'        => json_encode($payload),
            'status'          => $outcome['status'],
            'received_at'     => $receivedAt,
        ]);

        foreach ($source->destinations()->orderBy('name')->get() as $index => $destination) {
            // only the first destination suffers the outcome; the others answer straight away
            $steps = $index === 0 ? $outcome['steps'] : [[200, null, 'ok']];

            foreach ($steps as $number => [$status, $error, $body]) {
                DeliveryAttempt::create([
                    'event_id'             => $event->id,
                    'destination_id'       => $destination->id,
                    'attempt_number'       => $number + 1,
                    'response_status_code' => $status,
                    'response_body'        => $body,
                    'error_message'        => $error,
                    'latency_ms'           => $status === null ? 10000 + mt_rand(0, 30) : mt_rand(35, 420),
                    'attempted_at'         => $receivedAt->copy()->addSeconds($this->delay($number)),
                ]);
            }
        }
    }

    /** Seconds after arrival for attempt 1, 2, 3...: the backoff schedule plus a little jitter. */
    private function delay(int $number): int
    {
        return [1, 12, 75, 380, 1900, 7300][$number] + mt_rand(0, 4);
    }

    /** @return array{status: string, steps: list<array{0: ?int, 1: ?string, 2: ?string}>} */
    private function outcome(): array
    {
        $ok = [200, null, '{"received":true}'];
        $serverError = [500, null, 'Internal Server Error'];
        $unavailable = [503, null, '<html><body><h1>503 Service Unavailable</h1></body></html>'];
        $timeout = [null, 'cURL error 28: Operation timed out after 10001 milliseconds', null];

        $roll = mt_rand(1, 100);

        return match (true) {
            $roll <= 72 => ['status' => 'delivered', 'steps' => [$ok]],
            $roll <= 82 => ['status' => 'delivered', 'steps' => [$serverError, $ok]],
            $roll <= 90 => ['status' => 'failed',    'steps' => [$unavailable, $timeout, $serverError, $unavailable, $timeout, $serverError]],
            $roll <= 94 => ['status' => 'failed',    'steps' => [[404, null, '{"error":"unknown endpoint"}']]],
            default     => ['status' => 'retrying',  'steps' => [$serverError, $timeout]],
        };
    }

    /** @return array{0: array, 1: array, 2: string} payload, headers, idempotency key */
    private function content(Source $source): array
    {
        $signature = 'sha256=' . hash('sha256', Str::random(16));
        $json = ['content-type' => ['application/json'], 'x-hub-signature-256' => [$signature]];

        return match (true) {
            str_starts_with($source->name, 'Stripe') => $this->stripe($json),
            $source->name === 'GitHub'               => $this->github($json),
            default                                  => $this->shopify($json),
        };
    }

    private function stripe(array $headers): array
    {
        $id = 'evt_' . Str::lower(Str::random(14));
        $customer = 'cus_' . Str::random(10);
        $amount = [900, 2900, 4900, 9900, 19900][mt_rand(0, 4)];

        $type = ['invoice.paid', 'invoice.paid', 'invoice.payment_failed', 'customer.subscription.created', 'charge.refunded', 'customer.subscription.deleted'][mt_rand(0, 5)];

        $payload = [
            'id'       => $id,
            'type'     => $type,
            'livemode' => true,
            'data'     => ['object' => [
                'id'       => (str_starts_with($type, 'invoice') ? 'in_' : (str_starts_with($type, 'charge') ? 'ch_' : 'sub_')) . Str::random(12),
                'customer' => $customer,
                'amount'   => $amount,
                'currency' => 'usd',
                'status'   => $type === 'invoice.payment_failed' ? 'open' : 'paid',
            ]],
        ];

        return [$payload, $headers + ['user-agent' => ['Stripe/1.0 (+https://stripe.com/docs/webhooks)']], $id];
    }

    private function github(array $headers): array
    {
        $delivery = (string) Str::uuid();
        $repo = ['acme/api', 'acme/web', 'acme/infrastructure'][mt_rand(0, 2)];
        $event = ['push', 'push', 'pull_request', 'issues'][mt_rand(0, 3)];

        $payload = match ($event) {
            'push' => [
                'event'      => 'push',
                'ref'        => 'refs/heads/' . ['main', 'main', 'develop', 'fix/login-redirect'][mt_rand(0, 3)],
                'repository' => ['full_name' => $repo],
                'pusher'     => ['name' => ['maria', 'tomasz', 'priya'][mt_rand(0, 2)]],
                'commits'    => mt_rand(1, 6),
            ],
            'pull_request' => [
                'event'        => 'pull_request',
                'action'       => ['opened', 'closed', 'synchronize'][mt_rand(0, 2)],
                'number'       => mt_rand(100, 480),
                'repository'   => ['full_name' => $repo],
                'pull_request' => ['title' => ['Add retry budget to deliveries', 'Fix signature header casing', 'Bump dependencies'][mt_rand(0, 2)]],
            ],
            default => [
                'event'      => 'issues',
                'action'     => ['opened', 'labeled', 'closed'][mt_rand(0, 2)],
                'repository' => ['full_name' => $repo],
                'issue'      => ['number' => mt_rand(1, 90), 'title' => 'Webhook shows as pending after restart'],
            ],
        };

        return [$payload, $headers + ['x-github-event' => [$event], 'user-agent' => ['GitHub-Hookshot/2f1c4a8']], $delivery];
    }

    private function shopify(array $headers): array
    {
        $topic = ['orders/create', 'orders/create', 'orders/paid', 'products/update', 'refunds/create'][mt_rand(0, 4)];
        $webhookId = (string) Str::uuid();

        $payload = [
            'type'  => $topic,
            'id'    => mt_rand(4_000_000_000, 4_999_999_999),
            'email' => ['alex@example.com', 'sam@example.org', 'jo@example.net'][mt_rand(0, 2)],
            'total_price' => number_format(mt_rand(1500, 38000) / 100, 2, '.', ''),
            'currency'    => 'EUR',
            'line_items'  => mt_rand(1, 4),
        ];

        return [$payload, $headers + ['x-shopify-topic' => [$topic], 'user-agent' => ['Shopify-Captain-Hook']], $webhookId];
    }
}
