<?php declare(strict_types=1);
// Pure test: the Technical support number answered by the bot (App\Services\Isp\IspSupportTurn).
// DishNet, 5 Dec 2026: +211 921 443 002 moves to ShopBot; engineers are alerted when a customer needs one.   php qa/isp_support_line.php
require __DIR__ . '/../app/Services/Isp/IspQuotePlan.php';
require __DIR__ . '/../app/Services/Isp/IspSupportTurn.php';
require __DIR__ . '/../app/Services/WhatsApp/WhatsAppLines.php';

use App\Services\Isp\IspSupportTurn as S;
use App\Services\WhatsApp\WhatsAppLines as L;

$pass = 0; $fail = 0;
function chk(string $l, $g, $w): void {
    global $pass, $fail;
    if ($g === $w) { $pass++; echo "  [PASS] $l\n"; }
    else { $fail++; echo "  [FAIL] $l — got " . json_encode($g) . " want " . json_encode($w) . "\n"; }
}

echo "== the hidden escalation line\n";
$r = "I'm sorry the internet is still down. An engineer from our support team will contact you during support hours.\n"
    . '<<ESCALATE {"service":"starlink","issue":"No internet","summary":"Dish shows offline since this morning, Munuki","tried":"Restarted the router"}>>';
$t = S::takeEscalation($r);
chk('the customer never sees it', $t['reply'], "I'm sorry the internet is still down. An engineer from our support team will contact you during support hours.");
chk('its fields are read', $t['escalation'], ['service' => 'starlink', 'issue' => 'No internet', 'summary' => 'Dish shows offline since this morning, Munuki', 'tried' => 'Restarted the router']);
chk('no line: no escalation, reply unchanged', S::takeEscalation('Please restart the router and tell me what the light shows.'), ['reply' => 'Please restart the router and tell me what the light shows.', 'escalation' => null]);
chk('a broken line still escalates, and is removed', S::takeEscalation("We will check.\n<<ESCALATE {not json}>>"), ['reply' => 'We will check.', 'escalation' => ['service' => 'unknown', 'issue' => '', 'summary' => '', 'tried' => '']]);
chk('a bare <<ESCALATE>> escalates', S::takeEscalation("An engineer will call you.\n<<ESCALATE>>")['escalation']['service'], 'unknown');
chk('an unknown service is "unknown"', S::takeEscalation('x <<ESCALATE {"service":"wimax"}>>')['escalation']['service'], 'unknown');
chk('a long summary is cut to 300', mb_strlen(S::takeEscalation('x <<ESCALATE {"summary":"' . str_repeat('a', 500) . '"}>>')['escalation']['summary']), 300);

echo "== no quotation from the support line\n";
chk('<<QUOTE>> is removed', S::withoutSalesMarkers("Our sales team can help with an upgrade: +211923400000.\n<<QUOTE {\"items\":[{\"name\":\"Starlink Mini\"}]}>>"), 'Our sales team can help with an upgrade: +211923400000.');
chk('<<ORDER>> and <<ACCEPT_QUOTE>> are removed', S::withoutSalesMarkers("Sure.\n<<ORDER {\"a\":1}>>\n<<ACCEPT_QUOTE>>"), 'Sure.');
chk('<<ESCALATE>> is left for takeEscalation', S::withoutSalesMarkers('ok <<ESCALATE {}>>'), 'ok <<ESCALATE {}>>');

echo "== a promise that an engineer will come back\n";
chk('"An engineer from our support team will contact you"', S::promisesEngineer('An engineer from our support team will contact you shortly.'), true);
chk('"our technician will visit"', S::promisesEngineer('Our technician will visit to check the dish.'), true);
chk('"the support team will call you"', S::promisesEngineer('The support team will call you today.'), true);
chk('a troubleshooting step is not a promise', S::promisesEngineer('Please unplug the router for 30 seconds and plug it back in.'), false);
chk('"engineers are busy" is not a promise', S::promisesEngineer('Our engineers are working on the area outage.'), false);

echo "== the engineers' alert\n";
$a = S::alertText('DishNet', '+211926000111', 'my internet is not working since morning', $t['escalation'], $t['reply']);
chk('says who and what', [str_contains($a, 'DishNet support: a customer needs an engineer'), str_contains($a, '+211926000111'), str_contains($a, 'Service: Starlink · No internet'), str_contains($a, 'Problem: Dish shows offline since this morning, Munuki'), str_contains($a, 'Already tried: Restarted the router')], [true, true, true, true, true]);
chk('quotes the customer and the bot', [str_contains($a, 'Customer: "my internet is not working since morning"'), str_contains($a, 'Bot: "I\'m sorry the internet')], [true, true]);
$b = S::alertText('DishNet', '+211926000111', 'hello?', null, 'Our support team will call you.');
chk('without the hidden line: no empty fields', [str_contains($b, 'Service:'), str_contains($b, 'Problem:'), str_contains($b, 'Customer: "hello?"')], [false, false, true]);

echo "== the engineers' numbers\n";
chk('written with spaces, commas, semicolons, new lines', S::numbers("+211 955 000 001, 211955000002\n0955 000 003; 12;211955000002"), ['211955000001', '211955000002', '0955000003']);
chk('none', S::numbers(''), []);

echo "== the rules the model is given\n";
foreach (['ONE question at a time', 'FIX ONLY WITH APPROVED STEPS', 'ask for a password', 'promise a refund, credit', 'CUSTOMER ACCOUNT FACTS', 'never prepare a quotation here', '<<ESCALATE', 'outrank every rule above, including SUPPORT', 'never send the customer to another support number'] as $p) {
    chk("rules say: {$p}", str_contains(S::RULES, $p), true);
}

echo "== \"Belongs to: Technical support\"\n";
chk('the choice', [L::isSupportChoice('Technical support'), L::isSupportChoice(' technical SUPPORT '), L::isSupportChoice('The business'), L::isSupportChoice('66 — Aida'), L::isSupportChoice(null)], [true, true, false, false, false]);
chk('no salesperson id is read from it', L::pickedId('Technical support'), null);

echo $fail ? "\n$pass pass, $fail fail\n" : "\nALL PASS: $pass passed, 0 failed\n";
exit($fail ? 1 : 0);
