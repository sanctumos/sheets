<?php
require_once __DIR__ . '/../includes/api_auth.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    $user = sheetsRequireApiAuth();
    $isAdmin = $user['role'] === 'admin' && $user['account_type'] === 'human';
    $target = $user['id'];
    if (isset($_GET['user_id']) && $_GET['user_id'] !== '') {
        if ((int)$_GET['user_id'] !== $user['id']) {
            sheetsRequireAdmin($user);
        }
        $target = (int)$_GET['user_id'];
    } elseif ($isAdmin && isset($_GET['all'])) {
        $target = null;
    }
    // companion_bridge keys are never exposed over the API.
    $keys = sheetsListApiKeys($target, false);
    sheetsApiSuccess(['api_keys' => $keys], ['count' => count($keys)]);
} catch (SheetsApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    sheetsApiError('server.error', 'Internal server error.', 500);
}
