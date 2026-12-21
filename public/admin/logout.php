<?php
// Sanctum Sheets - sign out. POST + CSRF clears the session and returns to the sign-in page; a GET only shows a
// confirm button (a link can never sign anyone out).
require_once __DIR__ . '/../includes/layout.php';

sheetsSendPageHeaders();
$user = sheetsCurrentUser();
if ($user === null) {
    sheetsRedirect('/admin/login.php');
}

$post = sheetsIsPost();
if ($post) {
    if (sheetsPostCsrfOk()) {
        sheetsAuditLog($user['id'], 'auth.logout', 'user', $user['id'], ['via' => 'admin_logout']);
        sheetsLogout();
        sheetsRedirect('/admin/login.php?signed_out=1', 303);
    }
    sheetsPageStatus(403);
}

sheetsRenderHeader('Sign out', 'logout', [], ['show_nav' => false, 'body_class' => 'sheet-login-page']);
?>
<div class="sheet-login">
  <div class="sheet-card sheet-login__card">
    <div class="sheet-card__body">
      <h1 class="sheet-login__brand">Sign out?</h1>
      <?php if ($post): ?>
        <div class="alert alert-danger sheet-alert" role="alert">Your session expired. Please try again.</div>
      <?php endif; ?>
      <p class="sheet-muted">Signed in as <?= sheetsE($user['username']) ?>.</p>
      <form method="post" action="/admin/logout.php" class="d-flex flex-wrap gap-2">
        <?= sheetsCsrfField() ?>
        <button type="submit" class="btn btn-primary">Sign out</button>
        <a class="btn btn-outline-secondary" href="/admin/index.php">Cancel</a>
      </form>
    </div>
  </div>
</div>
<?php sheetsRenderFooter(['chrome' => false]);
