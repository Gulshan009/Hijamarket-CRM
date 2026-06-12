<?php
declare(strict_types=1);

namespace Api\Controllers;

use Api\RateLimit;
use Api\Idempotency;
use Api\Core\Request;
use Api\Core\Response;

/**
 * Funding extras: a provider-agnostic online deposit flow, crypto deposits,
 * saved payout methods, and a wallet currency-exchange request.
 *
 * The online gateway is config-driven (crm_settings): set `payment_gateway`
 * (e.g. stripe|paypal|local) and `payment_checkout_base` to a hosted-checkout
 * URL; deposits return a redirect_url. The webhook verifies a shared secret in
 * `payment_webhook_secret`. Crypto wallets come from `crypto_wallets_json`.
 * Everything degrades to a pending manual deposit when nothing is configured.
 */
final class PaymentsController
{
    /** GET /v1/client/payment-methods — what funding options are available. */
    public static function methods(Request $req): void
    {
        $gateway = trim((string)\setting('payment_gateway', ''));
        $wallets = json_decode((string)\setting('crypto_wallets_json', '[]'), true) ?: [];
        Response::ok([
            'online' => [
                'enabled'  => $gateway !== '' && $gateway !== 'none',
                'provider' => $gateway ?: null,
                'cards'    => $gateway !== '' && $gateway !== 'none',
            ],
            'crypto' => array_map(fn($w) => ['network' => $w['network'] ?? '', 'has_address' => !empty($w['address'])], $wallets),
            'manual' => [
                ['key' => 'bank',   'label' => 'Bank Transfer'],
                ['key' => 'wallet', 'label' => 'E-Wallet'],
            ],
        ]);
    }

    /**
     * POST /v1/client/deposits/online  { mt5_login, amount }
     * Creates a pending deposit and returns a checkout redirect (or manual
     * instructions if no gateway is configured).
     */
    public static function onlineDeposit(Request $req): void
    {
        RateLimit::write('client', $req->userId(), 'deposit', 15, 60);
        $cid    = $req->userId();
        $login  = $req->int('mt5_login');
        $amount = (float)$req->input('amount', 0);
        if ($amount <= 0) Response::error('Amount must be greater than zero', 422);
        if (!\dbRow("SELECT id FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$cid, $login])) {
            Response::error('Select a valid trading account', 422);
        }

        $gateway = trim((string)\setting('payment_gateway', ''));
        $ref     = 'ON-' . strtoupper(bin2hex(random_bytes(5)));
        $idem    = Idempotency::begin($req, 'deposit');
        \dbAffect(
            "INSERT INTO crm_deposits (client_id,mt5_login,amount,currency,method,reference,status,created_at)
             VALUES (?,?,?,?,?,?,'pending',NOW())",
            [$cid, $login, $amount, 'USD', 'online:' . ($gateway ?: 'manual'), $ref]
        );

        $redirect = null;
        if ($gateway !== '' && $gateway !== 'none') {
            $base = rtrim((string)\setting('payment_checkout_base', ''), '?&');
            if ($base !== '') {
                $sep = str_contains($base, '?') ? '&' : '?';
                $redirect = $base . $sep . http_build_query(['ref' => $ref, 'amount' => $amount, 'currency' => 'USD']);
            }
        }
        $payload = [
            'success'      => true,
            'data'         => ['reference' => $ref, 'redirect_url' => $redirect],
            'message'      => $redirect ? 'Complete your payment in the secure checkout.' : 'Deposit request created — follow the payment instructions to fund it.',
        ];
        Idempotency::finish($idem, 201, $payload);
        Response::json($payload, 201);
    }

    /** POST /v1/client/deposits/crypto  { mt5_login, amount, network } — returns the deposit address. */
    public static function cryptoDeposit(Request $req): void
    {
        RateLimit::write('client', $req->userId(), 'deposit', 15, 60);
        $cid     = $req->userId();
        $login   = $req->int('mt5_login');
        $amount  = (float)$req->input('amount', 0);
        $network = strtoupper(trim($req->str('network')));
        if ($amount <= 0) Response::error('Amount must be greater than zero', 422);
        if (!\dbRow("SELECT id FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$cid, $login])) {
            Response::error('Select a valid trading account', 422);
        }
        $wallets = json_decode((string)\setting('crypto_wallets_json', '[]'), true) ?: [];
        $wallet  = null;
        foreach ($wallets as $w) { if (strtoupper($w['network'] ?? '') === $network) { $wallet = $w; break; } }
        if (!$wallet || empty($wallet['address'])) Response::error('That crypto network is not available', 422);

        $ref  = 'CR-' . strtoupper(bin2hex(random_bytes(5)));
        $idem = Idempotency::begin($req, 'deposit');
        \dbAffect(
            "INSERT INTO crm_deposits (client_id,mt5_login,amount,currency,method,reference,status,created_at)
             VALUES (?,?,?,?,?,?,'pending',NOW())",
            [$cid, $login, $amount, 'USD', 'crypto:' . $network, $ref]
        );
        $payload = [
            'success' => true,
            'data'    => ['reference' => $ref, 'network' => $network, 'address' => $wallet['address'], 'amount' => $amount],
            'message' => "Send the exact amount to the address, then our team will confirm your deposit.",
        ];
        Idempotency::finish($idem, 201, $payload);
        Response::json($payload, 201);
    }

    /**
     * POST /v1/payments/webhook/{provider}  (public)
     * Marks a deposit paid when the configured shared secret matches. Provider-
     * specific signature logic plugs in here once a PSP is chosen.
     */
    public static function webhook(Request $req): void
    {
        $secret = (string)\setting('payment_webhook_secret', '');
        $given  = (string)($req->header('X-Webhook-Secret') ?? '');
        if ($secret === '' || !hash_equals($secret, $given)) Response::error('Unauthorized', 401);

        $ref    = $req->str('reference');
        $status = $req->str('status');
        if ($ref === '') Response::error('Missing reference', 422);
        if ($status !== 'paid') { Response::ok(null, null, 'Ignored'); }

        // Atomic claim → credit MT5 → mark approved (mirrors admin approval).
        $dep = \dbRow("SELECT id, mt5_login, amount FROM crm_deposits WHERE reference=? AND status='pending'", [$ref]);
        if (!$dep) Response::ok(null, null, 'No matching pending deposit');
        $claim = \dbAffect("UPDATE crm_deposits SET status='approved', processed_at=NOW() WHERE id=? AND status='pending'", [$dep->id]);
        if (!$claim) Response::ok(null, null, 'Already processed');

        $res = \apiPost('/api/balance/deposit', ['login' => (int)$dep->mt5_login, 'amount' => (float)$dep->amount, 'comment' => 'Online deposit ' . $ref]);
        if (empty($res['success'])) {
            \dbAffect("UPDATE crm_deposits SET status='pending', processed_at=NULL WHERE id=?", [$dep->id]);
            Response::error('Crediting failed; will retry', 502);
        }
        Response::ok(['reference' => $ref], null, 'Deposit credited');
    }

    // ── Saved payout methods ────────────────────────────────────────────────────

    /** GET /v1/client/saved-methods */
    public static function savedMethods(Request $req): void
    {
        $rows = \dbRows("SELECT id, type, label, details_json, is_default FROM crm_saved_methods WHERE client_id=? ORDER BY is_default DESC, id DESC", [$req->userId()]);
        Response::ok(array_map(fn($r) => [
            'id' => (int)$r->id, 'type' => $r->type, 'label' => $r->label,
            'details' => $r->details_json ? json_decode($r->details_json, true) : null, 'is_default' => (int)$r->is_default,
        ], $rows));
    }

    /** POST /v1/client/saved-methods  { type, label, details:{...} } */
    public static function addSavedMethod(Request $req): void
    {
        $cid  = $req->userId();
        $type = in_array($req->str('type'), ['bank', 'wallet', 'crypto', 'card'], true) ? $req->str('type') : 'bank';
        $label = trim($req->str('label'));
        if ($label === '') Response::error('Enter a label', 422);
        $details = $req->input('details', []);
        if (!is_array($details)) $details = [];
        // Never store full card numbers / secrets — keep only a masked tail.
        if (isset($details['number'])) $details = ['last4' => substr(preg_replace('/\D/', '', (string)$details['number']), -4)] + $details;
        unset($details['number'], $details['cvv'], $details['cvc']);

        if ((int)(\dbRow("SELECT COUNT(*) n FROM crm_saved_methods WHERE client_id=?", [$cid])->n ?? 0) >= 20) {
            Response::error('You have reached the maximum saved methods', 422);
        }
        \dbAffect("INSERT INTO crm_saved_methods (client_id,type,label,details_json,is_default,created_at) VALUES (?,?,?,?,0,NOW())",
            [$cid, $type, $label, json_encode($details)]);
        global $crm_db;
        Response::created(['id' => (int)$crm_db->lastInsertId()], 'Payment method saved');
    }

    /** DELETE /v1/client/saved-methods/{id} */
    public static function deleteSavedMethod(Request $req): void
    {
        \dbAffect("DELETE FROM crm_saved_methods WHERE id=? AND client_id=?", [(int)$req->param('id'), $req->userId()]);
        Response::ok(null, null, 'Removed');
    }

    // ── Currency exchange (between the client's own accounts) ────────────────────

    /** GET /v1/client/exchange/quote?from=USD&to=EUR&amount=100 — indicative rate. */
    public static function exchangeQuote(Request $req): void
    {
        $from = strtoupper($req->str('from', 'USD'));
        $to   = strtoupper($req->str('to', 'USD'));
        $amt  = (float)$req->input('amount', 0);
        $rate = self::rate($from, $to);
        Response::ok(['from' => $from, 'to' => $to, 'rate' => $rate, 'amount' => $amt, 'converted' => round($amt * $rate, 2)]);
    }

    /** POST /v1/client/exchange  { from_login, to_login, amount } — request a wallet exchange. */
    public static function exchange(Request $req): void
    {
        RateLimit::write('client', $req->userId(), 'exchange', 10, 60);
        $cid  = $req->userId();
        $from = $req->int('from_login');
        $to   = $req->int('to_login');
        $amt  = (float)$req->input('amount', 0);
        if ($amt <= 0 || $from === $to) Response::error('Enter a valid amount and two different accounts', 422);

        $fa = \dbRow("SELECT mt5_group FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$cid, $from]);
        $ta = \dbRow("SELECT mt5_group FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$cid, $to]);
        if (!$fa || !$ta) Response::error('Both accounts must belong to you', 422);

        $fc = self::currencyOf((int)$from);
        $tc = self::currencyOf((int)$to);
        $rate = self::rate($fc, $tc);
        $converted = round($amt * $rate, 2);

        $idem = Idempotency::begin($req, 'exchange');
        \dbAffect(
            "INSERT INTO crm_exchange_requests (client_id,from_login,to_login,from_currency,to_currency,amount,rate,converted,status,created_at)
             VALUES (?,?,?,?,?,?,?,?, 'pending', NOW())",
            [$cid, $from, $to, $fc, $tc, $amt, $rate, $converted]
        );
        \dbAffect("INSERT INTO crm_notifications (user_type,user_id,title,message,link,created_at)
                   VALUES ('admin',0,'Currency Exchange Request',?, '/admin/transfers', NOW())",
            ["A client requested to exchange {$amt} {$fc} → {$converted} {$tc} (#{$from}→#{$to})."]);
        $payload = ['success' => true, 'data' => ['converted' => $converted, 'rate' => $rate], 'message' => 'Exchange requested — it will be processed shortly.'];
        Idempotency::finish($idem, 201, $payload);
        Response::json($payload, 201);
    }

    private static function currencyOf(int $login): string
    {
        $live = \apiGet("/api/account/{$login}");
        return strtoupper((string)($live['currency'] ?? $live['Currency'] ?? 'USD')) ?: 'USD';
    }

    /** Rate from an admin-maintained table (crm_settings.fx_rates_json), default 1.0. */
    private static function rate(string $from, string $to): float
    {
        if ($from === $to) return 1.0;
        $rates = json_decode((string)\setting('fx_rates_json', '{}'), true) ?: [];
        $key = "{$from}_{$to}";
        if (isset($rates[$key])) return (float)$rates[$key];
        if (isset($rates["{$to}_{$from}"]) && (float)$rates["{$to}_{$from}"] > 0) return round(1 / (float)$rates["{$to}_{$from}"], 6);
        return 1.0;
    }
}
