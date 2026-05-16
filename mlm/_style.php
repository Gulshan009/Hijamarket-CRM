<?php
// Shared style — reuses CRM glassmorphism theme
$crmStylePath = dirname(__DIR__).'/_style.php';
if (file_exists($crmStylePath)) {
    include $crmStylePath;
} else {
    // Fallback minimal style if CRM not present
    ?>
<meta name="viewport" content="width=device-width,initial-scale=1">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root{--bg:#060910;--bg2:rgba(12,16,30,.8);--glass:rgba(13,17,32,.58);--glass-b:blur(20px);--glass-bor:rgba(255,255,255,.07);--card:rgba(15,19,35,.68);--inp:rgba(18,23,44,.75);--acc:#6c8cff;--acc2:#5a7aff;--acc-g:rgba(108,140,255,.13);--green:#34d399;--red:#f87171;--ora:#fbbf24;--pur:#a78bfa;--sky:#38bdf8;--fg:#edf0f7;--fg2:#6b7394;--fg3:#8892b0;--bor:rgba(255,255,255,.07);--bor-acc:rgba(108,140,255,.28);--r:16px;--rs:10px;--sh:0 8px 32px rgba(0,0,0,.45);--sw:262px;--tr:.22s cubic-bezier(.4,0,.2,1)}
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:Inter,sans-serif;background:var(--bg);color:var(--fg);min-height:100vh;font-size:14px;line-height:1.5}
.card{background:var(--card);border:1px solid var(--bor);border-radius:var(--r);padding:24px}
.btn{display:inline-flex;align-items:center;gap:8px;padding:9px 20px;border-radius:var(--rs);border:none;cursor:pointer;font-size:14px;font-weight:500;transition:var(--tr);font-family:inherit}
.btn-primary{background:linear-gradient(135deg,var(--acc),var(--acc2));color:#fff}
.btn-sm{padding:6px 14px;font-size:13px}
.badge{display:inline-block;padding:3px 10px;border-radius:20px;font-size:11px;font-weight:600;letter-spacing:.3px}
.badge-green{background:rgba(52,211,153,.12);color:#34d399;border:1px solid rgba(52,211,153,.2)}
.badge-orange{background:rgba(251,191,36,.12);color:#fbbf24;border:1px solid rgba(251,191,36,.2)}
.badge-red{background:rgba(248,113,113,.12);color:#f87171;border:1px solid rgba(248,113,113,.2)}
.badge-info{background:rgba(56,189,248,.12);color:#38bdf8;border:1px solid rgba(56,189,248,.2)}
.badge-secondary{background:rgba(255,255,255,.06);color:var(--fg3);border:1px solid var(--bor)}
.form-control{width:100%;background:var(--inp);border:1px solid var(--bor);border-radius:var(--rs);padding:9px 14px;color:var(--fg);font-family:inherit;font-size:14px;outline:none;transition:var(--tr)}
.form-control:focus{border-color:var(--acc);box-shadow:0 0 0 3px var(--acc-g)}
table{width:100%;border-collapse:collapse}
th{padding:10px 14px;text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);border-bottom:1px solid var(--bor)}
td{padding:10px 14px;border-bottom:1px solid var(--bor2,rgba(255,255,255,.03));font-size:13px}
tr:last-child td{border-bottom:none}
.alert{padding:12px 16px;border-radius:var(--rs);margin-bottom:16px;font-size:13px}
.alert-success{background:rgba(52,211,153,.1);border:1px solid rgba(52,211,153,.2);color:#34d399}
.alert-danger{background:rgba(248,113,113,.1);border:1px solid rgba(248,113,113,.2);color:#f87171}
.alert-info{background:rgba(108,140,255,.1);border:1px solid rgba(108,140,255,.2);color:#6c8cff}
</style>
<?php } ?>
