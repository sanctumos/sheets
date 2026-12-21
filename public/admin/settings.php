<?php
// Sanctum Sheets - Settings (VISUAL-SPEC §12). Tabs are real links: Appearance (default) · Share Links · Webhooks.
// There is no Import/Export tab, no formula settings and no number-format defaults. Share links and webhooks go
// through the same helpers as the JSON API (sharing.php, outbox.php); the share accent is guarded with the same
// contrast function as tools/contrast-check.php (skin.php).
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/workbooks.php';
require_once __DIR__ . '/../includes/share_page.php';

$user = sheetsRequirePage();
$isAdmin = sheetsUserIsAdmin($user);
$db = sheetsGetDb();

$tab = (string)($_GET['tab'] ?? 'appearance');
if (!in_array($tab, array_column(sheetsSettingsTabs(), 'key'), true)) {
    $tab = 'appearance';
}

// ------------------------------------------------------------------ POST actions (PRG)
if (sheetsIsPost()) {
    $action = (string)($_POST['action'] ?? '');
    $back = match ($action) {
        'save_share_accent', 'revoke_share' => 'share',
        'create_webhook', 'toggle_webhook', 'delete_webhook', 'test_webhook' => 'webhooks',
        default => 'appearance',
    };
    if (!sheetsPostCsrfOk()) {
        sheetsFlash('danger', 'Your session expired. Please try again.');
        sheetsRedirect('/admin/settings.php?tab=' . $back, 303);
    }
    $requireAdmin = static function () use ($isAdmin): void {
        if (!$isAdmin) {
            throw new InvalidArgumentException('Only administrators can change this setting.');
        }
    };
    try {
        switch ($action) {
            case 'save_skin':
                $slug = sheetsSaveUserSkin($user['id'], (string)($_POST['skin_slug'] ?? ''), $db);
                sheetsAuditLog($user['id'], 'user.skin_update', 'user', $user['id'], ['skin_slug' => $slug], null, $db);
                sheetsFlash('success', $slug === null ? 'Using the site default skin.' : 'Skin set to ' . sheetsSkinLabel($slug) . '.');
                break;

            case 'save_default_skin':
                $requireAdmin();
                $slug = sheetsSetDefaultSkin((string)($_POST['default_skin_slug'] ?? ''), $db);
                sheetsAuditLog($user['id'], 'settings.update', 'app_setting', null, ['key' => 'default_skin_slug', 'value' => $slug], null, $db);
                sheetsFlash('success', 'Site default skin set to ' . sheetsSkinLabel($slug) . '.');
                break;

            case 'save_share_accent':
                $requireAdmin();
                $raw = (string)($_POST['share_accent'] ?? '');
                try {
                    $accent = sheetsSetShareAccent($raw, $db);
                } catch (InvalidArgumentException $e) {
                    // Inline error under the field (§12), with the rejected value kept for the next render.
                    $_SESSION['sheets_field_errors'] = ['share_accent' => $e->getMessage()];
                    $_SESSION['sheets_field_values'] = ['share_accent' => $raw];
                    sheetsRedirect('/admin/settings.php?tab=share', 303);
                }
                sheetsAuditLog($user['id'], 'settings.update', 'app_setting', null, ['key' => 'share_accent', 'value' => $accent], null, $db);
                sheetsFlash('success', 'Public page accent saved.');
                break;

            case 'revoke_share':
                $res = sheetsRevokeShare($db, $user, (int)($_POST['workbook_id'] ?? 0));
                sheetsFlash('success', $res['revoked'] ? 'Share link turned off.' : 'That link was already off.');
                break;

            case 'create_webhook':
                $events = array_values(array_filter((array)($_POST['events'] ?? []), 'is_string'));
                $hook = sheetsCreateWebhook($user, [
                    'name' => (string)($_POST['name'] ?? ''),
                    'url' => (string)($_POST['url'] ?? ''),
                    'events' => $events === [] ? ['*'] : $events,
                    'is_active' => !empty($_POST['is_active']),
                ], $db);
                // The signing secret is shown exactly once, on the next page view.
                $_SESSION['sheets_webhook_secret'] = ['id' => $hook['id'], 'secret' => $hook['secret']];
                sheetsFlash('success', 'Webhook added.');
                break;

            case 'toggle_webhook':
                $active = !empty($_POST['is_active']);
                sheetsUpdateWebhook($user, (int)($_POST['webhook_id'] ?? 0), ['is_active' => $active], $db);
                sheetsFlash('success', $active ? 'Webhook enabled.' : 'Webhook paused.');
                break;

            case 'test_webhook':
                sheetsOutboxRequireAdmin($user);
                $row = sheetsRequireWebhookRow($db, (int)($_POST['webhook_id'] ?? 0));
                $sender = $GLOBALS['__sheets_http_sender'] ?? 'sheetsDefaultHttpSender';
                $res = sheetsDeliverToWebhook($db, $row, [
                    'event' => 'webhook.test', 'test' => true, 'webhook_id' => (int)$row['id'], 'sent_at' => sheetsUtcNow(),
                ], 'webhook.test', $sender);
                sheetsAuditLog($user['id'], 'webhook.test', 'webhook', (int)$row['id'], ['status' => $res['status']], null, $db);
                sheetsFlash($res['ok'] ? 'success' : 'danger', $res['ok']
                    ? 'Test delivered (HTTP ' . $res['status'] . ').'
                    : 'Test failed: ' . ($res['error'] ?? 'HTTP ' . $res['status']) . '.');
                break;

            case 'delete_webhook':
                sheetsDeleteWebhook($user, (int)($_POST['webhook_id'] ?? 0), $db);
                sheetsFlash('success', 'Webhook deleted.');
                break;

            default:
                throw new InvalidArgumentException('Unknown action.');
        }
    } catch (SheetsDomainException | InvalidArgumentException $e) {
        sheetsFlash('danger', $e->getMessage());
    }
    sheetsRedirect('/admin/settings.php?tab=' . $back, 303);
}

// ------------------------------------------------------------------ view data
$siteDefault = sheetsGetDefaultSkin($db);
$ownSkin = sheetsSkinNormalizeSlug($user['skin_slug'] ?? null);
$fieldErrors = is_array($_SESSION['sheets_field_errors'] ?? null) ? $_SESSION['sheets_field_errors'] : [];
$fieldValues = is_array($_SESSION['sheets_field_values'] ?? null) ? $_SESSION['sheets_field_values'] : [];
$newSecret = is_array($_SESSION['sheets_webhook_secret'] ?? null) ? $_SESSION['sheets_webhook_secret'] : null;
unset($_SESSION['sheets_field_errors'], $_SESSION['sheets_field_values'], $_SESSION['sheets_webhook_secret']);

/** Inline --sheet-* declarations from a skin file, so its mini-preview renders in that skin's real palette. */
$previewStyle = static function (string $slug): string {
    $decls = [];
    foreach (sheetsSkinTokens($slug) as $name => $value) {
        $decls[] = '--' . $name . ':' . $value;
    }
    return implode(';', $decls);
};

$shares = $tab === 'share' ? sheetsListShares($db) : [];
$shareAccent = sheetsShareAccent($db);
$webhooks = $tab === 'webhooks' && $isAdmin ? sheetsListWebhooks($user, $db) : [];

sheetsRenderHeader('Settings', 'settings', $user, ['context' => ['page' => 'settings'], 'db' => $db, 'drawer' => ['workbook' => false]]);
?>
<div class="sheet-page">
  <div class="page-header">
    <div>
      <h1 class="page-header__title">Settings</h1>
      <p class="page-header__subtitle">Appearance, share links and webhooks.</p>
    </div>
    <form method="post" action="/admin/logout.php" class="page-header__actions sheet-account">
      <?= sheetsCsrfField() ?>
      <span class="sheet-muted">Signed in as <?= sheetsE($user['display_name'] !== '' ? $user['display_name'] : $user['username']) ?></span>
      <button type="submit" class="btn btn-sm btn-outline-secondary" data-sign-out>Sign out</button>
    </form>
  </div>
  <?php sheetsRenderSettingsTabs($tab); ?>

<?php if ($tab === 'appearance'): ?>
  <section class="sheet-card mb-4" aria-labelledby="skin-heading" id="settings-appearance">
    <div class="sheet-card__body">
      <h2 class="sheet-section-title" id="skin-heading">Your skin</h2>
      <form method="post" action="/admin/settings.php?tab=appearance">
        <?= sheetsCsrfField() ?>
        <input type="hidden" name="action" value="save_skin">
        <div class="sheet-skin-grid mb-3" role="radiogroup" aria-labelledby="skin-heading">
          <?php foreach (sheetsSkinCatalog() as $slug => $skin): ?>
          <label class="sheet-skin-card" data-skin-card="<?= sheetsE($slug) ?>">
            <span class="sheet-skin-card__head">
              <input class="form-check-input mt-0" type="radio" name="skin_slug" value="<?= sheetsE($slug) ?>"<?= $ownSkin === $slug ? ' checked' : '' ?>>
              <span class="sheet-skin-card__name"><?= sheetsE($skin['label']) ?></span>
            </span>
            <span class="sheet-skin-card__desc"><?= sheetsE($skin['description']) ?></span>
            <span class="sheet-skin-preview" data-skin-preview="<?= sheetsE($slug) ?>" style="<?= sheetsE($previewStyle($slug)) ?>" aria-hidden="true">
              <span class="sheet-pv-row sheet-pv-head">
                <span class="sheet-pv-gutter"></span>
                <span class="sheet-pv-cell"><span class="sheet-pv-letter">A</span> Aa Name</span>
                <span class="sheet-pv-cell"><span class="sheet-pv-letter">B</span> ◉ Status</span>
                <span class="sheet-pv-cell sheet-pv-num"><span class="sheet-pv-letter sheet-pv-letter--active">C</span> # Amount</span>
              </span>
              <span class="sheet-pv-row">
                <span class="sheet-pv-gutter">1</span>
                <span class="sheet-pv-cell">Acme renewal</span>
                <span class="sheet-pv-cell"><span class="sheet-opt" data-slot="1">Won</span></span>
                <span class="sheet-pv-cell sheet-pv-num sheet-pv-diff" data-op="add">+ 12,000</span>
              </span>
              <span class="sheet-pv-row sheet-pv-row--range">
                <span class="sheet-pv-gutter sheet-pv-gutter--active">2</span>
                <span class="sheet-pv-cell">Birch &amp; Co</span>
                <span class="sheet-pv-cell sheet-pv-diff" data-op="del">− Lost</span>
                <span class="sheet-pv-cell sheet-pv-num sheet-pv-cell--active">3,400</span>
              </span>
              <span class="sheet-pv-row sheet-pv-foot">
                <span class="sheet-pv-gutter"></span>
                <span class="sheet-pv-cell">2 rows</span>
                <span class="sheet-pv-cell"></span>
                <span class="sheet-pv-cell sheet-pv-num"><span class="sheet-pv-label">Sum</span> 15,400</span>
              </span>
            </span>
          </label>
          <?php endforeach; ?>
        </div>
        <div class="form-check mb-3">
          <input class="form-check-input" type="radio" name="skin_slug" value="" id="skin-default"<?= $ownSkin === null ? ' checked' : '' ?>>
          <label class="form-check-label" for="skin-default">Use the site default (<?= sheetsE(sheetsSkinLabel($siteDefault)) ?>)</label>
        </div>
        <button type="submit" class="btn btn-primary">Save</button>
        <?php if ($isAdmin): ?>
          <span class="form-text ms-2">Admins can preview any skin with <code>?preview_skin=</code>; previews are never saved.</span>
        <?php endif; ?>
      </form>
    </div>
  </section>

  <?php if ($isAdmin): ?>
  <section class="sheet-card mb-4" aria-labelledby="site-heading" id="settings-site-default">
    <div class="sheet-card__body">
      <h2 class="sheet-section-title" id="site-heading">Site default skin</h2>
      <form method="post" action="/admin/settings.php?tab=appearance" class="row g-2 align-items-end">
        <?= sheetsCsrfField() ?>
        <input type="hidden" name="action" value="save_default_skin">
        <div class="col-sm-6 col-lg-4">
          <label class="form-label" for="default_skin_slug">Used for sign-in and anyone without their own skin</label>
          <select class="form-select" id="default_skin_slug" name="default_skin_slug">
            <?php foreach (sheetsSkinCatalog() as $slug => $skin): ?>
              <option value="<?= sheetsE($slug) ?>"<?= $slug === $siteDefault ? ' selected' : '' ?>><?= sheetsE($skin['label']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Save default</button></div>
      </form>
    </div>
  </section>
  <?php endif; ?>

<?php elseif ($tab === 'share'): ?>
  <section class="sheet-card mb-4" aria-labelledby="share-heading" id="settings-share">
    <div class="sheet-card__body">
      <h2 class="sheet-section-title" id="share-heading">Active share links</h2>
      <?php if ($shares === []): ?>
        <p class="sheet-muted mb-0" data-empty="share">No active share links. Create one from a workbook's <strong>Share</strong> button.</p>
      <?php else: ?>
      <div class="sheet-table-wrap">
        <table class="table sheet-table" id="share-links">
          <thead><tr><th scope="col">Workbook</th><th scope="col" class="sheet-col-date">Expires</th><th scope="col" class="sheet-col-actions"><span class="visually-hidden">Actions</span></th></tr></thead>
          <tbody>
          <?php foreach ($shares as $s): ?>
            <tr data-share-workbook-id="<?= (int)$s['workbook_id'] ?>">
              <td class="sheet-col-title"><a href="/admin/workbook.php?id=<?= (int)$s['workbook_id'] ?>"><?= sheetsE($s['title']) ?></a></td>
              <td class="sheet-col-date"><?= $s['share_expires_at'] === null ? 'Never' : sheetsE(sheetsShortDate($s['share_expires_at'])) ?></td>
              <td class="sheet-col-actions">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-copy-link="<?= sheetsE((string)$s['share_url']) ?>">Copy link</button>
                <form method="post" action="/admin/settings.php?tab=share" class="sheet-inline-form" data-confirm="Turn off this share link? Anyone who opens it will see “This link isn't available.”" data-confirm-label="Turn off">
                  <?= sheetsCsrfField() ?>
                  <input type="hidden" name="action" value="revoke_share">
                  <input type="hidden" name="workbook_id" value="<?= (int)$s['workbook_id'] ?>">
                  <button type="submit" class="btn btn-sm btn-link">Turn off</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>
  </section>

  <section class="sheet-card mb-4" aria-labelledby="accent-heading" id="settings-share-accent">
    <div class="sheet-card__body">
      <h2 class="sheet-section-title" id="accent-heading">Public page accent</h2>
      <?php if ($isAdmin):
          $accentError = isset($fieldErrors['share_accent']) ? (string)$fieldErrors['share_accent'] : null;
      ?>
      <form method="post" action="/admin/settings.php?tab=share" novalidate>
        <?= sheetsCsrfField() ?>
        <input type="hidden" name="action" value="save_share_accent">
        <label class="form-label" for="share_accent">Link, tab and button colour on <code>/share.php</code></label>
        <div class="sheet-accent-row">
          <input type="text" class="form-control sheet-accent-input<?= $accentError !== null ? ' is-invalid' : '' ?>" id="share_accent" name="share_accent"
                 value="<?= sheetsE($accentError !== null ? (string)($fieldValues['share_accent'] ?? '') : $shareAccent) ?>" maxlength="7" spellcheck="false" autocomplete="off"
                 aria-describedby="share_accent_help<?= $accentError !== null ? ' share_accent_error' : '' ?>"<?= $accentError !== null ? ' aria-invalid="true"' : '' ?>>
          <span class="sheet-muted">Current <code><?= sheetsE($shareAccent) ?></code> · <?= number_format(round(sheetsContrastRatio($shareAccent, '#ffffff'), 2), 2) ?>:1 on white</span>
          <button type="submit" class="btn btn-primary">Save</button>
        </div>
        <?php if ($accentError !== null): ?>
          <div class="sheet-field-error mt-1" id="share_accent_error" role="alert"><?= sheetsE($accentError) ?></div>
        <?php endif; ?>
        <div class="form-text" id="share_accent_help">A hex colour. Default <code>#0047ff</code>. Needs at least 4.5:1 contrast against white.</div>
      </form>
      <?php else: ?>
        <p class="sheet-muted mb-0">Shared pages use <code><?= sheetsE($shareAccent) ?></code>. Only administrators can change it.</p>
      <?php endif; ?>
    </div>
  </section>

<?php elseif (!$isAdmin): ?>
  <section class="sheet-card mb-4" id="settings-webhooks"><div class="sheet-card__body">
    <p class="sheet-muted mb-0">Only administrators can manage webhooks.</p>
  </div></section>
<?php else: ?>
  <?php if ($newSecret !== null): ?>
    <div class="alert alert-warning sheet-alert" role="status" id="webhook-secret">
      <strong>Signing secret for webhook #<?= (int)$newSecret['id'] ?>.</strong> Copy it now; it is shown only once.
      <code class="sheet-secret mt-2"><?= sheetsE((string)$newSecret['secret']) ?></code>
    </div>
  <?php endif; ?>
  <section class="sheet-card mb-4" aria-labelledby="hooks-heading" id="settings-webhooks">
    <div class="sheet-card__body">
      <h2 class="sheet-section-title" id="hooks-heading">Endpoints</h2>
      <?php if ($webhooks === []): ?>
        <p class="sheet-muted" data-empty="webhooks">No webhooks yet.</p>
      <?php else: ?>
      <div class="sheet-table-wrap mb-3">
        <table class="table sheet-table" id="webhook-list">
          <thead><tr><th scope="col">URL</th><th scope="col" class="sheet-col-hide-sm">Events</th><th scope="col">Active</th><th scope="col">Last delivery</th><th scope="col" class="sheet-col-actions"><span class="visually-hidden">Actions</span></th></tr></thead>
          <tbody>
          <?php foreach ($webhooks as $h):
              $code = $h['last_status_code'];
              $state = $h['last_error'] !== null ? 'error' : ($h['last_delivered_at'] === null ? 'none' : 'ok');
          ?>
            <tr data-webhook-id="<?= (int)$h['id'] ?>">
              <td class="sheet-col-title"><strong><?= sheetsE($h['name']) ?></strong><br><span class="sheet-path"><?= sheetsE($h['url']) ?></span></td>
              <td class="sheet-col-hide-sm"><code><?= sheetsE(implode(', ', $h['events'])) ?></code></td>
              <td>
                <form method="post" action="/admin/settings.php?tab=webhooks" class="form-check form-switch m-0">
                  <?= sheetsCsrfField() ?>
                  <input type="hidden" name="action" value="toggle_webhook">
                  <input type="hidden" name="webhook_id" value="<?= (int)$h['id'] ?>">
                  <input class="form-check-input" type="checkbox" role="switch" name="is_active" value="1" id="hook-active-<?= (int)$h['id'] ?>"
                         <?= $h['is_active'] ? 'checked' : '' ?> data-autosubmit>
                  <label class="form-check-label visually-hidden" for="hook-active-<?= (int)$h['id'] ?>">Active</label>
                  <noscript><button type="submit" class="btn btn-sm btn-link">Apply</button></noscript>
                </form>
              </td>
              <td>
                <span class="sheet-status-pill" data-state="<?= $state ?>"<?= $h['last_error'] !== null ? ' title="' . sheetsE($h['last_error']) . '"' : '' ?>>
                  <?= $state === 'none' ? 'Never' : ($state === 'error' ? 'Failed · ' . sheetsE((string)($code ?: '—')) : sheetsE(sheetsShortDate($h['last_delivered_at'])) . ' · ' . sheetsE((string)($code ?? '—'))) ?>
                </span>
              </td>
              <td class="sheet-col-actions">
                <form method="post" action="/admin/settings.php?tab=webhooks" class="sheet-inline-form">
                  <?= sheetsCsrfField() ?>
                  <input type="hidden" name="action" value="test_webhook">
                  <input type="hidden" name="webhook_id" value="<?= (int)$h['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-outline-secondary">Send test</button>
                </form>
                <form method="post" action="/admin/settings.php?tab=webhooks" class="sheet-inline-form" data-confirm="Delete this webhook? Deliveries stop immediately." data-confirm-label="Delete">
                  <?= sheetsCsrfField() ?>
                  <input type="hidden" name="action" value="delete_webhook">
                  <input type="hidden" name="webhook_id" value="<?= (int)$h['id'] ?>">
                  <button type="submit" class="btn btn-sm btn-link">Delete</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>

      <h3 class="h6 mt-3">Add an endpoint</h3>
      <form method="post" action="/admin/settings.php?tab=webhooks" class="row g-3" id="webhook-create">
        <?= sheetsCsrfField() ?>
        <input type="hidden" name="action" value="create_webhook">
        <div class="col-md-4">
          <label class="form-label" for="hook-name">Name</label>
          <input class="form-control" id="hook-name" name="name" type="text" maxlength="100" placeholder="Optional">
        </div>
        <div class="col-md-8">
          <label class="form-label" for="hook-url">URL</label>
          <input class="form-control" id="hook-url" name="url" type="url" required placeholder="https://example.com/hooks/sheets">
        </div>
        <fieldset class="col-12">
          <legend class="form-label fs-6">Events</legend>
          <div class="sheet-events">
            <?php foreach (SHEETS_OUTBOX_EVENTS as $i => $ev): ?>
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="events[]" value="<?= sheetsE($ev) ?>" id="hook-ev-<?= $i ?>" checked>
              <label class="form-check-label" for="hook-ev-<?= $i ?>"><code><?= sheetsE($ev) ?></code></label>
            </div>
            <?php endforeach; ?>
          </div>
        </fieldset>
        <div class="col-12 form-check form-switch ms-2">
          <input class="form-check-input" type="checkbox" role="switch" name="is_active" value="1" id="hook-new-active" checked>
          <label class="form-check-label" for="hook-new-active">Active</label>
        </div>
        <div class="col-12"><button type="submit" class="btn btn-primary">Save</button></div>
      </form>
    </div>
  </section>
<?php endif; ?>
</div>
<?php sheetsRenderFooter();
