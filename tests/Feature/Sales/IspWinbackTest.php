<?php

namespace Tests\Feature\Sales;

use App\Jobs\NotifyOwner;
use App\Models\CustomerProfile;
use App\Models\Lead;
use App\Models\Tenant;
use App\Models\User;
use App\Services\WhatsApp\EvolutionAdmin;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * `php artisan isp:winback` with the real database and a stand-in for Evolution's stored history: a dry run
 * writes nothing; --apply gives each past customer to a salesperson as a lead with a suggested first
 * message, alerts each salesperson once, sends nothing to customers, and is safe to re-run.
 * Every conversation here is made up.
 */
class IspWinbackTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    private function rec(string $phone, int $daysAgo, bool $me, string $text, string $name = ''): array
    {
        static $i = 0;

        return ['key' => ['remoteJid' => $phone . '@s.whatsapp.net', 'fromMe' => $me, 'id' => 'M' . (++$i)], 'pushName' => $name,
            'messageTimestamp' => time() - $daysAgo * 86400, 'message' => ['conversation' => $text]];
    }

    private function setUpBusiness(bool $withSales = true, array $more = []): Tenant
    {
        $t = Tenant::factory()->create(['whatsapp_instance' => 'inst_' . uniqid(), 'whatsapp_driver' => 'evolution', 'settings' => ['vertical' => 'isp', 'currency' => 'USD', 'timezone' => 'Africa/Juba', 'bot_muted' => ['211900000009']]]);
        app(TenantContext::class)->set($t->id);
        if ($withSales) {
            $this->addSales($t);
        }

        $records = [
            $this->rec('211900000001', 20, false, 'I want starlink mini, where is your office?', 'Mary Akech'),
            $this->rec('211900000002', 60, false, 'how much is fiber 20 mbps', 'John'),
            $this->rec('211900000002', 60, true, 'Here are our plans.'),
            $this->rec('211900000003', 30, false, 'Hello! Can I get more info on this?'),
            $this->rec('211900000004', 10, false, 'I got 150,000 SSP! You should try it too https://scam.example/x'),
            $this->rec('211900000005', 10, true, "\u{1F514} HOT LEAD / From: someone"),
            $this->rec('211900000005', 10, false, 'Client not yet replied'),
            $this->rec('211900000009', 10, false, 'staff colleague on the muted list'),
            $this->rec('211900000006', 5, false, 'price?'),
            $this->rec('211900000006', 4, false, 'not interested, stop'),
            $this->rec('211900000007', 15, false, 'my starlink has a red light'),
            // WhatsApp hid this customer's number (an @lid chat, no number from Evolution): imported and flagged: replies to such chats arrive (live, 16 Nov 2026)
            ['key' => ['remoteJid' => '123456789012345@lid', 'fromMe' => false, 'id' => 'LID1'], 'pushName' => 'Deng', 'messageTimestamp' => time() - 25 * 86400, 'message' => ['conversation' => 'fiber price for my office please']],
            // WhatsApp's own account (the "busiest season" tips): never a customer
            ['key' => ['remoteJid' => '0@s.whatsapp.net', 'fromMe' => false, 'id' => 'WA0'], 'pushName' => '0', 'messageTimestamp' => time() - 9 * 86400, 'message' => ['conversation' => '*Get ready for the busiest season of the year*']],
        ];
        $records = array_merge($records, $more);
        $evo = new class($records) extends EvolutionAdmin {
            public function __construct(private array $records) {}
            public function configured(): bool { return true; }
            public function findMessages(string $instance, int $page = 1, int $offset = 200): array { return $page === 1 ? $this->records : []; }
        };
        $this->app->instance(EvolutionAdmin::class, $evo);

        return $t;
    }

    public function test_a_dry_run_writes_nothing_and_names_the_staff_alert_numbers(): void
    {
        Bus::fake([NotifyOwner::class]);
        $t = $this->setUpBusiness();

        $this->artisan('isp:winback', ['tenant' => $t->id])
            ->expectsOutputToContain('[DRY RUN')
            ->expectsOutputToContain('To chase: 5')
            ->expectsOutputToContain('there is no number to call (message from the inbox only): 1')
            ->expectsOutputToContain('211900000005')                     // received the old bot's staff alerts
            ->assertSuccessful();

        $this->assertSame(0, Lead::withoutGlobalScopes()->where('tenant_id', $t->id)->count());
        $this->assertSame(0, CustomerProfile::withoutGlobalScopes()->where('tenant_id', $t->id)->whereNotNull('owner_user_id')->count(), 'no salesperson assigned on a dry run');
        Bus::assertNotDispatched(NotifyOwner::class);
    }

    public function test_apply_gives_each_past_customer_to_a_salesperson_with_a_first_message_and_is_safe_to_rerun(): void
    {
        Bus::fake([NotifyOwner::class]);
        $t = $this->setUpBusiness();

        $this->artisan('isp:winback', ['tenant' => $t->id, '--apply' => true, '--per-day' => 1])->assertSuccessful();

        $leads = Lead::withoutGlobalScopes()->where('tenant_id', $t->id)->get()->keyBy('customer_phone');
        $this->assertEqualsCanonicalizing(['211900000001', '211900000002', '211900000003', '211900000007', '123456789012345'], $leads->keys()->all(),
            'scam-only, staff-alert, muted and "stop" numbers and WhatsApp\'s own account are left out');
        $this->assertStringContainsString('cannot be called', (string) $leads['123456789012345']->notes, 'a hidden number is flagged for the salesperson');
        $this->assertSame('winback · number hidden: use inbox', $leads['123456789012345']->tag, 'and tagged, so the legacy Leads page shows it beside its call link');
        $this->assertStringNotContainsString('cannot be called', (string) $leads['211900000001']->notes);
        $mary = $leads['211900000001'];
        $this->assertSame(['winback', 'winback', 'Starlink', 'Mary Akech'], [$mary->source, $mary->tag, $mary->interest, $mary->customer_name]);
        $this->assertNotNull($mary->owner_user_id, 'given to a salesperson');
        $this->assertSame('assigned', $mary->status);
        $owner = User::find($mary->owner_user_id);
        $this->assertStringContainsString("Hello Mary, this is {$owner->name} from {$t->name}.", (string) $mary->notes);
        $this->assertStringContainsString('WE NEVER ANSWERED', (string) $mary->notes);
        $this->assertSame((int) $mary->owner_user_id, (int) CustomerProfile::withoutGlobalScopes()->where('tenant_id', $t->id)->where('phone', '211900000001')->value('owner_user_id'), 'the customer now belongs to that salesperson');
        $this->assertStringContainsString('account manager', (string) $leads['211900000007']->notes, 'an existing customer hears from their account manager');
        foreach ($leads as $l) {
            $this->assertDoesNotMatchRegularExpression('/\$\s?\d|USD\s?\d/', (string) $l->notes, 'no amount in a first message');
        }

        // Spread: at most one due per salesperson per day; the best lead of each is due today.
        foreach ($leads->groupBy('owner_user_id') as $list) {
            $this->assertSame($list->count(), $list->pluck('next_followup_at')->map(fn ($d) => $d->toDateString())->unique()->count());
        }

        // One summary per salesperson; nothing sent to any customer.
        Bus::assertDispatchedTimes(NotifyOwner::class, $leads->pluck('owner_user_id')->unique()->count());
        Bus::assertNotDispatched(NotifyOwner::class, fn ($j) => str_starts_with((string) $j->to, '2119000'));

        $this->artisan('isp:winback', ['tenant' => $t->id, '--apply' => true])->assertSuccessful();
        $this->assertSame(5, Lead::withoutGlobalScopes()->where('tenant_id', $t->id)->count(), 're-running adds nothing');
    }

    /**
     * 1 Dec 2026: 158 of 168 leads said "cannot be called" although crm:recover-numbers had found most numbers,
     * and an existing customer moving their office was sent "are you still looking? quotation today".
     */
    public function test_refresh_gives_the_leads_their_number_and_the_right_kind_and_message(): void
    {
        Bus::fake([NotifyOwner::class]);
        $t = $this->setUpBusiness(true, [$this->rec('211900000008', 5, false, "I'm using Dishnet WiFi and I want to relocate the office")]);
        $sales = User::where('tenant_id', $t->id)->where('role', 'sales')->orderBy('id')->first();
        CustomerProfile::withoutGlobalScopes()->create(['tenant_id' => $t->id, 'phone' => '123456789012345', 'alt_phone' => '211933000001']);
        $lead = fn (string $phone, string $label, string $tag, string $extra = '') => Lead::create([
            'tenant_id' => $t->id, 'customer_phone' => $phone, 'intent' => 'lead', 'interest' => 'Internet', 'dedupe_key' => 'winback:' . $phone,
            'lead_score' => 80, 'message' => 'old', 'source' => 'winback', 'tag' => $tag, 'status' => 'assigned', 'owner_user_id' => $sales->id,
            'notes' => "WIN-BACK · {$label} · last wrote 26 Nov 2026{$extra}\nSuggested first message (edit it, then send it yourself from the inbox):\nHello, this is {$sales->name} from DishNet. You were asking about getting internet with us. Are you still looking? I can send you a quotation today and arrange the installation.",
            'next_followup_at' => now()->addDays(2)->setTime(9, 0),
        ]);
        $hidden = $lead('123456789012345', 'Asked about a service or price', 'winback · number hidden: use inbox',
            "\nWhatsApp hides this customer's phone number: message them from the ShopBot inbox (they cannot be called) and ask for a number to call.");
        $moving = $lead('211900000008', 'Was ready to buy, visit or be called', 'winback');
        $due = $moving->next_followup_at->toDateTimeString();

        $this->artisan('isp:winback', ['tenant' => $t->id, '--refresh' => true])
            ->expectsOutputToContain('Would update: 1 leads now have a number to call; kind of customer changed: 1 hot → existing_customer')
            ->assertSuccessful();
        $this->assertSame('winback · number hidden: use inbox', $hidden->fresh()->tag, 'a dry run changes nothing');

        $this->artisan('isp:winback', ['tenant' => $t->id, '--refresh' => true, '--apply' => true])->assertSuccessful();
        $h = $hidden->fresh();
        $this->assertSame('winback · chat id hidden: call +211933000001', $h->tag, 'the old Leads page builds its call link from the chat id: the tag gives the number (Codex on #185)');
        $this->assertStringContainsString('Their phone number is +211933000001', (string) $h->notes);
        $this->assertStringNotContainsString('cannot be called', (string) $h->notes);
        $m = $moving->fresh();
        $this->assertStringContainsString('WIN-BACK · Already a customer', (string) $m->notes);
        $this->assertStringContainsString('account manager', (string) $m->notes, 'their account manager, not "quotation today"');
        $this->assertStringNotContainsString('quotation today', (string) $m->notes);
        $this->assertSame([$sales->id, 'assigned', $due], [(int) $m->owner_user_id, $m->status, $m->next_followup_at->toDateTimeString()], 'owner, status and date kept');
        $this->assertSame(2, Lead::withoutGlobalScopes()->where('tenant_id', $t->id)->count(), 'nothing new created');
        Bus::assertNotDispatched(NotifyOwner::class);
    }

    private function addSales(Tenant $t): void
    {
        User::create(['tenant_id' => $t->id, 'name' => 'Akol Deng', 'role' => 'sales', 'phone' => '211922000001', 'email' => 'a' . $t->id . '@t.test', 'password' => 'secret']);
        User::create(['tenant_id' => $t->id, 'name' => 'Nyibol Garang', 'role' => 'sales', 'phone' => '211922000002', 'email' => 'n' . $t->id . '@t.test', 'password' => 'secret']);
    }

    /** Live, 17 Nov 2026: --apply ran before any salesperson existed; all 337 leads had no one to chase them. */
    public function test_with_no_salesperson_apply_refuses_and_assign_gives_them_out_later(): void
    {
        Bus::fake([NotifyOwner::class]);
        $t = $this->setUpBusiness(false);

        $this->artisan('isp:winback', ['tenant' => $t->id, '--apply' => true])->assertFailed();
        $this->assertSame(0, Lead::withoutGlobalScopes()->where('tenant_id', $t->id)->count(), 'nothing written without a salesperson');

        // What happened live: leads created with no one to own them.
        $this->artisan('isp:winback', ['tenant' => $t->id, '--apply' => true, '--allow-unassigned' => true])->assertSuccessful();
        $this->assertSame(5, Lead::withoutGlobalScopes()->where('tenant_id', $t->id)->whereNull('owner_user_id')->count());
        $this->artisan('isp:winback', ['tenant' => $t->id, '--assign' => true])->assertFailed();   // still nobody to give them to

        // A manager already worked one of them: its progress must survive the assignment.
        Lead::withoutGlobalScopes()->where('tenant_id', $t->id)->where('customer_phone', '211900000002')->update(['status' => 'contacted']);

        $this->addSales($t);
        Bus::fake([NotifyOwner::class]);
        $this->artisan('isp:winback', ['tenant' => $t->id, '--assign' => true])->expectsOutputToContain('[DRY RUN')->assertSuccessful();
        $this->assertSame(5, Lead::withoutGlobalScopes()->where('tenant_id', $t->id)->whereNull('owner_user_id')->count(), 'a dry run changes nothing');

        $this->artisan('isp:winback', ['tenant' => $t->id, '--assign' => true, '--apply' => true, '--per-day' => 1])->expectsOutputToContain('Assigned 5 win-back leads.')->assertSuccessful();
        $leads = Lead::withoutGlobalScopes()->where('tenant_id', $t->id)->get();
        $this->assertSame(0, $leads->whereNull('owner_user_id')->count());
        $this->assertSame(2, $leads->pluck('owner_user_id')->unique()->count(), 'shared between the two salespeople');
        foreach ($leads as $l) {
            $this->assertSame($l->customer_phone === '211900000002' ? 'contacted' : 'assigned', $l->status, 'new becomes assigned; a lead already contacted stays contacted');
            $this->assertStringNotContainsString('this is your salesperson from', (string) $l->notes);
            $this->assertStringContainsString('this is ' . User::find($l->owner_user_id)->name . ' from', (string) $l->notes);
        }
        foreach ($leads->groupBy('owner_user_id') as $list) {
            $this->assertSame($list->count(), $list->pluck('next_followup_at')->map(fn ($d) => $d->toDateString())->unique()->count(), 'at most one due a day');
        }
        Bus::assertDispatchedTimes(NotifyOwner::class, 2);   // one summary per salesperson
        $this->assertSame((int) $leads->firstWhere('customer_phone', '211900000001')->owner_user_id,
            (int) \App\Models\CustomerProfile::withoutGlobalScopes()->where('tenant_id', $t->id)->where('phone', '211900000001')->value('owner_user_id'), 'the customer is theirs too');

        $this->artisan('isp:winback', ['tenant' => $t->id, '--assign' => true, '--apply' => true])->expectsOutputToContain('0 win-back leads without a salesperson')->assertSuccessful();
    }

    public function test_only_an_internet_provider(): void
    {
        $t = Tenant::factory()->create(['settings' => ['vertical' => 'grocery']]);
        $this->artisan('isp:winback', ['tenant' => $t->id])->assertFailed();
    }
}
