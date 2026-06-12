<?php
declare(strict_types=1);

namespace Api\Controllers;

use Api\Push;
use Api\Core\Request;
use Api\Core\Response;

/** Device push-token registration for the authenticated principal. */
final class PushController
{
    /** POST /v1/push/register  { token, platform } */
    public static function register(Request $req): void
    {
        $token = $req->str('token');
        if ($token === '' || stripos($token, 'ExpoPushToken') === false && stripos($token, 'ExponentPushToken') === false) {
            Response::error('A valid Expo push token is required', 422);
        }
        Push::register($req->role(), $req->userId(), $token, $req->str('platform') ?: null);
        Response::ok(null, null, 'Device registered for notifications');
    }

    /** POST /v1/push/unregister  { token } */
    public static function unregister(Request $req): void
    {
        $token = $req->str('token');
        if ($token !== '') Push::unregister($token);
        Response::ok(null, null, 'Device unregistered');
    }
}
