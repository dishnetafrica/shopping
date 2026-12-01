<?php

namespace Tests\Feature\Sales;

use App\Jobs\NotifyOwner;
use App\Jobs\ProcessIncomingMessage;
use App\Models\Message;
use App\Models\Tenant;
use App\Services\WhatsApp\LateReplyGuard;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A line passing customer messages on late (DishNet, 1 Dec 2026: the main line delivered them ~18 hours late and
 * the bot answered a day late, unnoticed). Names and numbers are test values.
 */
class LateArrivalTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    private function business(): Tenant
    {
        $t = Tenant::factory()->create(['whatsapp_instance' => 'main_' . uniqid(), 'whatsapp_driver' => 'evolution',
            'settings' => ['vertical' => 'isp', 'currency' => 'USD', 'timezone' => 'Africa/Juba', 'owner_alert_phone' => '211900000100']]);
        $t->whatsapp_number = '211923400000';
        $t->save();
        app(TenantContext::class)->set($t->id);

        return $t;
    }

    private function receive(Tenant $t, string $from, int $sentAt, string $text = 'What are the available data plans?'): void
    {
        $this->postJson('/api/webhook/whatsapp/evolution', ['event' => 'messages.upsert', 'instance' => $t->whatsapp_instance, 'data' => [
            'key' => ['remoteJid' => $from . '@s.whatsapp.net', 'fromMe' => false, 'id' => 'IN' . uniqid()],
            'message' => ['conversation' => $text], 'messageTimestamp' => $sentAt, 'pushName' => 'Customer',
        ]])->assertOk();
    }

    public function test_messages_that_arrive_hours_late_alert_the_business_once(): void
    {
        Bus::fake([ProcessIncomingMessage::class, NotifyOwner::class]);
        $t = $this->business();
        $sent = now()->getTimestamp() - 18 * 3600;

        $this->receive($t, '211911000001', $sent);
        $job = Bus::dispatched(ProcessIncomingMessage::class)->first();
        $this->assertSame($sent, $job->incoming['sent_at'], 'when the customer sent it reaches the message job');
        Bus::assertNotDispatched(NotifyOwner::class);   // one late message could be a phone that was off

        $this->receive($t, '211911000002', $sent + 60);
        $this->receive($t, '211911000003', $sent + 120);
        Bus::assertDispatched(NotifyOwner::class, fn ($j) => $j->to === '211900000100'
            && str_contains($j->text, 'WhatsApp line (+211923400000) is passing customer messages on late')
            && str_contains($j->text, 'hours after the customer sent them'));
        Bus::assertDispatchedTimes(NotifyOwner::class, 1);   // once, not per message
        $this->assertSame(3, DB::table('bot_events')->where('tenant_id', $t->id)->where('stage', 'wa_arrived_late')->count());
        $this->assertSame(3, count(Bus::dispatched(ProcessIncomingMessage::class)), 'every message is still answered');
    }

    public function test_messages_on_time_change_nothing(): void
    {
        Bus::fake([ProcessIncomingMessage::class, NotifyOwner::class]);
        $t = $this->business();
        foreach (['211911000001', '211911000002', '211911000003'] as $i => $p) {
            $this->receive($t, $p, now()->getTimestamp() - 20 - $i);
        }
        $this->postJson('/api/webhook/whatsapp/evolution', ['event' => 'messages.upsert', 'instance' => $t->whatsapp_instance, 'data' => [
            'key' => ['remoteJid' => '211911000009@s.whatsapp.net', 'fromMe' => false, 'id' => 'NOTIME'], 'message' => ['conversation' => 'Hi'],
        ]])->assertOk();

        Bus::assertNotDispatched(NotifyOwner::class);
        $this->assertSame(0, DB::table('bot_events')->where('tenant_id', $t->id)->where('stage', 'wa_arrived_late')->count());
        $this->assertNull(Bus::dispatched(ProcessIncomingMessage::class)->last()->incoming['sent_at'], 'no time from WhatsApp: never treated as late');
    }

    public function test_a_late_message_the_team_already_answered_by_hand_is_not_answered_again(): void
    {
        $t = $this->business();
        $g = app(LateReplyGuard::class);
        $sent = now()->getTimestamp() - 18 * 3600;
        $out = function (string $phone, string $sender, array $meta = [], ?int $createdAgoMin = null) use ($t) {
            $m = Message::create(['tenant_id' => $t->id, 'customer_phone' => $phone, 'instance' => $t->whatsapp_instance, 'direction' => 'out',
                'sender' => $sender, 'body' => 'Our team will call you.', 'meta' => $meta ?: null]);
            if ($createdAgoMin !== null) {
                $m->forceFill(['created_at' => now()->subMinutes($createdAgoMin)])->save();
            }
        };

        $out('211911000001', 'human', ['sent_at' => $sent + 600]);            // typed on the phone after; reached us late too
        $this->assertTrue($g->answeredByHand($t->id, '211911000001', $sent));

        $out('211911000002', 'human', ['sent_at' => $sent - 600]);            // typed before the customer's message
        $this->assertFalse($g->answeredByHand($t->id, '211911000002', $sent), 'what a person said BEFORE does not answer it');

        $out('211911000003', 'bot');
        $this->assertFalse($g->answeredByHand($t->id, '211911000003', $sent), 'the bot\'s own reply never counts');

        $out('211911000004', 'agent', [], 60);                                   // answered in the panel an hour ago
        $this->assertTrue($g->answeredByHand($t->id, '211911000004', $sent));

        // The message job: the guard runs after the takeover checks and before any answer; the answer apologises;
        // a reply typed on the phone keeps when it was really typed.
        $job = file_get_contents(app_path('Jobs/ProcessIncomingMessage.php'));
        $guard = strpos($job, '->answeredByHand($this->tenantId, $from, (int) $sentAt)');
        $this->assertNotFalse($guard);
        $this->assertGreaterThan(strpos($job, "'owner is handling this chat (recent manual reply)'"), $guard);
        $this->assertLessThan(strpos($job, '$reply = \App\Services\WhatsApp\LateArrival::apologise($reply);'), $guard);
        $this->assertLessThan(strpos($job, '$gateway->sendText($tenant->whatsapp_instance, $this->incoming[\'from\'], $reply);'),
            strpos($job, '$reply = \App\Services\WhatsApp\LateArrival::apologise($reply);'));
        $this->assertStringContainsString("'out', 'human', \$txt, null, null, \$typedAt)", $job);
    }

    public function test_ai_and_n8n_replies_to_a_late_message_get_one_apology_first(): void
    {
        $t = $this->business();
        $gw = new class implements \App\Contracts\WhatsAppGateway {
            public array $sent = [];
            public function sendText(string $i, string $to, string $m, ?array $q = null): array { $this->sent[] = [$to, $m]; return []; }
            public function sendImage(string $i, string $to, string $m, string $c = ''): array { return []; }
            public function markRead(string $i, string $id): void {}
            public function parseIncoming(array $payload): ?array { return null; }
            public function fetchContacts(string $i): array { return []; }
        };
        $convo = \App\Models\Conversation::create(['tenant_id' => $t->id, 'customer_phone' => '211911000001', 'instance' => $t->whatsapp_instance, 'state' => [], 'cart' => []]);
        $job = new ProcessIncomingMessage($t->id, 'evolution', ['instance' => $t->whatsapp_instance, 'from' => '211911000001']);
        $apologise = new \ReflectionMethod($job, 'lateApology');
        $apologise->setAccessible(true);

        $apologise->invoke($job, $t, $gw, $convo, '211911000001');
        $apologise->invoke($job, $t, $gw, $convo, '211911000001');   // the next message of the same late batch
        $this->assertSame([['211911000001', 'Sorry for our late reply.']], $gw->sent, 'once, not for every late message');
        $this->assertSame(1, Message::where('customer_phone', '211911000001')->where('body', 'Sorry for our late reply.')->count(), 'and it shows in the chat');

        // Wired before both brains that send their own replies (Codex on #183), and measured at the webhook.
        $src = file_get_contents(app_path('Jobs/ProcessIncomingMessage.php'));
        $this->assertLessThan(strpos($src, '$ok = app(\App\Services\Bot\AiBrain::class)->handle('), strpos($src, '$this->lateApology($tenant, $gateway, $convo, $from);   // the AI brain'));
        $n8n = strpos($src, '$this->forwardToN8n($tenant, $convo, $from, (string) $this->incoming[\'text\'], $trace);');
        $this->assertSame('$this->lateApology($tenant, $gateway, $convo, $from);', trim(substr($src, strrpos(substr($src, 0, $n8n), '$this->lateApology'), 54)));
        $this->assertStringContainsString("LateArrival::lateBy(\$sentAt, (int) (\$this->incoming['t_recv'] ?? time()))", $src);
    }
}
