<?php
// Sanctum Sheets - standard Sanctum API envelope + request authentication.

require_once __DIR__ . '/security_headers.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/audit.php';

/** Thrown instead of exit() when sheetsTestMode() is on. */
class SheetsApiResponse extends RuntimeException
{
    public function __construct(public int $status, public mixed $body, public array $extraHeaders = [])
    {
        parent::__construct('API response ' . $status);
    }
}

function sheetsJsonResponse(mixed $data, int $status = 200, array $headers = []): void
{
    if (sheetsTestMode()) {
        throw new SheetsApiResponse($status, $data, $headers);
    }
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
    }
    echo json_encode($data);
    exit();
}

/** Non-JSON success body (e.g. a CSV download). Errors still use the JSON envelope. */
function sheetsRawResponse(string $body, array $headers, int $status = 200): void
{
    if (sheetsTestMode()) {
        throw new SheetsApiResponse($status, $body, $headers);
    }
    if (!headers_sent()) {
        http_response_code($status);
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
        header('Content-Length: ' . strlen($body));
    }
    echo $body;
    exit();
}

function sheetsApiSuccess(array $payload = [], array $meta = [], int $status = 200): void
{
    $response = array_merge($payload, ['success' => true]);
    $response['data'] = $payload;
    if (!empty($meta)) {
        $response['meta'] = $meta;
    }
    sheetsJsonResponse($response, $status);
}

function sheetsApiError(string $code, string $message, int $status = 400, array $details = [], array $extra = []): void
{
    sheetsJsonResponse(array_merge([
        'success' => false,
        'error' => $message,
        'error_object' => ['code' => $code, 'message' => $message, 'details' => $details],
    ], $extra), $status);
}

/** Decoded JSON object body; [] when empty; null when malformed. */
function sheetsReadJsonBody(): ?array
{
    $raw = $GLOBALS['__sheets_raw_body'] ?? file_get_contents('php://input');
    if ($raw === false || trim((string)$raw) === '') {
        return [];
    }
    $decoded = json_decode((string)$raw, true);
    if (is_array($decoded)) {
        return $decoded;
    }
    return !empty($_POST) ? [] : null;
}

/** JSON body (or form fields when there is no JSON body). Responds 400 on malformed JSON. */
function sheetsRequestInput(): array
{
    $body = sheetsReadJsonBody();
    if ($body === null) {
        sheetsApiError('request.invalid_json', 'Request body must be a JSON object.', 400);
    }
    return $body === [] ? $_POST : $body;
}

function sheetsRequireMethod(string ...$methods): void
{
    $m = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($m, $methods, true)) {
        sheetsApiError('request.method_not_allowed', 'Method not allowed.', 405);
    }
}

/** API key from X-API-Key or Authorization: Bearer only. Query-string keys are rejected. */
function sheetsGetApiKeyFromRequest(): ?string
{
    if (isset($_GET['api_key']) || isset($_GET['apikey'])) {
        sheetsApiError('auth.query_key_rejected', 'API keys in the query string are not accepted. Use the X-API-Key or Authorization: Bearer header.', 400);
    }
    if (isset($_SERVER['HTTP_X_API_KEY']) && trim((string)$_SERVER['HTTP_X_API_KEY']) !== '') {
        return trim((string)$_SERVER['HTTP_X_API_KEY']);
    }
    if (isset($_SERVER['HTTP_AUTHORIZATION']) && preg_match('/^\s*Bearer\s+(\S+)\s*$/i', (string)$_SERVER['HTTP_AUTHORIZATION'], $m)) {
        return $m[1];
    }
    return null;
}

/**
 * Authenticate via API key or session. Session writes require CSRF.
 * Result includes auth_method ('api_key'|'session') and api_key_scopes.
 */
function sheetsRequireApiAuth(bool $requireCsrfForSessionWrite = true): array
{
    $key = sheetsGetApiKeyFromRequest();
    if ($key !== null) {
        $user = sheetsResolveApiKey($key);
        if ($user === null) {
            sheetsApiError('auth.invalid_api_key', 'Invalid or revoked API key.', 401);
        }
        // P5-4 trust boundary (§14): a human's hidden companion bridge token only works on /companion-bridge/*. The
        // companion writes under its own agent account and policy, never as the human it is chatting with.
        if (($user['api_key_kind'] ?? '') === 'companion_bridge' && ($user['account_type'] ?? '') === 'human') {
            sheetsApiError('auth.forbidden', 'Companion bridge tokens only work on the companion bridge.', 403);
        }
        $user['auth_method'] = 'api_key';
        return $user;
    }
    $user = sheetsCurrentUser();
    if ($user === null) {
        sheetsApiError('auth.required', 'Authentication required.', 401);
    }
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($requireCsrfForSessionWrite && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        sheetsRequireCsrf();
    }
    $user['auth_method'] = 'session';
    $user['api_key_scopes'] = [];
    return $user;
}

/** Admins are always human accounts. */
function sheetsRequireAdmin(array $user): void
{
    if (($user['role'] ?? '') !== 'admin' || ($user['account_type'] ?? '') !== 'human') {
        sheetsApiError('auth.forbidden', 'Administrator access required.', 403);
    }
}

function sheetsRequireHuman(array $user): void
{
    if (($user['account_type'] ?? '') !== 'human') {
        sheetsApiError('auth.human_required', 'This action requires a human account.', 403);
    }
}
