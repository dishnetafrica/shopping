<?php declare(strict_types=1);
// Pure test: a customer's message that reached ShopBot late (App\Services\WhatsApp\LateArrival).
// DishNet, 1 Dec 2026: the main line passed messages on ~18 hours late.   php qa/late_arrival.php
require __DIR__ . '/../app/Services/WhatsApp/LateArrival.php';

use App\Services\WhatsApp\LateArrival as L;

$pass = 0; $fail = 0;
function chk(string $l, $g, $w): void {
    global $pass, $fail;
    if ($g === $w) { $pass++; echo "  [PASS] $l\n"; }
    else { $fail++; echo "  [FAIL] $l — got " . json_encode($g) . " want " . json_encode($w) . "\n"; }
}

$now = 1_800_000_000;
echo "== WhatsApp's send time, in any shape\n";
chk('seconds', L::seconds(1764500000), 1764500000);
chk('a numeric string', L::seconds('1764500000'), 1764500000);
chk('milliseconds', L::seconds(1764500000123), 1764500000);
chk('the {low,high} shape', L::seconds(['low' => 1764500000, 'high' => 0]), 1764500000);
chk('missing or junk: no time', [L::seconds(null), L::seconds(''), L::seconds('abc'), L::seconds(0)], [null, null, null, null]);

echo "== late or not\n";
chk('18 hours late', L::late(L::lateBy($now - 18 * 3600, $now)), true);
chk('10 minutes: late', L::late(L::lateBy($now - 600, $now)), true);
chk('9 minutes: not (queue, combining messages, a slow phone)', L::late(L::lateBy($now - 540, $now)), false);
chk('no time from WhatsApp: never late (no guessing)', [L::lateBy(null, $now), L::late(null)], [null, false]);
chk('a clock a little ahead never goes negative', L::lateBy($now + 30, $now), 0);

echo "== already answered by a person?\n";
$sent = $now - 18 * 3600;
chk('typed on the phone after the customer wrote', L::answeredSince([['sender' => 'human', 'at' => $sent + 300]], $sent), true);
chk('answered in the panel after', L::answeredSince([['sender' => 'agent', 'at' => $sent + 60]], $sent), true);
chk('a person\'s reply from BEFORE the message does not count', L::answeredSince([['sender' => 'human', 'at' => $sent - 60]], $sent), false);
chk('the bot\'s own reply never counts', L::answeredSince([['sender' => 'bot', 'at' => $sent + 60], ['sender' => 'system', 'at' => $sent + 90]], $sent), false);
chk('nothing sent', L::answeredSince([], $sent), false);

echo "== the late answer\n";
chk('starts with an apology', L::apologise('Starlink Mini is USD 400.'), "Sorry for our late reply.\n\nStarlink Mini is USD 400.");
chk('never twice', L::apologise('Sorry, we are closed on Sunday.'), 'Sorry, we are closed on Sunday.');
chk('an empty reply stays empty', L::apologise(''), '');

echo "== the alert\n";
$t = L::alertText('DishNet', '211923400000', 18 * 3600 + 600);
chk('which line', str_contains($t, 'DishNet: WhatsApp line (+211923400000) is passing customer messages on late'), true);
chk('how late, in words', str_contains($t, '18.2 hours after the customer sent them'), true);
chk('minutes when short', L::human(25 * 60), '25 minutes');
chk('how to fix it', [str_contains($t, 'log out every device'), str_contains($t, '*New link code*')], [true, true]);
chk('two late messages within 30 minutes, then at most every 2 hours', [L::ALERT_AFTER, L::COUNT_MINUTES, L::ALERT_EVERY_HOURS], [2, 30, 2]);

echo "\n" . ($fail ? "FAILURES" : "ALL PASS") . ": $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
