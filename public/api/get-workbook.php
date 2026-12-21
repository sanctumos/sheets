<?php
require_once __DIR__ . '/../includes/workbooks.php';
sheetsSendSecurityHeaders(true);

try {
    sheetsRequireMethod('GET');
    sheetsRequireApiAuth();
    $id = sheetsApiId($_GET, 'id', 'workbook_id');
    $wb = sheetsGetWorkbookStructure(
        $id,
        sheetsInputBool($_GET['include_rows'] ?? false),
        sheetsInputBool($_GET['include_trashed'] ?? false)
    );
    $tables = $wb['tables'];
    unset($wb['tables']);
    $wb += sheetsWorkbookShareFields(sheetsFetchWorkbookRow($id, sheetsGetDb()));
    sheetsApiSuccess(['workbook' => $wb, 'tables' => $tables]);
} catch (Throwable $e) {
    sheetsApiHandleException($e);
}
