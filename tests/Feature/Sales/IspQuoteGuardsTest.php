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

    public function test_a_yes_to_an_expired_quotation_is_never_confirmed(): void
    {
        Bus::fake([NotifyOwner::class]);
        $t = $this->business();
        Quotation::create(['tenant_id' => $t->id, 'quote_no' => 'ORD-Q-OLD', 'customer_phone' => self::CUSTOMER, 'currency' => 'USD', 'total' => 380,
            'status' => 'sent', 'source' => 'bot', 'valid_until' => now()->subDays(2)->toDateString()]);
        $accept = new \ReflectionMethod(AiBrain::class, 'acceptQuote');
        $accept->setAccessible(true);

        $out = (string) $accept->invoke(app(AiBrain::class), $t, self::CUSTOMER, "Great! Your order is confirmed.\n<<ACCEPT_QUOTE>>");

        $this->assertSame(0, Order::withoutGlobalScopes()->where('tenant_id', $t->id)->count());
        $this->assertStringNotContainsString('order is confirmed', $out);
        $this->assertStringContainsString('will send you an up-to-date quotation', $out);
        Bus::assertDispatched(NotifyOwner::class, fn ($j) => $j->to === '211922000003' && str_contains($j->text, 'has no valid quotation'));
    }

    public function test_the_internet_provider_is_told_how_to_accept_even_with_shop_auto_convert_off(): void
    {
        $t = $this->business(['bot_quote_autoconvert' => false]);
        Quotation::create(['tenant_id' => $t->id, 'quote_no' => 'ORD-Q-OPEN', 'customer_phone' => self::CUSTOMER, 'currency' => 'USD', 'total' => 380,
            'status' => 'sent', 'source' => 'bot', 'valid_until' => now()->addDays(5)->toDateString()]);
        $block = new \ReflectionMethod(AiBrain::class, 'outstandingQuoteBlock');
        $block->setAccessible(true);

        $b = (string) $block->invoke(app(AiBrain::class), $t, self::CUSTOMER);

        $this->assertStringContainsString('ORD-Q-OPEN', $b);
        $this->assertStringContainsString('<<ACCEPT_QUOTE>>', $b, 'Codex on #191: not tied to the shop setting');
        $this->assertStringContainsString('never say an order, a booking or an installation is confirmed', $b);
        $this->assertStringContainsString('A request to resend the quotation', $b);
        $this->assertStringNotContainsString('treat it as confirmed', $b);
        $this->assertStringNotContainsString('delivery area', $b);

        Quotation::where('quote_no', 'ORD-Q-OPEN')->update(['valid_until' => now()->subDay()->toDateString()]);
        $this->assertSame('', (string) $block->invoke(app(AiBrain::class), $t, self::CUSTOMER), 'an expired quotation is not offered');
    }

    public function test_i_sent_you_the_quotation_is_untrue_when_it_was_saved_but_never_delivered(): void
    {
        Bus::fake([NotifyOwner::class]);
        $t = $this->business();
        Quotation::create(['tenant_id' => $t->id, 'quote_no' => 'ORD-Q-UNSENT', 'customer_phone' => self::CUSTOMER, 'currency' => 'USD', 'total' => 380,
            'status' => 'sent', 'source' => 'bot', 'valid_until' => now()->addDays(5)->toDateString()]);
        $gw = $this->gateway();

        $r = $this->capture($t, $gw, 'I have sent you the quotation earlier.');
        $this->assertStringContainsString(IspAutoQuote::SENT_LATER, $r['reply'], 'saved, not delivered: the claim goes');
        Bus::assertDispatched(NotifyOwner::class, fn ($j) => str_contains($j->text, 'quotation the bot could not prepare'));

        Message::create(['tenant_id' => $t->id, 'customer_phone' => self::CUSTOMER, 'instance' => $t->whatsapp_instance, 'direction' => 'out', 'sender' => 'bot',
            'body' => '[quotation ORD-Q-UNSENT] ...', 'meta' => ['via' => 'ai', 'kind' => 'quotation', 'quote_no' => 'ORD-Q-UNSENT']]);
        $this->assertSame('I have sent you the quotation earlier.', $this->capture($t, $gw, 'I have sent you the quotation earlier.')['reply'], 'delivered: true, untouched');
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

    /** Live, 8 Dec 2026: "Send quotations of both" — one PDF was made and the second <<QUOTE>> line reached the customer. */
    public function test_two_quotation_lines_make_two_quotations_and_no_marker_reaches_the_customer(): void
    {
        Bus::fake([NotifyOwner::class]);
        $t = $this->business();
        $gw = $this->gateway();

        $r = $this->capture($t, $gw, "Thank you, Samuel! I'll prepare the quotations for both options now.\n\n"
            . "Here is your quotation for the Mini 📄\n<<QUOTE {\"items\":[{\"name\":\"Starlink Mini Test\",\"qty\":1},{\"name\":\"Starlink Plan Test\",\"qty\":1}]}>>\n"
            . "And here is your quotation for the Standard 📄\n\n<<QUOTE {\"customer_name\":\"Samuel Kenyi\",\"items\":[{\"name\":\"Starlink Standard Test\",\"qty\":1},{\"name\":\"Starlink Plan Test\",\"qty\":1}]}>>\n\n"
            . 'If you have any questions, feel free to ask!');

        $this->assertTrue($r['sent'], (string) DB::table('bot_events')->where('tenant_id', $t->id)->pluck('stage')->implode(','));
        $this->assertCount(2, $gw->docs, 'one PDF per line');
        $this->assertSame(2, Quotation::withoutGlobalScopes()->where('tenant_id', $t->id)->count());
        $this->assertEqualsCanonicalizing([380.0 + 0, 600.0 + 0], Quotation::withoutGlobalScopes()->where('tenant_id', $t->id)->get()
            ->map(fn ($q) => (float) $q->total)->all(), 'the Mini and the Standard (one-time totals)');
        $all = implode("\n", array_column($gw->texts, 1)) . "\n" . $r['reply'];
        $this->assertStringNotContainsString('<<', $all, 'no hidden line reaches the customer');
        $this->assertStringNotContainsString('here is your quotation for', mb_strtolower($all), 'the PDFs say it');
        $this->assertStringContainsString('feel free to ask!', $all);
        $this->assertStringContainsString('Here are your quotations', $r['reply']);
        $this->assertSame(1, substr_count($r['reply'], 'will call you'), 'one closing message, not two');
    }

    public function test_more_quotation_lines_than_are_made_at_once_go_to_the_salesperson(): void
    {
        Bus::fake([NotifyOwner::class]);
        $t = $this->business();
        $gw = $this->gateway();
        $line = fn (string $kit) => "<<QUOTE {\"items\":[{\"name\":\"{$kit}\",\"qty\":1},{\"name\":\"Starlink Plan Test\",\"qty\":1}]}>>";

        $r = $this->capture($t, $gw, "Here are the options.\n" . $line('Starlink Mini Test') . "\n" . $line('Starlink Standard Test')
            . "\n<<QUOTE {\"items\":[{\"name\":\"Starlink Mini Test\",\"qty\":2},{\"name\":\"Starlink Plan Test\",\"qty\":2}]}>>\n"
            . "<<QUOTE {\"items\":[{\"name\":\"Starlink Standard Test\",\"qty\":2},{\"name\":\"Starlink Plan Test\",\"qty\":2}]}>>");

        $this->assertCount(IspAutoQuote::MAX_QUOTES, $gw->docs);
        $this->assertStringContainsString(IspAutoQuote::OTHERS_LATER, $r['reply'], 'the customer is told the rest is coming');
        Bus::assertDispatched(NotifyOwner::class, fn ($j) => str_contains($j->text, 'asked for 4 quotations; the bot sent the first 3')
            && str_contains($j->text, '2 x Starlink Standard Test'));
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
