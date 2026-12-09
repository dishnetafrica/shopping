<?php declare(strict_types=1);
// Pure test of the quotation guards added after a live DishNet chat on 7 Dec 2026 (customer …7011):
//   - "here is your updated quotation" with no quotation made  → IspAutoQuote::claimsQuoteSent / withoutSentClaims
//   - 45 users quoted the Starlink Mini                         → IspQuotePlan::users, IspAutoQuote::miniTooSmall
//   - "USD 380 + USD 330 = USD 710" removed as an unknown price → IspReplyGuard::totals
// Framework-free.   php qa/isp_quote_guards.php
require __DIR__ . '/../app/Services/Travel/Conversation/ReplyGuard.php';
require __DIR__ . '/../app/Services/Isp/IspReplyGuard.php';
require __DIR__ . '/../app/Services/Isp/IspQuotePlan.php';
require __DIR__ . '/../app/Services/Isp/IspAutoQuote.php';

use App\Services\Isp\IspAutoQuote as A;
use App\Services\Isp\IspQuotePlan as P;
use App\Services\Isp\IspReplyGuard as G;

$pass = 0; $fail = 0;
function chk(string $l, $g, $w): void {
    global $pass, $fail;
    if ($g === $w) { $pass++; echo "  [PASS] $l\n"; }
    else { $fail++; echo "  [FAIL] $l — got " . json_encode($g) . " want " . json_encode($w) . "\n"; }
}

echo "== a quotation the model says is here, when none was made\n";
$live1 = "Sure — here is your updated quotation 📄\n\nThis includes the *Starlink Mini (Gen 4)* kit, *Starlink Residential Plan + High-Speed Boost*, and the *Anker SOLIX C200 DC Power Bank Station*.";
$live2 = "I apologize for the inconvenience! Let me resend the updated quotation for you.\n\nHere it is again:";
chk('live 20:28 "here is your updated quotation": a claim', A::claimsQuoteSent($live1), true);
chk('live 20:30 "resend the updated quotation": a claim', A::claimsQuoteSent($live2), true);
chk('the claim goes, the rest stays', A::withoutSentClaims($live1), 'This includes the *Starlink Mini (Gen 4)* kit, *Starlink Residential Plan + High-Speed Boost*, and the *Anker SOLIX C200 DC Power Bank Station*.');
chk('a question is not a claim', [A::claimsQuoteSent('Shall I send you an updated quotation with the power bank included?'), A::claimsQuoteSent('Would you like me to prepare a quotation?')], [false, false]);
chk('a summary is not a claim', A::claimsQuoteSent('Here is a summary of the items: the Mini kit and the plan.'), false);
chk('"I sent you the quotation": untrue with no quotation, true with one', [A::claimsQuoteSent('I have sent you the quotation earlier.', false), A::claimsQuoteSent('I have sent you the quotation earlier.', true)], [true, false]);
chk('"here is" is untrue even with an earlier quotation (none made now)', A::claimsQuoteSent($live1, true), true);
chk('a hidden marker line is not read', A::claimsQuoteSent("Thanks!\n<<ACCEPT_QUOTE {\"quote_no\":\"Q1\"}>>"), false);
chk('live 20:30 "Your order is confirmed": removed', A::withoutSentClaims('Great! Your order is confirmed. Here is the updated quotation 📄 Your salesperson will contact you tomorrow.', true), 'Great! Your salesperson will contact you tomorrow.');

echo "== two quotations in one reply (live, 8 Dec 2026)\n";
$live4 = "Thank you, Samuel Kenyi! I'll prepare the quotations for both options now.\n\nHere is your quotation for the Starlink Mini (Gen 4) kit 📄\n<<QUOTE {\"items\":[{\"name\":\"Starlink Mini (Gen 4)\",\"qty\":1}]}>>\nAnd here is your quotation for the Starlink Standard kit 📄\n\n\n<<QUOTE {\"customer_name\":\"Samuel Kenyi\",\"items\":[{\"name\":\"Starlink Standard\",\"qty\":1}]}>>\n\nIf you have any questions or need further assistance, feel free to ask!";
chk('both lines found, in order', array_map(fn ($b) => str_contains($b, 'Standard'), A::quoteBlocks($live4)), [false, true]);
chk('one line, no line', [count(A::quoteBlocks('ok <<QUOTE {"items":[]}>>')), count(A::quoteBlocks('no marker'))], [1, 0]);
chk('an unclosed last line is still found', count(A::quoteBlocks("text\n<<QUOTE {\"items\":[")), 1);
$plain = A::withoutMarkers($live4);
chk('no marker is left for the customer', [str_contains($plain, '<<'), str_contains($plain, 'QUOTE'), str_contains($plain, 'feel free to ask!')], [false, false, true]);
chk('an unclosed marker is removed to the end', A::withoutMarkers("Sure.\n<<QUOTE {\"items\":[{\"name\""), 'Sure.');
chk('the claims go too (the PDFs say it)', str_contains(A::withoutQuoteClaims($plain), 'here is your quotation'), false);
require_once __DIR__ . '/../app/Services/Travel/Conversation/TravelTurn.php';
chk('stripRetailMarkers removes every one, not only the first', \App\Services\Travel\Conversation\TravelTurn::stripRetailMarkers("a <<QUOTE {}>> b <<QUOTE {}>> c <<ORDER {}>> d <<ORDER {}>>"), 'a  b  c  d');

echo "== how many users\n";
chk('live: "18 people" then "let the number users reach 45"', P::users(['It can connect 18 people, and they may use it for their own coordination  purposes', "If that's so, let the number users reach 45 minimal"]), 45);
chk('"users will be about 40", "people up to 35"', [P::users(['users will be about 40']), P::users(['people up to 35'])], [40, 35]);
chk('no number of users', P::users(['for my family', 'Jonglei state']), 0);

echo "== the Mini for 30+ users (published: the Standard kit)\n";
$kits = ['Starlink Mini (Gen 4)', 'Starlink Standard Kit'];
$lines = ['Starlink Mini (Gen 4)', 'Starlink Residential Plan + High-Speed Boost'];
$texts = ['It can connect 18 people', 'let the number users reach 45 minimal', 'Yes'];
chk('live: 45 users on the Mini → offer the Standard', A::miniTooSmall($lines, $kits, 45, $texts, 30), ['kit' => 'Starlink Standard Kit', 'users' => 45]);
chk('18 users: the Mini is fine', A::miniTooSmall($lines, $kits, 18, $texts, 30), null);
chk('a clear choice of the Mini', [A::choseMini(['I want the mini']), A::choseMini(['Mini please']), A::choseMini(['The mini']), A::choseMini(['we will take the Starlink Mini kit']), A::choseMini(['Mini is fine for me'])], [true, true, true, true, true]);
chk('a question or a refusal is not a choice (Codex on #191)', [A::choseMini(['Is the mini enough for 45 users?']), A::choseMini(["I don't want the Mini"]), A::choseMini(['not the mini, something bigger']), A::choseMini(['what is the difference between mini and standard'])], [false, false, false, false]);
chk('a question about the Mini does not stop the Standard offer', A::miniTooSmall($lines, $kits, 45, ['Is the mini enough?', '45 users'], 30), ['kit' => 'Starlink Standard Kit', 'users' => 45]);
chk('they asked for the Mini by name: their choice stands', A::miniTooSmall($lines, $kits, 45, ['I want the mini', '45 users'], 30), null);
chk('the Standard already chosen', A::miniTooSmall(['Starlink Standard Kit', 'Starlink Residential Plan + High-Speed Boost'], $kits, 45, $texts, 30), null);
chk('no other kit to offer', A::miniTooSmall($lines, ['Starlink Mini (Gen 4)'], 45, $texts, 30), null);
chk('switched off (0)', A::miniTooSmall($lines, $kits, 45, $texts, 0), null);
chk('the message', sprintf(A::MINI_TOO_SMALL, 45, 'Starlink Standard Kit', 'Starlink Standard Kit'), 'For about 45 people using it at the same time, the *Starlink Standard Kit* is the right kit: the Mini is made for fewer users. Shall I prepare your quotation with the *Starlink Standard Kit* instead?');

echo "== a total of real prices\n";
$allowed = [380.0, 330.0, 70.0];
$live3 = "Here’s the total calculation for your order:\n- One-time charges: USD 380.00 + USD 330.00 = USD 710.00\nSo, the total one-time payment is **USD 710.00**, and the monthly charge is **USD 70.00**.";
$g = G::clean($live3, $allowed, []);
chk('live 20:33: the total stays', [$g['price_hits'], str_contains($g['reply'], 'USD 710.00')], [0, true]);
chk('2 kits: "2 x USD 380 = USD 760 in total"', G::clean('That is 2 x USD 380 = USD 760 in total.', $allowed, [])['price_hits'], 0);
chk('a made-up price equal to a sum, NOT in a total sentence: still removed', G::clean('Installation costs USD 450.', $allowed, [])['price_hits'], 1);
chk('a made-up total: still removed', G::clean('The total is USD 999.', $allowed, [])['price_hits'], 1);
chk('sums of 2 and 3, and quantities', [in_array(710.0, G::totals($allowed), true), in_array(780.0, G::totals($allowed), true), in_array(760.0, G::totals($allowed), true), in_array(999.0, G::totals($allowed), true)], [true, true, true, false]);

echo $fail ? "\n$pass pass, $fail fail\n" : "\nALL PASS: $pass passed, 0 failed\n";
exit($fail ? 1 : 0);
