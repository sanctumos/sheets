<?php
// Sanctum Sheets - public, neutral, read-only share page. Contract: docs/VISUAL-SPEC.md §13.2.
//
//   GET /share.php?token=<token>[&t=<table_slug>]               current version of one table, rendered
//   GET /share.php?token=<token>[&t=<table_slug>]&format=csv    that table as CSV (admin Export CSV, view=all)
//
// Unknown, malformed, expired, turned-off and trashed tokens all get the same 404. Unauthenticated: no session,
// no API key. All logic lives in sheetsShareHandleRequest() (public/includes/share_page.php); this file only
// emits it.

declare(strict_types=1);

require_once __DIR__ . '/includes/share_page.php';

try {
    $db = sheetsGetDb();
} catch (Throwable) {
    $db = null;
}

$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
$res = sheetsShareHandleRequest($db, $_GET, $method, (string)($_SERVER['REMOTE_ADDR'] ?? ''));

http_response_code($res['status']);
foreach ($res['headers'] as $name => $value) {
    header($name . ': ' . $value);
}
if (strtoupper($method) !== 'HEAD') {
    echo $res['body'];
}
