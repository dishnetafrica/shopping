<?php

namespace Tests\Feature\Sales;

use App\Jobs\NotifyOwner;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsappChannel;
use App\Services\Isp\IspSupportTurn;
use App\Services\WhatsApp\EvolutionAdmin;
use App\Services\WhatsApp\WhatsAppManager;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

/**
 * The Technical support number answered by the bot (DishNet, 5 Dec 2026: +211 921 443 002 moves to ShopBot, the
 * old auto-reply is switched off). Names and numbers are test values; Evolution and WhatsApp are faked.
 */
class SupportLineTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $t;

    private User $owner;

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    private function business(string $vertical = 'isp', array $settings = []): void
    {
        $this->t = Tenant::factory()->create(['whatsapp_driver' => 'evolution', 'settings' => $settings + ['vertical' => $vertical, 'currency' => 'USD', 'timezone' => 'Africa/Juba']]);
        $this->t->whatsapp_instance = 'shopbot_t' . $this->t->id;
        $this->t->save();
        app(TenantContext::class)->set($this->t->id);
        $this->owner = User::create(['tenant_id' => $this->t->id, 'name' => 'Owner', 'role' => 'owner', 'email' => 'o' . $this->t->id . '@t.test', 'password' => 'secret']);

        $main = (string) $this->t->whatsapp_instance;
        $evo = Mockery::mock(EvolutionAdmin::class);
        $evo->shouldReceive('configured')->andReturn(true);
        $evo->shouldReceive('createIfMissing')->andReturn([]);
        $evo->shouldReceive('state')->andReturn('open');
        $evo->shouldReceive('setWebhook')->andReturnNull();
        $evo->shouldReceive('pairingCode')->andReturn('ABCD-1234');
        $evo->shouldReceive('instanceInfo')->andReturnUsing(fn ($i) => $i === $main ? ['number' => '211900000000', 'state' => 'open'] : ['state' => 'open']);
        $this->app->instance(EvolutionAdmin::class, $evo);
    }

    private function supportNumber(): WhatsappChannel
    {
        return WhatsappChannel::create(['tenant_id' => $this->t->id, 'instance' => 'shopbot_t' . $this->t->id . '_4', 'number' => '211900000002',
            'driver' => 'evolution', 'label' => 'Support', 'is_primary' => false, 'active' => true]);
    }

    private function cmd(string $action, array $body)
    {
        return $this->postJson('/api/v1/workspace/settings/_/' . $action, $body);
    }

    public function test_an_owner_makes_a_number_the_technical_support_line_and_can_take_it_back(): void
    {
        $this->business('isp', ['bot_mode' => 'ai']);
        $line = $this->supportNumber();
        $this->actingAs($this->owner);

        $this->cmd('wa_line_owner', ['line' => $line->instance . ' — +211900000002 (The business)', 'belongs_to' => 'Technical support'])
            ->assertJson(['ok' => true, 'message' => '+211900000002 is now the Technical support number: the bot answers it as support and alerts the support engineers.']);
        $line->refresh();
        $this->assertSame([WhatsappChannel::PURPOSE_SUPPORT, null], [$line->purpose, $line->owner_user_id]);
        $this->assertTrue(IspSupportTurn::isSupportLine($this->t, $line->instance));
        $this->assertFalse(IspSupportTurn::isSupportLine($this->t, (string) $this->t->whatsapp_instance), 'the main number stays sales');
        $lines = collect(app(\App\Services\WhatsApp\WhatsAppLines::class)->lines($this->t))->keyBy('instance');
        $this->assertSame('Technical support', $lines[$line->instance]['owner']);

        $this->t->syncPrimaryChannel();
        $this->cmd('wa_line_owner', ['line' => $this->t->whatsapp_instance . ' — +211900000000 (The business)', 'belongs_to' => 'Technical support'])
            ->assertJson(['ok' => false, 'message' => 'The main number takes new customers: choose another number for technical support.']);

        $this->cmd('wa_line_owner', ['line' => $line->instance . ' — +211900000002 (Technical support)', 'belongs_to' => 'The business'])->assertJson(['ok' => true]);
        $this->assertNull($line->fresh()->purpose);
        $this->assertFalse(IspSupportTurn::isSupportLine($this->t, $line->instance));
    }

    /** Only the AI assistant answers as support: in another bot mode the choice is refused (Codex on #188). */
    public function test_the_technical_support_line_needs_the_ai_bot_mode(): void
    {
        $this->business('isp', ['bot_mode' => 'auto']);
        $line = $this->supportNumber();
        $this->actingAs($this->owner);

        $this->cmd('wa_line_owner', ['line' => $line->instance . ' — x', 'belongs_to' => 'Technical support'])
            ->assertJson(['ok' => false, 'message' => \App\Services\WhatsApp\WhatsAppLines::SUPPORT_NEEDS_AI]);
        $this->assertNull($line->fresh()->purpose);
        $this->cmd('wa_add_number', ['number' => '211900000003', 'label' => '', 'belongs_to' => 'Technical support'])
            ->assertJson(['ok' => false, 'message' => \App\Services\WhatsApp\WhatsAppLines::SUPPORT_NEEDS_AI]);
        $this->assertFalse(WhatsappChannel::where('number', '211900000003')->exists());
    }

    public function test_only_an_internet_provider_has_a_technical_support_line(): void
    {
        $this->business('grocery');
        $line = $this->supportNumber();
        $line->purpose = WhatsappChannel::PURPOSE_SUPPORT;
        $line->save();
        $this->actingAs($this->owner);

        $this->assertFalse(IspSupportTurn::isSupportLine($this->t, $line->instance), 'a shop is never answered as ISP support');
        $this->cmd('wa_line_owner', ['line' => $line->instance . ' — x', 'belongs_to' => 'Technical support'])->assertJson(['ok' => true]);
        $this->assertNull($line->fresh()->purpose, 'the choice means nothing outside an Internet provider: the number belongs to the business');
    }

    public function test_the_support_bot_alerts_the_engineers_once_and_never_quotes(): void
    {
        Bus::fake([NotifyOwner::class]);
        $this->business('isp', ['support_alert_phone' => '+211 955 000 001, 211955000002']);
        $turn = app(IspSupportTurn::class);
        $from = '211926000111';

        $out = $turn->afterReply($this->t, $from, 'my internet is not working since morning, I restarted the router',
            "I'm sorry about that. An engineer from our support team will contact you.\n"
            . "<<QUOTE {\"items\":[{\"name\":\"Starlink Mini\"}]}>>\n"
            . '<<ESCALATE {"service":"starlink","issue":"No internet","summary":"Offline since morning, Munuki","tried":"Restarted the router"}>>');

        $this->assertSame("I'm sorry about that. An engineer from our support team will contact you.", $out, 'no marker reaches the customer');
        foreach (['211955000001', '211955000002'] as $engineer) {
            Bus::assertDispatched(NotifyOwner::class, fn ($j) => $j->to === $engineer && $j->tenantId === $this->t->id
                && str_contains($j->text, 'support: a customer needs an engineer') && str_contains($j->text, '+' . $from)
                && str_contains($j->text, 'Service: Starlink · No internet') && str_contains($j->text, 'Problem: Offline since morning, Munuki'));
        }
        Bus::assertDispatchedTimes(NotifyOwner::class, 2);
        $this->assertSame('No internet', DB::table('bot_events')->where('tenant_id', $this->t->id)->where('stage', 'isp_support_escalated')->value('detail'));

        $turn->afterReply($this->t, $from, 'still not working', "Thank you. Our engineer will call you.\n<<ESCALATE {\"issue\":\"No internet\"}>>");
        Bus::assertDispatchedTimes(NotifyOwner::class, 2);   // once per customer per 2 hours

        $this->assertSame('Please unplug the router for 30 seconds.', $turn->afterReply($this->t, '211926000222', 'slow', 'Please unplug the router for 30 seconds.'), 'a troubleshooting step is untouched');
        Bus::assertDispatchedTimes(NotifyOwner::class, 2);
        $this->assertStringNotContainsString('$45', $turn->afterReply($this->t, '211926000333', 'how much to fix?', 'The repair costs $45.'), 'no amount that is not published');
    }

    public function test_without_engineer_numbers_the_owner_alert_numbers_are_told(): void
    {
        Bus::fake([NotifyOwner::class]);
        $this->business('isp', ['owner_alert_phone' => '211955000009']);

        app(IspSupportTurn::class)->afterReply($this->t, '211926000111', 'hello?', "The support team will call you.");

        Bus::assertDispatched(NotifyOwner::class, fn ($j) => $j->to === '211955000009' && str_contains($j->text, 'Customer: "hello?"'));
    }

    public function test_the_model_is_told_the_support_rules_and_that_no_account_facts_are_known_yet(): void
    {
        $this->business();
        $block = app(IspSupportTurn::class)->promptBlock($this->t, '211926000111');

        $this->assertStringStartsWith(IspSupportTurn::RULES, $block);
        $this->assertStringContainsString('CUSTOMER ACCOUNT FACTS: not available for this chat.', $block);
        $this->assertArrayHasKey('support', \App\Services\Sales\Brain\Knowledge::TOPICS, 'support guides are approved and published like any knowledge');
    }

    public function test_a_chat_on_the_support_number_is_never_chased_with_a_sales_follow_up(): void
    {
        Bus::fake([NotifyOwner::class]);
        $this->business('isp', ['business_hours' => '24/7', 'isp_quote_followup' => true]);
        User::create(['tenant_id' => $this->t->id, 'name' => 'Akol Deng', 'role' => 'sales', 'phone' => '211922000001', 'email' => 'a' . $this->t->id . '@t.test', 'password' => 'secret']);
        $support = $this->supportNumber();
        $support->purpose = WhatsappChannel::PURPOSE_SUPPORT;
        $support->save();

        $gw = new class implements \App\Contracts\WhatsAppGateway {
            public array $sent = [];
            public function sendText(string $i, string $to, string $m, ?array $q = null): array { $this->sent[] = [$to, $m]; return ['key' => ['id' => 'X']]; }
            public function sendImage(string $i, string $to, string $m, string $c = ''): array { return []; }
            public function markRead(string $i, string $id): void {}
            public function parseIncoming(array $payload): ?array { return null; }
            public function fetchContacts(string $i): array { return []; }
        };
        $this->app->instance(WhatsAppManager::class, new class($gw) extends WhatsAppManager {
            public function __construct(private \App\Contracts\WhatsAppGateway $g) {}
            public function forTenant(Tenant $t): \App\Contracts\WhatsAppGateway { return $this->g; }
        });
        $chat = function (string $phone, string $instance) {
            foreach ([['in', 'How much is Starlink for my shop in Munuki?', 30], ['out', 'The Starlink Standard kit is ... Which area are you in?', 29.9]] as [$dir, $body, $h]) {
                $m = Message::create(['tenant_id' => $this->t->id, 'customer_phone' => $phone, 'instance' => $instance, 'direction' => $dir,
                    'sender' => $dir === 'in' ? 'customer' : 'bot', 'body' => $body]);
                $m->forceFill(['created_at' => now()->subMinutes((int) ($h * 60))])->save();
            }
            Conversation::firstOrCreate(['tenant_id' => $this->t->id, 'customer_phone' => $phone, 'instance' => $instance], ['state' => [], 'cart' => []]);
        };
        $chat('211911000066', (string) $this->t->whatsapp_instance);
        $chat('211911000077', $support->instance);

        $this->artisan('isp:quote-followup', ['--tenant' => $this->t->id, '--no-pause' => true])->assertSuccessful();

        $this->assertSame(['211911000066'], array_column($gw->sent, 0), 'the sales enquiry is followed up; the support chat is not');
    }
}
