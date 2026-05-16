<?php
// PrimeX shared style — reuses CRM glassmorphism theme if available
$crmStylePath = dirname(__DIR__).'/_style.php';
if (file_exists($crmStylePath)) {
    include $crmStylePath;
} else {
?>
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root{--bg:#060910;--bg2:rgba(12,16,30,.8);--glass:rgba(13,17,32,.58);--glass-b:blur(20px);--glass-hover:rgba(255,255,255,.04);--card:rgba(15,19,35,.68);--inp:rgba(18,23,44,.75);--acc:#6c8cff;--acc2:#5a7aff;--acc-g:rgba(108,140,255,.13);--green:#34d399;--red:#f87171;--ora:#fbbf24;--pur:#a78bfa;--sky:#38bdf8;--fg:#edf0f7;--fg2:#6b7394;--fg3:#8892b0;--bor:rgba(255,255,255,.07);--bor2:rgba(255,255,255,.03);--bor-acc:rgba(108,140,255,.28);--r:16px;--rs:10px;--sh:0 8px 32px rgba(0,0,0,.45);--sw:262px;--tr:.22s cubic-bezier(.4,0,.2,1)}
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:Inter,sans-serif;background:var(--bg);color:var(--fg);min-height:100vh;font-size:14px;line-height:1.5}
a{color:var(--acc);text-decoration:none}a:hover{opacity:.85}
table{width:100%;border-collapse:collapse}
th{padding:10px 14px;text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);border-bottom:1px solid var(--bor);white-space:nowrap}
td{padding:10px 14px;border-bottom:1px solid var(--bor2);font-size:13px;vertical-align:middle}
tr:last-child td{border-bottom:none}
tr:hover td{background:rgba(255,255,255,.015)}
</style>
<?php } ?>
