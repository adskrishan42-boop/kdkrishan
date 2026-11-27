TELEGRAM JOIN TRACKING (Website + Bot + Meta Pixel + Conversions API)
=====================================================================

KAAM KAISE KARTA HAI
--------------------
1. User ad se page par aata hai -> Pixel PageView.
2. JOIN button dabata hai -> usko apna ALAG (unique) "request to join" link milta hai.
3. User channel me request bhejta hai -> bot turant approve karta hai.
4. Server Meta ko "Lead" event bhejta hai (usi click ki fbp/fbc/IP ke saath) -> ad ko sahi credit.

BAHUT SAARE CLICKS EK SAATH (koi problem nahi)
----------------------------------------------
- 25 links pehle se tayyar rehte hain (cron bharta rehta hai) -> 25 log ek saath dabayen, sabko turant link.
- Pool khatam ho jaye to bot naya link banata hai (Telegram busy ho to 10 sec tak rukta hai).
- Phir bhi na bane to user ko aapka BACKUP link (FALLBACK_INVITE_LINK) milta hai.
  Us link se aayi request par bhi Lead jata hai (backup wale click ke saath joda jata hai).
- Ek user ka Lead sirf ek baar jata hai.

FILES
-----
config.php            <- SIRF ISE BHARNA HAI
index.html            <- page ka naam/text yahan badlo (CHANNEL NAME)
logo.jpg              <- (optional) apna logo isi naam se upload karo
join.php              <- button click par link deta hai
telegram-webhook.php  <- join approve + Meta Lead
setup.php             <- ek baar kholna hai (webhook + check)
maintenance.php       <- cron (har 5 min)
pixel.php, lib.php, privacy.html, .htaccess, data/   <- haath mat lagao

SETUP STEPS
-----------
1. Hostinger me subdomain/folder banao, saari files usme upload karo (data folder bhi).
2. config.php bharo:
   SITE_URL, BOT_TOKEN, CHANNEL_ID, ADMIN_IDS, META_PIXEL_ID, META_ACCESS_TOKEN,
   FALLBACK_INVITE_LINK, SETUP_KEY (apna 20+ letter password)
3. Bot ko channel me ADMIN banao, "Invite users via link" permission ON.
   Channel ka ek link banao "Request admin approval" ON karke -> wahi FALLBACK_INVITE_LINK me daalo.
4. Browser me kholo:  SITE_URL/setup.php?key=SETUP_KEY
   Sab ✅ aana chahiye. ❌ ho to bataya gaya kaam karo aur page dobara kholo.
5. Cron: hPanel > Advanced > Cron Jobs > PHP > har 5 minute:
   public_html/<folder>/maintenance.php
6. index.html me CHANNEL NAME aur line badlo. Page kholke JOIN dabake test karo.

ADMIN ID kaise nikalein: bot me /myid bhejo.
STATS: admin bot me /start ya /stats bheje -> aaj aur kal ki ginti.
TESTING: Events Manager > Test Events ka code META_TEST_EVENT_CODE me daalo,
         test ke baad '' (khali) kar do.


CUSTOM BUILD NOTES
------------------
Landing page design: GAUTAM JHA | STOCK LEARNERS (gold/black), profile photo
cropped from the supplied reference image, and 5-second automatic Telegram redirect.

Configured SITE_URL: https://kdkrishan.vercel.app
Telegram channel title provided: test channel krishan
Backup request link configured: https://t.me/+vuIn2aqsoig0NWJl

Generated SETUP_KEY (keep private):
xu0DxkxJO8wOicA5BFRWwTgJqvgNsI1u

IMPORTANT HOSTING NOTE:
This project uses PHP endpoints (join.php, setup.php, pixel.php, telegram-webhook.php).
Vercel static hosting does not execute PHP. Upload the ZIP to PHP hosting with cURL enabled.
Point SITE_URL to that PHP-hosted domain before running setup.php.
