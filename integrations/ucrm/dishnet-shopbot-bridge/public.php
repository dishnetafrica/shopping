<?php
// dishnet-shopbot-bridge — the plugin's Public URL. PHP 7.4.
//
//   POST, signed by ShopBot (X-ShopBot-Signature)  {"action":"lookup","phone":…}            → the client's few facts
//                                                  {"action":"ticket","phone":…,"subject","body"} → a UCRM ticket
//   GET ?_clientId=N   (UISP client-page widget)   that client's recent WhatsApp conversation    — UISP admins only
//   GET ?check=PHONE                               what ShopBot would be told for that number    — UISP admins only
//   GET                                            whether the plugin is set up                   — UISP admins only
declare(strict_types=1);

require __DIR__ . '/src/Bridge.php';
require __DIR__ . '/src/Ucrm.php';

use DishNet\ShopBotBridge\Bridge;
use DishNet\ShopBotBridge\Ucrm;

$ucrm = new Ucrm(__DIR__);

function sb_json(array $d, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function sb_h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

/** The one client with this number, and their facts. */
function sb_lookup(Ucrm $ucrm, string $phone): array
{
    $last9 = Bridge::last9($phone);
    if ($last9 === '') {
        return ['ok' => true, 'match' => 'none'];
    }
    // UISP's client search does not find clients by phone: our own index of every client, each candidate re-read.
    $idx = $ucrm->freshIndex();
    if ($idx === null) {
        return ['ok' => false, 'error' => 'crm_unavailable'];
    }
    $m = Bridge::resolve($idx, $phone, function (int $id) use ($ucrm) {
        return $ucrm->get('clients/' . $id);
    });
    if ($m['match'] === 'error') {
        return ['ok' => false, 'error' => 'crm_unavailable'];
    }
    if ($m['match'] !== 'one') {
        return ['ok' => true, 'match' => $m['match']];
    }
    $id = (int) $m['client']['id'];
    $client = $m['client'];          // just read from UISP by resolve()
    $services = $ucrm->get('clients/services?clientId=' . $id) ?: [];
    $invoices = $ucrm->get('invoices?clientId=' . $id . '&statuses[]=1&statuses[]=2&limit=50') ?: [];
    $payments = $ucrm->get('payments?clientId=' . $id . '&createdDateFrom=' . gmdate('Y-m-d', time() - 400 * 86400) . '&limit=200') ?: [];
    if (!$payments) {
        // Nothing in the last 400 days: the real last payment may be older (Codex on #189), so look at all of them.
        $payments = $ucrm->get('payments?clientId=' . $id . '&limit=1000') ?: [];
    }

    return ['ok' => true, 'match' => 'one', 'clientId' => $id, 'client' => Bridge::facts($client, $services, $invoices, $payments)];
}

// ── ShopBot → plugin (signed) ─────────────────────────────────────────────────────────────────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_SERVER['HTTP_X_SHOPBOT_SIGNATURE'])) {
    $raw = (string) file_get_contents('php://input');
    $secret = trim((string) ($ucrm->config()['sharedSecret'] ?? ''));
    if (!Bridge::verify($secret, (string) ($_SERVER['HTTP_X_SHOPBOT_TIMESTAMP'] ?? ''), (string) $_SERVER['HTTP_X_SHOPBOT_SIGNATURE'], $raw, time())) {
        $ucrm->log('refused: bad or old signature');
        sb_json(['ok' => false, 'error' => 'unauthorised'], 401);
        exit;
    }
    $in = json_decode($raw, true);
    $in = is_array($in) ? $in : [];
    $action = (string) ($in['action'] ?? '');
    $phone = (string) ($in['phone'] ?? '');

    if ($action === 'lookup') {
        $r = sb_lookup($ucrm, $phone);
        $ucrm->log('lookup …' . substr(Bridge::digits($phone), -3) . ': ' . ($r['match'] ?? ($r['error'] ?? '?')));
        unset($r['clientId']);
        sb_json($r, $r['ok'] ? 200 : 502);
        exit;
    }
    if ($action === 'ticket') {
        $r = sb_lookup($ucrm, $phone);
        if (($r['match'] ?? '') !== 'one') {
            sb_json(['ok' => false, 'error' => 'no_single_client', 'match' => $r['match'] ?? null]);
            exit;
        }
        $res = $ucrm->post('ticketing/tickets', Bridge::ticket((int) $r['clientId'], (string) ($in['subject'] ?? ''), (string) ($in['body'] ?? '')));
        $id = (int) ($res['json']['id'] ?? 0);
        $ucrm->log('ticket for client ' . $r['clientId'] . ': HTTP ' . $res['code'] . ($id ? " #{$id}" : ' ' . $res['body']));
        sb_json($id ? ['ok' => true, 'ticketId' => $id] : ['ok' => false, 'error' => 'ticket_refused', 'status' => $res['code']], $id ? 200 : 502);
        exit;
    }
    sb_json(['ok' => false, 'error' => 'unknown_action'], 400);
    exit;
}

// ── Everything else: signed-in UISP administrators only ─────────────────────────────────────────────────────────
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; frame-ancestors 'self'");
if (!Bridge::isAdmin($ucrm->currentUser())) {
    http_response_code(403);
    echo '<p style="font:14px sans-serif;color:#666">Sign in to UISP as an administrator to see this.</p>';
    exit;
}
$css = 'body{font:13px/1.45 -apple-system,Segoe UI,Roboto,sans-serif;margin:0;padding:10px;color:#1d2433;background:#fff}'
    . '.m{max-width:80%;margin:4px 0;padding:6px 9px;border-radius:8px;white-space:pre-wrap;word-wrap:break-word}'
    . '.in{background:#f1f3f6}.out{background:#e3f4e8;margin-left:auto}.meta{font-size:11px;color:#6b7383}'
    . '.wrap{display:flex;flex-direction:column}.muted{color:#6b7383}pre{white-space:pre-wrap}';

if (isset($_GET['_clientId'])) {
    $client = $ucrm->get('clients/' . (int) $_GET['_clientId']);
    $phones = [];
    foreach ((array) ($client['contacts'] ?? []) as $ct) {
        if (Bridge::last9((string) ($ct['phone'] ?? '')) !== '') {
            $phones[] = Bridge::digits((string) $ct['phone']);
        }
    }
    echo '<!doctype html><meta charset="utf-8"><style>' . $css . '</style>';
    if (!$phones) {
        echo '<p class="muted">This client has no phone number, so there is no WhatsApp conversation to show.</p>';
        exit;
    }
    $d = $ucrm->conversation(array_slice(array_values(array_unique($phones)), 0, 5));
    if ($d === null) {
        echo '<p class="muted">ShopBot could not be reached. Check the plugin settings (ShopBot conversation URL, Shared secret).</p>';
        exit;
    }
    $msgs = (array) ($d['messages'] ?? []);
    if (!$msgs) {
        echo '<p class="muted">No WhatsApp messages with this client yet.</p>';
        exit;
    }
    echo '<div class="wrap">';
    foreach ($msgs as $m) {
        $out = ($m['dir'] ?? '') === 'out';
        $who = $out ? (($m['who'] ?? '') === 'human' ? 'Staff' : 'ShopBot') : 'Customer';
        echo '<div class="m ' . ($out ? 'out' : 'in') . '"><div class="meta">' . sb_h($who . ' · ' . (string) ($m['at'] ?? '') . ' · ' . (($m['line'] ?? '') === 'support' ? 'support line' : 'sales line'))
            . '</div>' . sb_h((string) ($m['text'] ?? '')) . '</div>';
    }
    echo '</div><script>window.scrollTo(0,document.body.scrollHeight)</script>';
    exit;
}

echo '<!doctype html><meta charset="utf-8"><title>DishNet ShopBot Bridge</title><style>' . $css . '</style><h3>DishNet ShopBot Bridge</h3>';
$cfg = $ucrm->config();
echo '<p>ShopBot conversation URL: ' . (trim((string) ($cfg['shopbotUrl'] ?? '')) !== '' ? 'set' : '<b>not set</b>')
    . ' · Shared secret: ' . (trim((string) ($cfg['sharedSecret'] ?? '')) !== '' ? 'set' : '<b>not set</b>') . '</p>';
$idx = isset($_GET['rebuild']) ? $ucrm->rebuildIndex() : $ucrm->index();
echo '<p>Phone index: ' . ($idx ? sb_h($idx['clients'] . ' clients, ' . count($idx['map']) . ' phone numbers, built ' . gmdate('Y-m-d H:i', (int) $idx['built']) . ' UTC' . (empty($idx['complete']) ? ' — INCOMPLETE' : '')) : '<b>not built yet</b>')
    . ' · <a href="?rebuild=1">Rebuild now</a></p>';
echo '<form method="get"><label>What would ShopBot be told for this WhatsApp number? <input name="check" value="' . sb_h((string) ($_GET['check'] ?? '')) . '" placeholder="211926000111"></label> <button>Check</button></form>';
if (isset($_GET['check']) && $_GET['check'] !== '') {
    echo '<pre>' . sb_h((string) json_encode(sb_lookup($ucrm, (string) $_GET['check']), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</pre>';
    echo '<p class="muted">Compare with the client in UISP before turning the support line on.</p>';
}
