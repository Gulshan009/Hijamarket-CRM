<?php
declare(strict_types=1);

namespace Api\Controllers;

use Api\Auth;
use Api\Core\Request;
use Api\Core\Response;

/**
 * Self-hosted product analytics — events land in crm_app_events (no third party,
 * data stays in your CRM). Public endpoint so pre-login funnel events
 * (login_attempt/success/fail) are captured; attributed to a user if a valid
 * bearer token is present.
 */
final class EventsController
{
    private const ALLOWED = [
        'app_open', 'screen_view',
        'login_attempt', 'login_success', 'login_fail', 'logout',
        'deposit_started', 'deposit_submitted', 'withdraw_started', 'withdraw_submitted',
        'transfer_submitted', 'copy_subscribe', 'pamm_allocate',
        'kyc_upload', 'receipt_upload', 'api_error',
    ];

    /** POST /v1/events  { events:[{event, props?, ts?}], platform?, app_version? }  (also accepts a single event) */
    public static function track(Request $req): void
    {
        // Soft auth: attribute to a user when a valid token is supplied.
        $userType = null; $userId = null;
        $tok = $req->bearerToken();
        if ($tok) {
            $auth = Auth::resolve($tok, 'access');
            if ($auth) { $userType = $auth['role']; $userId = $auth['id']; }
        }

        $batch = $req->input('events');
        if (!is_array($batch)) {
            $batch = [['event' => $req->str('event'), 'props' => $req->input('props')]];
        }
        $platform = substr($req->str('platform'), 0, 12) ?: null;
        $appVer   = substr($req->str('app_version'), 0, 20) ?: null;
        $ip       = $_SERVER['REMOTE_ADDR'] ?? null;

        $n = 0;
        foreach (array_slice($batch, 0, 50) as $e) {
            $name = is_array($e) ? (string)($e['event'] ?? '') : '';
            if ($name === '' || !in_array($name, self::ALLOWED, true)) continue;
            $props = (is_array($e) && isset($e['props']) && is_array($e['props'])) ? json_encode($e['props']) : null;
            \dbAffect(
                "INSERT INTO crm_app_events (user_type,user_id,event,props,platform,app_version,ip,created_at)
                 VALUES (?,?,?,?,?,?,?,NOW())",
                [$userType, $userId, $name, $props, $platform, $appVer, $ip]
            );
            $n++;
        }
        Response::ok(['accepted' => $n]);
    }
}
