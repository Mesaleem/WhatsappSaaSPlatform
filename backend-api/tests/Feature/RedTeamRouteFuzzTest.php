<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\User;
use Database\Seeders\Phase1FoundationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 2026-12-02 red-team sweep (owner request: "red team test for every plan, each module, create to update and
 * delete"). Every API route is called by every kind of caller — each plan's client admin, an agent and the Super
 * Admin — with an empty body, with junk of the wrong type and with oversized text, against ids that do not exist.
 *
 * Nothing may answer with a server error: a 5xx is a crash a user (or an attacker) can trigger at will. The
 * outside world is faked (HTTP, mail, queues), so no message leaves the machine.
 *
 * @group redteam
 */
class RedTeamRouteFuzzTest extends TestCase
{
    use RefreshDatabase;

    /** Routes that are not ours to fuzz (framework / third-party callbacks) or end the caller's own session. */
    private const SKIP = [
        '#^api/auth/logout#',
        '#^api/webhooks/#',
        '#^api/v1/#',              // Developer API: API-key auth, fuzzed by its own tests
        '#^api/oauth/.*/callback#',
        '#^api/broadcasting/#',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(Phase1FoundationSeeder::class);
        Http::fake(fn () => Http::response(['success' => true, 'id' => 'fake', 'data' => []], 200));
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Bus::fake();
    }

    private function superAdmin(): User
    {
        $u = User::factory()->create(['account_id' => null, 'is_active' => true]);
        $u->assignRole('super_admin');

        return $u;
    }

    private function clientOnPlan(User $by, string $plan): Account
    {
        $id = $this->as($by)->postJson('/api/admin/accounts', [
            'company_name' => "Fuzz {$plan}", 'admin_name' => 'Owner', 'admin_email' => "{$plan}-".Str::random(6).'@fuzz.test',
            'admin_password' => 'secret-pass', 'primary_phone' => '9800000000', 'admin_phone' => '9800000001',
            'module_assignment' => 'both', 'plan_key' => $plan, 'payment_method' => 'cash',
        ])->assertCreated()->json('id');

        return Account::findOrFail($id);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u);
    }

    /** @return list<array{0: string, 1: string}> method, uri with every {param} filled */
    private function routes(): array
    {
        $out = [];
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/')) {
                continue;
            }
            foreach (self::SKIP as $re) {
                if (preg_match($re, $uri)) {
                    continue 2;
                }
            }
            $filled = preg_replace('/\{[^}]+\}/', '987654', $uri);
            foreach ($route->methods() as $method) {
                if ($method === 'HEAD') {
                    continue;
                }
                $out[] = [$method, '/'.$filled];
            }
        }

        return $out;
    }

    /** The junk bodies every write route gets. */
    private function payloads(): array
    {
        $long = str_repeat('Ω', 70000);

        return [
            'empty' => [],
            'wrong types' => [
                'name' => ['x'], 'title' => ['x'], 'email' => 123, 'phone' => ['a' => 1], 'phone_number' => ['x'],
                'status' => ['active'], 'id' => 'abc', 'ids' => 'not-an-array', 'account_id' => 'x', 'page' => ['1'],
                'per_page' => -5, 'amount' => 'NaN', 'date' => ['2026'], 'from' => 'not-a-date', 'permissions' => 'all',
                'items' => [[['deep']]], 'message' => ['x'], 'body' => 12.5, 'file' => 'not-a-file', 'search' => ['x'],
            ],
            'oversized' => [
                'name' => $long, 'title' => $long, 'message' => $long, 'description' => $long, 'search' => $long,
                'notes' => $long, 'label' => $long, 'email' => $long.'@x.test', 'phone_number' => $long,
            ],
        ];
    }

    private function sweep(User $user, string $who): array
    {
        $crashes = [];
        foreach ($this->routes() as [$method, $uri]) {
            $bodies = in_array($method, ['GET', 'DELETE'], true) ? ['empty' => []] : $this->payloads();
            foreach ($bodies as $label => $body) {
                $this->as($user);
                try {
                    $res = match ($method) {
                        'GET' => $this->getJson($uri.'?page=-1&per_page=abc&search[]=x&from=bad'),
                        'DELETE' => $this->deleteJson($uri),
                        default => $this->json($method, $uri, $body),
                    };
                    $status = $res->status();
                } catch (\Throwable $e) {
                    $status = 'exception '.class_basename($e).': '.Str::limit($e->getMessage(), 120);
                }
                if (! is_int($status) || $status >= 500) {
                    $crashes[] = "{$who} {$method} {$uri} [{$label}] → {$status}".(is_int($status) ? ' '.Str::limit((string) ($res->json('message') ?? ''), 140) : '');
                }
            }
        }

        return $crashes;
    }

    public function test_no_route_crashes_for_any_plan_or_role(): void
    {
        $super = $this->superAdmin();
        $callers = ['super_admin' => $super];
        foreach (['starter', 'education', 'meta_ads_crm'] as $plan) {
            $account = $this->clientOnPlan($super, $plan);
            $callers[$plan] = User::where('account_id', $account->id)->orderBy('id')->firstOrFail();
        }
        $agentAccount = Account::factory()->create(['account_type' => 'agent', 'company_name' => 'Fuzz agent']);
        \App\Models\Subscription::factory()->for($agentAccount)->create(['engine_type' => 'qr']);
        $agent = User::factory()->create(['account_id' => $agentAccount->id, 'is_active' => true]);
        $agent->assignRole(['admin', 'agent']);
        $callers['agent'] = $agent;

        $crashes = [];
        foreach ($callers as $who => $user) {
            $crashes = [...$crashes, ...$this->sweep($user, $who)];
        }

        $this->assertSame([], $crashes, count($crashes)." crash(es):\n".implode("\n", array_slice($crashes, 0, 80)));
    }
}
