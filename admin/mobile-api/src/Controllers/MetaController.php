<?php
declare(strict_types=1);

namespace Api\Controllers;

use Api\Core\Request;
use Api\Core\Response;

/** Public, unauthenticated metadata: health check + app branding. */
final class MetaController
{
    /** GET /v1/health */
    public static function health(Request $req): void
    {
        $db = false;
        try { $db = (bool)\dbRow("SELECT 1 AS ok")->ok; } catch (\Throwable $e) {}

        $mt5 = \apiGet('/api/health');
        Response::ok([
            'status'  => 'ok',
            'version' => 'v1',
            'time'    => date('c'),
            'db'      => $db,
            'mt5'     => empty($mt5['error']),
        ]);
    }

    /** GET /v1/meta/branding */
    public static function branding(Request $req): void
    {
        $name = \setting('brand_name', defined('CRM_BRAND') ? CRM_BRAND : 'ForexCRM');
        Response::ok([
            'brand'        => $name,
            'currency'     => defined('CRM_CURRENCY') ? CRM_CURRENCY : 'USD',
            'support_email'=> \setting('support_email', ''),
            'roles'        => ['client', 'ib', 'admin'],
        ]);
    }

    /** GET /v1/meta/help?category= — published help-center articles. */
    public static function help(Request $req): void
    {
        $cat  = $req->str('category');
        $args = [];
        $cond = "is_published=1 AND (audience IN ('client','all') OR audience IS NULL)";
        if ($cat !== '') { $cond .= " AND category=?"; $args[] = $cat; }
        Response::ok(\dbRows(
            "SELECT id, category, title, slug, body, is_featured, views
             FROM crm_help_articles WHERE $cond ORDER BY is_featured DESC, sort_order ASC, id ASC LIMIT 100", $args
        ));
    }
}
