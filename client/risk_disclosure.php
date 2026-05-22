<?php
/**
 * Client Portal — Risk Disclosure (public, no auth)
 */
require_once __DIR__.'/../config.php';

$brand    = dbVal("SELECT `value` FROM crm_settings WHERE `key`='brand_name'") ?: 'ForexCRM';
$company  = dbVal("SELECT `value` FROM crm_settings WHERE `key`='legal_company_name'") ?: $brand;
$year     = date('Y');

$pageTitle = 'Risk Disclosure';
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($pageTitle) ?> — <?= e($brand) ?></title>
<?php include __DIR__.'/../_style.php'; ?>
<style>
.legal-wrap{max-width:860px;margin:40px auto;padding:0 20px 60px}
.legal-wrap h1{font-size:28px;font-weight:800;margin-bottom:6px}
.legal-wrap .meta{font-size:13px;color:var(--fg2);margin-bottom:32px}
.legal-wrap h2{font-size:17px;font-weight:700;margin:28px 0 10px;color:var(--fg)}
.legal-wrap p,.legal-wrap li{font-size:14px;line-height:1.75;color:var(--fg2)}
.legal-wrap ul{padding-left:22px;margin:8px 0}
.legal-wrap a{color:var(--acc)}
.legal-wrap .warning-box{background:rgba(239,68,68,.08);border:1.5px solid rgba(239,68,68,.3);border-radius:10px;padding:16px 20px;margin:20px 0}
.legal-wrap .warning-box p{color:var(--fg);font-weight:500;margin:0}
.back-link{display:inline-flex;align-items:center;gap:6px;font-size:13px;color:var(--fg2);text-decoration:none;margin-bottom:24px}
.back-link:hover{color:var(--fg)}
</style>
</head>
<body>
<div class="legal-wrap">
  <a href="<?= USER_BASE ?>/index" class="back-link"><i class="fa-solid fa-arrow-left"></i> Back to Portal</a>
  <h1>Risk Disclosure Statement</h1>
  <div class="meta"><?= e($company) ?> &mdash; Last updated <?= $year ?></div>

  <div class="warning-box">
    <p><i class="fa-solid fa-triangle-exclamation" style="color:#ef4444;margin-right:8px"></i>
    <strong>WARNING:</strong> Trading in leveraged financial products carries a high level of risk to your capital and may not be suitable for all investors. You may lose more than your initial investment. Please ensure you fully understand the risks involved before trading.</p>
  </div>

  <h2>1. General Risk Warning</h2>
  <p>The services offered by <?= e($company) ?> involve trading in leveraged financial instruments including but not limited to: foreign exchange (Forex), Contracts for Difference (CFDs), precious metals, energy products, equity indices, individual shares, and cryptocurrencies.</p>
  <p>The high degree of leverage available with these products can work against you as well as for you. Leverage can lead to large losses as well as large gains. Before deciding to trade, you should carefully consider your investment objectives, level of experience, and risk appetite.</p>

  <h2>2. Market Risk</h2>
  <p>Financial markets are subject to unpredictable price movements driven by economic data releases, geopolitical events, central bank policy decisions, and other factors. Past performance is not indicative of future results. The value of your positions can fall as well as rise, and you may receive back less than you invested.</p>

  <h2>3. Leverage Risk</h2>
  <p>Leveraged trading means you only need to put up a fraction of the total trade value as margin. While this amplifies potential profits, it equally amplifies potential losses. A relatively small adverse market movement can result in the loss of your entire deposit. You may be required to deposit additional funds at short notice to maintain your positions.</p>

  <h2>4. Margin Call and Stop Out</h2>
  <p>If the equity in your account falls below the required margin level, you will receive a margin call. If equity continues to fall to the stop-out level, your positions may be automatically closed by the trading platform to prevent further losses. You remain liable for any negative balance.</p>

  <h2>5. Currency Risk</h2>
  <p>If your account currency differs from the currency of the instruments you are trading, changes in exchange rates may affect the value of your positions. Currency risk can increase or reduce your gains and losses.</p>

  <h2>6. Liquidity Risk</h2>
  <p>Under certain market conditions, it may be difficult or impossible to execute orders at the desired price. This can occur during periods of high market volatility, low liquidity, or around major news events. Slippage may result in trades being executed at prices different from those requested.</p>

  <h2>7. Technology Risk</h2>
  <p>Electronic trading platforms are subject to technical failures including internet connectivity issues, server outages, and software errors. You should ensure you have alternative means to manage your positions if the trading platform is unavailable. We do not accept liability for losses resulting from technology failures beyond our reasonable control.</p>

  <h2>8. Counterparty Risk</h2>
  <p>CFDs are over-the-counter (OTC) products. You are entering into a contract with <?= e($company) ?> as the counterparty. Your positions are not traded on a regulated exchange and are not protected by a central clearing house.</p>

  <h2>9. Cryptocurrency Risk</h2>
  <p>Cryptocurrency instruments are subject to extreme price volatility and may be subject to regulatory changes, hacking, fraud, and technical vulnerabilities in the underlying blockchain networks. Cryptocurrencies are not legal tender and are not backed by any government or central bank.</p>

  <h2>10. Not Suitable for All Investors</h2>
  <p>You should not trade leveraged financial products unless you:</p>
  <ul>
    <li>Understand how they work and are aware of the associated risks</li>
    <li>Can afford to sustain a total loss of the funds invested</li>
    <li>Have sufficient trading knowledge and experience</li>
    <li>Have considered seeking independent financial advice</li>
  </ul>

  <h2>11. Acknowledgement</h2>
  <p>By opening a trading account and using our services, you acknowledge that you have read, understood, and accepted this Risk Disclosure Statement. You confirm that trading leveraged products is appropriate for your financial situation, investment objectives, and risk tolerance.</p>

  <div style="margin-top:40px;padding-top:20px;border-top:1px solid var(--bor);font-size:12px;color:var(--fg2)">
    &copy; <?= $year ?> <?= e($company) ?>. All rights reserved.
    &nbsp;|&nbsp; <a href="<?= USER_BASE ?>/terms">Terms &amp; Conditions</a>
    &nbsp;|&nbsp; <a href="<?= USER_BASE ?>/privacy">Privacy Policy</a>
  </div>
</div>
</body>
</html>
