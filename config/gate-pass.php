<?php
// Gate passes for equipment that leaves the school premises. A pass is issued when the property
// custodian releases (fulfills) an off-campus requisition, verified out and back in by Security.

const OFFSITE_PREFIX = 'Off campus: ';

function gate_pass_ensure_schema(mysqli $conn): void
{
  static $ready = false;
  if ($ready) {
    return;
  }
  $conn->query("CREATE TABLE IF NOT EXISTS `tbl_gate_passes` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `requisition_id` INT UNSIGNED NOT NULL,
    `pass_number` VARCHAR(30) NOT NULL,
    `token` CHAR(64) NOT NULL,
    `destination` VARCHAR(190) NOT NULL,
    `status` VARCHAR(20) NOT NULL DEFAULT 'Issued',
    `issued_by` INT UNSIGNED NULL,
    `issued_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `out_by` INT UNSIGNED NULL,
    `out_at` DATETIME NULL,
    `in_by` INT UNSIGNED NULL,
    `in_at` DATETIME NULL,
    `remarks` VARCHAR(255) NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_gate_pass_requisition` (`requisition_id`),
    UNIQUE KEY `uq_gate_pass_number` (`pass_number`),
    UNIQUE KEY `uq_gate_pass_token` (`token`)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
  foreach (['is_offsite' => 'TINYINT(1) NOT NULL DEFAULT 0', 'destination' => 'VARCHAR(190) NULL'] as $column => $definition) {
    $exists = $conn->query("SHOW COLUMNS FROM `tbl_requisitions` LIKE '$column'")->num_rows > 0;
    if (!$exists) {
      $conn->query("ALTER TABLE `tbl_requisitions` ADD COLUMN `$column` $definition");
    }
  }
  $ready = true;
}

/** Issues (once) the gate pass for an off-campus requisition row. */
function gate_pass_issue(mysqli $conn, array $req, int $issuedBy): array
{
  gate_pass_ensure_schema($conn);
  $existing = gate_pass_find($conn, 'requisition_id', (string) $req['id']);
  if ($existing) {
    return $existing;
  }
  $number = 'GP-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
  $token = bin2hex(random_bytes(32));
  $destination = (string) ($req['destination'] ?: $req['use_location']);
  $statement = $conn->prepare('INSERT INTO tbl_gate_passes (requisition_id, pass_number, token, destination, issued_by) VALUES (?, ?, ?, ?, ?)');
  $statement->bind_param('isssi', $req['id'], $number, $token, $destination, $issuedBy);
  $statement->execute();
  return gate_pass_find($conn, 'requisition_id', (string) $req['id']);
}

/** @param string $by one of: requisition_id, token, pass_number */
function gate_pass_find(mysqli $conn, string $by, string $value): ?array
{
  gate_pass_ensure_schema($conn);
  if (!in_array($by, ['requisition_id', 'token', 'pass_number'], true)) {
    return null;
  }
  $statement = $conn->prepare("SELECT g.*, r.req_number, r.requester_id, r.purpose, r.borrow_from, r.borrow_until, r.status AS req_status,
      u.full_name AS requester, iu.full_name AS issuer, ou.full_name AS out_name, nu.full_name AS in_name
    FROM tbl_gate_passes g
    INNER JOIN tbl_requisitions r ON r.id = g.requisition_id
    INNER JOIN tbl_users u ON u.id = r.requester_id
    LEFT JOIN tbl_users iu ON iu.id = g.issued_by
    LEFT JOIN tbl_users ou ON ou.id = g.out_by
    LEFT JOIN tbl_users nu ON nu.id = g.in_by
    WHERE g.$by = ? LIMIT 1");
  $statement->bind_param('s', $value);
  $statement->execute();
  return $statement->get_result()->fetch_assoc() ?: null;
}

/** Items and quantities that leave with the pass. */
function gate_pass_items(mysqli $conn, int $requisitionId): array
{
  $statement = $conn->prepare("SELECT l.item_name, l.quantity,
      (SELECT GROUP_CONCAT(i.asset_tag ORDER BY i.asset_tag SEPARATOR ', ') FROM tbl_requisition_items ri INNER JOIN tbl_inventory i ON i.id = ri.inventory_id WHERE ri.requisition_id = l.requisition_id AND i.asset_name = l.item_name AND i.is_countable = 0) AS tags
    FROM tbl_requisition_lines l WHERE l.requisition_id = ? AND l.approval_status = 'Approved' ORDER BY l.id");
  $statement->bind_param('i', $requisitionId);
  $statement->execute();
  return $statement->get_result()->fetch_all(MYSQLI_ASSOC);
}

function gate_pass_badge(string $status): string
{
  return ['Issued' => 'bg-warning text-dark', 'Out' => 'bg-primary', 'Returned' => 'bg-success'][$status] ?? 'bg-secondary';
}

function gate_pass_status_text(string $status): string
{
  return ['Issued' => 'Awaiting exit', 'Out' => 'Off campus', 'Returned' => 'Back on campus'][$status] ?? $status;
}

function gate_pass_url(string $token): string
{
  $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
  return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . APP_BASE_URL . '/pages/gate-security.php?token=' . $token;
}
