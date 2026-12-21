<?php
// Sanctum Sheets - CSV import, THIN SHELL (P5-1). The §7 mapping screen lands in a later slice; the JSON import API
// (preview-csv / import-csv) already works for agents.
require_once __DIR__ . '/../includes/layout.php';

$user = sheetsRequirePage();
sheetsRenderPlaceholderPage($user, 'import', 'Import CSV', 'The CSV import screen is not built yet.');
