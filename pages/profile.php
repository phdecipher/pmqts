<?php
require_once __DIR__ . '/../config/app.php';
require_login();
require_once __DIR__ . '/../config/db.php';

$userId = (int) $_SESSION['user_id'];
$statement = $conn->prepare('SELECT full_name, username, email, password_hash, role, is_active, created_at FROM tbl_users WHERE id = ?');
$statement->bind_param('i', $userId);
$statement->execute();
$user = $statement->get_result()->fetch_assoc();
if (!$user) {
  http_response_code(404);
  exit('Account not found.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Invalid form token. Refresh the page and try again.');
  }
  try {
    $action = $_POST['action'] ?? '';
    if ($action === 'details') {
      $fullName = preg_replace('/\s+/u', ' ', trim(is_string($_POST['full_name'] ?? null) ? $_POST['full_name'] : ''));
      $username = trim(is_string($_POST['username'] ?? null) ? $_POST['username'] : '');
      $email = trim(is_string($_POST['email'] ?? null) ? $_POST['email'] : '');
      $currentPassword = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
      if (!is_string($fullName) || $fullName === '' || mb_strlen($fullName) > 150
        || !preg_match('/^[A-Za-z0-9_.-]{3,80}$/', $username)
        || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
        throw new InvalidArgumentException('Enter a full name, a 3–80 character username, and a valid email address.');
      }
      if (!password_verify($currentPassword, $user['password_hash'])) {
        throw new InvalidArgumentException('Your current password is incorrect.');
      }
      $update = $conn->prepare('UPDATE tbl_users SET full_name = ?, username = ?, email = ? WHERE id = ? AND password_hash = ?');
      $update->bind_param('sssis', $fullName, $username, $email, $userId, $user['password_hash']);
      try {
        $update->execute();
      } catch (mysqli_sql_exception $exception) {
        if ($exception->getCode() === 1062) {
          throw new InvalidArgumentException('That username or email is already in use.');
        }
        throw $exception;
      }
      if ($update->affected_rows === 0 && ($fullName !== $user['full_name'] || $username !== $user['username'] || $email !== $user['email'])) {
        throw new InvalidArgumentException('Your account changed. Refresh the page and try again.');
      }
      $_SESSION['full_name'] = $fullName;
      $_SESSION['username'] = $username;
      set_flash('Profile details saved.');
    } elseif ($action === 'password') {
      $currentPassword = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
      $newPassword = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
      $confirmPassword = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
      if (!password_verify($currentPassword, $user['password_hash'])) {
        throw new InvalidArgumentException('Your current password is incorrect.');
      }
      if (strlen($newPassword) < 12 || strlen($newPassword) > 72) {
        throw new InvalidArgumentException('The new password must be between 12 and 72 bytes.');
      }
      if ($newPassword !== $confirmPassword) {
        throw new InvalidArgumentException('The new passwords do not match.');
      }
      $hash = password_hash($newPassword, PASSWORD_DEFAULT);
      $update = $conn->prepare('UPDATE tbl_users SET password_hash = ? WHERE id = ? AND password_hash = ?');
      $update->bind_param('sis', $hash, $userId, $user['password_hash']);
      $update->execute();
      if ($update->affected_rows !== 1) {
        throw new InvalidArgumentException('Your account changed. Refresh the page and try again.');
      }
      session_regenerate_id(true);
      set_flash('Password changed.');
    } elseif ($action === 'picture') {
      $upload = $_FILES['picture'] ?? null;
      if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Select a JPEG, PNG, or WebP image up to 2 MB.');
      }
      if (!is_int($upload['size']) || $upload['size'] < 1 || $upload['size'] > 2 * 1024 * 1024
        || !is_string($upload['tmp_name']) || !is_uploaded_file($upload['tmp_name'])) {
        throw new InvalidArgumentException('Select a JPEG, PNG, or WebP image up to 2 MB.');
      }
      $image = @getimagesize($upload['tmp_name']);
      $allowedTypes = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];
      if (!$image || !isset($allowedTypes[$image[2]]) || $image[0] < 1 || $image[1] < 1
        || $image[0] > 4000 || $image[1] > 4000) {
        throw new InvalidArgumentException('Use a valid JPEG, PNG, or WebP image no larger than 4000 × 4000 pixels.');
      }
      $imageData = file_get_contents($upload['tmp_name']);
      if ($imageData === false) {
        throw new RuntimeException('Unable to read uploaded profile picture.');
      }
      $mimeType = $allowedTypes[$image[2]];
      $update = $conn->prepare('INSERT INTO tbl_user_profile_pictures (user_id, mime_type, image_data) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE mime_type = VALUES(mime_type), image_data = VALUES(image_data)');
      $update->bind_param('iss', $userId, $mimeType, $imageData);
      $update->execute();
      set_flash('Profile picture updated.');
    } elseif ($action === 'remove_picture') {
      $delete = $conn->prepare('DELETE FROM tbl_user_profile_pictures WHERE user_id = ?');
      $delete->bind_param('i', $userId);
      $delete->execute();
      set_flash('Profile picture removed.');
    } else {
      throw new InvalidArgumentException('Invalid profile action.');
    }
  } catch (Throwable $exception) {
    if (!($exception instanceof InvalidArgumentException)) {
      error_log('Profile update failed: ' . $exception->getMessage());
    }
    set_flash($exception instanceof InvalidArgumentException ? $exception->getMessage() : 'Your profile could not be updated. Please try again.', 'danger');
  }
  header('Location: ' . APP_BASE_URL . '/pages/profile.php');
  exit();
}

$csrfToken = csrf_token();
$flash = take_flash();
$pictureStatement = $conn->prepare('SELECT 1 FROM tbl_user_profile_pictures WHERE user_id = ?');
$pictureStatement->bind_param('i', $userId);
$pictureStatement->execute();
$hasPicture = (bool) $pictureStatement->get_result()->fetch_row();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <base href="<?= h(APP_BASE_URL) ?>/">
  <title>My Profile - PMQTS</title>
  <link href="assets/img/favicon.png" rel="icon">
  <link href="https://fonts.googleapis.com/css?family=Open+Sans:400,600,700|Nunito:400,600,700|Poppins:400,500,600,700" rel="stylesheet">
  <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
  <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
  <link href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>" rel="stylesheet">
  <link href="assets/css/responsive.css" rel="stylesheet">
  <script src="assets/js/responsive.js" defer></script>
  <style>
    .profile-page .card-body { padding: 1.4rem; }
    .profile-page .profile-photo { width: 120px; height: 120px; object-fit: cover; border: 4px solid #eef2fa; }
    .profile-page .profile-name { color: #012970; font-size: 1.25rem; font-weight: 700; overflow-wrap: anywhere; }
    .profile-page .section-title { color: #012970; font-family: Poppins, sans-serif; font-size: 1.05rem; font-weight: 600; }
    .profile-page .detail-label { color: #65748b; font-size: .83rem; font-weight: 600; }
    .profile-page .detail-value { overflow-wrap: anywhere; }
    .profile-page .form-label { color: #425675; font-size: .9rem; font-weight: 600; }
    @media (max-width: 575.98px) { .profile-page .card-body { padding: 1rem; } }
  </style>
</head>
<body>
<?php include __DIR__ . '/../includes/header.php'; include __DIR__ . '/../includes/navbar.php'; ?>
<main id="main" class="main">
  <div class="container-fluid profile-page">
    <div class="pagetitle">
      <h1>My Profile</h1>
      <nav><ol class="breadcrumb"><li class="breadcrumb-item"><a href="pages/dashboard.php">Home</a></li><li class="breadcrumb-item active">My Profile</li></ol></nav>
    </div>
    <?php if ($flash): ?>
      <div class="alert alert-<?= h($flash['type']) ?> alert-dismissible fade show" role="alert">
        <?= h($flash['message']) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
      </div>
    <?php endif; ?>
    <div class="row">
      <div class="col-lg-4">
        <div class="card">
          <div class="card-body text-center">
            <img class="profile-photo rounded-circle mb-3" src="pages/profile-picture.php" alt="Your profile picture">
            <h2 class="profile-name mb-1"><?= h($user['full_name'] ?: $user['username']) ?></h2>
            <div class="text-muted mb-3"><?= h(role_label($user['role'])) ?></div>
            <form method="post" enctype="multipart/form-data" id="pictureForm" class="text-start">
              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
              <input type="hidden" name="action" value="picture">
              <label class="form-label" for="picture">Change profile picture</label>
              <input class="form-control" type="file" id="picture" name="picture" accept="image/jpeg,image/png,image/webp" required aria-describedby="pictureHelp">
              <div id="pictureHelp" class="form-text">JPEG, PNG, or WebP; up to 2 MB and 4000 × 4000 pixels.</div>
              <noscript><button class="btn btn-primary mt-3 w-100" type="submit"><i class="bi bi-upload me-1"></i>Upload picture</button></noscript>
            </form>
            <?php if ($hasPicture): ?>
              <form method="post" class="mt-2">
                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                <input type="hidden" name="action" value="remove_picture">
                <button class="btn btn-outline-secondary w-100" type="submit">Remove picture</button>
              </form>
            <?php endif; ?>
          </div>
        </div>
        <div class="card">
          <div class="card-body">
            <h2 class="section-title mb-3">Account details</h2>
            <dl class="row g-2 mb-0">
              <dt class="col-5 detail-label">Status</dt><dd class="col-7 detail-value mb-0"><?= (int) $user['is_active'] === 1 ? 'Active' : 'Inactive' ?></dd>
              <dt class="col-5 detail-label">Member since</dt><dd class="col-7 detail-value mb-0"><?= h(date('M j, Y', strtotime($user['created_at']))) ?></dd>
            </dl>
          </div>
        </div>
      </div>
      <div class="col-lg-8">
        <div class="card">
          <div class="card-body">
            <h2 class="section-title mb-1">Edit profile</h2>
            <p class="text-muted small mb-3">Notifications are sent to your email.</p>
            <form method="post" class="row g-3">
              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
              <input type="hidden" name="action" value="details">
              <div class="col-12"><label class="form-label" for="fullName">Full name</label><input class="form-control" id="fullName" name="full_name" value="<?= h($user['full_name']) ?>" maxlength="150" autocomplete="name" required></div>
              <div class="col-md-6"><label class="form-label" for="username">Username</label><input class="form-control" id="username" name="username" value="<?= h($user['username']) ?>" minlength="3" maxlength="80" pattern="[A-Za-z0-9_.-]{3,80}" autocomplete="username" required><div class="form-text">Letters, numbers, underscores, periods, and hyphens.</div></div>
              <div class="col-md-6"><label class="form-label" for="email">Email address</label><input class="form-control" type="email" id="email" name="email" value="<?= h($user['email']) ?>" maxlength="190" autocomplete="email" required></div>
              <div class="col-12"><label class="form-label" for="detailsPassword">Current password</label><input class="form-control" type="password" id="detailsPassword" name="current_password" autocomplete="current-password" required></div>
              <div class="col-12"><button class="btn btn-primary" type="submit">Save changes</button></div>
            </form>
          </div>
        </div>
        <div class="card">
          <div class="card-body">
            <h2 class="section-title mb-1">Change password</h2>
            <p class="text-muted small mb-3">Use a password of at least 12 characters and no more than 72 bytes.</p>
            <form method="post" class="row g-3">
              <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
              <input type="hidden" name="action" value="password">
              <div class="col-12"><label class="form-label" for="currentPassword">Current password</label><input class="form-control" type="password" id="currentPassword" name="current_password" autocomplete="current-password" required></div>
              <div class="col-md-6"><label class="form-label" for="newPassword">New password</label><input class="form-control" type="password" id="newPassword" name="new_password" minlength="12" autocomplete="new-password" required></div>
              <div class="col-md-6"><label class="form-label" for="confirmPassword">Confirm new password</label><input class="form-control" type="password" id="confirmPassword" name="confirm_password" minlength="12" autocomplete="new-password" required></div>
              <div class="col-12"><button class="btn btn-primary" type="submit">Change password</button></div>
            </form>
          </div>
        </div>
      </div>
    </div>
  </div>
</main>
<script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
<script src="assets/js/main.js"></script>
<script>
  document.getElementById('picture').addEventListener('change', function () {
    if (this.files.length) {
      document.getElementById('pictureForm').requestSubmit();
    }
  });
</script>
</body>
</html>
