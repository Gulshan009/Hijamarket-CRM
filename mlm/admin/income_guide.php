<?php
/**
 * Income Guide — Reference documentation for all MLM income types.
 */
require_once __DIR__.'/../bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$pageTitle   = 'Income Guide';
$pageSection = 'income_guide';
include __DIR__.'/_layout.php';
?>

<div class="page-hdr"><div><h1><i class="fa fa-book-open"></i> Income Guide</h1><p style="color:var(--fg2);margin-top:4px;font-size:13px">How every income type works — calculation, eligibility, triggers & caps.</p></div></div>

<!-- Quick summary cards -->
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:14px;margin-bottom:28px">
  <?php
  $types = [
      ['Direct Income',    'fa-user-plus',   '#6c8cff', 'On CT/RoboFund investment approval', '4% split over 4 upline levels'],
      ['FD Referral',      'fa-landmark',     '#f59e0b', 'On Fixed Deposit approval',          '5% to direct referrer'],
      ['Booster Income',   'fa-rocket',       '#8b5cf6', 'On every investment approval',        '10% of buyer\'s earned commissions'],
      ['Cashback',         'fa-circle-dollar-to-slot', '#10b981', 'Admin monthly batch',       '4%/mo (100% lifetime cap)'],
      ['Level Income',     'fa-layer-group',  '#f97316', 'Auto on cashback/CT profit',          'Depth 1–20 upline, configurable % per depth'],
      ['Binary Matching',  'fa-scale-balanced','#06b6d4', 'Admin periodic batch',               '3% of new balanced volume'],
      ['CT Profit',        'fa-chart-line',   '#ef4444', 'Admin from MT5 trade P/L',            'Actual P/L → triggers Level Income'],
  ];
  foreach($types as [$name,$icon,$color,$trigger,$rate]): ?>
  <div style="background:var(--glass);border:1px solid var(--bor);border-radius:12px;padding:16px;border-top:3px solid <?=e($color)?>">
    <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">
      <i class="fa <?=e($icon)?>" style="color:<?=e($color)?>;font-size:16px"></i>
      <span style="font-weight:700;font-size:14px;color:var(--fg)"><?=e($name)?></span>
    </div>
    <div style="font-size:12px;color:var(--fg2);line-height:1.6">
      <div><b>Rate:</b> <?=e($rate)?></div>
      <div><b>Trigger:</b> <?=e($trigger)?></div>
    </div>
  </div>
  <?php endforeach; ?>
</div>

<!-- ═══════════════════════════════════════════════════════════════════════ -->

<!-- 1. Direct Income -->
<div class="card" id="direct" style="margin-bottom:20px">
  <div class="card-header" style="border-bottom:2px solid #6c8cff">
    <h2><i class="fa fa-user-plus" style="color:#6c8cff"></i> 1. Direct Income</h2>
  </div>
  <div style="padding:4px 0">
    <table style="width:100%;font-size:13px">
      <tr><td style="width:160px;font-weight:600;color:var(--fg2);padding:8px 0">Trigger</td>
          <td>Automatic — when a <b>Copy Trading</b> or <b>RoboFund</b> investment is approved</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">NOT for</td>
          <td>Fixed Deposit transactions (those use FD Referral Income instead)</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Formula</td>
          <td><code>investment_amount × rate_per_level</code>, distributed to 4 upline positions</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Default Rates</td>
          <td>
            <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:4px">
              <span class="badge badge-info">L1: 2%</span>
              <span class="badge badge-info">L2: 1%</span>
              <span class="badge badge-info">L3: 0.5%</span>
              <span class="badge badge-info">L4: 0.5%</span>
              <span style="color:var(--fg3);font-size:12px;align-self:center">= 4% total</span>
            </div>
          </td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Compression</td>
          <td>Inactive uplines are <b>skipped</b> (the slot passes to the next active upline)</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Credited to</td>
          <td><code>wallet_balance</code></td></tr>
    </table>

    <div style="margin-top:16px;padding:14px;background:rgba(108,140,255,.06);border:1px solid rgba(108,140,255,.15);border-radius:10px">
      <div style="font-size:12px;font-weight:700;color:#6c8cff;margin-bottom:8px"><i class="fa fa-lightbulb"></i> Example</div>
      <div style="font-size:13px;color:var(--fg2);line-height:1.8">
        <b>User D</b> invests <b>$1,000</b> in Copy Trading.<br>
        → <b>User C</b> (L1 upline) gets $1,000 × 2% = <b style="color:var(--green)">$20</b><br>
        → <b>User B</b> (L2 upline) gets $1,000 × 1% = <b style="color:var(--green)">$10</b><br>
        → <b>User A</b> (L3 upline) gets $1,000 × 0.5% = <b style="color:var(--green)">$5</b><br>
        → <b>Root</b> (L4 upline) gets $1,000 × 0.5% = <b style="color:var(--green)">$5</b><br>
        Total paid out: <b>$40</b> (4% of investment)
      </div>
    </div>
  </div>
</div>

<!-- 2. FD Referral Income -->
<div class="card" id="fd_referral" style="margin-bottom:20px">
  <div class="card-header" style="border-bottom:2px solid #f59e0b">
    <h2><i class="fa fa-landmark" style="color:#f59e0b"></i> 2. FD Referral Income</h2>
  </div>
  <div style="padding:4px 0">
    <table style="width:100%;font-size:13px">
      <tr><td style="width:160px;font-weight:600;color:var(--fg2);padding:8px 0">Trigger</td>
          <td>Automatic — when a <b>Fixed Deposit</b> transaction is approved</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Formula</td>
          <td><code>FD_amount × 5%</code></td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Rate Source</td>
          <td>MLM Settings key <code>fd_referral_pct</code> (default 5%)</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Eligible</td>
          <td><b>Direct referrer only</b> (not the full upline chain)</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Credited to</td>
          <td><code>wallet_balance</code></td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Guard</td>
          <td>One FD referral per transaction per referrer (no duplicates)</td></tr>
    </table>

    <div style="margin-top:16px;padding:14px;background:rgba(245,158,11,.06);border:1px solid rgba(245,158,11,.15);border-radius:10px">
      <div style="font-size:12px;font-weight:700;color:#f59e0b;margin-bottom:8px"><i class="fa fa-lightbulb"></i> Example</div>
      <div style="font-size:13px;color:var(--fg2);line-height:1.8">
        <b>User B</b> invests <b>$5,000</b> in a Fixed Deposit. User B was referred by <b>User A</b>.<br>
        → <b>User A</b> gets $5,000 × 5% = <b style="color:var(--green)">$250</b>
      </div>
    </div>
  </div>
</div>

<!-- 3. Booster Income -->
<div class="card" id="booster" style="margin-bottom:20px">
  <div class="card-header" style="border-bottom:2px solid #8b5cf6">
    <h2><i class="fa fa-rocket" style="color:#8b5cf6"></i> 3. Booster Income</h2>
  </div>
  <div style="padding:4px 0">
    <table style="width:100%;font-size:13px">
      <tr><td style="width:160px;font-weight:600;color:var(--fg2);padding:8px 0">Trigger</td>
          <td>Automatic — on <b>every</b> investment approval (all service types)</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Formula</td>
          <td><code>buyer's_commissions_from_this_txn × booster_pct</code></td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Default Rate</td>
          <td><b>10%</b> of the buyer's own commissions earned from this transaction</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Eligible</td>
          <td>Buyer's <b>direct referrer</b> only, but <b>all 3 conditions</b> must be met:
            <ol style="margin:6px 0 0 16px;color:var(--fg2);line-height:1.8;font-size:12px">
              <li>Has at least one active investment (completed / locked / matured)</li>
              <li>Referred ≥ <b>2 users</b> within the last <b>15 days</b></li>
              <li>Buyer actually earned commissions from this transaction</li>
            </ol>
          </td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Credited to</td>
          <td><code>wallet_balance</code></td></tr>
    </table>

    <div style="margin-top:16px;padding:14px;background:rgba(139,92,246,.06);border:1px solid rgba(139,92,246,.15);border-radius:10px">
      <div style="font-size:12px;font-weight:700;color:#8b5cf6;margin-bottom:8px"><i class="fa fa-lightbulb"></i> Example</div>
      <div style="font-size:13px;color:var(--fg2);line-height:1.8">
        <b>User C</b> invests $1,000 and earns <b>$20</b> in commissions from the transaction (as an upline of others).<br>
        <b>User B</b> (C's referrer) has 2 recent referrals and an active investment.<br>
        → <b>User B</b> gets $20 × 10% = <b style="color:var(--green)">$2</b> booster income
      </div>
    </div>
  </div>
</div>

<!-- 4. Cashback -->
<div class="card" id="cashback" style="margin-bottom:20px">
  <div class="card-header" style="border-bottom:2px solid #10b981">
    <h2><i class="fa fa-circle-dollar-to-slot" style="color:#10b981"></i> 4. Cashback</h2>
  </div>
  <div style="padding:4px 0">
    <table style="width:100%;font-size:13px">
      <tr><td style="width:160px;font-weight:600;color:var(--fg2);padding:8px 0">Trigger</td>
          <td><b>Manual admin batch</b> — Admin selects month and clicks <a href="cashback_release.php" style="color:var(--acc)">Release Cashback</a></td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Applies to</td>
          <td>Solar, Property, and Fixed Deposit investments with status <code>completed</code> or <code>locked</code></td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Formula</td>
          <td>
            <b>Solar / Property:</b> <code>amount × 4%/month</code><br>
            <b>Fixed Deposit:</b> <code>amount × (ROI% ÷ period_months ÷ 100)</code> per month<br>
            <small style="color:var(--fg3)">Custom date range: prorated by days</small>
          </td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Lifetime Cap</td>
          <td><b style="color:var(--red)">100% of invested amount</b> — tracked via <code>total_cashback_paid</code>. Once hit, investment auto-matures.</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Side Effect</td>
          <td>Automatically triggers <b>Level Income</b> to all upline referrers (see #5)</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Reverts</td>
          <td>Admin can revert individual releases (reverses cashback + all derived Level Income)</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Credited to</td>
          <td><code>wallet_balance</code></td></tr>
    </table>

    <div style="margin-top:16px;padding:14px;background:rgba(16,185,129,.06);border:1px solid rgba(16,185,129,.15);border-radius:10px">
      <div style="font-size:12px;font-weight:700;color:#10b981;margin-bottom:8px"><i class="fa fa-lightbulb"></i> Example</div>
      <div style="font-size:13px;color:var(--fg2);line-height:1.8">
        <b>User A</b> has a <b>$10,000</b> Solar investment.<br>
        Admin releases cashback for March 2026:<br>
        → $10,000 × 4% = <b style="color:var(--green)">$400</b> credited to wallet<br>
        Lifetime cap = $10,000 (100%). After 25 months ($10K total), investment auto-matures.
      </div>
    </div>
  </div>
</div>

<!-- 5. Level Income -->
<div class="card" id="level_income" style="margin-bottom:20px">
  <div class="card-header" style="border-bottom:2px solid #f97316">
    <h2><i class="fa fa-layer-group" style="color:#f97316"></i> 5. Level Income (on Earnings)</h2>
  </div>
  <div style="padding:4px 0">
    <table style="width:100%;font-size:13px">
      <tr><td style="width:160px;font-weight:600;color:var(--fg2);padding:8px 0">Trigger</td>
          <td><b>Automatic side-effect</b> of: (1) Cashback release, (2) CT Profit crediting</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">NOT at</td>
          <td>Investment time — only on <b>earnings</b> (cashback, CT profit)</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Formula</td>
          <td><code>earning_amount × depth_rate</code> — rate depends on position in the upline chain</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Depth Levels</td>
          <td><b>20 levels</b> — depth 1 = direct referrer, depth 2 = referrer's referrer, … depth 20</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Rate Config</td>
          <td>Admin-configurable per depth (1–20) via <a href="income_rates.php?tab=level" style="color:var(--acc)">Income Rates → Level Income</a></td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Credited to</td>
          <td><code style="color:#f97316;font-weight:600">withdrawal_wallet</code> <small style="color:var(--fg3)">(different from other incomes!)</small></td></tr>
    </table>

    <div style="margin-top:14px">
      <div style="font-size:12px;font-weight:700;color:#f97316;margin-bottom:8px">Depth-Based Rates (configurable)</div>
      <div style="display:flex;flex-wrap:wrap;gap:4px">
        <?php for($d=1;$d<=20;$d++): ?>
          <span style="padding:2px 6px;border-radius:4px;font-size:10px;background:rgba(249,115,22,.1);color:#f97316">Depth <?=$d?></span>
        <?php endfor; ?>
      </div>
      <div style="font-size:11px;color:var(--fg3);margin-top:6px">Each depth position has a separate configurable percentage. Set rates in Income Rates → Level Income tab.</div>
    </div>

    <div style="margin-top:16px;padding:14px;background:rgba(249,115,22,.06);border:1px solid rgba(249,115,22,.15);border-radius:10px">
      <div style="font-size:12px;font-weight:700;color:#f97316;margin-bottom:8px"><i class="fa fa-lightbulb"></i> Example</div>
      <div style="font-size:13px;color:var(--fg2);line-height:1.8">
        <b>User D</b> earns <b>$400</b> cashback. Suppose depth rates: 10%, 5%, 3%, 2%, 1%…<br>
        → <b>User C</b> (depth 1 — direct referrer): $400 × 10% = <b style="color:var(--green)">$40</b> → withdrawal_wallet<br>
        → <b>User B</b> (depth 2): $400 × 5% = <b style="color:var(--green)">$20</b> → withdrawal_wallet<br>
        → <b>User A</b> (depth 3): $400 × 3% = <b style="color:var(--green)">$12</b> → withdrawal_wallet<br>
        … continues up to depth 20 if rates are set.
      </div>
    </div>
  </div>
</div>

<!-- 7. Binary Matching Income -->
<div class="card" id="binary_matching" style="margin-bottom:20px">
  <div class="card-header" style="border-bottom:2px solid #06b6d4">
    <h2><i class="fa fa-scale-balanced" style="color:#06b6d4"></i> 6. Binary Matching Income</h2>
  </div>
  <div style="padding:4px 0">
    <table style="width:100%;font-size:13px">
      <tr><td style="width:160px;font-weight:600;color:var(--fg2);padding:8px 0">Trigger</td>
          <td><b>Manual admin batch</b> — Admin sets period & rate, runs via <a href="matching_income.php" style="color:var(--acc)">Matching Income</a></td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Default Rate</td>
          <td><b>3%</b> of new balanced volume (adjustable per run)</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Eligibility</td>
          <td>Active user, level ≥ 1, has at least one direct referral</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Carry System</td>
          <td>Cumulative tracking — only <b>new</b> balanced volume since last run gets paid</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Revert</td>
          <td>Full run reversal available (restores wallets, rolls back carry)</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Credited to</td>
          <td><code>wallet_balance</code></td></tr>
    </table>

    <div style="margin-top:14px;font-size:13px;font-weight:600;color:var(--fg2)">Algorithm (Big-Leg / Small-Leg):</div>
    <ol style="margin:8px 0 0 16px;font-size:13px;color:var(--fg2);line-height:2">
      <li>Find the <b>biggest</b> direct-child branch by all-time investment volume → <b>Big Leg</b></li>
      <li><b>Combined</b> = total downline volume − Big Leg (all other branches)</li>
      <li><b>Matched</b> = min(Big Leg, Combined) — the balanced portion</li>
      <li><b>New Matched</b> = Matched − previously paid (from carry table)</li>
      <li><b>Carry Forward</b> = |Big Leg − Combined| — unmatched excess rolls over</li>
      <li><b>Bonus</b> = New Matched × 3%</li>
    </ol>

    <div style="margin-top:16px;padding:14px;background:rgba(6,182,212,.06);border:1px solid rgba(6,182,212,.15);border-radius:10px">
      <div style="font-size:12px;font-weight:700;color:#06b6d4;margin-bottom:8px"><i class="fa fa-lightbulb"></i> Example</div>
      <div style="font-size:13px;color:var(--fg2);line-height:1.8">
        <b>User A</b> has 3 direct referrals with branches:
        <span style="font-weight:600">B = $50K</span>,
        <span style="font-weight:600">C = $20K</span>,
        <span style="font-weight:600">D = $10K</span><br>
        → Big Leg = <b>$50K</b> (Branch B)<br>
        → Combined = $20K + $10K = <b>$30K</b><br>
        → Matched = min($50K, $30K) = <b>$30K</b><br>
        → Carry Forward = $50K − $30K = <b>$20K</b> (rolls over for next run)<br>
        → Previous Paid = <b>$10K</b><br>
        → New Matched = $30K − $10K = <b>$20K</b><br>
        → Bonus = $20K × 3% = <b style="color:var(--green)">$600</b>
      </div>
    </div>
  </div>
</div>

<!-- 8. CT Profit Deduction -->
<div class="card" id="ct_profit" style="margin-bottom:20px">
  <div class="card-header" style="border-bottom:2px solid #ef4444">
    <h2><i class="fa fa-chart-line" style="color:#ef4444"></i> 7. CT Profit Deduction (Copy Trading Profit)</h2>
  </div>
  <div style="padding:4px 0">
    <table style="width:100%;font-size:13px">
      <tr><td style="width:160px;font-weight:600;color:var(--fg2);padding:8px 0">Trigger</td>
          <td><b>Manual admin action</b> — Admin fetches real P/L from MT5 API via <a href="ct_profit_deduction.php" style="color:var(--acc)">Profit Deduction</a></td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Source</td>
          <td>Actual trading profit/loss from MT5 deal history (closed trades, not balance operations)</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Side Effect</td>
          <td>Automatically triggers <b>Level Income</b> distribution to all upline referrers</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Guard</td>
          <td>No duplicate deduction for the same (account + date range) pair</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Revert</td>
          <td>Individual profit deductions can be reverted</td></tr>
      <tr><td style="font-weight:600;color:var(--fg2);padding:8px 0">Credited to</td>
          <td><code style="color:#f97316;font-weight:600">withdrawal_wallet</code></td></tr>
    </table>

    <div style="margin-top:16px;padding:14px;background:rgba(239,68,68,.06);border:1px solid rgba(239,68,68,.15);border-radius:10px">
      <div style="font-size:12px;font-weight:700;color:#ef4444;margin-bottom:8px"><i class="fa fa-lightbulb"></i> Example</div>
      <div style="font-size:13px;color:var(--fg2);line-height:1.8">
        Admin selects Master #7700012 and date range Mar 1–22.<br>
        MT5 API returns <b>User X</b> earned <b>$200</b> profit from closed trades.<br>
        → <b>$200</b> credited to User X's withdrawal_wallet<br>
        → Level Income auto-distributes to all uplines (e.g. direct referrer gets $200 × 10% = $20)
      </div>
    </div>
  </div>
</div>

<!-- Commission Processing Flow -->
<div class="card" id="flow" style="margin-bottom:20px">
  <div class="card-header">
    <h2><i class="fa fa-diagram-project" style="color:var(--acc)"></i> Processing Flow</h2>
  </div>
  <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px">
    <div>
      <div style="font-size:13px;font-weight:700;color:var(--fg);margin-bottom:10px;border-bottom:1px solid var(--bor);padding-bottom:6px">
        <i class="fa fa-bolt" style="color:#f59e0b"></i> At Investment Approval (Automatic)
      </div>
      <div style="font-size:12px;color:var(--fg2);line-height:2.2;padding-left:12px;border-left:2px solid rgba(245,158,11,.25)">
        <div>1. <b>Direct Income</b> → 4% split across 4 upline levels <small>(CT/RF only)</small></div>
        <div>1b. <b>FD Referral</b> → 5% to direct referrer <small>(FD only)</small></div>
        <div>2. <b>Booster Income</b> → 10% of buyer's commissions to referrer</div>
      </div>
    </div>
    <div>
      <div style="font-size:13px;font-weight:700;color:var(--fg);margin-bottom:10px;border-bottom:1px solid var(--bor);padding-bottom:6px">
        <i class="fa fa-calendar-check" style="color:#10b981"></i> On Earnings (Admin/Batch)
      </div>
      <div style="font-size:12px;color:var(--fg2);line-height:2.2;padding-left:12px;border-left:2px solid rgba(16,185,129,.25)">
        <div>3. <b>Cashback Release</b> → 4%/mo of investment → triggers Level Income</div>
        <div>4. <b>CT Profit Deduction</b> → real MT5 P/L → triggers Level Income</div>
        <div>5. <b>Level Income</b> → auto side-effect of #3 and #4, 20 depth levels (→ withdrawal_wallet)</div>
        <div>6. <b>Binary Matching</b> → 3% of new balanced volume (periodic batch)</div>
      </div>
    </div>
  </div>
</div>

<!-- Wallet Reference -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header">
    <h2><i class="fa fa-wallet" style="color:var(--acc)"></i> Wallet Reference</h2>
  </div>
  <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px">
    <div style="padding:14px;background:rgba(108,140,255,.06);border:1px solid rgba(108,140,255,.15);border-radius:10px">
      <div style="font-size:13px;font-weight:700;color:#6c8cff;margin-bottom:8px"><code>wallet_balance</code></div>
      <ul style="margin:0;padding-left:18px;font-size:12px;color:var(--fg2);line-height:2">
        <li>Direct Income</li>
        <li>FD Referral Income</li>
        <li>Booster Income</li>
        <li>Binary Matching Income</li>
        <li>Cashback</li>
      </ul>
    </div>
    <div style="padding:14px;background:rgba(249,115,22,.06);border:1px solid rgba(249,115,22,.15);border-radius:10px">
      <div style="font-size:13px;font-weight:700;color:#f97316;margin-bottom:8px"><code>withdrawal_wallet</code></div>
      <ul style="margin:0;padding-left:18px;font-size:12px;color:var(--fg2);line-height:2">
        <li>Level Income (from cashback)</li>
        <li>Level Income (from CT profit)</li>
        <li>CT Profit Deductions</li>
      </ul>
    </div>
  </div>
</div>

<?php include __DIR__.'/_layout_end.php'; ?>
