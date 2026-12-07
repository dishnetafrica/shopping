<?php

namespace Tests\Feature\Sales;

use App\Jobs\NotifyOwner;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Models\Quotation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Bot\AiBrain;
use App\Services\Catalog\ProductWriteService;
use App\Services\Isp\IspAutoQuote;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Quotation guards after a live DishNet chat on 7 Dec 2026: "Yes, please" (to resend the paper) became Order ORD-5
 * with a "before we deliver" message; "here is your updated quotation" twice with no quotation; 45 users quoted the
 * Starlink Mini. Names, numbers and prices are test values.
 */
class IspQuoteGuardsTest extends TestCase
{
    use RefreshDatabase;

    private const CUSTOMER = '211926007011';

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    private function business(array $settings = []): Tenant
    {
        $t = Tenant::factory()->create(['whatsapp_instance' => 'inst_' . uniqid(), 'whatsapp_driver' => 'evolution',
            'settings' => ['vertical' => 'isp', 'currency' => 'USD', 'timezone' => 'Africa/Juba', 'quote_validity_days' => 7, 'business_hours' => '24/7'] + $settings]);
        app(TenantContext::class)->set($t->id);
        $w = app(ProductWriteService::class);
        $w->create($t, ['name' => 'Starlink Mini Test', 'price' => 380, 'billing' => 'one_off', 'service_line' => 'starlink']);
        $w->create($t, ['name' => 'Starlink Standard Test', 'price' => 600, 'billing' => 'one_off', 'service_line' => 'starlink']);
        $w->create($t, ['name' => 'Starlink Plan Test', 'price' => 70, 'billing' => 'monthly', 'service_line' => 'starlink']);
        User::create(['tenant_id' => $t->id, 'name' => 'Mecklyne', 'role' => 'sales', 'phone' => '211922000003', 'email' => 'm' . $t->id . '@t.test', 'password' => 'secret']);

        return $t;
    }

    private function gateway(): object
    {
        return new class implements \App\Contracts\WhatsAppGateway {
            public array $texts = [];
            public array $docs = [];
            public function sendText(string $i, string $to, string $m, ?array $q = null): array { $this->texts[] = [$to, $m]; return ['ok' => true]; }
            public function sendImage(string $i, string $to, string $m, string $c = ''): array { return ['ok' => true]; }
            public function sendDocument(string $i, string $to, string $media, string $file, string $caption = ''): array { $this->docs[] = [$to, $file]; return ['key' => ['id' => 'X']]; }
            public function markRead(string $i, string $id): void {}
            public function parseIncoming(array $payload): ?array { return null; }
            public function fetchContacts(string $i): array { return []; }
        };
    }

    private function capture(Tenant $t, object $gw, string $reply): array
    {
        $c = Conversation::firstOrCreate(['tenant_id' => $t->id, 'customer_phone' => self::CUSTOMER], ['instance' => $t->whatsapp_instance, 'state' => [], 'cart' => []]);

        return app(IspAutoQuote::class)->capture($t, $c, self::CUSTOMER, $reply, $gw);
    }

    private function said(Tenant $t, string $text): void
    {
        Message::create(['tenant_id' => $t->id, 'customer_phone' => self::CUSTOMER, 'instance' => $t->whatsapp_instance, 'direction' => 'in', 'sender' => 'customer', 'body' => $text]);
    }

    public function test_a_yes_to_a_quotation_makes_no_order_and_tells_the_salesperson(): void
    {
        Bus::fake([NotifyOwner::class]);
        $t = $this->business();
        $q = Quotation::create(['tenant_id' => $t->id, 'quote_no' => 'ORD-Q-TEST', 'customer_phone' => self::CUSTOMER, 'currency' => 'USD', 'total' => 380,
            'status' => 'sent', 'source' => 'bot', 'valid_until' => now()->addDays(7)->toDateString()]);
        $accept = new \ReflectionMethod(AiBrain::class, 'acceptQuote');
        $accept->setAccessible(true);

        $out = (string) $accept->invoke(app(AiBrain::class), $t, self::CUSTOMER,
            "Great! Your order is confirmed. Here is the updated quotation 📄\n<<ACCEPT_QUOTE {\"quote_no\":\"ORD-Q-TEST\"}>>");

        $this->assertSame(0, Order::withoutGlobalScopes()->where('tenant_id', $t->id)->count(), 'no order from the chat');
        $this->assertSame('sent', $q->fresh()->status, 'the quotation stays as it was');
        $this->assertStringNotContainsString('order is confirmed', $out);
        $this->assertStringNotContainsString('Here is the updated quotation', $out);
        $this->assertStringNotContainsString('ACCEPT_QUOTE', $out);
        $this->assertStringContainsString('will call you', $out);
        $this->assertStringContainsString('the installation date and payment', $out);
        Bus::assertDispatched(NotifyOwner::class, fn ($j) => $j->to === '211922000003' && str_contains($j->text, 'said YES to quotation ORD-Q-TEST')
            && str_contains($j->text, 'Nothing was ordered automatically'));

        $accept->invoke(app(AiBrain::class), $t, self::CUSTOMER, "Thanks\n<<ACCEPT_QUOTE>>");
        Bus::assertDispatchedTimes(NotifyOwner::class, 1);   // once per quotation
    }

    public function test_a_shop_still_converts_an_accepted_quotation(): void
    {
        $t = Tenant::factory()->create(['settings' => ['vertical' => 'grocery', 'currency' => 'USD']]);
        app(TenantContext::class)->set($t->id);
        $accept = new \ReflectionMethod(AiBrain::class, 'acceptQuote');
        $accept->setAccessible(true);

        $out = (string) $accept->invoke(app(AiBrain::class), $t, self::CUSTOMER, "Sure\n<<ACCEPT_QUOTE>>");

        $this->assertStringNotContainsString('will call you to confirm coverage', $out, 'the Internet-provider path is not used for a shop');
        $this->assertSame(0, DB::table('bot_events')->where('tenant_id', $t->id)->where('stage', 'isp_quote_accepted')->count());
    }

    public function test_here_is_your_quotation_without_one_is_removed_and_the_salesperson_is_asked_to_send_it(): void
    {
        Bus::fake([NotifyOwner::class]);
        $t = $this->business();
        $gw = $this->gateway();

        $r = $this->capture($t, $gw, "Sure — here is your updated quotation 📄\n\nThis includes the *Starlink Mini Test* and the plan.");

        $this->assertFalse($r['sent']);
        $this->assertStringNotContainsString('here is your updated quotation', $r['reply']);
        $this->assertStringContainsString('This includes the *Starlink Mini Test* and the plan.', $r['reply']);
        $this->assertStringContainsString(IspAutoQuote::SENT_LATER, $r['reply']);
        $this->assertCount(0, $gw->docs, 'nothing is sent');
        Bus::assertDispatched(NotifyOwner::class, fn ($j) => $j->to === '211922000003' && str_contains($j->text, 'quotation the bot could not prepare'));
        $this->assertSame(1, DB::table('bot_events')->where('tenant_id', $t->id)->where('stage', 'isp_quote_claimed')->count());

        $this->capture($t, $gw, 'Let me resend the updated quotation for you.');
        Bus::assertDispatchedTimes(NotifyOwner::class, 1);   // once in 30 minutes

        $this->assertSame('Shall I send you an updated quotation?', $this->capture($t, $gw, 'Shall I send you an updated quotation?')['reply'], 'a question is untouched');
    }

    public function test_45_users_are_offered_the_standard_kit_not_the_mini(): void
    {
        Bus::fake([NotifyOwner::class]);
        $t = $this->business();
        $this->said($t, 'It can connect 18 people');
        $this->said($t, 'let the number users reach 45 minimal');
        $gw = $this->gateway();

        $r = $this->capture($t, $gw, "Sure — here is your quotation 📄\n<<QUOTE {\"items\":[{\"name\":\"Starlink Mini Test\",\"qty\":1},{\"name\":\"Starlink Plan Test\",\"qty\":1}]}>>");

        $this->assertFalse($r['sent']);
        $this->assertCount(0, $gw->docs, 'no Mini quotation');
        $this->assertSame(0, Quotation::withoutGlobalScopes()->where('tenant_id', $t->id)->count());
        $this->assertStringContainsString('For about 45 people using it at the same time, the *Starlink Standard Test* is the right kit', $r['reply']);
        $this->assertStringNotContainsString('here is your quotation', $r['reply']);

        // The Standard kit is quoted.
        $r2 = $this->capture($t, $gw, "Sure — here is your quotation 📄\n<<QUOTE {\"items\":[{\"name\":\"Starlink Standard Test\",\"qty\":1},{\"name\":\"Starlink Plan Test\",\"qty\":1}]}>>");
        $this->assertTrue($r2['sent'], (string) DB::table('bot_events')->where('tenant_id', $t->id)->pluck('stage')->implode(','));
        $this->assertCount(1, $gw->docs);
    }

    public function test_the_customers_own_choice_of_the_mini_stands(): void
    {
        Bus::fake([NotifyOwner::class]);
        $t = $this->business();
        $this->said($t, 'I want the mini');
        $this->said($t, 'about 40 users');
        $gw = $this->gateway();

        $r = $this->capture($t, $gw, "Here is your quotation 📄\n<<QUOTE {\"items\":[{\"name\":\"Starlink Mini Test\",\"qty\":1},{\"name\":\"Starlink Plan Test\",\"qty\":1}]}>>");

        $this->assertTrue($r['sent']);
        $this->assertCount(1, $gw->docs);
    }
}
