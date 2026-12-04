<?php
const SCHOOL_HOURS_DEFAULT_OPEN = '05:00';
const SCHOOL_HOURS_DEFAULT_CLOSE = '18:00';

function school_hours_valid_time(string $value): bool
{
  return (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value);
}

function school_hours_ensure_table(mysqli $conn): void
{
  $conn->query('CREATE TABLE IF NOT EXISTS `tbl_settings` (
    `setting_key` VARCHAR(60) NOT NULL,
    `setting_value` VARCHAR(255) NOT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`setting_key`)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}

/** @return array{open: string, close: string} times as HH:MM */
function school_hours(mysqli $conn): array
{
  school_hours_ensure_table($conn);
  $hours = ['open' => SCHOOL_HOURS_DEFAULT_OPEN, 'close' => SCHOOL_HOURS_DEFAULT_CLOSE];
  $result = $conn->query("SELECT setting_key, setting_value FROM tbl_settings WHERE setting_key IN ('school_open', 'school_close')");
  foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
    if (school_hours_valid_time($row['setting_value'])) {
      $hours[$row['setting_key'] === 'school_open' ? 'open' : 'close'] = $row['setting_value'];
    }
  }
  return $hours;
}

function school_hours_save(mysqli $conn, string $open, string $close): void
{
  if (!school_hours_valid_time($open) || !school_hours_valid_time($close) || $open >= $close) {
    throw new InvalidArgumentException('Enter a valid opening time that is earlier than the closing time.');
  }
  school_hours_ensure_table($conn);
  $statement = $conn->prepare('INSERT INTO tbl_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
  foreach (['school_open' => $open, 'school_close' => $close] as $key => $value) {
    $statement->bind_param('ss', $key, $value);
    $statement->execute();
  }
}

function school_hours_label(string $time): string
{
  return date('g:i A', strtotime($time));
}

function school_hours_contains(DateTime $moment, array $hours): bool
{
  $time = $moment->format('H:i');
  return $time >= $hours['open'] && $time <= $hours['close'];
}
