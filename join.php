<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out(array $d, int $code = 200): void {
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(['ok' => false, 'error' => 'POST required'], 405);
if (config_missing()) out(['ok' => false, 'error' => 'Setup incomplete'], 500);

/* Sirf apni website se aayi request */
$site   = host_of(SITE_URL);
$origin = (string)($_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? ''));
if ($origin !== '' && host_of($origin) !== $site) out(['ok' => false, 'error' => 'Invalid origin'], 403);

$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) $in = [];

$pageUrl = substr((string)($in['page_url'] ?? ''), 0, 1500);
if ($pageUrl === '' || host_of($pageUrl) !== $site) $pageUrl = SITE_URL;

$fbp = clean_fb((string)($in['fbp'] ?? ''));
$fbc = clean_fb((string)($in['fbc'] ?? ''));
parse_str((string)parse_url($pageUrl, PHP_URL_QUERY), $q);
$fbclid = (string)($q['fbclid'] ?? '');
if ($fbc === '' && preg_match('~^[A-Za-z0-9._-]{10,500}$~', $fbclid)) {
    $fbc = 'fb.1.' . (int)round(microtime(true) * 1000) . '.' . $fbclid;
}

$ip = client_ip();
$ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
$vk = hash('sha256', $fbp !== '' ? 'fbp:' . $fbp : 'ipua:' . $ip . '|' . $ua);
$click = ['t' => time(), 'url' => $pageUrl, 'fbp' => $fbp, 'fbc' => $fbc, 'ip' => $ip, 'ua' => $ua, 'vk' => $vk];

/* 1) Same user dobara dabaye -> wahi link.  2) Ready pool se turant link. */
$ready = with_state(function (&$s) use ($vk, $click) {
    stat_bump($s, 'clicks');
    $v = $s['visitors'][$vk] ?? null;
    if ($v && time() - (int)$v['t'] < 6 * 3600 && isset($s['links'][$v['link']]) && empty($s['links'][$v['link']]['used'])) {
        stat_bump($s, 'links_reused');
        return $v['link'];
    }
    while (!empty($s['pool'])) {
        $p = array_shift($s['pool']);
        if (time() - (int)$p['created'] > (LINK_EXPIRE_HOURS * 3600) / 2) continue; // purana pool link chhodo
        $s['links'][$p['link']] = $click + ['created' => (int)$p['created']];
        $s['visitors'][$vk] = ['t' => time(), 'link' => $p['link']];
        stat_bump($s, 'links_pool');
        return $p['link'];
    }
    return null;
});
if ($ready) out(['ok' => true, 'link' => $ready]);

/* 3) Pool khali -> abhi naya link banao (Telegram busy ho to MAX_WAIT_SECONDS tak ruko) */
try {
    $link = create_invite_link('web-' . substr($vk, 0, 10), MAX_WAIT_SECONDS);
    with_state(function (&$s) use ($link, $click, $vk) {
        $s['links'][$link] = $click + ['created' => time()];
        $s['visitors'][$vk] = ['t' => time(), 'link' => $link];
        stat_bump($s, 'links_live');
        if (random_int(1, 30) === 1) prune_state($s);
    });
    out(['ok' => true, 'link' => $link]);
} catch (Throwable $e) {
    debug_log('LINK FAIL: ' . $e->getMessage());
}

/* 4) Telegram ne link nahi diya -> backup (channel ka apna) link. Click save, join aane par jod denge. */
if (FALLBACK_INVITE_LINK !== '') {
    with_state(function (&$s) use ($click) {
        $s['fallback_queue'][] = $click;
        stat_bump($s, 'fallback');
    });
    out(['ok' => true, 'link' => FALLBACK_INVITE_LINK]);
}
with_state(function (&$s) { stat_bump($s, 'link_fail'); });
out(['ok' => false, 'error' => 'Server busy, please tap again'], 503);
