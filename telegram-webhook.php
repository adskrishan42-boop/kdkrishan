<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

if (config_missing()) { http_response_code(200); exit; }
if (!hash_equals(webhook_secret(), (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''))) {
    http_response_code(403);
    exit;
}
$u = json_decode((string)file_get_contents('php://input'), true);

/* Telegram ko turant OK bhej do, kaam uske baad (taaki Telegram timeout na kare) */
ignore_user_abort(true);
@set_time_limit(90);
http_response_code(200);
header('Content-Type: text/plain');
header('Connection: close');
echo 'OK';
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} elseif (function_exists('litespeed_finish_request')) {
    litespeed_finish_request();
} else {
    @ob_end_flush(); @flush();
}
if (!is_array($u)) exit;

/* Ek update do baar process na ho */
$updId = (string)($u['update_id'] ?? '');
$dup = with_state(function (&$s) use ($updId) {
    if ($updId === '') return false;
    if (isset($s['updates'][$updId])) return true;
    $s['updates'][$updId] = time();
    return false;
});
if ($dup) exit;

try {
    if (isset($u['chat_join_request']))  handle_join($u['chat_join_request']);
    elseif (isset($u['chat_member']))    handle_member($u['chat_member']);
    elseif (isset($u['message']))        handle_message($u['message']);
} catch (Throwable $e) {
    debug_log('WEBHOOK ERROR: ' . $e->getMessage());
}
exit;

/* ================= JOIN REQUEST ================= */
function handle_join(array $r): void {
    $chat = (string)($r['chat']['id'] ?? '');
    $user = (string)($r['from']['id'] ?? '');
    $link = (string)($r['invite_link']['invite_link'] ?? '');
    if ($chat !== (string)CHANNEL_ID || $user === '') return;
    debug_log('JOIN REQUEST user=' . $user . ' link=' . ($link ?: '-'));

    /* 1) Approve */
    if (AUTO_APPROVE) {
        try {
            tg('approveChatJoinRequest', ['chat_id' => CHANNEL_ID, 'user_id' => (int)$user], 30);
            with_state(function (&$s) { stat_bump($s, 'approved'); });
        } catch (Throwable $e) {
            if (stripos($e->getMessage(), 'USER_ALREADY_PARTICIPANT') === false) debug_log('APPROVE FAIL user=' . $user . ' ' . $e->getMessage());
        }
    }

    /* 2) Kis click se aaya? unique link -> wahi click; backup link -> sabse purana backup click */
    [$click, $source, $send] = with_state(function (&$s) use ($user, $link) {
        stat_bump($s, 'requests');
        $isTest = in_array($user, array_map('strval', TEST_USER_IDS), true);
        $already = isset($s['leads'][$user]) && !$isTest;
        $click = null; $source = 'other';
        if ($link !== '' && isset($s['links'][$link])) {
            $click = $s['links'][$link];
            $s['links'][$link]['used'] = time();
            $source = 'unique';
        } elseif (is_fallback_link($link) && $already) {
            $source = 'fallback';   // pehle hi Lead ja chuka, kisi aur ka click mat lo
        } elseif (is_fallback_link($link)) {
            $now = time();
            $q = array_values(array_filter($s['fallback_queue'] ?? [], fn($c) => $now - (int)$c['t'] < FALLBACK_MATCH_MINUTES * 60));
            $click = $q ? array_shift($q) : null;
            $s['fallback_queue'] = $q;
            $source = $click ? 'fallback' : 'fallback_noclick';
        }
        if ($source === 'other') return [null, 'other', false];
        if ($already) return [$click, $source, false];
        $s['leads'][$user] = time();
        return [$click, $source, true];
    });

    /* 3) Meta event */
    if ($send && meta_ready()) {
        $ev = build_event($click, $user, $source);
        [$ok, $info] = meta_send($ev);
        debug_log('META ' . ($ok ? 'SENT' : 'FAIL') . ' ' . META_EVENT_NAME . ' user=' . $user . ' source=' . $source . ' ' . $info);
        with_state(function (&$s) use ($ok, $ev, $user, $info) {
            if ($ok) { stat_bump($s, 'leads_sent'); return; }
            stat_bump($s, 'leads_failed');
            $s['meta_queue'][] = ['user' => $user, 'ev' => $ev, 'tries' => 1, 'err' => $info];
        });
    } elseif (!$send) {
        debug_log('NO META (' . ($source === 'other' ? 'link website ka nahi' : 'is user ka event pehle ja chuka') . ') user=' . $user);
    }

    /* 4) Welcome message (khali ho to kuch nahi) */
    if (WELCOME_TEXT !== '') {
        try {
            tg('sendMessage', ['chat_id' => (int)($r['user_chat_id'] ?? $user), 'text' => WELCOME_TEXT,
                'link_preview_options' => ['is_disabled' => true]], 10);
        } catch (Throwable $e) { debug_log('WELCOME FAIL user=' . $user . ' ' . $e->getMessage()); }
    }
}

/* ================= MEMBER LEFT ================= */
function handle_member(array $m): void {
    if ((string)($m['chat']['id'] ?? '') !== (string)CHANNEL_ID) return;
    $new = (string)($m['new_chat_member']['status'] ?? '');
    $old = (string)($m['old_chat_member']['status'] ?? '');
    if (in_array($new, ['left', 'kicked'], true) && in_array($old, ['member', 'restricted'], true)) {
        with_state(function (&$s) { stat_bump($s, 'left'); });
    }
}

/* ================= BOT PRIVATE MESSAGES ================= */
function handle_message(array $m): void {
    if (($m['chat']['type'] ?? '') !== 'private') return;
    $chat = (int)$m['chat']['id'];
    $from = (string)($m['from']['id'] ?? '');
    $cmd  = strtolower((string)preg_replace('~@\w+$~', '', strtok(trim((string)($m['text'] ?? '')) ?: ' ', " \n")));

    if ($cmd === '/myid') {
        tg('sendMessage', ['chat_id' => $chat, 'text' => 'Your Telegram ID: ' . $from], 10);
        return;
    }
    if (is_admin($from) && in_array($cmd, ['/start', '/stats'], true)) {
        $txt = with_state(function (&$s) { return stats_text($s); });
        tg('sendMessage', ['chat_id' => $chat, 'text' => $txt], 10);
        return;
    }
    if ($cmd === '/start' && WELCOME_TEXT !== '') {
        tg('sendMessage', ['chat_id' => $chat, 'text' => WELCOME_TEXT, 'link_preview_options' => ['is_disabled' => true]], 10);
    }
}
