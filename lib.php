<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

defined('TG_API')    || define('TG_API', 'https://api.telegram.org');
defined('GRAPH_API') || define('GRAPH_API', 'https://graph.facebook.com');

date_default_timezone_set(TIMEZONE);

/* ---------------- config check ---------------- */
function config_missing(): array {
    $m = [];
    if (!preg_match('~^https://[^\s/]+(/[^\s]*)?$~', SITE_URL)) $m[] = 'SITE_URL';
    if (!preg_match('~^\d{6,12}:[A-Za-z0-9_-]{30,}$~', BOT_TOKEN)) $m[] = 'BOT_TOKEN';
    if (!preg_match('~^-100\d{5,}$~', CHANNEL_ID)) $m[] = 'CHANNEL_ID';
    if (!preg_match('~^[A-Za-z0-9]{20,}$~', SETUP_KEY)) $m[] = 'SETUP_KEY (20+ letters/numbers)';
    return $m;
}
function meta_ready(): bool {
    return (bool)preg_match('~^\d{5,}$~', META_PIXEL_ID) && META_ACCESS_TOKEN !== '';
}
function site_base(): string { return rtrim(SITE_URL, '/'); }
function webhook_secret(): string { return substr(hash('sha256', 'wh|' . BOT_TOKEN . '|' . SETUP_KEY), 0, 48); }
function key_ok(): bool {
    if (PHP_SAPI === 'cli') return true;
    return SETUP_KEY !== '' && hash_equals(SETUP_KEY, (string)($_GET['key'] ?? ''));
}
function is_admin(string $id): bool { return in_array($id, array_map('strval', ADMIN_IDS), true); }
function host_of(string $url): string {
    $h = strtolower((string)parse_url($url, PHP_URL_HOST));
    return preg_replace('~^www\.~', '', $h);
}

/* ---------------- logging ---------------- */
function debug_log(string $s): void {
    if (!DEBUG_LOG) return;
    ensure_data_dir();
    $f = DATA_DIR . '/debug.log';
    if (@filesize($f) > 2000000) @rename($f, DATA_DIR . '/debug.old.log');
    @file_put_contents($f, '[' . date('Y-m-d H:i:s') . '] ' . $s . "\n", FILE_APPEND | LOCK_EX);
}
function ensure_data_dir(): void {
    if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0755, true);
    if (!is_file(DATA_DIR . '/.htaccess')) @file_put_contents(DATA_DIR . '/.htaccess', "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
}

/* ---------------- HTTP ---------------- */
function http_post_json(string $url, array $payload, int $timeout = 15): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => $timeout,
    ]);
    $body = curl_exec($ch);
    $err  = $body === false ? curl_error($ch) : '';
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = is_string($body) ? json_decode($body, true) : null;
    return [$http, is_array($data) ? $data : null, $err];
}

/* Telegram API call.
   429 (Too Many Requests) aaye to Telegram ka bataya time ruk kar dobara try,
   par $maxWait seconds se zyada nahi. Network error par 2 baar aur try. */
function tg(string $method, array $params, int $maxWait = 20) {
    $url = TG_API . '/bot' . BOT_TOKEN . '/' . $method;
    $waited = 0; $tries = 0;
    while (true) {
        [$http, $d, $err] = http_post_json($url, $params);
        $tries++;
        if ($http === 429) {
            $ra = max(1, (int)($d['parameters']['retry_after'] ?? 1));
            if ($waited + $ra <= $maxWait) {
                usleep($ra * 1000000 + random_int(50000, 600000));
                $waited += $ra;
                continue;
            }
        } elseif (($http === 0 || $http >= 500) && $tries < 3) {
            usleep(600000);
            continue;
        }
        break;
    }
    if ($http !== 200 || empty($d['ok'])) {
        $desc = (string)($d['description'] ?? $err);
        throw new RuntimeException($method . ' HTTP ' . $http . ' ' . $desc, $http);
    }
    return $d['result'] ?? true;
}

/* ---------------- state (JSON + file lock) ---------------- */
function with_state(callable $fn) {
    ensure_data_dir();
    $lock = fopen(DATA_DIR . '/state.lock', 'c');
    if (!$lock) throw new RuntimeException('data folder not writable');
    flock($lock, LOCK_EX);
    try {
        $raw = @file_get_contents(STATE_FILE);
        $s = ($raw !== false && $raw !== '') ? json_decode($raw, true) : [];
        if (!is_array($s)) {
            @copy(STATE_FILE, DATA_DIR . '/state.corrupt-' . time() . '.json');
            $s = [];
        }
        $r = $fn($s);
        $tmp = STATE_FILE . '.tmp' . getmypid();
        if (@file_put_contents($tmp, json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false) {
            @rename($tmp, STATE_FILE);
        }
        return $r;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
function stat_bump(array &$s, string $k, int $n = 1): void {
    $d = date('Y-m-d');
    $s['stats'][$d][$k] = ($s['stats'][$d][$k] ?? 0) + $n;
}
function prune_state(array &$s): void {
    $now = time();
    foreach (($s['links'] ?? []) as $l => $v) {
        if ($now - (int)($v['created'] ?? $v['t'] ?? 0) > (LINK_EXPIRE_HOURS + 24) * 3600) unset($s['links'][$l]);
    }
    foreach (($s['visitors'] ?? []) as $k => $v) if ($now - (int)$v['t'] > 6 * 3600) unset($s['visitors'][$k]);
    foreach (($s['updates'] ?? []) as $k => $t) if ($now - (int)$t > 2 * 86400) unset($s['updates'][$k]);
    foreach (($s['leads'] ?? []) as $k => $t) if ($now - (int)$t > 120 * 86400) unset($s['leads'][$k]);
    $s['fallback_queue'] = array_values(array_filter($s['fallback_queue'] ?? [], fn($c) => $now - (int)$c['t'] < FALLBACK_MATCH_MINUTES * 60));
    $s['pool'] = array_values(array_filter($s['pool'] ?? [], fn($p) => $now - (int)$p['created'] < (LINK_EXPIRE_HOURS * 3600) / 2));
    $s['meta_queue'] = array_values(array_filter($s['meta_queue'] ?? [], fn($q) => $now - (int)$q['ev']['event_time'] < 6 * 86400 && (int)$q['tries'] < 8));
    if (!empty($s['stats'])) {
        ksort($s['stats']);
        while (count($s['stats']) > 90) array_shift($s['stats']);
    }
}

/* ---------------- invite links ---------------- */
function create_invite_link(string $tag, int $maxWait): string {
    $r = tg('createChatInviteLink', [
        'chat_id'              => CHANNEL_ID,
        'name'                 => substr($tag, 0, 32),
        'creates_join_request' => true,
        'expire_date'          => time() + LINK_EXPIRE_HOURS * 3600,
    ], $maxWait);
    return (string)$r['invite_link'];
}
/* Pool me links pehle se bana ke rakhna (cron/maintenance se) */
function fill_pool(int $maxNew = POOL_SIZE): array {
    $now = time();
    $need = with_state(function (&$s) { prune_state($s); return max(0, POOL_SIZE - count($s['pool'] ?? [])); });
    $need = min($need, $maxNew);
    $made = []; $err = '';
    for ($i = 0; $i < $need; $i++) {
        try { $made[] = ['link' => create_invite_link('pool-' . date('dHi') . '-' . $i, 6), 'created' => $now]; }
        catch (Throwable $e) { $err = $e->getMessage(); break; }
    }
    if ($made) with_state(function (&$s) use ($made) { foreach ($made as $m) $s['pool'][] = $m; stat_bump($s, 'pool_made', count($made)); });
    return [count($made), $need, $err];
}
/* Telegram dusre admin ke link ka aakhri hissa "..." se chhupa deta hai, isliye shuru ka hissa match karte hain */
function link_key(string $l): string {
    $l = strtolower(trim($l));
    $l = preg_replace('~^https?://~', '', $l);
    $l = preg_replace('~^(t\.me|telegram\.me)/(joinchat/|\+)~', '', $l);
    return rtrim(str_replace('…', '', $l), '.');
}
function is_fallback_link(string $got): bool {
    if (FALLBACK_INVITE_LINK === '' || $got === '') return false;
    $g = link_key($got); $f = link_key(FALLBACK_INVITE_LINK);
    return $g !== '' && strlen($g) >= 4 && strncmp($f, $g, strlen($g)) === 0;
}

/* ---------------- Meta Conversions API ---------------- */
function build_event(?array $click, string $userId, string $source): array {
    $ud = [
        'external_id' => [hash('sha256', $userId)],
        'country'     => [hash('sha256', strtolower(META_COUNTRY))],
    ];
    if (!empty($click['fbp'])) $ud['fbp'] = $click['fbp'];
    if (!empty($click['fbc'])) $ud['fbc'] = $click['fbc'];
    if (!empty($click['ip']))  $ud['client_ip_address'] = $click['ip'];
    if (!empty($click['ua']))  $ud['client_user_agent'] = $click['ua'];
    $web = !empty($click['ua']);
    $ev = [
        'event_name'    => META_EVENT_NAME,
        'event_time'    => time(),
        'event_id'      => 'tgjoin_' . $userId,
        'action_source' => $web ? 'website' : 'chat',
        'user_data'     => $ud,
        'custom_data'   => ['join_source' => $source],
    ];
    if ($web) $ev['event_source_url'] = (string)($click['url'] ?? SITE_URL);
    return $ev;
}
function meta_send(array $ev, string $testCode = META_TEST_EVENT_CODE): array {
    if (!meta_ready()) return [false, 'Meta pixel/token not set'];
    $body = ['data' => [$ev], 'access_token' => META_ACCESS_TOKEN];
    if ($testCode !== '') $body['test_event_code'] = $testCode;
    [$http, $d, $err] = http_post_json(GRAPH_API . '/' . META_API_VERSION . '/' . META_PIXEL_ID . '/events', $body, 20);
    if ($http === 200 && isset($d['events_received'])) return [true, 'events_received=' . $d['events_received']];
    return [false, 'HTTP ' . $http . ' ' . (string)($d['error']['message'] ?? $err)];
}
function meta_retry_queue(): array {
    if (!meta_ready()) return [0, 0];
    $items = with_state(function (&$s) { $q = $s['meta_queue'] ?? []; $s['meta_queue'] = []; return $q; });
    $ok = 0; $back = [];
    foreach ($items as $it) {
        [$sent, $info] = meta_send($it['ev']);
        if ($sent) { $ok++; debug_log('META RETRY OK user=' . $it['user']); }
        else { $it['tries'] = (int)$it['tries'] + 1; $it['err'] = $info; $back[] = $it; }
    }
    if ($back || $ok) with_state(function (&$s) use ($back, $ok) {
        foreach ($back as $b) $s['meta_queue'][] = $b;
        if ($ok) stat_bump($s, 'leads_sent', $ok);
        prune_state($s);
    });
    return [$ok, count($back)];
}

/* ---------------- misc ---------------- */
function client_ip(): string {
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'REMOTE_ADDR'] as $h) {
        $v = trim(explode(',', (string)($_SERVER[$h] ?? ''))[0]);
        if ($v !== '' && filter_var($v, FILTER_VALIDATE_IP)) return $v;
    }
    return '';
}
function clean_fb(string $v): string {
    $v = trim($v);
    return preg_match('~^fb\.\d\.\d{10,13}\.[A-Za-z0-9._-]{1,500}$~', $v) ? $v : '';
}
function stats_text(array $s): string {
    $keys = ['clicks' => 'Clicks', 'links_pool' => 'Link (ready pool)', 'links_live' => 'Link (live)', 'links_reused' => 'Same user again',
             'fallback' => 'Backup link diya', 'link_fail' => 'Link fail', 'requests' => 'Join requests', 'approved' => 'Approved',
             'leads_sent' => 'Meta ' . META_EVENT_NAME . ' sent', 'leads_failed' => 'Meta failed (retry)', 'left' => 'Left channel'];
    $out = '';
    foreach ([date('Y-m-d') => 'TODAY', date('Y-m-d', time() - 86400) => 'YESTERDAY'] as $d => $label) {
        $out .= "📊 $label ($d)\n";
        $st = $s['stats'][$d] ?? [];
        foreach ($keys as $k => $name) $out .= "  $name: " . (int)($st[$k] ?? 0) . "\n";
        $out .= "\n";
    }
    $out .= 'Ready links in pool: ' . count($s['pool'] ?? []) . '/' . POOL_SIZE . "\n";
    $out .= 'Meta retry queue: ' . count($s['meta_queue'] ?? []);
    return $out;
}
