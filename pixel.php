<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
header('Content-Type: application/javascript; charset=utf-8');
header('Cache-Control: no-store');
if (!preg_match('/^[0-9]{5,}$/', META_PIXEL_ID)) { echo '// Pixel ID not configured'; exit; }
?>
!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');
fbq('init', <?php echo json_encode(META_PIXEL_ID); ?>);
fbq('track', 'PageView');
