<?php
// Sanctum Sheets - security headers.

/** @return list<string> */
function sheetsSecurityHeaderList(bool $isApi = false): array
{
    $headers = [
        'X-Content-Type-Options: nosniff',
        'X-Frame-Options: SAMEORIGIN',
        'Referrer-Policy: same-origin',
    ];
    if ($isApi) {
        $headers[] = 'Cache-Control: no-store';
    }
    return $headers;
}

function sheetsSendSecurityHeaders(bool $isApi = false): void
{
    if (headers_sent()) {
        return;
    }
    foreach (sheetsSecurityHeaderList($isApi) as $h) {
        header($h);
    }
}
