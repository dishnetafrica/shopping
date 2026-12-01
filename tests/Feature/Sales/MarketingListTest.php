<?php

namespace Tests\Feature\Sales;

use App\Models\Conversation;
use App\Models\CustomerProfile;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsappChannel;
use App\Services\Relationship\RelationshipExtractor;
use App\Services\WhatsApp\EvolutionAdmin;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

/**
 * Customer data a business can market to (DishNet, 1 Dec 2026: "take all the numbers who sent a message to that
 * number in the last one year"). Names and numbers are test values.
 */
class MarketingListTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $t;

    private User $owner;

    private User $justus;

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    private function business(): void
    {
        $this->t = Tenant::factory()->create(['name' => 'DishNet', 'whatsapp_instance' => 'main_' . uniqid(), 'whatsapp_driver' => 'evolution',
            'settings' => ['vertical' => 'isp', 'currency' => 'USD', 'timezone' => 'Africa/Juba', 'owner_alert_phone' => '211900000100']]);
        $this->t->whatsapp_number = '211923400000';
        $this->t->save();
        app(TenantContext::class)->set($this->t->id);
        $this->owner = User::create(['tenant_id' => $this->t->id, 'name' => 'Owner Person', 'role' => 'owner', 'email' => 'o' . $this->t->id . '@t.test', 'password' => 'secret']);
        $this->justus = User::create(['tenant_id' => $this->t->id, 'name' => 'Justus', 'role' => 'sales', 'phone' => '211926134489', 'email' => 'j' . $this->t->id . '@t.test', 'password' => 'secret']);
        WhatsappChannel::create(['tenant_id' => $this->t->id, 'instance' => 'line3_' . $this->t->id, 'number' => '211921443003', 'driver' => 'evolution', 'is_primary' => false, 'active' => true]);
    }

    private function wrote(string $phone, int $daysAgo, int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            DB::table('messages')->insert(['tenant_id' => $this->t->id, 'customer_phone' => $phone, 'instance' => $this->t->whatsapp_instance,
                'direction' => 'in', 'sender' => 'customer', 'body' => 'How much is Starlink?', 'created_at' => now()->subDays($daysAgo)->subMinutes($i), 'updated_at' => now()]);
        }
    }

    private function profile(string $phone, array $attrs): CustomerProfile
    {
        $p = CustomerProfile::withoutGlobalScopes()->firstOrNew(['tenant_id' => $this->t->id, 'phone' => $phone]);
        $p->forceFill($attrs)->save();

        return $p;
    }

    public function test_everyone_who_wrote_in_the_year_with_a_number_to_reach_them_on(): void
    {
        $this->business();
        $this->wrote('211911000001', 10, 3);                                   // a plain chat
        $this->profile('211911000001', ['name' => 'Justus', 'owner_user_id' => $this->justus->id, 'stage' => 'QUOTED',
            'facts' => ['service_interest' => 'starlink', 'service_location' => 'Gudele 2', 'home_or_business' => 'business']]);
        $this->wrote('100051800064147', 20);                                   // hidden id, real number known
        Conversation::create(['tenant_id' => $this->t->id, 'customer_phone' => '100051800064147', 'instance' => $this->t->whatsapp_instance, 'state' => ['wa_hidden' => true], 'cart' => []]);
        $this->profile('100051800064147', ['name' => 'Deng Garang', 'alt_phone' => '211911000002']);
        $this->wrote('135030215028879', 30);                                   // hidden id, no number
        $this->wrote('211911000009', 400);                                     // more than a year ago
        $this->wrote('211921443003', 5);                                       // our own line
        $this->wrote('211926134489', 5);                                       // a salesperson's phone
        $this->wrote('211911000007', 5);                                       // opted out
        $this->profile('211911000007', ['marketing_opted_out_at' => now()]);
        $this->wrote('211911000008', 5);                                       // on the do-not-contact list only
        DB::table('comm_suppressions')->insert(['tenant_id' => $this->t->id, 'channel' => 'whatsapp', 'address' => '211911000008', 'reason' => 'unsubscribed', 'created_at' => now()]);

        $this->actingAs($this->owner);
        $res = $this->get('/api/v1/doc/marketing-list?days=365')->assertOk();
        $this->assertStringStartsWith('text/csv', (string) $res->headers->get('Content-Type'));
        $csv = (string) $res->getContent();
        $lines = array_values(array_filter(explode("\n", trim(ltrim($csv, "\xEF\xBB\xBF")))));

        $this->assertStringStartsWith('Name,"WhatsApp number","Number from",Area,"Interested in"', $lines[0]);
        $this->assertCount(3, $lines, 'two customers you can reach, newest first: ' . $csv);
        $this->assertStringContainsString(',+211911000001,chat,"Gudele 2",starlink,,business,', $lines[1]);
        $this->assertStringStartsWith(',', $lines[1], 'a customer is never called "Justus" (the salesperson)');
        $this->assertStringContainsString(',3,Justus,QUOTED,"not asked",211911000001', $lines[1]);
        $this->assertStringStartsWith('"Deng Garang",+211911000002,"given (WhatsApp hides the chat number)"', $lines[2]);
        foreach (['211911000009', '211921443003', '211926134489', '211911000007', '211911000008', '135030215028879'] as $not) {
            $this->assertStringNotContainsString($not, $csv, $not);
        }

        $all = (string) $this->get('/api/v1/doc/marketing-list?days=365&all=1')->getContent();
        $this->assertStringContainsString('none: WhatsApp hides it (reply in the chat)', $all, 'all=1 also lists the hidden ones, with their chat id');
        $this->assertStringContainsString('135030215028879', $all);

        $this->actingAs($this->justus);
        $this->get('/api/v1/doc/marketing-list')->assertForbidden();   // the whole contact list: owners and managers only
    }

    public function test_the_customer_list_leaves_out_our_own_numbers_and_offers_the_marketing_list(): void
    {
        $this->business();
        $this->profile('211923400000', ['name' => 'Oliver Ladu Remijo Jiggo']);   // the main line
        $this->profile('211921443003', ['name' => 'Anena']);                     // a line of ours
        $this->profile('211911000001', ['name' => 'Abany Mabior', 'facts' => ['service_location' => 'Munuki block C']]);

        $this->actingAs($this->owner);
        $screen = json_encode($this->getJson('/api/v1/workspace/customers')->assertOk()->json(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Abany Mabior', $screen);
        $this->assertStringContainsString('Munuki block C', $screen, 'where the service is wanted shows as the location');
        $this->assertStringNotContainsString('Oliver Ladu Remijo Jiggo', $screen);
        $this->assertStringNotContainsString('Anena', $screen);
        $this->assertStringContainsString('/api/v1/doc/marketing-list?days=365', $screen);
    }

    public function test_names_that_are_not_names_are_never_written_and_old_ones_are_cleared(): void
    {
        $this->business();
        $x = app(RelationshipExtractor::class);
        $c = Conversation::create(['tenant_id' => $this->t->id, 'customer_phone' => '211911000001', 'instance' => $this->t->whatsapp_instance, 'state' => [], 'cart' => []]);
        $p = $this->profile('211911000001', []);
        $x->apply($this->t, $p, $c, ['customer' => ['customer_name' => 'Justus']]);
        $this->assertNull($p->fresh()->name, 'the salesperson they greeted is not their name');
        $x->apply($this->t, $p, $c, ['customer' => ['customer_name' => 'their name if stated or clearly inferable, else ""']]);
        $this->assertNull($p->fresh()->name);
        $x->apply($this->t, $p, $c, ['customer' => ['customer_name' => 'Deng Garang']]);
        $this->assertSame('Deng Garang', $p->fresh()->name);

        $bad = [$this->profile('211911000002', ['name' => 'brother']), $this->profile('100051800064147', ['name' => '100051800064147']),
            $this->profile('211911000003', ['name' => 'their name if stated or clearly inferable, else ""'])];
        $good = $this->profile('211911000004', ['name' => 'Abany Mabior']);

        $this->artisan('crm:clean-customers', ['tenant' => $this->t->id])->expectsOutputToContain('3 names that are not names would be cleared')->assertSuccessful();
        $this->assertSame('brother', $bad[0]->fresh()->name, 'a dry run changes nothing');
        $this->artisan('crm:clean-customers', ['tenant' => $this->t->id, '--apply' => true])->assertSuccessful();
        foreach ($bad as $b) {
            $this->assertNull($b->fresh()->name);
        }
        $this->assertSame('Abany Mabior', $good->fresh()->name);
    }

    public function test_real_numbers_are_recovered_from_the_line_history(): void
    {
        $this->business();
        $this->profile('100051800064147', ['name' => 'Deng Garang']);                       // a customer, no number yet
        $this->profile('135030215028879', ['alt_phone' => '211911000099']);                  // a number staff typed
        $this->wrote('108066360029313', 3);                                                  // wrote, no profile yet
        $records = [
            ['key' => ['id' => 'a', 'remoteJid' => '100051800064147@lid', 'remoteJidAlt' => '211911000002@s.whatsapp.net']],
            ['key' => ['id' => 'b', 'remoteJid' => '211911000003@s.whatsapp.net', 'remoteJidAlt' => '135030215028879@lid']],
            ['key' => ['id' => 'c', 'remoteJid' => '108066360029313@lid', 'senderPn' => '256701000004@s.whatsapp.net']],
            ['key' => ['id' => 'd', 'remoteJid' => '199999999999999@lid', 'remoteJidAlt' => '211911000005@s.whatsapp.net']],   // never wrote to us
        ];
        $evo = Mockery::mock(EvolutionAdmin::class);
        $evo->shouldReceive('configured')->andReturn(true);
        $evo->shouldReceive('state')->andReturnUsing(fn ($i) => str_starts_with($i, 'line3_') ? 'missing' : 'open');
        $evo->shouldReceive('findMessages')->andReturnUsing(fn ($i, $page) => $page === 1 ? $records : []);
        $this->app->instance(EvolutionAdmin::class, $evo);

        $this->artisan('crm:recover-numbers', ['tenant' => $this->t->id])->expectsOutputToContain('3 are your customers: 1 already had a number, 2 would be saved')->assertSuccessful();
        $this->assertNull(CustomerProfile::withoutGlobalScopes()->where('phone', '100051800064147')->value('alt_phone'), 'a dry run saves nothing');

        $this->artisan('crm:recover-numbers', ['tenant' => $this->t->id, '--apply' => true])->assertSuccessful();
        $alt = fn ($p) => CustomerProfile::withoutGlobalScopes()->where('tenant_id', $this->t->id)->where('phone', $p)->value('alt_phone');
        $this->assertSame('211911000002', $alt('100051800064147'));
        $this->assertSame('256701000004', $alt('108066360029313'));
        $this->assertSame('211911000099', $alt('135030215028879'), 'a number staff typed is never replaced');
        $this->assertFalse(CustomerProfile::withoutGlobalScopes()->where('phone', '199999999999999')->exists(), 'no customer made up from the history');
    }
}
