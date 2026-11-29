<?php declare(strict_types=1);
// Pure test: is a salesperson's WhatsApp line dead? (App\Services\WhatsApp\LineHealth) Judged on its state only —
// never on how many messages it gets.   php qa/line_health.php
require __DIR__ . '/../app/Services/WhatsApp/LineHealth.php';

use App\Services\WhatsApp\LineHealth as H;

$pass = 0; $fail = 0;
function chk(string $l, $g, $w): void {
    global $pass, $fail;
    if ($g === $w) { $pass++; echo "  [PASS] $l\n"; }
    else { $fail++; echo "  [FAIL] $l — got " . json_encode($g) . " want " . json_encode($w) . "\n"; }
}

$now = 1_800_000_000;
echo "== up or down\n";
chk('open is up', H::up('open'), true);
chk('connecting (waiting for a link code), close, missing, unknown are down', [H::up('connecting'), H::up('close'), H::up('missing'), H::up(null)], [false, false, false, false]);
chk('missing = gone from Evolution, must be created again', [H::missing('missing'), H::missing('close')], [true, false]);

echo "== when to tell someone\n";
chk('just went down: not yet (a restart or reconnect)', H::alertDue($now - 60, $now), false);
chk('down 15 minutes: tell', H::alertDue($now - 15 * 60, $now), true);
chk('never seen down: no', H::alertDue(0, $now), false);
chk('then at most every 6 hours', H::ALERT_EVERY_HOURS, 6);

echo "== what they read\n";
$t = H::alertText('DishNet', '211921443003', 'Mecklyne');
chk('whose line, which number', str_contains($t, "DishNet: Mecklyne's WhatsApp line (+211921443003) is not connected"), true);
chk('what it means for customers', str_contains($t, 'Customers who message it get no reply'), true);
chk('how to fix it in V3, step by step', [str_contains($t, 'Settings → WhatsApp & bot → *New link code*'), str_contains($t, 'Link with phone number instead')], [true, true]);
chk('a line of the business (no salesperson)', str_contains(H::alertText('DishNet', '211921443009', null), "DishNet: WhatsApp line (+211921443009) is not connected"), true);

echo "\n" . ($fail ? "FAILURES" : "ALL PASS") . ": $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
