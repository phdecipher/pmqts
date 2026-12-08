<?php
// Lightweight in-app notification system. Rows are created by the workflow pages below
// (requisitions, procurement) and surfaced through the bell menu in includes/header.php
// and the full list in pages/notifications.php.

function notifications_ensure_table(mysqli $conn): void
{
  static $ready = false;
  if ($ready) {
    return;
  }
  $conn->query("CREATE TABLE IF NOT EXISTS `tbl_notifications` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `icon` VARCHAR(40) NOT NULL DEFAULT 'bi-bell',
    `title` VARCHAR(190) NOT NULL,
    `message` VARCHAR(255) NOT NULL,
    `link` VARCHAR(255) NULL,
    `is_read` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_notifications_user` (`user_id`, `is_read`, `created_at`)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
  $ready = true;
}

/** Notifies one user. $link is an APP_BASE_URL-relative path, e.g. "pages/requisitions.php?status=Fulfilled". */
function notify_user(mysqli $conn, int $userId, string $title, string $message, string $link = '', string $icon = 'bi-bell'): void
{
  if ($userId <= 0) {
    return;
  }
  notifications_ensure_table($conn);
  $statement = $conn->prepare('INSERT INTO tbl_notifications (user_id, icon, title, message, link) VALUES (?, ?, ?, ?, ?)');
  $linkValue = $link === '' ? null : $link;
  $statement->bind_param('issss', $userId, $icon, $title, $message, $linkValue);
  $statement->execute();
  queue_notification_email($conn, (int) $conn->insert_id);
}

/**
 * Emails are sent after the response, once the page's transaction has settled, so slow SMTP
 * never holds database locks and a rolled-back notification is never emailed.
 */
function queue_notification_email(mysqli $conn, int $notificationId): void
{
  static $queue = [];
  static $registered = false;
  static $configurationLogged = false;
  require_once __DIR__ . '/mailer.php';
  if ($notificationId <= 0) {
    return;
  }
  $configurationError = mail_configuration_error(mail_settings());
  if ($configurationError !== null) {
    if (!$configurationLogged) {
      error_log('PMQTS notification emails not sent: ' . $configurationError);
      $configurationLogged = true;
    }
    return;
  }
  $queue[] = $notificationId;
  if ($registered) {
    return;
  }
  $registered = true;
  register_shutdown_function(static function () use ($conn, &$queue): void {
    if (function_exists('fastcgi_finish_request')) {
      fastcgi_finish_request();
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
      session_write_close();
    }
    ignore_user_abort(true);
    set_time_limit(0);
    try {
      $placeholders = implode(',', array_fill(0, count($queue), '?'));
      $statement = $conn->prepare("SELECT n.title, n.message, n.link, n.created_at, u.email, u.full_name
        FROM tbl_notifications n INNER JOIN tbl_users u ON u.id = n.user_id
        WHERE n.id IN ($placeholders) AND u.is_active = 1 AND u.email <> ''");
      $statement->bind_param(str_repeat('i', count($queue)), ...$queue);
      $statement->execute();
      foreach ($statement->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        send_notification_email((string) $row['email'], (string) $row['full_name'], (string) $row['title'], (string) $row['message'], (string) ($row['link'] ?? ''), (string) $row['created_at']);
      }
    } catch (Throwable $exception) {
      error_log('PMQTS notification email queue failed: ' . $exception->getMessage());
    }
  });
}

/** @param int[] $userIds */
function notify_users(mysqli $conn, array $userIds, string $title, string $message, string $link = '', string $icon = 'bi-bell'): void
{
  foreach (array_unique(array_filter($userIds)) as $userId) {
    notify_user($conn, (int) $userId, $title, $message, $link, $icon);
  }
}

/** Notifies every active user in a role (administrators always see role-based notices too). */
function notify_role(mysqli $conn, string $role, string $title, string $message, string $link = '', string $icon = 'bi-bell', ?int $excludeUserId = null): void
{
  notify_roles($conn, [$role], $title, $message, $link, $icon, $excludeUserId);
}

/** Notifies active users in the listed roles, including administrators once. */
function notify_roles(mysqli $conn, array $roles, string $title, string $message, string $link = '', string $icon = 'bi-bell', ?int $excludeUserId = null): void
{
  if (!$roles) {
    return;
  }
  $marks = implode(',', array_fill(0, count($roles), '?'));
  $statement = $conn->prepare("SELECT id FROM tbl_users WHERE is_active = 1 AND (role IN ($marks) OR role = 'admin') AND id <> ?");
  $exclude = $excludeUserId ?? 0;
  $params = array_merge($roles, [$exclude]);
  $statement->bind_param(str_repeat('s', count($roles)) . 'i', ...$params);
  $statement->execute();
  $ids = array_column($statement->get_result()->fetch_all(MYSQLI_ASSOC), 'id');
  notify_users($conn, $ids, $title, $message, $link, $icon);
}

/**
 * Notifies whoever is specifically assigned (via tbl_inventory.$column) to any of the named
 * items. If none of the items has anyone assigned, falls back to everyone in $fallbackRole,
 * the same "assigned, else open to the whole role" rule used for requisition routing.
 * @param string[] $itemNames
 */
function notify_assigned_or_role(mysqli $conn, array $itemNames, string $column, string $fallbackRole, string $title, string $message, string $link = '', string $icon = 'bi-bell'): void
{
  $itemNames = array_values(array_unique(array_filter($itemNames, fn($name) => $name !== '')));
  if (!$itemNames) {
    notify_role($conn, $fallbackRole, $title, $message, $link, $icon);
    return;
  }
  $placeholders = implode(',', array_fill(0, count($itemNames), '?'));
  $statement = $conn->prepare("SELECT DISTINCT $column AS user_id FROM tbl_inventory WHERE $column IS NOT NULL AND asset_name IN ($placeholders)");
  $statement->bind_param(str_repeat('s', count($itemNames)), ...$itemNames);
  $statement->execute();
  $ids = array_column($statement->get_result()->fetch_all(MYSQLI_ASSOC), 'user_id');
  if ($ids) {
    notify_users($conn, $ids, $title, $message, $link, $icon);
  } else {
    notify_role($conn, $fallbackRole, $title, $message, $link, $icon);
  }
}

function unread_notification_count(mysqli $conn, int $userId): int
{
  notifications_ensure_table($conn);
  $statement = $conn->prepare('SELECT COUNT(*) AS n FROM tbl_notifications WHERE user_id = ? AND is_read = 0');
  $statement->bind_param('i', $userId);
  $statement->execute();
  return (int) ($statement->get_result()->fetch_assoc()['n'] ?? 0);
}

/** @return array<int, array{id:int,icon:string,title:string,message:string,link:?string,is_read:int,created_at:string}> */
function list_notifications(mysqli $conn, int $userId, int $limit = 20, int $offset = 0, bool $unreadOnly = false): array
{
  notifications_ensure_table($conn);
  $sql = 'SELECT id, icon, title, message, link, is_read, created_at FROM tbl_notifications WHERE user_id = ?' . ($unreadOnly ? ' AND is_read = 0' : '') . ' ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?';
  $statement = $conn->prepare($sql);
  $statement->bind_param('iii', $userId, $limit, $offset);
  $statement->execute();
  return $statement->get_result()->fetch_all(MYSQLI_ASSOC);
}

function mark_notification_read(mysqli $conn, int $userId, int $notificationId): void
{
  notifications_ensure_table($conn);
  $statement = $conn->prepare('UPDATE tbl_notifications SET is_read = 1 WHERE id = ? AND user_id = ?');
  $statement->bind_param('ii', $notificationId, $userId);
  $statement->execute();
}

function mark_all_notifications_read(mysqli $conn, int $userId): void
{
  notifications_ensure_table($conn);
  $statement = $conn->prepare('UPDATE tbl_notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0');
  $statement->bind_param('i', $userId);
  $statement->execute();
}

// A friendly "x min/hr/day ago" label, capped at the point where the date is clearer instead.
function notification_time_ago(string $datetime): string
{
  $diff = max(0, time() - strtotime($datetime));
  if ($diff < 60) {
    return 'Just now';
  }
  if ($diff < 3600) {
    $m = intdiv($diff, 60);
    return $m . ' min' . ($m === 1 ? '' : 's') . ' ago';
  }
  if ($diff < 86400) {
    $h = intdiv($diff, 3600);
    return $h . ' hour' . ($h === 1 ? '' : 's') . ' ago';
  }
  if ($diff < 86400 * 7) {
    $d = intdiv($diff, 86400);
    return $d . ' day' . ($d === 1 ? '' : 's') . ' ago';
  }
  return date('M j, Y', strtotime($datetime));
}
