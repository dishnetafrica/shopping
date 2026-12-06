<?php
// PHP 7.4. The UISP API (with the plugin's own app key from ucrm.json) and the signed call to ShopBot.
declare(strict_types=1);

namespace DishNet\ShopBotBridge;

final class Ucrm
{
    /** @var array */
    private $ucrm;

    /** @var string */
    private $root;

    public function __construct(string $root)
    {
        $this->root = $root;
        $u = is_file($root . '/ucrm.json') ? json_decode((string) file_get_contents($root . '/ucrm.json'), true) : null;
        $this->ucrm = is_array($u) ? $u : [];
    }

    /** The plugin settings typed in UISP (data/config.json). */
    public function config(): array
    {
        $f = $this->root . '/data/config.json';
        $c = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;

        return is_array($c) ? $c : [];
    }

    public function log(string $line): void
    {
        @file_put_contents($this->root . '/data/plugin.log', gmdate('Y-m-d H:i:s') . ' ' . $line . PHP_EOL, FILE_APPEND);
    }

    private function base(string $version): string
    {
        $url = (string) ($this->ucrm['ucrmLocalUrl'] ?? ($this->ucrm['ucrmPublicUrl'] ?? ''));

        return $url === '' ? '' : rtrim($url, '/') . '/api/' . $version . '/';
    }

    /** GET from the UCRM API; null on any failure. */
    public function get(string $path, string $version = 'v2.1'): ?array
    {
        $r = $this->request('GET', $this->base($version) . ltrim($path, '/'), null);

        return $r['code'] >= 200 && $r['code'] < 300 && is_array($r['json']) ? $r['json'] : null;
    }

    /** @return array{code:int,json:?array,body:string} */
    public function post(string $path, array $body, string $version = 'v1.0'): array
    {
        return $this->request('POST', $this->base($version) . ltrim($path, '/'), $body);
    }

    private function request(string $method, string $url, ?array $body): array
    {
        $key = (string) ($this->ucrm['pluginAppKey'] ?? '');
        if ($key === '' || strpos($url, 'http') !== 0) {
            return ['code' => 0, 'json' => null, 'body' => 'not configured'];
        }
        $ch = curl_init($url);
        $headers = ['X-Auth-App-Key: ' . $key, 'Accept: application/json'];
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_CUSTOMREQUEST => $method];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($body);
            $headers[] = 'Content-Type: application/json';
        }
        if (strpos($url, 'https://localhost') === 0 || strpos($url, 'https://127.0.0.1') === 0) {
            $opts[CURLOPT_SSL_VERIFYPEER] = false;            // UISP's own local URL: a self-signed certificate
            $opts[CURLOPT_SSL_VERIFYHOST] = 0;
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        $res = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $res = is_string($res) ? $res : '';
        $json = json_decode($res, true);

        return ['code' => $code, 'json' => is_array($json) ? $json : null, 'body' => substr($res, 0, 300)];
    }

    /** The phone index of every client (Bridge::buildIndex), kept in data/phone_index.json; null when none yet. */
    public function index(): ?array
    {
        $f = $this->root . '/data/phone_index.json';
        $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;

        return is_array($d) && isset($d['built'], $d['map']) ? $d : null;
    }

    /** Read every client from UISP and save a new phone index; null when UISP did not answer. */
    public function rebuildIndex(): ?array
    {
        $ucrm = $this;
        $idx = Bridge::buildIndex(function (int $limit, int $offset) use ($ucrm) {
            return $ucrm->get('clients?limit=' . $limit . '&offset=' . $offset);
        }, time());
        if ($idx === null) {
            $this->log('index: UISP did not answer');

            return null;
        }
        @mkdir($this->root . '/data', 0775, true);
        $tmp = $this->root . '/data/phone_index.json.tmp';
        if (@file_put_contents($tmp, json_encode($idx)) !== false) {
            @rename($tmp, $this->root . '/data/phone_index.json');
        }
        $this->log('index: ' . $idx['clients'] . ' clients, ' . count($idx['map']) . ' numbers' . ($idx['complete'] ? '' : ' (INCOMPLETE: too many clients)'));

        return $idx;
    }

    /**
     * The index, rebuilt first when missing or older than Bridge::INDEX_MAX_AGE. Null when it is out of date and
     * cannot be rebuilt: an old index could call a new customer's number "no client" (Codex on #190).
     */
    public function freshIndex(): ?array
    {
        $idx = $this->index();
        if ($idx === null || time() - (int) $idx['built'] > Bridge::INDEX_MAX_AGE) {
            return $this->rebuildIndex();
        }

        return $idx;
    }

    /** The signed-in UISP user (null when not signed in), from /current-user with the browser's UISP cookies. */
    public function currentUser(): ?array
    {
        $cookies = [];
        foreach (['nms-crm-php-session-id', 'nms-session', 'PHPSESSID'] as $name) {
            $v = (string) ($_COOKIE[$name] ?? ($_COOKIE[str_replace('-', '_', $name)] ?? ''));
            if ($v !== '') {
                $cookies[] = $name . '=' . preg_replace('/[^A-Za-z0-9._\-]/', '', $v);
            }
        }
        if (!$cookies) {
            return null;
        }
        foreach (array_unique(array_filter([(string) ($this->ucrm['ucrmLocalUrl'] ?? ''), (string) ($this->ucrm['ucrmPublicUrl'] ?? '')])) as $base) {
            $ch = curl_init(rtrim($base, '/') . '/current-user');
            $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_HTTPHEADER => ['Accept: application/json', 'Cookie: ' . implode('; ', $cookies)]];
            if (strpos($base, 'https://localhost') === 0 || strpos($base, 'https://127.0.0.1') === 0) {
                $opts[CURLOPT_SSL_VERIFYPEER] = false;
                $opts[CURLOPT_SSL_VERIFYHOST] = 0;
            }
            curl_setopt_array($ch, $opts);
            $res = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $u = is_string($res) ? json_decode($res, true) : null;
            if ($code === 200 && is_array($u)) {
                return $u;
            }
        }

        return null;
    }

    /** The client's recent WhatsApp conversation from ShopBot (signed GET); null on failure. */
    public function conversation(array $phones): ?array
    {
        $cfg = $this->config();
        $url = trim((string) ($cfg['shopbotUrl'] ?? ''));
        $secret = trim((string) ($cfg['sharedSecret'] ?? ''));
        if (strpos($url, 'https://') !== 0 || strpos($url, '?') !== false || $secret === '') {
            return null;
        }
        $query = http_build_query(['phones' => implode(',', $phones)]);
        $ts = time();
        $ch = curl_init($url . '?' . $query);              // the signature covers exactly this query string
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'X-ShopBot-Timestamp: ' . $ts,
            'X-ShopBot-Signature: ' . Bridge::sign($secret, $ts, $query),
        ]]);
        $res = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $d = is_string($res) ? json_decode($res, true) : null;
        if ($code !== 200 || !is_array($d)) {
            $this->log('widget: ShopBot answered HTTP ' . $code);

            return null;
        }

        return $d;
    }
}
