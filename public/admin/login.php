<?php
// Sanctum Sheets - human sign-in (site default skin, CSRF, session `sanctum_sheets_session`) and the forced
// `must_change_password` step (?step=change-password). Agents cannot use this page (sheetsLogin() is human-only).
require_once __DIR__ . '/../includes/layout.php';

sheetsSendPageHeaders();
$next = sheetsSafeNextPath($_POST['next'] ?? $_GET['next'] ?? null);
$current = sheetsCurrentUser();
if ($current !== null && $current['account_type'] !== 'human') {
    sheetsLogout();
    $current = null;
}
$step = $current !== null && $current['must_change_password'] ? 'change-password' : 'login';

if ($current !== null && $step === 'login') {
    sheetsRedirect($next);
}

$error = null;
$login = '';
if (sheetsIsPost()) {
    if (!sheetsPostCsrfOk()) {
        sheetsPageStatus(403);
        $error = 'Your session expired. Please try again.';
    } elseif ($step === 'login') {
        $login = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        if ($login === '' || $password === '') {
            sheetsPageStatus(400);
            $error = 'Enter your username and password.';
        } else {
            $user = sheetsLogin($login, $password);
            if ($user === null) {
                sheetsAuditLog(null, 'auth.login_failed', 'user', null, ['login' => mb_substr($login, 0, 100), 'via' => 'admin_login']);
                sheetsPageStatus(401);
                $error = 'Invalid username or password.';
            } else {
                sheetsAuditLog($user['id'], 'auth.login', 'user', $user['id'], ['via' => 'admin_login']);
                sheetsRedirect($user['must_change_password']
                    ? '/admin/login.php?step=change-password&next=' . rawurlencode($next)
                    : $next, 303);
            }
        }
    } else {
        $new = (string)($_POST['new_password'] ?? '');
        if ($new !== (string)($_POST['confirm_password'] ?? '')) {
            sheetsPageStatus(400);
            $error = 'The new passwords do not match.';
        } elseif (sheetsVerifyPassword($current['username'], $new) !== null) {
            sheetsPageStatus(400);
            $error = 'Choose a password different from your current one.';
        } else {
            try {
                sheetsUpdateUser($current['id'], ['password' => $new, 'must_change_password' => false]);
                sheetsAuditLog($current['id'], 'user.password_change', 'user', $current['id'], ['via' => 'forced_change']);
                sheetsFlash('success', 'Password changed.');
                sheetsRedirect($next, 303);
            } catch (InvalidArgumentException $e) {
                sheetsPageStatus(400);
                $error = $e->getMessage();
            }
        }
    }
}

sheetsRenderHeader($step === 'login' ? 'Sign in' : 'Choose a new password', 'login', [], ['show_nav' => false, 'body_class' => 'sheet-login-page']);
?>
<div class="sheet-login">
  <div class="sheet-card sheet-login__card">
    <div class="sheet-card__body">
      <p class="sheet-login__brand"><span class="sheet-brand__mark" aria-hidden="true">▦</span> Sanctum Sheets</p>
<?php if ($step === 'login'): ?>
      <h1 class="h5 mb-3">Sign in</h1>
      <?php if (isset($_GET['signed_out']) && $error === null): ?>
        <div class="alert alert-success sheet-alert" role="status" data-signed-out>You have been signed out.</div>
      <?php endif; ?>
      <?php if ($error !== null): ?>
        <div class="alert alert-danger sheet-alert" role="alert" id="login-error"><?= sheetsE($error) ?></div>
      <?php endif; ?>
      <form method="post" action="/admin/login.php" novalidate>
        <?= sheetsCsrfField() ?>
        <input type="hidden" name="next" value="<?= sheetsE($next) ?>">
        <div class="mb-3">
          <label class="form-label" for="username">Username or email</label>
          <input class="form-control" id="username" name="username" type="text" autocomplete="username" required autofocus
                 value="<?= sheetsE($login) ?>"<?= $error !== null ? ' aria-describedby="login-error"' : '' ?>>
        </div>
        <div class="mb-3">
          <label class="form-label" for="password">Password</label>
          <input class="form-control" id="password" name="password" type="password" autocomplete="current-password" required>
        </div>
        <button type="submit" class="btn btn-primary w-100">Sign in</button>
      </form>
<?php else: ?>
      <h1 class="h5 mb-2">Choose a new password</h1>
      <p class="sheet-muted">Signed in as <?= sheetsE($current['username']) ?>. Your administrator asked you to set a new password before continuing.</p>
      <?php if ($error !== null): ?>
        <div class="alert alert-danger sheet-alert" role="alert" id="password-error"><?= sheetsE($error) ?></div>
      <?php endif; ?>
      <form method="post" action="/admin/login.php?step=change-password" novalidate>
        <?= sheetsCsrfField() ?>
        <input type="hidden" name="next" value="<?= sheetsE($next) ?>">
        <input type="text" name="username" value="<?= sheetsE($current['username']) ?>" autocomplete="username" hidden>
        <div class="mb-3">
          <label class="form-label" for="new_password">New password</label>
          <input class="form-control" id="new_password" name="new_password" type="password" autocomplete="new-password" minlength="8" required autofocus
                 aria-describedby="new_password_help<?= $error !== null ? ' password-error' : '' ?>">
          <div class="form-text" id="new_password_help">At least 8 characters.</div>
        </div>
        <div class="mb-3">
          <label class="form-label" for="confirm_password">Confirm new password</label>
          <input class="form-control" id="confirm_password" name="confirm_password" type="password" autocomplete="new-password" minlength="8" required>
        </div>
        <button type="submit" class="btn btn-primary w-100">Save password</button>
      </form>
      <form method="post" action="/admin/logout.php" class="mt-3 text-center">
        <?= sheetsCsrfField() ?>
        <button type="submit" class="btn btn-link btn-sm">Sign out</button>
      </form>
<?php endif; ?>
    </div>
  </div>
</div>
<?php sheetsRenderFooter(['chrome' => false]);
