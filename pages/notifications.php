<?php
require_once __DIR__ . '/../config/app.php';
require_login();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/notifications.php';

$userId = (int) $_SESSION['user_id'];
$csrfToken = csrf_token();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Invalid form token. Refresh the page and try again.');
  }
  $action = $_POST['action'] ?? '';
  if ($action === 'mark_all') {
    mark_all_notifications_read($conn, $userId);
    set_flash('All notifications marked as read.');
    header('Location: ' . APP_BASE_URL . '/pages/notifications.php');
    exit();
  }
  if ($action === 'open') {
    $notificationId = (int) filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT);
    mark_notification_read($conn, $userId, $notificationId);
    $target = (string) ($_POST['link'] ?? '');
    $target = preg_match('#^pages/[a-z0-9_\-]+\.php(\?[^\s]*)?$#i', $target) ? $target : 'pages/notifications.php';
    header('Location: ' . APP_BASE_URL . '/' . $target);
    exit();
  }
}

$flash = take_flash();
$items = array_map(static function (array $row): array {
  $row['ago'] = notification_time_ago($row['created_at']);
  return $row;
}, list_notifications($conn, $userId, 200));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta content="width=device-width, initial-scale=1.0" name="viewport">
  <base href="<?= h(APP_BASE_URL) ?>/">
  <title>Notifications - PMQTS</title>
  <link href="assets/img/favicon.png" rel="icon">
  <link href="https://fonts.googleapis.com/css?family=Open+Sans:300,400,600,700|Nunito:300,400,600,700|Poppins:300,400,500,600,700" rel="stylesheet">
  <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
  <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
  <link href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>" rel="stylesheet">
  <link href="assets/css/responsive.css" rel="stylesheet">
  <script src="assets/js/responsive.js" defer></script>
  <style>
    .ntf-row { display: flex; align-items: flex-start; gap: .75rem; padding: .85rem 1rem; border-bottom: 1px solid #eef0f3; background: #fff; }
    .ntf-row:last-child { border-bottom: 0; }
    .ntf-row.is-unread { background: #f6f9ff; }
    .ntf-icon { width: 38px; height: 38px; flex: 0 0 38px; display: grid; place-items: center; border-radius: 50%; background: #eaf2ff; color: #4154f1; }
    .ntf-body { min-width: 0; flex: 1 1 auto; }
    .ntf-title { color: #012970; font-weight: 600; }
    .ntf-message { color: #495057; font-size: .9rem; }
    .ntf-time { color: #98a6b3; font-size: .75rem; }
    .ntf-dot { width: 8px; height: 8px; margin-top: .4rem; border-radius: 50%; background: #4154f1; flex: 0 0 8px; }
    .ntf-open { border: 0; background: none; padding: 0; text-align: left; width: 100%; }
  </style>
</head>
<body>
<?php include __DIR__ . '/../includes/header.php'; include __DIR__ . '/../includes/navbar.php'; ?>
<main id="main" class="main">
<div class="container-fluid">
  <div class="pagetitle d-flex justify-content-between align-items-center">
    <div>
      <h1>Notifications</h1>
      <nav><ol class="breadcrumb"><li class="breadcrumb-item"><a href="pages/dashboard.php">Home</a></li><li class="breadcrumb-item active">Notifications</li></ol></nav>
    </div>
    <?php if (array_filter($items, fn($i) => !$i['is_read'])): ?>
      <form method="post"><input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>"><input type="hidden" name="action" value="mark_all"><button class="btn btn-outline-primary"><i class="bi bi-check2-all me-1"></i>Mark all as read</button></form>
    <?php endif; ?>
  </div>

  <?php if ($flash): ?>
    <div class="alert alert-<?= h($flash['type']) ?> alert-dismissible fade show" role="alert">
      <?= h($flash['message']) ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
  <?php endif; ?>

  <section class="section">
    <div class="card">
      <?php if (!$items): ?>
        <div class="card-body text-center py-5 text-muted"><i class="bi bi-bell-slash display-5 d-block mb-2"></i>No notifications yet.</div>
      <?php else: ?>
        <div>
          <?php foreach ($items as $item): ?>
            <form method="post" class="ntf-open-form">
              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
              <input type="hidden" name="action" value="open">
              <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
              <input type="hidden" name="link" value="<?= h((string) $item['link']) ?>">
              <button type="submit" class="ntf-open" <?= $item['link'] ? '' : 'disabled' ?>>
                <div class="ntf-row <?= $item['is_read'] ? '' : 'is-unread' ?>">
                  <span class="ntf-icon"><i class="bi <?= h($item['icon']) ?>"></i></span>
                  <div class="ntf-body">
                    <div class="ntf-title"><?= h($item['title']) ?></div>
                    <div class="ntf-message"><?= h($item['message']) ?></div>
                    <div class="ntf-time"><?= h($item['ago']) ?></div>
                  </div>
                  <?php if (!$item['is_read']): ?><span class="ntf-dot"></span><?php endif; ?>
                </div>
              </button>
            </form>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </section>
</div>
</main>
<script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
<script src="assets/js/main.js"></script>
</body>
</html>
