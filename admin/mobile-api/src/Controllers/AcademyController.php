<?php
declare(strict_types=1);

namespace Api\Controllers;

use Api\Core\Request;
use Api\Core\Response;

/** Education / Academy: admin-curated lessons (article or video link), by level. */
final class AcademyController
{
    /** GET /v1/client/academy?level=beginner — lesson list (no body). */
    public static function list(Request $req): void
    {
        $level  = strtolower($req->str('level'));
        $params = [];
        $where  = 'is_active=1';
        if (in_array($level, ['beginner', 'intermediate', 'advanced'], true)) { $where .= ' AND level=?'; $params[] = $level; }

        $rows = \dbRows(
            "SELECT id, title, category, summary, media_url, level FROM crm_academy WHERE {$where} ORDER BY sort_order, id DESC LIMIT 100",
            $params
        );
        Response::ok(array_map(fn($r) => [
            'id' => (int)$r->id, 'title' => $r->title, 'category' => $r->category,
            'summary' => $r->summary, 'media_url' => $r->media_url, 'level' => $r->level,
            'has_video' => !empty($r->media_url),
        ], $rows));
    }

    /** GET /v1/client/academy/{id} — full lesson content. */
    public static function lesson(Request $req): void
    {
        $id = (int)$req->param('id');
        $r  = \dbRow("SELECT id, title, category, summary, content, media_url, level FROM crm_academy WHERE id=? AND is_active=1", [$id]);
        if (!$r) Response::notFound('Lesson not found');
        Response::ok([
            'id' => (int)$r->id, 'title' => $r->title, 'category' => $r->category, 'summary' => $r->summary,
            'content' => $r->content, 'media_url' => $r->media_url, 'level' => $r->level,
        ]);
    }
}
