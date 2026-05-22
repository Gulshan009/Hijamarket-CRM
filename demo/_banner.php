<?php if (!empty($_SESSION['crm_demo_mode'])): ?>
<div id="demo-banner" style="background:linear-gradient(90deg,#d97706,#f59e0b);color:#fff;padding:10px 20px;display:flex;align-items:center;gap:12px;font-size:13px;font-weight:500;position:sticky;top:0;z-index:9999;box-shadow:0 2px 8px rgba(0,0,0,.25)">
  <i class="fa-solid fa-flask" style="font-size:15px"></i>
  <span><strong>Demo Mode</strong> &mdash; You are exploring a live preview. All actions are simulated and no data is saved.</span>
  <span id="demo-timer" style="margin-left:auto;background:rgba(0,0,0,.2);padding:3px 10px;border-radius:20px;font-size:12px;white-space:nowrap"></span>
  <a href="<?= defined('ADMIN_URL') ? e(ADMIN_URL) : '' ?>/demo/" style="color:#fff;text-decoration:underline;font-size:12px;white-space:nowrap">Exit Demo</a>
</div>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
(function(){
  // Countdown timer
  var exp = <?= (int)(($_SESSION['crm_demo_started_at'] ?? time()) + 7200) ?>;
  var el  = document.getElementById('demo-timer');
  function tick(){
    var rem = exp - Math.floor(Date.now()/1000);
    if (!el) return;
    if (rem <= 0) { el.textContent = 'Session expired'; return; }
    var m = Math.floor(rem/60), s = rem%60;
    el.textContent = m + 'm ' + (s < 10 ? '0'+s : s) + 's remaining';
    setTimeout(tick, 1000);
  }
  tick();

  // Toast notification for blocked writes
  window.demoBlocked = function(msg) {
    var t = document.createElement('div');
    t.textContent = msg || 'Action disabled in demo mode';
    t.style.cssText = 'position:fixed;bottom:24px;right:24px;background:#d97706;color:#fff;padding:12px 20px;border-radius:8px;font-size:13px;font-weight:500;z-index:99999;box-shadow:0 4px 16px rgba(0,0,0,.3);transition:opacity .4s';
    document.body.appendChild(t);
    setTimeout(function(){ t.style.opacity='0'; setTimeout(function(){ t.remove(); },400); }, 3500);
  };

  // Intercept fetch() to detect _demo:true in JSON responses and show toast
  var _origFetch = window.fetch;
  window.fetch = function() {
    return _origFetch.apply(this, arguments).then(function(resp) {
      var clone = resp.clone();
      clone.json().then(function(d){ if (d && d._demo) demoBlocked(); }).catch(function(){});
      return resp;
    });
  };
})();
</script>
<?php endif; ?>
