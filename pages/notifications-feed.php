<?php
require_once __DIR__ . '/../config/app.php';
if (empty($_SESSION['user_id'])) {
  // A background poll must never become the post-login landing page.
  http_response_code(401);
  header('Content-Type: application/json');
  exit('{"count":0,"items":[]}');
}
require_login();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/notifications.php';

header('Content-Type: application/json');
$userId = (int) $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid form token.']);
    exit();
  }
  $action = $_POST['action'] ?? '';
  if ($action === 'mark_read') {
    mark_notification_read($conn, $userId, (int) filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT));
  } elseif ($action === 'mark_all') {
    mark_all_notifications_read($conn, $userId);
  }
}

$items = array_map(static function (array $row): array {
  $row['ago'] = notification_time_ago($row['created_at']);
  return $row;
}, list_notifications($conn, $userId, 8));

echo json_encode(['count' => unread_notification_count($conn, $userId), 'items' => $items]);
