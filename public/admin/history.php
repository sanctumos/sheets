<?php
// Sanctum Sheets - revision compare, THIN SHELL (P5-1). The §8.4 diff screen lands with the grid slice.
require_once __DIR__ . '/../includes/layout.php';

$user = sheetsRequirePage();
$wb = isset($_GET['wb']) && ctype_digit((string)$_GET['wb']) ? (int)$_GET['wb'] : null;
sheetsRenderPlaceholderPage($user, 'history', 'History', 'The revision compare screen is not built yet.', ['context' => ['workbook_id' => $wb]]);
