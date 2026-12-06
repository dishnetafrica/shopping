<?php declare(strict_types=1);
// Pure test: the UISP plugin dishnet-shopbot-bridge and ShopBot's side of it (DishNet, 5 Dec 2026: "we have to go
// with CRM facts we have"). Numbers, names and amounts are test values.   php qa/ucrm_bridge.php
require __DIR__ . '/../integrations/ucrm/dishnet-shopbot-bridge/src/Bridge.php';
require __DIR__ . '/../app/Services/Isp/UcrmBridge.php';
require __DIR__ . '/../app/Services/Isp/UcrmFacts.php';

use App\Services\Isp\UcrmBridge as S;
use App\Services\Isp\UcrmFacts as F;
use DishNet\ShopBotBridge\Bridge as P;

$pass = 0; $fail = 0;
function chk(string $l, $g, $w): void {
    global $pass, $fail;
    if ($g === $w) { $pass++; echo "  [PASS] $l\n"; }
    else { $fail++; echo "  [FAIL] $l — got " . json_encode($g) . " want " . json_encode($w) . "\n"; }
}

echo "== one signature, both sides\n";
$secret = str_repeat('ab', 32);
$body = '{"action":"lookup","phone":"211926000111"}';
chk('ShopBot and the plugin sign the same way', S::sign($secret, 1764970000, $body), P::sign($secret, 1764970000, $body));
chk('the plugin accepts what ShopBot signed', P::verify($secret, '1764970000', S::sign($secret, 1764970000, $body), $body, 1764970100), true);
chk('ShopBot accepts what the plugin signed', S::verify($secret, '1764970000', P::sign($secret, 1764970000, 'phones=211926000111'), 'phones=211926000111', 1764970000), true);
chk('a changed body is refused', P::verify($secret, '1764970000', S::sign($secret, 1764970000, $body), str_replace('111', '222', $body), 1764970000), false);
chk('another secret is refused', P::verify(str_repeat('cd', 32), '1764970000', S::sign($secret, 1764970000, $body), $body, 1764970000), false);
chk('older than 5 minutes is refused (both sides)', [P::verify($secret, '1764970000', S::sign($secret, 1764970000, $body), $body, 1764970301), S::verify($secret, '1764970000', S::sign($secret, 1764970000, $body), $body, 1764970301)], [false, false]);
chk('no secret, no timestamp, no signature: refused', [P::verify('', '1764970000', 'x', $body, 1764970000), P::verify($secret, 'abc', S::sign($secret, 0, $body), $body, 1764970000), S::verify($secret, '1764970000', '', $body, 1764970000)], [false, false, false]);

echo "== which client has this WhatsApp number\n";
$deng = ['id' => 7, 'firstName' => 'Deng', 'contacts' => [['phone' => '0926 000 111'], ['phone' => '']]];
$ayen = ['id' => 9, 'firstName' => 'Ayen', 'contacts' => [['phone' => '+211-926-000-222']]];
$shared = ['id' => 12, 'companyName' => 'Juba Lodge', 'contacts' => [['phone' => '211926000111']]];
chk('the last 9 digits, any format', [P::last9('+211 926 000 111'), P::last9('0926000111'), P::last9('12345')], ['926000111', '926000111', '']);
$m = P::match([$deng, $ayen], '211926000111');
chk('exactly one client: matched', [$m['match'], $m['client']['id']], ['one', 7]);
chk('nobody', P::match([$ayen], '211926000111'), ['match' => 'none', 'client' => null]);
chk('two clients with the number: no facts for either', P::match([$deng, $shared], '211926000111'), ['match' => 'many', 'client' => null]);
chk('a number that only starts the same is not a match', P::match([['id' => 3, 'contacts' => [['phone' => '2119260001119']]]], '211926000111')['match'], 'none');
chk('too short a number matches nobody', P::match([['id' => 3, 'contacts' => [['phone' => '']]]], '111')['match'], 'none');

echo "== the phone index of every client (UISP search does not find phones)\n";
$all = [];
for ($i = 1; $i <= 230; $i++) { $all[] = ['id' => 1000 + $i, 'contacts' => [['phone' => '211955' . str_pad((string) $i, 6, '0', STR_PAD_LEFT)]]]; }
$all[] = $deng;
$all[] = ['id' => 21, 'contacts' => [['phones' => [['number' => '+211 926 000 333']]]]];
$asked = [];
$pager = function (int $limit, int $offset) use ($all, &$asked) { $asked[] = $offset; return array_slice($all, $offset, $limit); };
$idx = P::buildIndex($pager, 1764970000);
chk('every page read, to the short one', [$asked, $idx['clients'], $idx['complete']], [[0, 100, 200], 232, true]);
chk('a number maps to its client(s)', [$idx['map']['926000111'], $idx['map']['926000333'], isset($idx['map']['926000999'])], [[7], [21], false]);
chk('a page that fails: no index', P::buildIndex(function () { return null; }, 1), null);
$huge = function (int $limit, int $offset) { $o = []; for ($i = 0; $i < $limit; $i++) { $o[] = ['id' => $offset + $i + 1, 'contacts' => []]; } return $o; };
chk('more clients than it may read: marked incomplete', P::buildIndex($huge, 1)['complete'], false);

echo "== each candidate is read again before it counts\n";
$byId = [7 => $deng, 12 => $shared, 21 => $all[231]];
$get = function (int $id) use (&$byId) { return $byId[$id] ?? null; };
chk('one client: one', P::resolve($idx, '0926000111', $get)['client']['id'], 7);
chk('number not in the index: none', P::resolve($idx, '211926000999', $get)['match'], 'none');
chk('two clients in the index: many', P::resolve(['complete' => true, 'map' => ['926000111' => [7, 12]]], '211926000111', $get)['match'], 'many');
chk('the number has since left that client: none (stale index never trusted)', P::resolve(['complete' => true, 'map' => ['926000111' => [21]]], '211926000111', $get)['match'], 'none');
chk('stale second candidate dropped: still one', P::resolve(['complete' => true, 'map' => ['926000111' => [7, 21]]], '211926000111', $get)['client']['id'], 7);
chk('a client that cannot be read: error, never a guess', P::resolve(['complete' => true, 'map' => ['926000111' => [99]]], '211926000111', $get)['match'], 'error');
chk('an incomplete index: many (cannot be sure)', P::resolve(['complete' => false, 'map' => ['926000111' => [7]]], '211926000111', $get)['match'], 'many');
chk('more than 5 candidates: many', P::resolve(['complete' => true, 'map' => ['926000111' => [1, 2, 3, 4, 5, 6]]], '211926000111', $get)['match'], 'many');
chk('the index read back from its JSON file still works', P::resolve(json_decode((string) json_encode($idx), true), '+211 926 000 111', $get)['client']['id'], 7);
chk('numbers under contacts[].phones count too', P::phonesOf($all[231]), ['926000333']);

echo "== the facts the plugin returns\n";
$client = ['id' => 7, 'firstName' => 'Deng', 'lastName' => 'Garang', 'street1' => 'Plot 4', 'email' => 'x@y.z', 'accountOutstanding' => 140.0, 'accountCredit' => 0,
    'currencyCode' => 'USD', 'hasSuspendedService' => true];
$services = [['servicePlanName' => 'Starlink Residential', 'status' => 1], ['name' => 'Fiber 10 Mbps', 'status' => 3], ['status' => 1]];
$invoices = [['amountToPay' => 70, 'dueDate' => '2026-11-01T00:00:00+0000'], ['amountToPay' => 70, 'dueDate' => '2026-10-01T00:00:00+0000'], ['amountToPay' => 0, 'dueDate' => '2026-09-01T00:00:00+0000']];
$payments = [['amount' => 70, 'currencyCode' => 'USD', 'createdDate' => '2026-09-03T10:00:00+0000'], ['amount' => 50, 'currencyCode' => 'USD', 'createdDate' => '2026-10-02T08:00:00+0000']];
$f = P::facts($client, $services, $invoices, $payments);
chk('name, services, owed, unpaid, oldest due, last payment, suspended', $f, [
    'firstName' => 'Deng',
    'services' => [['plan' => 'Starlink Residential', 'active' => true], ['plan' => 'Fiber 10 Mbps', 'active' => false]],
    'outstanding' => 140.0, 'currency' => 'USD', 'unpaidInvoices' => 2, 'oldestDue' => '2026-10-01',
    'lastPayment' => ['amount' => 50.0, 'currency' => 'USD', 'date' => '2026-10-02'], 'suspended' => true,
]);
chk('never the surname, address or email', [isset($f['lastName']), isset($f['street1']), isset($f['email'])], [false, false, false]);
chk('a company: its name', P::facts(['companyName' => 'Juba Lodge'], [], [], [])['firstName'], 'Juba Lodge');
chk('no suspension flag from UISP: none claimed', array_key_exists('suspended', P::facts(['firstName' => 'A'], [], [], [])), false);
chk('no payments: none', P::facts(['firstName' => 'A'], [], [], [])['lastPayment'], null);

echo "== who may see the widget\n";
chk('an admin with client access', P::isAdmin(['isClient' => false, 'permissions' => ['clients/clients' => 'view']]), true);
chk('a client, no client access, nobody', [P::isAdmin(['isClient' => true, 'clientId' => 7, 'permissions' => []]), P::isAdmin(['isClient' => false, 'permissions' => ['clients/clients' => 'denied']]), P::isAdmin(null)], [false, false, false]);

echo "== the ticket\n";
chk('admin-only, for the client', P::ticket(7, 'WhatsApp: No internet', 'Problem: offline'), ['subject' => 'WhatsApp: No internet', 'clientId' => 7, 'public' => false,
    'activity' => [['public' => false, 'comment' => ['body' => 'Problem: offline']]]]);

echo "== what the support bot is told (ShopBot)\n";
$b = F::format(['ok' => true, 'match' => 'one', 'client' => $f]);
foreach (['Name on the account: Deng', 'Services: Starlink Residential (active); Fiber 10 Mbps (not active)', 'A service on this account is SUSPENDED.',
    'Amount owed: USD 140.00 (2 unpaid invoices, oldest due 2026-10-01)', 'Last payment: USD 50.00 on 2026-10-02', 'the only account facts you may state', 'escalate'] as $want) {
    chk("says: {$want}", str_contains($b, $want), true);
}
$paid = F::format(['match' => 'one', 'client' => ['firstName' => 'Ayen', 'services' => [], 'outstanding' => 0, 'currency' => 'USD', 'lastPayment' => null, 'suspended' => false]]);
chk('nothing owed, no payment, not suspended', [str_contains($paid, 'Amount owed: nothing'), str_contains($paid, 'Last payment: none recorded'), str_contains($paid, 'No service on this account is suspended.'), str_contains($paid, 'Services: none on the account')], [true, true, true, true]);
chk('no suspension flag: nothing said either way', str_contains(F::format(['match' => 'one', 'client' => ['firstName' => 'A']]), 'suspended'), false);
foreach (['none' => 'no client in our CRM has this WhatsApp number', 'many' => 'more than one client', 'hidden' => 'WhatsApp hides this chat', 'error' => 'could not be reached'] as $k => $want) {
    $t = F::format(['match' => $k]);
    chk("{$k}: no facts, and says why", [str_contains($t, $want), str_contains($t, 'Amount owed')], [true, false]);
}
chk('a stray currency or date is not passed on', [str_contains(F::format(['match' => 'one', 'client' => ['currency' => '<b>USD', 'outstanding' => 5, 'oldestDue' => 'soon', 'unpaidInvoices' => 1]]), 'Amount owed: 5.00 (1 unpaid invoice)'), str_contains(F::format(['match' => 'one', 'client' => ['oldestDue' => 'soon', 'outstanding' => 5, 'unpaidInvoices' => 1]]), 'soon')], [true, false]);

echo $fail ? "\n$pass pass, $fail fail\n" : "\nALL PASS: $pass passed, 0 failed\n";
exit($fail ? 1 : 0);
