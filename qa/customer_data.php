<?php declare(strict_types=1);
// Pure test: customer data a business can market to (DishNet, 1 Dec 2026: 362 of 500 customers had only a
// WhatsApp hidden id; names like "Justus", "brother" and the AI's own instruction).   php qa/customer_data.php
require __DIR__ . '/../app/Services/Crm/CustomerName.php';
require __DIR__ . '/../app/Services/Crm/NumberRecovery.php';
require __DIR__ . '/../app/Services/Crm/MarketingList.php';

use App\Services\Crm\CustomerName as N;
use App\Services\Crm\MarketingList as M;
use App\Services\Crm\NumberRecovery as R;

$pass = 0; $fail = 0;
function chk(string $l, $g, $w): void {
    global $pass, $fail;
    if ($g === $w) { $pass++; echo "  [PASS] $l\n"; }
    else { $fail++; echo "  [FAIL] $l — got " . json_encode($g) . " want " . json_encode($w) . "\n"; }
}

$staff = ['Justus Lado', 'Aida', 'Mecklyne', 'Bhavin MADLANI'];
echo "== a name, or something that only looks like one\n";
foreach (['Deng Garang', 'Abany Mabior', 'Chol Dout ochwong', 'جوزفينا ارنس', 'Dr. Kennedy Muni', 'Umbrella Engineering And Technology Company'] as $ok) {
    chk("\"$ok\" is a name", N::acceptable($ok, $staff, 'DishNet'), true);
}
foreach ([
    'their name if stated or clearly inferable, else ""' => 'the AI\'s own instruction',
    'Justus' => 'the salesperson they greeted (first name)',
    'Aida' => 'a salesperson',
    'Bhavin MADLANI' => 'the owner',
    'brother' => 'a relation', 'their brother' => 'a relation', 'brather' => 'a misspelt relation', 'My friend' => 'a relation',
    'H' => 'one letter', '100051800064147' => 'a hidden id\'s digits', '' => 'empty',
    'DishNet' => 'the business', 'DishNet Support' => 'the business', 'Unnamed' => 'a placeholder', 'Not provided' => 'a placeholder',
    'Customer' => 'a role', 'Hi' => 'a greeting',
] as $bad => $why) {
    chk("\"$bad\" is not a name ($why)", N::acceptable((string) $bad, $staff, 'DishNet'), false);
}
chk('a staff first name too short to trust does not block names', N::acceptable('Al Hassan', ['Al'], ''), true);

echo "== the hidden id behind a number, from the line's own history\n";
$recs = [
    ['key' => ['id' => '1', 'remoteJid' => '100051800064147@lid', 'remoteJidAlt' => '211911000002@s.whatsapp.net']],
    ['key' => ['id' => '2', 'remoteJid' => '211911000003@s.whatsapp.net', 'remoteJidAlt' => '135030215028879@lid']],   // the other way round
    ['key' => ['id' => '3', 'remoteJid' => '108066360029313@lid', 'senderPn' => '256701000004@s.whatsapp.net']],
    ['key' => ['id' => '4', 'remoteJid' => '109363574345940@lid']],                                                     // no number given
    ['key' => ['id' => '5', 'remoteJid' => '211911000005@s.whatsapp.net']],                                             // a plain chat
    ['key' => ['id' => '6', 'remoteJid' => '1203630@g.us', 'remoteJidAlt' => '120@lid']],
    'junk',
];
chk('pairs, either way round, senderPn too', R::pairs($recs), ['100051800064147' => '211911000002', '135030215028879' => '211911000003', '108066360029313' => '256701000004']);

echo "== the number to reach a customer on\n";
chk('a chat number', M::numberFor('211911000001', null, false), ['number' => '211911000001', 'from' => 'chat']);
chk('a hidden chat: the number WhatsApp gave', M::numberFor('100051800064147', '+211 911 000 002', true)['number'], '211911000002');
chk('a hidden chat with no number: none', M::numberFor('100051800064147', null, true)['number'], null);
chk('a chat WhatsApp shows keeps its own number, whatever other number staff typed', M::numberFor('211911000001', '211999999999', false), ['number' => '211911000001', 'from' => 'chat']);
chk('an old chat never marked hidden, 15 digits: hidden', M::numberFor('100051800064147', null, false)['number'], null);
chk('13 digits: hidden id', M::looksHidden('1366655242240'), true);
chk('13 digits from Nigeria: a number', M::looksHidden('2348031234567'), false);
chk('South Sudan, Uganda, Kenya numbers', [M::looksHidden('211921443004'), M::looksHidden('256701000004'), M::looksHidden('254712345678')], [false, false, false]);

echo "== consent and a safe spreadsheet\n";
chk('consent', [M::consent(null, null), M::consent('2026-11-01', null), M::consent('2026-11-01', '2026-11-20')], ['not asked', 'opted in', 'opted out']);
chk('a name can never run as a formula', [M::cell('=HYPERLINK("x")'), M::cell('+cmd'), M::cell('@SUM(1)')], ["'=HYPERLINK(\"x\")", "'+cmd", "'@SUM(1)"]);
chk('the number keeps its +', M::cell('+211911000001', true), '+211911000001');
$csv = M::csv([['Name' => 'Deng Garang', 'WhatsApp number' => '+211911000001', 'Number from' => 'chat', 'Interested in' => 'starlink', 'Messages from them' => 3]]);
chk('CSV: header then the row', explode("\n", trim($csv))[1], '"Deng Garang",+211911000001,chat,,starlink,,,,,3,,,,');
chk('CSV opens as UTF-8 in Excel', str_starts_with($csv, "\xEF\xBB\xBF"), true);

echo "\n" . ($fail ? "FAILURES" : "ALL PASS") . ": $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
