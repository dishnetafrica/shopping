<?php declare(strict_types=1);
// Pure test: a customer who said yes and is giving their details (App\Services\Isp\ReadyToBuy).
// DishNet, 1 Dec 2026: Gatkuoth gave name, number, place, date and payment; nobody was told.   php qa/ready_to_buy.php
require __DIR__ . '/../app/Services/Isp/ReadyToBuy.php';

use App\Services\Isp\ReadyToBuy as R;

$pass = 0; $fail = 0;
function chk(string $l, $g, $w): void {
    global $pass, $fail;
    if ($g === $w) { $pass++; echo "  [PASS] $l\n"; }
    else { $fail++; echo "  [FAIL] $l — got " . json_encode($g) . " want " . json_encode($w) . "\n"; }
}

$ask = "Great choice! To proceed with the Starlink service, I need a few details:\n\n1. Your full name.\n2. Your phone number (confirming it's the one you're messaging from).\n3. Your preferred installation date and time.\n4. Your payment method (cash USD, cash SSP, bank transfer, or card).\n\nOnce I have this information, I'll hand you over to our sales team to finalize everything!";
echo "== we asked for the details of a sale\n";
chk('live: name, phone, installation date, payment', R::askedForDetails($ask), true);
chk('"what is your name and exact location?"', R::askedForDetails('Sure! What is your name and exact location?'), true);
chk('one question is not a checkout', [R::askedForDetails('Which area are you in?'), R::askedForDetails('May I have your name?')], [false, false]);
chk('an answer about plans is not an ask', R::askedForDetails('The Starlink Residential Plan is a monthly plan. Which service are you interested in?'), false);

echo "== they answered\n";
$live = ['Gatkuoth Nyak Gatkek', '0926033650', 'Gumbo', '1st December', 'SSP', 'No bank card'];
chk('live: their details, in six messages', R::gives($live), true);
chk('a plain "no" is not an answer', [R::gives(['No']), R::gives(['not now']), R::gives(["I'm not ready"])], [false, false, false]);
chk('"No bank card" among details is still an answer', R::gives(['Deng', 'No bank card']), true);
chk('turned down, in many words (Codex on #186)', [R::gives(['No thanks']), R::gives(['No, thank you']), R::gives(['Maybe later']), R::gives(["I'll think about it"]), R::gives(['Let me discuss with my wife first']), R::gives(['Not interested anymore']), R::gives(['too expensive for me'])], [false, false, false, false, false, false, false]);
chk('details then "I changed my mind" is not ready to buy', R::gives(['Deng', 'Munuki', 'sorry I changed my mind']), false);
chk('"Nyakuoth" or "Nov 5th" are not a "no"', [R::gives(['Nyakuoth Deng', 'Gudele']), R::gives(['Nov 5th', 'cash'])], [true, true]);
chk('nothing written', R::gives(['', '  ']), false);

echo "== the installation date they asked for\n";
$now = new DateTimeImmutable('2026-12-01 16:14', new DateTimeZone('Africa/Juba'));
chk('live: "1st December" asked on 1 December is today: too soon', [R::requestedDate($live, $now), R::tooSoon(R::requestedDate($live, $now), $now)], ['2026-12-01', true]);
chk('"today", "tomorrow"', [R::requestedDate(['install today please'], $now), R::requestedDate(['tomorrow is fine'], $now)], ['2026-12-01', '2026-12-02']);
chk('"December 5th" is ahead: not too soon', [R::requestedDate(['December 5th'], $now), R::tooSoon('2026-12-05', $now)], ['2026-12-05', false]);
chk('"28 November" is past', R::tooSoon(R::requestedDate(['28 November'], $now), $now), true);
chk('"10 January" in December is next year', R::requestedDate(['10 Jan'], $now), '2027-01-10');
chk('no date', [R::requestedDate(['Gumbo', 'SSP'], $now), R::tooSoon(null, $now)], [null, false]);

echo "\n" . ($fail ? "FAILURES" : "ALL PASS") . ": $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
