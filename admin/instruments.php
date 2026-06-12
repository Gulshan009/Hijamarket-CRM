<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin('instruments');

/* ── AJAX: live tick for a single symbol ──────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_ajax'])) {
    header('Content-Type: application/json');
    if (!csrf_check_ajax()) { echo json_encode(['ok'=>false]); exit; }
    $act = $_POST['action'] ?? '';
    if ($act === 'tick') {
        $sym = preg_replace('/[^A-Za-z0-9_\-\.#]/', '', $_POST['symbol'] ?? '');
        $r   = apiGet("/api/symbol/{$sym}/tick");
        echo json_encode(['ok' => true, 'tick' => $r]);
        exit;
    }
    if ($act === 'multi_tick') {
        $syms = array_slice(json_decode($_POST['symbols'] ?? '[]', true), 0, 20);
        $syms = array_map(fn($s) => preg_replace('/[^A-Za-z0-9_\-\.#]/', '', $s), $syms);
        $r    = apiPost('/api/symbol/ticks', $syms);
        echo json_encode(['ok' => true, 'ticks' => $r['ticks'] ?? $r['data'] ?? $r]);
        exit;
    }
    if ($act === 'spread') {
        $sym = preg_replace('/[^A-Za-z0-9_\-\.#]/', '', $_POST['symbol'] ?? '');
        $r   = apiGet("/api/symbol/{$sym}/spread");
        echo json_encode(['ok' => !isset($r['error']), 'spread' => $r]);
        exit;
    }
    if ($act === 'sessions') {
        $sym = preg_replace('/[^A-Za-z0-9_\-\.#]/', '', $_POST['symbol'] ?? '');
        $r   = apiGet("/api/symbol/{$sym}/sessions");
        echo json_encode(['ok' => !isset($r['error']), 'sessions' => $r]);
        exit;
    }
    echo json_encode(['ok'=>false]); exit;
}

$msg = $msgType = '';

/* ── Admin actions: add/update or delete a symbol ─────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['_ajax']) && csrf_check()) {
    $act = $_POST['action'] ?? '';
    if ($act === 'add_symbol') {
        $name   = trim($_POST['name'] ?? '');
        $source = trim($_POST['source_symbol'] ?? '');
        if ($name === '' || $source === '') {
            $msg = 'Symbol name and source symbol are both required.'; $msgType = 'danger';
        } else {
            $res = apiPost('/api/symbol/add', ['name' => $name, 'sourceSymbol' => $source]);
            if ($res['success'] ?? false) {
                audit($admin->id, $admin->name, 'add_mt5_symbol', 'mt5_symbol', 0, "Created '$name' from '$source'");
                $msg = "Symbol '$name' created from '$source'."; $msgType = 'success';
            } else {
                $msg = 'Failed to create symbol: '.($res['error'] ?? 'Unknown error'); $msgType = 'danger';
            }
        }
    } elseif ($act === 'delete_symbol') {
        $name = trim($_POST['name'] ?? '');
        if ($name !== '') {
            $res = apiDelete('/api/symbol/'.rawurlencode($name));
            if ($res['success'] ?? false) {
                audit($admin->id, $admin->name, 'delete_mt5_symbol', 'mt5_symbol', 0, "Deleted '$name'");
                $msg = "Symbol '$name' deleted."; $msgType = 'success';
            } else {
                $msg = 'Failed to delete symbol: '.($res['error'] ?? 'Unknown error'); $msgType = 'danger';
            }
        }
    }
}

/* ── Load symbols ─────────────────────────────────────────────────────── */
$symData  = apiGet('/api/symbol');
$symbols  = $symData['symbols'] ?? $symData['data'] ?? (is_array($symData)&&!isset($symData['error'])?$symData:[]);
if (!is_array($symbols)) $symbols = [];

$search   = strtolower(trim($_GET['q'] ?? ''));
if ($search) {
    $symbols = array_values(array_filter($symbols, fn($s) =>
        str_contains(strtolower($s['symbol']??$s['name']??''), $search) ||
        str_contains(strtolower($s['description']??''), $search)
    ));
}

$pageTitle   = 'Instruments';
$pageSection = 'instruments';
ob_start();
?>

<div class="toast-wrap" id="tw"></div>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-chart-candlestick" style="color:var(--sky)"></i> Instruments & Symbols</h1>
    <div class="breadcrumb">All tradeable symbols on this MT5 server with live bid/ask prices</div>
  </div>
  <div class="page-hdr-right">
    <button class="btn btn-outline" id="autoRefreshBtn" onclick="toggleAutoRefresh()"><i class="fa-solid fa-rotate"></i> Auto Refresh: OFF</button>
    <button class="btn btn-primary" onclick="document.getElementById('modal-add-symbol').classList.add('open')"><i class="fa-solid fa-plus"></i> Add Symbol</button>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= e($msg) ?></div><?php endif; ?>

<!-- Add/Update Symbol Modal -->
<div id="modal-add-symbol" class="modal-overlay">
  <div class="modal">
    <div class="modal-header">
      <h3><i class="fa-solid fa-plus"></i> Add / Update Symbol</h3>
      <button class="modal-close" onclick="closeModal('modal-add-symbol')">✕</button>
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="add_symbol">
      <div class="form-group">
        <label class="form-label">New Symbol Name</label>
        <input type="text" name="name" class="form-control" required placeholder="e.g. XAUUSDm">
      </div>
      <div class="form-group">
        <label class="form-label">Source Symbol (settings cloned from)</label>
        <input type="text" name="source_symbol" class="form-control" required placeholder="e.g. XAUUSD" list="symbol-list">
        <datalist id="symbol-list">
          <?php foreach ($symbols as $s): $sn = $s['symbol'] ?? $s['name'] ?? ''; if ($sn !== ''): ?>
          <option value="<?= e($sn) ?>">
          <?php endif; endforeach; ?>
        </datalist>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal('modal-add-symbol')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-check"></i> Create / Update</button>
      </div>
    </form>
  </div>
</div>

<!-- Search + filter bar -->
<div class="card" style="margin-bottom:14px">
  <form method="GET" class="flex-filter" style="margin-bottom:0;align-items:flex-end">
    <div class="form-group" style="margin-bottom:0;flex:1;min-width:200px">
      <label>Search symbol or description</label>
      <input type="text" name="q" value="<?= e($search) ?>" class="form-control" placeholder="e.g. EUR, Gold, BTC…" id="searchInput">
    </div>
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-search"></i> Search</button>
    <?php if ($search): ?><a href="instruments" class="btn btn-outline">Clear</a><?php endif; ?>
    <div class="form-group" style="margin-bottom:0">
      <label>Live Tick (select up to 20)</label>
      <button type="button" class="btn btn-outline" onclick="refreshSelectedTicks()"><i class="fa-solid fa-bolt" style="color:var(--ora)"></i> Refresh Selected</button>
    </div>
  </form>
</div>

<!-- Stats -->
<div class="stats-grid" style="grid-template-columns:repeat(3,1fr);margin-bottom:16px">
  <div class="stat-card"><div class="val"><?= count($symbols) ?></div><div class="lbl"><?= $search ? 'Matching Symbols' : 'Total Symbols' ?></div></div>
  <div class="stat-card sky"><div class="val" id="liveCount">0</div><div class="lbl">Live Ticks Loaded</div></div>
  <div class="stat-card orange"><div class="val" id="selectedCount">0</div><div class="lbl">Selected for Watch</div></div>
</div>

<!-- Symbol table -->
<div class="card" style="padding:0">
  <div class="table-wrap">
    <table id="symTable">
      <thead>
        <tr>
          <th style="width:32px"></th>
          <th>Symbol</th>
          <th>Description</th>
          <th>Type</th>
          <th>Digits</th>
          <th>Contract Size</th>
          <th>Bid</th>
          <th>Ask</th>
          <th>Spread</th>
          <th>Last Updated</th>
          <th>Action</th>
        </tr>
      </thead>
      <tbody>
      <?php if (empty($symbols)): ?>
      <tr><td colspan="11">
        <div class="empty">
          <i class="fa-solid fa-chart-candlestick"></i>
          <h3><?= $search ? 'No Matching Symbols' : 'No Symbols Found' ?></h3>
          <p><?= $search ? 'Try a different search term.' : 'Could not load symbols from MT5 server.' ?></p>
        </div>
      </td></tr>
      <?php endif; ?>
      <?php foreach ($symbols as $s):
        $name = $s['symbol'] ?? $s['name'] ?? '—';
        $desc = $s['description'] ?? '';
        $type = $s['path'] ?? $s['type'] ?? '';
        $digits = (int)($s['digits'] ?? 5);
        $contract = (float)($s['contractSize'] ?? $s['contract_size'] ?? 100000);
      ?>
      <tr data-symbol="<?= e($name) ?>" id="row_<?= e(preg_replace('/[^a-zA-Z0-9]/', '_', $name)) ?>">
        <td>
          <input type="checkbox" class="sym-chk" value="<?= e($name) ?>" onchange="updateSelCount()">
        </td>
        <td style="font-weight:700"><code><?= e($name) ?></code></td>
        <td class="text-muted text-sm"><?= e(mb_substr($desc,0,40)) ?></td>
        <td class="text-sm text-muted"><?= e(explode('\\', $type)[0] ?? $type) ?></td>
        <td class="text-sm"><?= $digits ?></td>
        <td class="text-sm"><?= number_format($contract) ?></td>
        <td class="tick-bid text-sm mono">—</td>
        <td class="tick-ask text-sm mono">—</td>
        <td class="tick-spread text-sm text-muted">—</td>
        <td class="tick-time text-xs text-muted">—</td>
        <td style="white-space:nowrap">
          <button class="btn btn-xs btn-outline" onclick="loadTick('<?= e($name) ?>')" title="Get live tick">
            <i class="fa-solid fa-bolt" style="color:var(--ora)"></i>
          </button>
          <button class="btn btn-xs btn-outline" onclick="loadSpread('<?= e($name) ?>')" title="Spread detail">
            <i class="fa-solid fa-arrows-left-right" style="color:var(--sky)"></i>
          </button>
          <button class="btn btn-xs btn-outline" onclick="loadSessions('<?= e($name) ?>')" title="Trading sessions">
            <i class="fa-solid fa-clock" style="color:var(--green)"></i>
          </button>
          <form method="post" style="display:inline" onsubmit="return confirm('Delete symbol \'<?= e(addslashes($name)) ?>\' from the server?')">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete_symbol">
            <input type="hidden" name="name" value="<?= e($name) ?>">
            <button type="submit" class="btn btn-xs btn-outline" style="border-color:#ef4444;color:#ef4444" title="Delete symbol">
              <i class="fa-solid fa-trash"></i>
            </button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<style>
.mono{font-family:'JetBrains Mono','Fira Code',monospace}
.tick-bid,.tick-ask{font-weight:700}
.tick-up{color:var(--green)!important;animation:flashGreen .5s ease}
.tick-down{color:var(--red)!important;animation:flashRed .5s ease}
@keyframes flashGreen{0%{background:var(--green-g)}100%{background:transparent}}
@keyframes flashRed{0%{background:var(--red-g)}100%{background:transparent}}
</style>

<script nonce="<?= defined('CSP_NONCE')?htmlspecialchars(CSP_NONCE,ENT_QUOTES):'' ?>">
const CSRF='<?= csrf_token() ?>';
let prevTicks={};
let autoTimer=null;

function updateSelCount(){
  const n=document.querySelectorAll('.sym-chk:checked').length;
  document.getElementById('selectedCount').textContent=n;
}

function loadTick(symbol){
  ajax({action:'tick',symbol},r=>{
    if(r.ok)applyTick(r.tick);
  });
}

function applyTick(tick){
  if(!tick)return;
  const sym=tick.symbol||tick.Symbol||'';
  const id='row_'+sym.replace(/[^a-zA-Z0-9]/g,'_');
  const row=document.getElementById(id);
  if(!row)return;

  const bid=Number(tick.bid||tick.Bid||0);
  const ask=Number(tick.ask||tick.Ask||0);
  const digits=parseInt(row.querySelector('td:nth-child(5)')?.textContent||5);
  const spread=((ask-bid)*Math.pow(10,digits)).toFixed(1);
  const prev=prevTicks[sym]||{};

  const bidEl=row.querySelector('.tick-bid');
  const askEl=row.querySelector('.tick-ask');
  if(bidEl){
    bidEl.textContent=bid.toFixed(digits);
    bidEl.className='tick-bid text-sm mono '+(bid>=(prev.bid||0)?'tick-up':'tick-down');
    setTimeout(()=>bidEl.className='tick-bid text-sm mono',600);
  }
  if(askEl){
    askEl.textContent=ask.toFixed(digits);
    askEl.className='tick-ask text-sm mono '+(ask>=(prev.ask||0)?'tick-up':'tick-down');
    setTimeout(()=>askEl.className='tick-ask text-sm mono',600);
  }
  const spreadEl=row.querySelector('.tick-spread');
  if(spreadEl)spreadEl.textContent=spread+' pts';
  const timeEl=row.querySelector('.tick-time');
  if(timeEl)timeEl.textContent='Just now';
  prevTicks[sym]={bid,ask};
  document.getElementById('liveCount').textContent=Object.keys(prevTicks).length;
}

function refreshSelectedTicks(){
  const syms=[...document.querySelectorAll('.sym-chk:checked')].map(c=>c.value);
  if(!syms.length){toast('Select symbols first','error');return;}
  ajax({action:'multi_tick',symbols:JSON.stringify(syms)},r=>{
    if(r.ok)(r.ticks||[]).forEach(t=>applyTick(t));
  });
}

function toggleAutoRefresh(){
  const btn=document.getElementById('autoRefreshBtn');
  if(autoTimer){clearInterval(autoTimer);autoTimer=null;btn.innerHTML='<i class="fa-solid fa-rotate"></i> Auto Refresh: OFF';}
  else{
    autoTimer=setInterval(()=>refreshSelectedTicks(),5000);
    btn.innerHTML='<i class="fa-solid fa-rotate fa-spin"></i> Auto Refresh: ON (5s)';
    btn.style.borderColor='var(--green)';btn.style.color='var(--green)';
    refreshSelectedTicks();
  }
}

function ajax(data,cb){
  data._csrf=CSRF;data._ajax=1;
  fetch('',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams(data)})
    .then(r=>r.json()).then(cb).catch(()=>{});
}
function toast(msg,type){const w=document.getElementById('tw');const t=document.createElement('div');t.className='toast toast-'+(type==='error'?'error':'info');t.innerHTML='<i class="fa-solid fa-circle-info"></i> '+msg;w.appendChild(t);setTimeout(()=>t.remove(),3000);}

// Quick filter as you type (client-side)
document.getElementById('searchInput')?.addEventListener('input',function(){
  const q=this.value.toLowerCase();
  document.querySelectorAll('#symTable tbody tr[data-symbol]').forEach(tr=>{
    tr.style.display=!q||tr.textContent.toLowerCase().includes(q)?'':'none';
  });
});

/* ── Spread detail ─────────────────────────────────────────────────── */
function loadSpread(symbol){
  ajax({action:'spread',symbol},r=>{
    if(!r.ok){toast('Could not load spread','error');return;}
    const s=r.spread||{};
    const bid=parseFloat(s.bid||0).toFixed(5);
    const ask=parseFloat(s.ask||0).toFixed(5);
    const pts=s.spreadPoints??'—';
    const pips=s.spreadPips??'—';
    showInfoModal(`Spread — ${symbol}`,
      `<div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-top:8px">
        <div style="text-align:center;padding:12px;background:var(--inp);border-radius:8px">
          <div style="font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px">Bid</div>
          <div style="font-size:22px;font-weight:700;color:var(--red);font-family:monospace">${bid}</div>
        </div>
        <div style="text-align:center;padding:12px;background:var(--inp);border-radius:8px">
          <div style="font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px">Ask</div>
          <div style="font-size:22px;font-weight:700;color:var(--green);font-family:monospace">${ask}</div>
        </div>
        <div style="text-align:center;padding:12px;background:var(--inp);border-radius:8px">
          <div style="font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px">Spread (pts)</div>
          <div style="font-size:22px;font-weight:700;font-family:monospace">${pts}</div>
        </div>
        <div style="text-align:center;padding:12px;background:var(--inp);border-radius:8px">
          <div style="font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px">Spread (pips)</div>
          <div style="font-size:22px;font-weight:700;font-family:monospace">${pips}</div>
        </div>
      </div>`
    );
  });
}

/* ── Session info ──────────────────────────────────────────────────── */
function loadSessions(symbol){
  ajax({action:'sessions',symbol},r=>{
    if(!r.ok){toast('Could not load sessions','error');return;}
    const cfg=(r.sessions&&r.sessions.config&&r.sessions.config.fields)||[];
    const sessionFields=cfg.filter(f=>f.name&&f.name.toLowerCase().includes('session'));
    let html='<div style="max-height:350px;overflow-y:auto">';
    if(sessionFields.length){
      html+='<table style="width:100%;font-size:12px;border-collapse:collapse"><thead><tr><th style="text-align:left;padding:6px;border-bottom:1px solid var(--bor)">Field</th><th style="text-align:left;padding:6px;border-bottom:1px solid var(--bor)">Value</th></tr></thead><tbody>';
      sessionFields.forEach(f=>{html+=`<tr><td style="padding:5px 6px;color:var(--muted);border-bottom:1px solid var(--bor2)">${f.name}</td><td style="padding:5px 6px;font-family:monospace;border-bottom:1px solid var(--bor2)">${f.value}</td></tr>`;});
      html+='</tbody></table>';
    } else {
      html+='<div class="alert alert-info" style="margin-top:8px"><i class="fa-solid fa-circle-info"></i> No session data returned for this symbol. Session times are configured server-side on the MT5 server.</div>';
    }
    html+='</div>';
    showInfoModal(`Sessions — ${symbol}`,html);
  });
}

/* ── Generic info modal ────────────────────────────────────────────── */
function showInfoModal(title,html){
  let m=document.getElementById('infoModal');
  if(!m){
    m=document.createElement('div');m.id='infoModal';m.className='modal-overlay';
    m.innerHTML=`<div class="modal modal-md" style="max-width:520px">
      <div class="modal-header">
        <h3 id="infoModalTitle"></h3>
        <button class="modal-close" onclick="document.getElementById('infoModal').classList.remove('open')"><i class="fa-solid fa-xmark"></i></button>
      </div>
      <div id="infoModalBody" style="padding:0 0 8px"></div>
    </div>`;
    m.addEventListener('click',e=>{if(e.target===m)m.classList.remove('open');});
    document.body.appendChild(m);
  }
  document.getElementById('infoModalTitle').textContent=title;
  document.getElementById('infoModalBody').innerHTML=html;
  m.classList.add('open');
}
</script>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php'; ?>
