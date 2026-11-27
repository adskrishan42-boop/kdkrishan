<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';
header('Content-Type: text/plain; charset=utf-8');

/* CRON: har 5 minute chalao.
   - ready links ka pool bhara rakhta hai (bahut saare clicks ek saath aaye to bhi turant link)
   - fail hue Meta events dobara bhejta hai
   - purana data saaf karta hai
   hPanel cron (PHP):  public_html/<folder>/maintenance.php
   ya URL:  SITE_URL/maintenance.php?key=SETUP_KEY */

if (config_missing()) exit("config incomplete\n");
if (!key_ok()) { http_response_code(403); exit("forbidden\n"); }

$lock = fopen(DATA_DIR . '/maintenance.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit("already running\n");
@set_time_limit(120);

[$made, $need, $err] = fill_pool(POOL_SIZE);
[$metaOk, $metaLeft] = meta_retry_queue();
with_state(function (&$s) { prune_state($s); $s['last_maintenance'] = time(); });

$msg = "pool +$made (need $need)" . ($err ? " err: $err" : '') . " | meta retry ok $metaOk, pending $metaLeft";
if ($made || $err || $metaOk || $metaLeft) debug_log('CRON ' . $msg);
echo $msg . "\n";
