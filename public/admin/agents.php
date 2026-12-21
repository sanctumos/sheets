<?php
// Sanctum Sheets - agent policies, THIN SHELL (P5-1). The §11 policy rows land in P5-3; the policy API already works.
require_once __DIR__ . '/../includes/layout.php';

$user = sheetsRequirePage();
sheetsRenderPlaceholderPage($user, 'agents', 'Agents', 'The agent policy screen is not built yet. New agents start at Propose.');
