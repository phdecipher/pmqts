<?php
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/notifications.php';
$headerUserId = (int) ($_SESSION['user_id'] ?? 0);
$headerUnreadCount = $headerUserId ? unread_notification_count($conn, $headerUserId) : 0;
$headerNotifications = $headerUserId ? array_map(static function (array $row): array {
  $row['ago'] = notification_time_ago($row['created_at']);
  return $row;
}, list_notifications($conn, $headerUserId, 6)) : [];
$headerCsrfToken = csrf_token();
?>
<header id="header" class="header fixed-top d-flex align-items-center">

  <div class="d-flex align-items-center justify-content-between">
    <a href="index.html" class="logo d-flex align-items-center">
      <img src="assets/img/3.jpg" alt="">
      <span class="d-none d-lg-block">System</span>
    </a>
    <i class="bi bi-list toggle-sidebar-btn"></i>
  </div><!-- End Logo -->

  <nav class="header-nav ms-auto">
    <ul class="d-flex align-items-center">

      <li class="nav-item d-block d-lg-none">
        <a class="nav-link nav-icon search-bar-toggle " href="#">
          <i class="bi bi-search"></i>
        </a>
      </li>

      <!-- Notification Nav -->
      <li class="nav-item dropdown" id="notificationNav">
        <a class="nav-link nav-icon" href="#" data-bs-toggle="dropdown">
          <i class="bi bi-bell"></i>
          <span class="badge bg-primary badge-number" id="notifBadge" <?= $headerUnreadCount ? '' : 'hidden' ?>><?= (int) $headerUnreadCount ?></span>
        </a>

        <ul class="dropdown-menu dropdown-menu-end dropdown-menu-arrow notifications" id="notifList">
          <li class="dropdown-header">
            <span id="notifHeaderText"><?= $headerUnreadCount ? h($headerUnreadCount) . ' new notification' . ($headerUnreadCount === 1 ? '' : 's') : 'No new notifications' ?></span>
            <a href="pages/notifications.php"><span class="badge rounded-pill bg-primary p-2 ms-2">View all</span></a>
          </li>
          <li><hr class="dropdown-divider"></li>
          <li id="notifEmpty" class="notification-item justify-content-center text-muted" <?= $headerNotifications ? 'hidden' : '' ?>>
            <div class="w-100 text-center py-2"><i class="bi bi-bell-slash"></i> Nothing to show yet</div>
          </li>
          <li id="notifAnchor" hidden></li>
          <?php foreach ($headerNotifications as $item): ?>
            <li class="notif-dynamic"><hr class="dropdown-divider"></li>
            <li class="notification-item notif-dynamic">
              <form method="post" action="pages/notifications.php" class="w-100 d-flex gap-2 notif-open-form">
                <input type="hidden" name="csrf_token" value="<?= h($headerCsrfToken) ?>">
                <input type="hidden" name="action" value="open">
                <input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
                <input type="hidden" name="link" value="<?= h((string) $item['link']) ?>">
                <i class="bi <?= h($item['icon']) ?> <?= $item['is_read'] ? 'text-muted' : 'text-primary' ?>"></i>
                <button type="submit" class="btn btn-link p-0 text-start text-decoration-none flex-fill">
                  <h4><?= h($item['title']) ?></h4>
                  <p><?= h($item['message']) ?></p>
                  <p><?= h($item['ago']) ?></p>
                </button>
              </form>
            </li>
          <?php endforeach; ?>
          <li><hr class="dropdown-divider"></li>
          <li class="dropdown-footer">
            <a href="pages/notifications.php">Show all notifications</a>
          </li>
        </ul>
      </li>

      <!-- Profile Nav -->
      <li class="nav-item dropdown pe-3">
        <a class="nav-link nav-profile d-flex align-items-center pe-0" href="#" data-bs-toggle="dropdown">
          <img src="pages/profile-picture.php" alt="" class="rounded-circle" style="width: 36px; height: 36px; object-fit: cover">
          <span class="d-none d-md-block dropdown-toggle ps-2"><?= h($_SESSION['full_name'] ?? '') ?></span>
        </a>

        <ul class="dropdown-menu dropdown-menu-end dropdown-menu-arrow profile">
          <li class="dropdown-header">
            <h6><?= h($_SESSION['full_name'] ?? '') ?></h6>
            <span><?= h(role_label(current_role())) ?></span>
          </li>
          <li><hr class="dropdown-divider"></li>
          <li>
            <a class="dropdown-item d-flex align-items-center" href="pages/profile.php">
              <i class="bi bi-person"></i>
              <span>My Profile</span>
            </a>
          </li>
          <li><hr class="dropdown-divider"></li>
          <li>
            <a class="dropdown-item d-flex align-items-center" href="pages/logout.php">
              <i class="bi bi-box-arrow-right"></i>
              <span>Sign Out</span>
            </a>
          </li>
        </ul>
      </li>

    </ul>
  </nav>

</header>
<script>
(() => {
  const nav = document.getElementById('notificationNav');
  if (!nav) return;
  const badge = document.getElementById('notifBadge');
  const headerText = document.getElementById('notifHeaderText');
  const emptyRow = document.getElementById('notifEmpty');
  const anchor = document.getElementById('notifAnchor');
  const list = document.getElementById('notifList');
  const csrfToken = <?= json_encode($headerCsrfToken) ?>;
  const feedUrl = 'pages/notifications-feed.php';

  function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  }

  function render(data) {
    const count = data.count || 0;
    if (badge) {
      badge.textContent = count;
      badge.hidden = count === 0;
    }
    if (headerText) {
      headerText.textContent = count ? `${count} new notification${count === 1 ? '' : 's'}` : 'No new notifications';
    }
    list.querySelectorAll('.notif-dynamic').forEach((node) => node.remove());
    const items = data.items || [];
    if (emptyRow) emptyRow.hidden = items.length > 0;
    const fragment = document.createDocumentFragment();
    items.forEach((item) => {
      const divider = document.createElement('li');
      divider.className = 'notif-dynamic';
      divider.innerHTML = '<hr class="dropdown-divider">';
      fragment.appendChild(divider);

      const row = document.createElement('li');
      row.className = 'notification-item notif-dynamic';
      row.innerHTML = `
        <form method="post" action="pages/notifications.php" class="w-100 d-flex gap-2 notif-open-form">
          <input type="hidden" name="csrf_token" value="${escapeHtml(csrfToken)}">
          <input type="hidden" name="action" value="open">
          <input type="hidden" name="id" value="${escapeHtml(item.id)}">
          <input type="hidden" name="link" value="${escapeHtml(item.link || '')}">
          <i class="bi ${escapeHtml(item.icon || 'bi-bell')} ${item.is_read ? 'text-muted' : 'text-primary'}"></i>
          <button type="submit" class="btn btn-link p-0 text-start text-decoration-none flex-fill">
            <h4>${escapeHtml(item.title)}</h4>
            <p>${escapeHtml(item.message)}</p>
            <p>${escapeHtml(item.ago)}</p>
          </button>
        </form>`;
      fragment.appendChild(row);
    });
    anchor.after(fragment);
  }

  async function refresh() {
    try {
      const response = await fetch(feedUrl, { credentials: 'same-origin' });
      if (!response.ok) return;
      render(await response.json());
    } catch (error) {
      // Silently ignore network hiccups; next poll will retry.
    }
  }

  refresh();
  setInterval(refresh, 45000);
})();
</script>