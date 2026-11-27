<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

/* Kholne ka tarika:  SITE_URL/setup.php?key=SETUP_KEY
   Yeh page webhook lagata hai, sab cheez check karta hai aur ready links banata hai.
   Kabhi bhi dobara khol sakte ho, koi nuksan nahi. */

$missing = config_missing();
if (in_array('SETUP_KEY (20+ letters/numbers)', $missing, true)) { http_response_code(403); exit("config.php me SETUP_KEY bharo (20+ letters/numbers)\n"); }
if (!key_ok()) { http_response_code(403); exit("forbidden: galat key\n"); }

$P = fn(string $s) => print($s . "\n");
$okAll = true;
$P('=== TELEGRAM JOIN TRACKING – SETUP ===');
$P('Time: ' . date('Y-m-d H:i:s'));
$P('');

/* 1) config */
if ($missing) {
    $P('❌ config.php me yeh bharo/theek karo: ' . implode(', ', $missing));
    exit;
}
$P('✅ config.php basic settings OK');

/* 2) data folder */
ensure_data_dir();
if (!is_writable(DATA_DIR)) { $P('❌ data folder writable nahi hai (permission 755 karo)'); exit; }
$P('✅ data folder OK');

/* 3) bot */
try {
    $me = tg('getMe', []);
    $P('✅ Bot: @' . $me['username'] . ' (id ' . $me['id'] . ')');
} catch (Throwable $e) { $P('❌ BOT_TOKEN galat hai: ' . $e->getMessage()); exit; }

/* 4) channel + permission */
try {
    $ch = tg('getChat', ['chat_id' => CHANNEL_ID]);
    $P('✅ Channel: ' . ($ch['title'] ?? '?'));
    $mem = tg('getChatMember', ['chat_id' => CHANNEL_ID, 'user_id' => (int)$me['id']]);
    $st = (string)($mem['status'] ?? '');
    if ($st !== 'administrator') { $P('❌ Bot channel me ADMIN nahi hai (status: ' . $st . ')'); $okAll = false; }
    elseif (empty($mem['can_invite_users'])) { $P('❌ Bot admin hai par "Invite users via link" permission OFF hai'); $okAll = false; }
    else $P('✅ Bot admin hai + invite permission ON');
} catch (Throwable $e) {
    $P('❌ CHANNEL_ID galat hai ya bot channel me add nahi: ' . $e->getMessage());
    exit;
}

/* 5) webhook */
$url = site_base() . '/telegram-webhook.php';
try {
    tg('setWebhook', [
        'url'             => $url,
        'secret_token'    => webhook_secret(),
        'allowed_updates' => ['chat_join_request', 'chat_member', 'message'],
        'max_connections' => 40,
    ]);
    tg('setMyCommands', ['commands' => [['command' => 'start', 'description' => 'Start'], ['command' => 'myid', 'description' => 'My Telegram ID']]]);
    $wi = tg('getWebhookInfo', []);
    $P('✅ Webhook: ' . $wi['url']);
    if (!empty($wi['last_error_message'])) $P('   ⚠️ Last webhook error: ' . $wi['last_error_message'] . ' (' . date('Y-m-d H:i', (int)$wi['last_error_date']) . ')');
} catch (Throwable $e) { $P('❌ Webhook set nahi hua: ' . $e->getMessage()); $okAll = false; }

/* 6) admins */
$P(ADMIN_IDS ? '✅ Admin IDs: ' . implode(', ', ADMIN_IDS) : 'ℹ️ ADMIN_IDS khali hai (bot me /myid bhejo, ID config me daalo, phir /start se stats milenge)');

/* 7) Meta */
if (!meta_ready()) {
    $P('⚠️ META_PIXEL_ID / META_ACCESS_TOKEN khali hai – Lead event nahi jayega');
    $okAll = false;
} else {
    $test = build_event(['url' => SITE_URL, 'ua' => 'setup-check', 'ip' => '1.1.1.1'], 'setup', 'setup');
    $test['event_name'] = 'PageView'; $test['event_id'] = 'setup_' . time();
    [$ok, $info] = meta_send($test, META_TEST_EVENT_CODE !== '' ? META_TEST_EVENT_CODE : 'TEST00000');
    if ($ok) $P('✅ Meta Pixel + Access Token OK (' . $info . ')');
    else { $P('❌ Meta token/pixel galat: ' . $info); $okAll = false; }
    $P('   Event name: ' . META_EVENT_NAME . (META_TEST_EVENT_CODE !== '' ? '   ⚠️ TEST CODE ON (' . META_TEST_EVENT_CODE . ') – live campaign se pehle khali karo' : ''));
}

/* 8) backup link */
if (FALLBACK_INVITE_LINK === '') { $P('⚠️ FALLBACK_INVITE_LINK khali hai – bahut zyada clicks par kuch users ko "try again" dikhega'); }
elseif (!preg_match('~^https://t\.me/(\+|joinchat/)[A-Za-z0-9_-]{6,}$~', FALLBACK_INVITE_LINK)) { $P('❌ FALLBACK_INVITE_LINK sahi format me nahi (https://t.me/+xxxx)'); $okAll = false; }
else $P('✅ Backup link set (dhyan rahe: link "Request admin approval" ON wala ho)');

/* 9) ready links pool */
[$made, $need, $err] = fill_pool(POOL_SIZE);
$pool = with_state(fn(&$s) => count($s['pool'] ?? []));
$P('✅ Ready links: ' . $pool . '/' . POOL_SIZE . ($made ? " (abhi $made naye bane)" : '') . ($err ? '  ⚠️ ' . $err . ' – cron baaki bana dega' : ''));

/* 10) cron reminder */
$last = with_state(fn(&$s) => (int)($s['last_maintenance'] ?? 0));
if ($last && time() - $last < 900) $P('✅ Cron chal raha hai (last: ' . date('H:i', $last) . ')');
else $P('⚠️ Cron abhi nahi chala. hPanel > Advanced > Cron Jobs me har 5 minute: maintenance.php (README dekho)');

$P('');
$P($okAll ? '🎉 SAB READY HAI. Page kholo aur JOIN button se test karo.' : '👆 Jo ❌ / ⚠️ hai use theek karke yeh page dobara kholo.');

/* stats + log */
$P('');
$P(with_state(fn(&$s) => stats_text($s)));
$log = @file(DATA_DIR . '/debug.log', FILE_IGNORE_NEW_LINES) ?: [];
if ($log) { $P(''); $P('--- last 25 log lines ---'); foreach (array_slice($log, -25) as $l) $P($l); }
