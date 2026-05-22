<?php
/**
 * Client Portal — Terms & Conditions (public, no auth)
 */
require_once __DIR__.'/../config.php';

$brand    = dbVal("SELECT `value` FROM crm_settings WHERE `key`='brand_name'") ?: 'ForexCRM';
$company  = dbVal("SELECT `value` FROM crm_settings WHERE `key`='legal_company_name'") ?: $brand;
$version  = dbVal("SELECT `value` FROM crm_settings WHERE `key`='gdpr_terms_version'") ?: '1.0';
$year     = date('Y');

$pageTitle = 'Terms & Conditions';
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
.back-link{display:inline-flex;align-items:center;gap:6px;font-size:13px;color:var(--fg2);text-decoration:none;margin-bottom:24px}
.back-link:hover{color:var(--fg)}
</style>
</head>
<body>
<div class="legal-wrap">
  <a href="<?= USER_BASE ?>/index" class="back-link"><i class="fa-solid fa-arrow-left"></i> Back to Portal</a>
  <h1>Terms &amp; Conditions</h1>
  <div class="meta"><?= e($company) ?> &mdash; Version <?= e($version) ?> &mdash; Last updated <?= $year ?></div>

  <h2>1. Introduction</h2>
  <p>These Terms and Conditions ("Terms") govern your use of the trading services provided by <?= e($company) ?> ("Company", "we", "us", or "our"). By accessing or using our services, you agree to be bound by these Terms.</p>

  <h2>2. Eligibility</h2>
  <p>You must be at least 18 years of age and legally capable of entering into binding contracts to use our services. Our services are not available to residents of jurisdictions where such services are prohibited by law.</p>

  <h2>3. Account Registration</h2>
  <p>To access our trading platform, you must register and open a trading account. You agree to:</p>
  <ul>
    <li>Provide accurate, current, and complete information during registration</li>
    <li>Maintain the security of your account credentials</li>
    <li>Notify us immediately of any unauthorized access to your account</li>
    <li>Accept responsibility for all activity that occurs under your account</li>
  </ul>

  <h2>4. Risk Warning</h2>
  <p>Trading in leveraged financial instruments, including forex, CFDs, metals, indices, and commodities, involves a high degree of risk. You may lose all of your invested capital. You should not invest money that you cannot afford to lose. Please read our Risk Disclosure carefully before trading.</p>

  <h2>5. Deposits and Withdrawals</h2>
  <p>All deposits and withdrawals are subject to our applicable fees, processing times, and verification procedures. We reserve the right to request additional documentation for anti-money laundering (AML) compliance purposes.</p>

  <h2>6. KYC / AML Policy</h2>
  <p>In accordance with applicable regulations, we are required to verify the identity of our clients. You agree to provide all documentation requested as part of our Know Your Customer (KYC) process. Failure to complete KYC may result in restrictions on your account.</p>

  <h2>7. Prohibited Activities</h2>
  <p>You agree not to use our services for any unlawful purpose, including but not limited to:</p>
  <ul>
    <li>Money laundering or terrorist financing</li>
    <li>Fraudulent or deceptive transactions</li>
    <li>Market manipulation or abusive trading practices</li>
    <li>Unauthorized use of another person's account</li>
  </ul>

  <h2>8. Intellectual Property</h2>
  <p>All content, trademarks, logos, and intellectual property displayed on our platform remain the exclusive property of <?= e($company) ?>. You may not reproduce, distribute, or create derivative works without our prior written consent.</p>

  <h2>9. Limitation of Liability</h2>
  <p>To the maximum extent permitted by applicable law, <?= e($company) ?> shall not be liable for any indirect, incidental, special, or consequential damages arising from your use of our services, including losses resulting from market movements or technical failures beyond our reasonable control.</p>

  <h2>10. Amendments</h2>
  <p>We reserve the right to amend these Terms at any time. Changes will be posted on our website and take effect immediately upon publication. Continued use of our services following any changes constitutes your acceptance of the revised Terms.</p>

  <h2>11. Governing Law</h2>
  <p>These Terms shall be governed by and construed in accordance with the laws of the jurisdiction in which <?= e($company) ?> is incorporated. Any disputes shall be subject to the exclusive jurisdiction of the courts of that jurisdiction.</p>

  <h2>12. Contact</h2>
  <p>For questions regarding these Terms, please contact our support team through the client portal.</p>

  <div style="margin-top:40px;padding-top:20px;border-top:1px solid var(--bor);font-size:12px;color:var(--fg2)">
    &copy; <?= $year ?> <?= e($company) ?>. All rights reserved.
    &nbsp;|&nbsp; <a href="<?= USER_BASE ?>/privacy">Privacy Policy</a>
    &nbsp;|&nbsp; <a href="<?= USER_BASE ?>/risk_disclosure">Risk Disclosure</a>
  </div>
</div>
</body>
</html>
