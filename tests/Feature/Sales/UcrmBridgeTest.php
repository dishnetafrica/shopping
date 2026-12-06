<?php

namespace Tests\Feature\Sales;

use App\Jobs\NotifyOwner;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\WhatsappChannel;
use App\Services\Isp\IspSupportTurn;
use App\Services\Isp\UcrmBridge;
use App\Services\Isp\UcrmFacts;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * ShopBot's side of the dishnet-shopbot-bridge UISP plugin (DishNet, 5 Dec 2026): CRM facts for the support bot,
 * a UCRM ticket on escalation, and the signed conversation endpoint for the UISP client-page widget. The plugin is
 * faked with Http::fake; names, numbers and amounts are test values.
 */
class UcrmBridgeTest extends TestCase
{
    use RefreshDatabase;

    private const PLUGIN = 'https://uisp.example.test/crm/_plugins/dishnet-shopbot-bridge/public/public.php';

    private Tenant $t;

    private string $secret;

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    private function business(bool $bridge = true): void
    {
        $this->t = Tenant::factory()->create(['settings' => ['vertical' => 'isp', 'currency' => 'USD', 'timezone' => 'Africa/Juba']]);
        app(TenantContext::class)->set($this->t->id);
        if ($bridge) {
            $this->t->putSetting('ucrm_bridge_url', self::PLUGIN);
            $this->secret = UcrmBridge::newSecret($this->t);
            $this->t->refresh();
        }
    }

    private function deng(): array
    {
        return ['ok' => true, 'match' => 'one', 'client' => ['firstName' => 'Deng', 'services' => [['plan' => 'Starlink Residential', 'active' => true]],
            'outstanding' => 70, 'currency' => 'USD', 'unpaidInvoices' => 1, 'oldestDue' => '2026-11-01', 'lastPayment' => ['amount' => 70, 'currency' => 'USD', 'date' => '2026-10-02'], 'suspended' => false]];
    }

    public function test_the_secret_is_kept_encrypted_and_requests_to_the_plugin_are_signed_with_it(): void
    {
        $this->business();
        $stored = (string) $this->t->setting('ucrm_bridge_secret');
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString($this->secret, $stored, 'never stored in the clear');
        $this->assertSame(64, strlen($this->secret));

        Http::fake([self::PLUGIN => Http::response($this->deng())]);
        app(UcrmFacts::class)->lookup($this->t, '211926000111');

        Http::assertSent(function (HttpRequest $r) {
            return $r->url() === self::PLUGIN && $r['action'] === 'lookup' && $r['phone'] === '211926000111'
                && UcrmBridge::verify($this->secret, $r->header('X-ShopBot-Timestamp')[0], $r->header('X-ShopBot-Signature')[0], $r->body(), time());
        });
    }

    public function test_the_support_bot_is_told_the_crm_facts_for_the_chat_number_only(): void
    {
        $this->business();
        Http::fake([self::PLUGIN => Http::response($this->deng())]);
        $facts = app(UcrmFacts::class);

        $b = $facts->block($this->t, '211926000111');
        $this->assertStringContainsString('Name on the account: Deng', $b);
        $this->assertStringContainsString('Amount owed: USD 70.00 (1 unpaid invoice, oldest due 2026-11-01)', $b);
        $this->assertStringContainsString('Last payment: USD 70.00 on 2026-10-02', $b);
        $facts->block($this->t, '211926000111');
        Http::assertSentCount(1);   // kept 10 minutes

        $this->assertStringContainsString('CUSTOMER ACCOUNT FACTS (from our CRM', app(IspSupportTurn::class)->promptBlock($this->t, '211926000111'), 'the support line gets them');

        Cache::put('wa_lid:211926000999', 1, 60);
        $this->assertStringContainsString('WhatsApp hides this chat\'s number', $facts->block($this->t, '211926000999'));
        Http::assertSentCount(1);   // a hidden number is never looked up
    }

    public function test_no_bridge_means_no_facts_and_no_call(): void
    {
        $this->business(false);
        Http::fake();
        $this->assertSame('', app(UcrmFacts::class)->block($this->t, '211926000111'));
        Http::assertNothingSent();
    }

    public function test_no_answer_from_the_bridge_means_no_facts_and_is_not_remembered(): void
    {
        $this->business();
        Http::fake([self::PLUGIN => Http::response(['ok' => false, 'error' => 'crm_unavailable'], 502)]);
        $this->assertStringContainsString('the CRM could not be reached just now', app(UcrmFacts::class)->block($this->t, '211926000111'));
        $this->assertSame('ucrm_bridge_error', DB::table('bot_events')->where('tenant_id', $this->t->id)->value('stage'));
        $this->assertNull(Cache::get("ucrm_facts:{$this->t->id}:211926000111"), 'a failure is not remembered');
    }

    public function test_an_escalation_opens_a_ucrm_ticket(): void
    {
        Bus::fake([NotifyOwner::class]);
        $this->business();
        $this->t->putSetting('owner_alert_phone', '211955000009');
        $this->t->refresh();
        Http::fake([self::PLUGIN => Http::response(['ok' => true, 'ticketId' => 55])]);

        app(IspSupportTurn::class)->afterReply($this->t, '211926000111', 'no internet since morning',
            "An engineer will contact you.\n<<ESCALATE {\"service\":\"starlink\",\"issue\":\"No internet\",\"summary\":\"Offline since morning\",\"tried\":\"Restarted\"}>>");

        Http::assertSent(fn (HttpRequest $r) => $r['action'] === 'ticket' && $r['phone'] === '211926000111' && $r['subject'] === 'WhatsApp: No internet'
            && str_contains($r['body'], 'Problem: Offline since morning') && str_contains($r['body'], 'Customer wrote: "no internet since morning"'));
        $this->assertSame('No internet · ticket 55', DB::table('bot_events')->where('tenant_id', $this->t->id)->where('stage', 'isp_support_escalated')->value('detail'));
        Bus::assertDispatched(NotifyOwner::class, fn ($j) => $j->to === '211955000009');
    }

    public function test_the_widget_reads_the_clients_conversation_only_when_signed(): void
    {
        $this->business();
        $main = (string) $this->t->whatsapp_instance;
        WhatsappChannel::create(['tenant_id' => $this->t->id, 'instance' => 'sup_' . $this->t->id, 'number' => '211900000002', 'driver' => 'evolution',
            'label' => 'Support', 'is_primary' => false, 'active' => true, 'purpose' => WhatsappChannel::PURPOSE_SUPPORT]);
        $msg = function (string $phone, string $instance, string $dir, string $body, int $minsAgo) {
            $m = Message::create(['tenant_id' => $this->t->id, 'customer_phone' => $phone, 'instance' => $instance, 'direction' => $dir,
                'sender' => $dir === 'in' ? 'customer' : 'bot', 'body' => $body]);
            $m->forceFill(['created_at' => now()->subMinutes($minsAgo)])->save();
        };
        $msg('211926000111', $main, 'in', 'How much is Starlink?', 600);
        $msg('211926000111', 'sup_' . $this->t->id, 'in', 'My internet is down', 30);
        $msg('211926000111', 'sup_' . $this->t->id, 'out', 'Please restart the router.', 29);
        $msg('211926000222', $main, 'in', 'Someone else', 10);
        $other = Tenant::factory()->create();
        Message::create(['tenant_id' => $other->id, 'customer_phone' => '211926000111', 'instance' => 'x', 'direction' => 'in', 'sender' => 'customer', 'body' => 'Another business']);

        $query = http_build_query(['phones' => '0926 000 111']);
        $url = '/api/ucrm-bridge/' . $this->t->id . '/conversation?' . $query;
        $ts = time();

        $r = $this->getJson($url, ['X-ShopBot-Timestamp' => (string) $ts, 'X-ShopBot-Signature' => UcrmBridge::sign($this->secret, $ts, $query)])->assertOk();
        $this->assertSame(['How much is Starlink?', 'My internet is down', 'Please restart the router.'], array_column($r->json('messages'), 'text'), 'oldest first; only this client; only this business');
        $this->assertSame(['sales', 'support', 'support'], array_column($r->json('messages'), 'line'));
        $this->assertSame(['in', 'in', 'out'], array_column($r->json('messages'), 'dir'));

        $this->getJson($url)->assertStatus(401);
        $this->getJson($url, ['X-ShopBot-Timestamp' => (string) ($ts - 400), 'X-ShopBot-Signature' => UcrmBridge::sign($this->secret, $ts - 400, $query)])->assertStatus(401);
        $this->getJson('/api/ucrm-bridge/' . $other->id . '/conversation?' . $query, ['X-ShopBot-Timestamp' => (string) $ts, 'X-ShopBot-Signature' => UcrmBridge::sign($this->secret, $ts, $query)])
            ->assertStatus(401);   // another business has no secret: never readable
        $this->getJson($url . '&x=1', ['X-ShopBot-Timestamp' => (string) $ts, 'X-ShopBot-Signature' => UcrmBridge::sign($this->secret, $ts, $query)])->assertStatus(401);
    }

    public function test_at_most_five_numbers_by_their_last_nine_digits(): void
    {
        $this->assertSame(['926000111', '926000222'], \App\Http\Controllers\Api\UcrmBridgeController::last9s('+211 926 000 111, 0926000111; 211926000222, 123'));
        $this->assertCount(5, \App\Http\Controllers\Api\UcrmBridgeController::last9s('211926000001,211926000002,211926000003,211926000004,211926000005,211926000006'));
    }

    public function test_the_command_saves_only_an_https_url_and_makes_a_new_secret(): void
    {
        $this->business(false);
        $this->artisan('isp:ucrm-bridge', ['tenant' => $this->t->id, '--url' => 'http://uisp.example.test/x'])->assertFailed();
        $this->artisan('isp:ucrm-bridge', ['tenant' => $this->t->id, '--url' => self::PLUGIN, '--new-secret' => true])
            ->expectsOutputToContain('Plugin URL saved.')->assertSuccessful();
        $t = $this->t->fresh();
        $this->assertSame(self::PLUGIN, UcrmBridge::url($t));
        $this->assertSame(64, strlen(UcrmBridge::secret($t)));
    }
}
