<?php

namespace Tests\Feature\Sales;

use App\Jobs\NotifyOwner;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsappChannel;
use App\Services\WhatsApp\EvolutionAdmin;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Mockery;
use Tests\TestCase;

/**
 * wa:watchdog and a salesperson's own WhatsApp line (DishNet, 29 Nov 2026: Mecklyne's line had been "missing" from
 * Evolution since Thursday and nobody was told). Evolution is mocked; names and numbers are test values.
 */
class LineWatchdogTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string,string> */
    private array $states = [];

    /** @var list<string> */
    private array $created = [];

    protected function tearDown(): void
    {
        \Illuminate\Support\Carbon::setTestNow();
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    public function test_a_salespersons_line_that_is_gone_is_created_again_and_reported_once(): void
    {
        Bus::fake([NotifyOwner::class]);
        $t = Tenant::factory()->create(['whatsapp_driver' => 'evolution', 'settings' => ['vertical' => 'isp', 'owner_alert_phone' => '211900000100']]);
        $t->whatsapp_instance = 'main_' . $t->id;
        $t->save();
        app(TenantContext::class)->set($t->id);
        $mk = User::create(['tenant_id' => $t->id, 'name' => 'Mecklyne', 'role' => 'sales', 'phone' => '211921443003', 'email' => 'm' . $t->id . '@t.test', 'password' => 'secret']);
        $line = 'line_' . $t->id;
        $c = WhatsappChannel::create(['tenant_id' => $t->id, 'instance' => $line, 'number' => '211921443003', 'driver' => 'evolution', 'is_primary' => false, 'active' => true]);
        $c->owner_user_id = $mk->id;
        $c->save();
        $quiet = WhatsappChannel::create(['tenant_id' => $t->id, 'instance' => 'quiet_' . $t->id, 'number' => '211921443004', 'driver' => 'evolution', 'is_primary' => false, 'active' => true]);

        $this->states = [(string) $t->whatsapp_instance => 'open', $line => 'missing', $quiet->instance => 'open'];
        $evo = Mockery::mock(EvolutionAdmin::class)->shouldIgnoreMissing();
        $evo->shouldReceive('configured')->andReturn(true);
        $evo->shouldReceive('state')->andReturnUsing(fn ($i) => $this->states[$i] ?? 'missing');
        $evo->shouldReceive('createIfMissing')->andReturnUsing(function ($i) { $this->created[] = $i; return []; });
        $evo->shouldReceive('getWebhook')->andReturn(['url' => 'https://example.test/api/webhook/whatsapp/evolution']);
        $this->app->instance(EvolutionAdmin::class, $evo);

        $this->artisan('wa:watchdog')->assertSuccessful();
        $this->assertSame([$line], $this->created, 'a line gone from Evolution is created again (so a link code can work)');
        Bus::assertNotDispatched(NotifyOwner::class, fn ($j) => str_contains($j->text, 'is not connected'));   // not yet: rides out a brief blip

        // Re-created, it waits for its link code ("connecting") — still not working. 16 minutes later: one alert.
        $this->states[$line] = 'connecting';
        \Illuminate\Support\Carbon::setTestNow(now()->addMinutes(16));
        $this->artisan('wa:watchdog')->assertSuccessful();
        $sent = fn ($to) => fn ($j) => $j->to === $to && str_contains($j->text, "Mecklyne's WhatsApp line (+211921443003) is not connected") && str_contains($j->text, 'New link code');
        Bus::assertDispatched(NotifyOwner::class, $sent('211900000100'));
        Bus::assertDispatched(NotifyOwner::class, $sent('211921443003'));

        $this->artisan('wa:watchdog')->assertSuccessful();
        Bus::assertDispatchedTimes(NotifyOwner::class, 2);   // once per 6 hours, not every run
        $this->assertTrue(\DB::table('bot_events')->where('tenant_id', $t->id)->where('stage', 'wa_line_down')->exists());

        // Linked again: back to normal; a quiet but connected line is never reported, however few messages it gets.
        $this->states[$line] = 'open';
        \Illuminate\Support\Carbon::setTestNow(now()->addHours(7));
        $this->artisan('wa:watchdog')->assertSuccessful();
        Bus::assertDispatchedTimes(NotifyOwner::class, 2);
        Bus::assertNotDispatched(NotifyOwner::class, fn ($j) => str_contains($j->text, '211921443004'));
    }
}
