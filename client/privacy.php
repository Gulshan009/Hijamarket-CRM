<?php
/**
 * Client Portal — Privacy Policy (public, no auth)
 */
require_once __DIR__.'/../config.php';

$brand    = dbVal("SELECT `value` FROM crm_settings WHERE `key`='brand_name'") ?: 'ForexCRM';
$company  = dbVal("SELECT `value` FROM crm_settings WHERE `key`='legal_company_name'") ?: $brand;
$version  = dbVal("SELECT `value` FROM crm_settings WHERE `key`='gdpr_privacy_version'") ?: '1.0';
$year     = date('Y');

$pageTitle = 'Privacy Policy';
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
  <h1>Privacy Policy</h1>
  <div class="meta"><?= e($company) ?> &mdash; Version <?= e($version) ?> &mdash; Last updated <?= $year ?></div>

  <h2>1. Introduction</h2>
  <p>This Privacy Policy explains how <?= e($company) ?> ("Company", "we", "us") collects, uses, and protects your personal information when you use our trading services. We are committed to protecting your privacy in accordance with applicable data protection laws.</p>

  <h2>2. Information We Collect</h2>
  <p>We collect the following types of personal information:</p>
  <ul>
    <li><strong>Identity data:</strong> Name, date of birth, national ID / passport number</li>
    <li><strong>Contact data:</strong> Email address, phone number, residential address</li>
    <li><strong>Financial data:</strong> Bank account details, payment card information, transaction history</li>
    <li><strong>Technical data:</strong> IP address, browser type, device identifiers, login times</li>
    <li><strong>Usage data:</strong> Trading activity, platform interactions, preferences</li>
    <li><strong>KYC documents:</strong> Government-issued identity documents, proof of address</li>
  </ul>

  <h2>3. How We Use Your Information</h2>
  <p>We use your personal information to:</p>
  <ul>
    <li>Open and manage your trading account</li>
    <li>Process deposits, withdrawals, and trades</li>
    <li>Comply with legal and regulatory obligations (KYC/AML)</li>
    <li>Communicate with you about your account and our services</li>
    <li>Prevent fraud and ensure platform security</li>
    <li>Improve our services and develop new products</li>
    <li>Send marketing communications (where you have consented)</li>
  </ul>

  <h2>4. Legal Basis for Processing</h2>
  <p>We process your personal data on the following legal bases:</p>
  <ul>
    <li><strong>Contract performance:</strong> Processing necessary to provide our services</li>
    <li><strong>Legal obligation:</strong> Compliance with AML, KYC, and financial regulations</li>
    <li><strong>Legitimate interests:</strong> Fraud prevention, security, and business operations</li>
    <li><strong>Consent:</strong> Marketing communications and optional data processing</li>
  </ul>

  <h2>5. Data Sharing</h2>
  <p>We may share your personal information with:</p>
  <ul>
    <li>Regulatory authorities as required by law</li>
    <li>Payment service providers to process transactions</li>
    <li>Identity verification and KYC service providers</li>
    <li>Our technology and infrastructure partners under data processing agreements</li>
  </ul>
  <p>We do not sell your personal data to third parties.</p>

  <h2>6. Data Retention</h2>
  <p>We retain your personal data for as long as your account remains active and for a minimum of 5 years after account closure, in compliance with financial regulations. KYC documents may be retained for longer periods as required by law.</p>

  <h2>7. Your Rights</h2>
  <p>Subject to applicable law, you have the right to:</p>
  <ul>
    <li>Access the personal data we hold about you</li>
    <li>Request correction of inaccurate data</li>
    <li>Request deletion of your data (subject to legal obligations)</li>
    <li>Object to or restrict certain processing</li>
    <li>Request portability of your data</li>
    <li>Withdraw consent at any time where processing is consent-based</li>
  </ul>

  <h2>8. Cookies</h2>
  <p>We use essential cookies to maintain your session and keep you logged in. By using our platform, you consent to the use of these session cookies. We do not use third-party tracking or advertising cookies.</p>

  <h2>9. Security</h2>
  <p>We implement industry-standard technical and organizational measures to protect your personal data, including encryption, access controls, and regular security assessments.</p>

  <h2>10. Contact</h2>
  <p>To exercise your rights or for questions about this Privacy Policy, please contact our Data Protection team through the client portal support system.</p>

  <div style="margin-top:40px;padding-top:20px;border-top:1px solid var(--bor);font-size:12px;color:var(--fg2)">
    &copy; <?= $year ?> <?= e($company) ?>. All rights reserved.
    &nbsp;|&nbsp; <a href="<?= USER_BASE ?>/terms">Terms &amp; Conditions</a>
    &nbsp;|&nbsp; <a href="<?= USER_BASE ?>/risk_disclosure">Risk Disclosure</a>
  </div>
</div>
</body>
</html>
