<?php
require_once __DIR__ . '/../config/app.php';
require_login();
require_once __DIR__ . '/../config/db.php';

$userId = (int) $_SESSION['user_id'];
$statement = $conn->prepare('SELECT mime_type, image_data FROM tbl_user_profile_pictures WHERE user_id = ?');
$statement->bind_param('i', $userId);
$statement->execute();
$picture = $statement->get_result()->fetch_assoc();

header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
if (!$picture) {
  header('Location: ' . APP_BASE_URL . '/assets/img/default-avatar.svg');
  exit();
}
if (!in_array($picture['mime_type'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
  error_log('PMQTS profile picture has an invalid image type for user ' . $userId);
  http_response_code(500);
  exit('Unable to display profile picture.');
}
header('Content-Type: ' . $picture['mime_type']);
echo $picture['image_data'];
