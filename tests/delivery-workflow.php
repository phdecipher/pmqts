<?php
// Runs against a newly created, disposable database; never uses the application's configured database.
if (($argv[1] ?? '') === 'request') {
  $input = json_decode(base64_decode($argv[2]), true, 512, JSON_THROW_ON_ERROR);
  $_SERVER['SCRIPT_NAME'] = '/pmqts/pages/' . $input['page'];
  $_SERVER['REQUEST_URI'] = $_SERVER['SCRIPT_NAME'];
  $_SERVER['REQUEST_METHOD'] = $input['post'] ? 'POST' : 'GET';
  $_SERVER['HTTP_HOST'] = 'localhost';
  require __DIR__ . '/../config/app.php';
  $_SESSION['user_id'] = $input['user'];
  $_SESSION['csrf_token'] = 'test-token';
  $_POST = $input['post'] + ['csrf_token' => 'test-token'];
  $_GET = $input['get'];
  register_shutdown_function(static function () use ($input): void {
    if ($input['post']) {
      echo "\nTEST_FLASH:" . json_encode($_SESSION['flash'] ?? null);
    }
    if ($input['page'] === 'job-order.php') {
      echo "\nTEST_HTTP:" . (http_response_code() ?: 200);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
      session_destroy();
    }
  });
  require __DIR__ . '/../pages/' . $input['page'];
  exit;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'pmqts_delivery_test_' . bin2hex(random_bytes(6));
$conn = new mysqli(getenv('PMQTS_DB_HOST') ?: 'localhost', getenv('PMQTS_DB_USER') ?: 'root', getenv('PMQTS_DB_PASSWORD') ?: '', '', (int) (getenv('PMQTS_DB_PORT') ?: 3306));
$conn->query("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
putenv('PMQTS_DB_NAME=' . $name);
putenv('PMQTS_SMTP_PORT=99999');

function run_sql(mysqli $conn, string $sql): void
{
  $conn->multi_query($sql);
  do {
    if ($result = $conn->store_result()) {
      $result->free();
    }
  } while ($conn->more_results() && $conn->next_result());
}

function check(bool $condition, string $message): void
{
  if (!$condition) {
    throw new RuntimeException($message);
  }
}

function value(mysqli $conn, string $sql)
{
  return $conn->query($sql)->fetch_row()[0];
}

function request(string $page, int $user, array $post = [], array $get = []): string
{
  $payload = base64_encode(json_encode(['page' => $page, 'user' => $user, 'post' => $post, 'get' => $get], JSON_THROW_ON_ERROR));
  $process = proc_open([PHP_BINARY, __FILE__, 'request', $payload], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
  if (!is_resource($process)) {
    throw new RuntimeException('Could not start request process.');
  }
  fclose($pipes[0]);
  $output = stream_get_contents($pipes[1]);
  $errors = stream_get_contents($pipes[2]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  $exit = proc_close($process);
  check($exit === 0 && !str_contains($errors, 'Fatal error'), "Request failed: $page $errors");
  return $output;
}

try {
  $conn->select_db($name);
  $schema = file_get_contents(__DIR__ . '/../database/schema.sql');
  run_sql($conn, substr($schema, strpos($schema, 'CREATE TABLE')));
  require_once __DIR__ . '/../config/gate-pass.php';
  gate_pass_ensure_schema($conn);
  run_sql($conn, "
    INSERT INTO tbl_users (id, full_name, username, email, password_hash, role) VALUES
      (1,'Admin','admin','admin@example.test','x','admin'),
      (2,'Maintenance','maint','maint@example.test','x','maintenance_personnel'),
      (3,'EDP','edp','edp@example.test','x','edp_personnel'),
      (4,'Custodian','cust','cust@example.test','x','property_custodian'),
      (5,'Teacher','teacher','teacher@example.test','x','teacher'),
      (6,'Inactive','inactive','inactive@example.test','x','maintenance_personnel'),
      (7,'Approver','approver','approver@example.test','x','approver'),
      (8,'Head','head','head@example.test','x','department_head');
    UPDATE tbl_users SET is_active=0 WHERE id=6;
    INSERT INTO tbl_locations (id, department, building, room_number) VALUES (1,'Test department','Test building','1');
    INSERT INTO tbl_inventory (id, asset_tag, asset_name, category, is_countable, quantity, location, delivery_personnel_id) VALUES
      (11,'TEST-STOCK','Test stock','Equipment',1,10,'Stock room',2),
      (12,'TEST-LAPTOP','Test laptop','Equipment',0,NULL,'Computer room',3),
      (13,'TEST-CHAIR','Test chair','Furniture',0,NULL,'Storage',NULL),
      (14,'TEST-HISTORY','Historical item','Furniture',0,NULL,'Storage',2),
      (15,'TEST-PROCESS','Process fixture','Equipment',0,NULL,'Storage',3);
    UPDATE tbl_inventory SET approver_id=7 WHERE id=11;
    INSERT INTO tbl_requisitions (id, req_number, requester_id, item_name, category, quantity, use_location, borrow_from, borrow_until, status, job_order_number, is_offsite, destination) VALUES
      (21,'REQ-TEST-1',5,'Test stock','Multiple',4,'Off campus: Test site',DATE_SUB(NOW(), INTERVAL 2 DAY),DATE_SUB(NOW(), INTERVAL 1 DAY),'Ready for Fulfillment','JO-TEST-1',1,'Test site'),
      (22,'REQ-TEST-2',5,'Test stock','Equipment',3,'Room 1',DATE_SUB(NOW(), INTERVAL 2 DAY),DATE_ADD(NOW(), INTERVAL 1 DAY),'Ready for Fulfillment','JO-TEST-2',0,NULL),
      (23,'REQ-HISTORY',5,'Historical item','Furniture',1,'Room 1',NULL,NULL,'Fulfilled','JO-HISTORY',0,NULL),
      (24,'REQ-PROCESS',5,'Process fixture','Equipment',1,'Room 1',NULL,NULL,'Pending Custodian',NULL,0,NULL);
    INSERT INTO tbl_requisition_items (requisition_id, inventory_id, quantity) VALUES (21,11,2),(21,12,1),(21,13,1),(22,11,3),(23,14,1);
    INSERT INTO tbl_requisition_lines (requisition_id, item_name, category, quantity) VALUES
      (21,'Test stock','Equipment',2),(21,'Test laptop','Equipment',1),(21,'Test chair','Furniture',1),
      (22,'Test stock','Equipment',3),(23,'Historical item','Furniture',1),(24,'Process fixture','Equipment',1);
  ");
  $migration = file_get_contents(__DIR__ . '/../database/migrations/20261208_add_delivery_assignments.sql');
  run_sql($conn, $migration);
  run_sql($conn, $migration);
  check(value($conn, 'SELECT fulfilled_at IS NOT NULL FROM tbl_requisition_items WHERE requisition_id=23') === '1', 'Historical fulfillment was not backfilled.');

  require_once __DIR__ . '/../config/app.php';
  $available = static fn() => (int) value($conn, 'SELECT ' . AVAILABLE_EXPR . ' FROM tbl_inventory i WHERE i.id=11');
  check($available() === 5, 'Initial stock reservations are incorrect.');
  $maintenancePage = request('assigned-assets.php', 2);
  $edpPage = request('assigned-assets.php', 3);
  check(str_contains($maintenancePage, 'TEST-STOCK') && !str_contains($maintenancePage, 'TEST-LAPTOP'), 'Maintenance assignments are not isolated.');
  check(str_contains($edpPage, 'TEST-LAPTOP') && !str_contains($edpPage, 'TEST-STOCK'), 'EDP assignments are not isolated.');
  check(substr_count($maintenancePage, 'Awaiting delivery') >= 2, 'Concurrent reservations are missing.');
  check(str_contains(request('maintenance.php', 3), 'Maintenance'), 'EDP cannot access maintenance.');
  check(str_contains(request('assigned-assets.php', 5), 'Your role does not have access'), 'Teacher could access assigned personnel assets.');
  foreach ([1, 4] as $user) {
    $document = request('job-order.php', $user, [], ['id' => 21]);
    check(str_contains($document, 'JO-TEST-1') && str_contains($document, 'TEST_HTTP:200'), 'Custodian or admin cannot view the job order.');
    check(str_contains(request('job-orders.php', $user), 'pages/job-order.php?id=21'), 'Custodian or admin cannot see the job-order link.');
    check(str_contains(request('requisitions.php', $user), 'pages/job-order.php?id=21'), 'Custodian or admin cannot see the requisition job-order link.');
  }
  foreach ([2, 3, 5, 7, 8] as $user) {
    foreach ([21, 23] as $orderId) {
      $document = request('job-order.php', $user, [], ['id' => $orderId]);
      check(str_contains($document, 'Job order not found.') && str_contains($document, 'TEST_HTTP:404'), 'Non-custodian can directly access a job order.');
    }
    check(!str_contains(request('requisitions.php', $user), 'pages/job-order.php?id='), 'Non-custodian can see a requisition job-order link.');
  }
  foreach ([2, 3, 5] as $user) {
    check(!str_contains(request('job-orders.php', $user), 'pages/job-order.php?id='), 'Non-custodian can see a job-order print link.');
  }
  check(str_contains(request('job-orders.php', 2), 'Confirm delivery'), 'Maintenance delivery controls were removed.');
  check(str_contains(request('job-orders.php', 3), 'Confirm delivery'), 'EDP delivery controls were removed.');
  check(str_contains(request('requisitions.php', 4, ['action' => 'process', 'id' => 24]), '"type":"success"'), 'Custodian could not process the requisition.');
  check((int) value($conn, "SELECT COUNT(*) FROM tbl_notifications WHERE user_id=3 AND title='New job order'") === 1, 'Assigned delivery personnel did not receive the job order.');
  check(str_contains(request('requisitions.php', 1, ['action' => 'fulfill', 'id' => 24]), '"type":"danger"'), 'Whole-order fulfillment without an item was accepted.');
  check(str_contains(request('requisitions.php', 1, ['action' => 'fulfill', 'id' => 24, 'inventory_id' => 15]), '"type":"success"'), 'Administrator could not deliver an assigned item.');

  $newAsset = ['action' => 'save', 'asset_name' => 'New delivery fixture', 'category' => 'Equipment', 'status' => 'Active', 'location_id' => 1, 'delivery_personnel_id' => 3];
  check(str_contains(request('inventory.php', 1, $newAsset), '"type":"success"'), 'Creating an asset with assigned personnel failed.');
  check((int) value($conn, "SELECT delivery_personnel_id FROM tbl_inventory WHERE asset_name='New delivery fixture'") === 3, 'New asset assignment was not saved.');

  $assetForm = ['action' => 'update', 'id' => 12, 'asset_tag' => 'TEST-LAPTOP', 'asset_name' => 'Test laptop',
    'category' => 'Equipment', 'status' => 'Active', 'location_id' => 1, 'delivery_personnel_id' => 'invalid'];
  check(str_contains(request('inventory.php', 1, $assetForm), '"type":"danger"'), 'Invalid delivery personnel input was silently cleared.');
  $assetForm['delivery_personnel_id'] = '6';
  check(str_contains(request('inventory.php', 1, $assetForm), '"type":"danger"'), 'Inactive personnel could be newly assigned.');
  $assetForm['delivery_personnel_id'] = '2';
  check(str_contains(request('inventory.php', 1, $assetForm), '"type":"success"'), 'Active personnel reassignment failed.');
  check((int) value($conn, 'SELECT delivery_personnel_id FROM tbl_inventory WHERE id=12') === 2, 'Reassignment was not saved.');
  check((int) value($conn, "SELECT COUNT(*) FROM tbl_notifications WHERE user_id=2 AND title='Delivery item assigned'") === 1, 'New assignee was not notified.');
  $assetForm['delivery_personnel_id'] = '3';
  check(str_contains(request('inventory.php', 1, $assetForm), '"type":"success"'), 'Restoring delivery assignment failed.');
  $laptopOrigin = value($conn, 'SELECT location FROM tbl_inventory WHERE id=12');
  $conn->query('UPDATE tbl_inventory SET delivery_personnel_id=6 WHERE id=14');
  check(str_contains(request('inventory.php', 1), 'inactive or role changed; reassign'), 'Existing inactive assignee was hidden from inventory editing.');
  $historyForm = ['action' => 'update', 'id' => 14, 'asset_tag' => 'TEST-HISTORY', 'asset_name' => 'Historical item',
    'category' => 'Furniture', 'status' => 'Active', 'location_id' => 1, 'delivery_personnel_id' => '6'];
  check(str_contains(request('inventory.php', 1, $historyForm), '"type":"success"'), 'Saving an existing inactive assignment failed.');
  check((int) value($conn, 'SELECT delivery_personnel_id FROM tbl_inventory WHERE id=14') === 6, 'Existing inactive assignment was silently removed.');

  $fulfill = static fn(int $user, int $asset) => request('requisitions.php', $user, ['action' => 'fulfill', 'id' => 21, 'inventory_id' => $asset, 'return' => 'job-orders', 'tab' => 'todo']);
  check(str_contains($fulfill(3, 11), '"type":"danger"'), 'Another assignee could deliver the item.');
  check(str_contains($fulfill(4, 11), '"type":"danger"'), 'Custodian could deliver an assigned item.');
  check(str_contains($fulfill(2, 11), '"type":"success"'), 'Assigned maintenance delivery failed.');
  check(str_contains(request('assigned-assets.php', 2), 'Gate pass pending'), 'Partial off-campus handover is not distinguished from gate exit.');
  check((int) value($conn, 'SELECT quantity FROM tbl_inventory WHERE id=11') === 8 && $available() === 5, 'Delivery deducted stock incorrectly or double-counted reservations.');
  check(value($conn, 'SELECT status FROM tbl_requisitions WHERE id=21') === 'Ready for Fulfillment', 'Partial delivery closed the requisition.');
  check((int) value($conn, 'SELECT COUNT(*) FROM tbl_gate_passes WHERE requisition_id=21') === 0, 'Gate pass was issued prematurely.');
  check(str_contains($fulfill(2, 11), '"type":"danger"'), 'Duplicate delivery was accepted.');
  $teacherPage = request('job-orders.php', 5);
  check(str_contains($teacherPage, 'TEST-STOCK') && !str_contains($teacherPage, 'TEST-LAPTOP'), 'Teacher cannot report only delivered items in a partial order.');
  check(str_contains(request('requisitions.php', 5, ['action' => 'report', 'id' => 21, 'inventory_id' => 12, 'report_type' => 'Repair']), '"type":"danger"'), 'An undelivered item could be reported.');
  check(str_contains(request('requisitions.php', 5, ['action' => 'report', 'id' => 21, 'inventory_id' => 11, 'report_type' => 'Repair', 'quantity' => 1]), '"type":"success"'), 'Delivered item could not be reported during partial fulfillment.');
  check(str_contains(request('assigned-assets.php', 2), 'Repair reported for 1 unit(s)'), 'Reported damage is missing from assigned assets.');
  check((int) value($conn, 'SELECT i.delivery_personnel_id FROM tbl_requisition_reports rp JOIN tbl_inventory i ON i.id=rp.split_inventory_id WHERE rp.requisition_id=21') === 2, 'Split damaged stock lost its delivery assignment.');
  check(str_contains($fulfill(3, 12), '"type":"success"'), 'Assigned EDP delivery failed.');
  check(str_contains($fulfill(4, 13), '"type":"success"'), 'Custodian could not deliver an unassigned item.');
  check(value($conn, 'SELECT status FROM tbl_requisitions WHERE id=21') === 'Fulfilled', 'Final delivery did not complete the requisition.');
  check((int) value($conn, 'SELECT COUNT(*) FROM tbl_gate_passes WHERE requisition_id=21') === 1, 'Final delivery did not issue exactly one gate pass.');
  check(str_contains(request('assigned-assets.php', 3), 'Awaiting gate exit'), 'Issued pass was incorrectly treated as a completed gate exit.');
  check(str_contains(request('requisitions.php', 3, ['action' => 'return', 'id' => 21]), '"type":"success"'), 'EDP could not return the completed order.');
  check(str_contains(request('job-order.php', 3, [], ['id' => 21]), 'TEST_HTTP:404'), 'Non-custodian can view a returned job order.');
  check((int) value($conn, 'SELECT quantity FROM tbl_inventory WHERE id=11') === 9, 'Return did not restore the undamaged stock.');
  check(value($conn, 'SELECT location FROM tbl_inventory WHERE id=12') === $laptopOrigin, 'Return did not restore the original asset location.');
  echo "Delivery workflow checks passed.\n";
} finally {
  $conn->query("DROP DATABASE `$name`");
  $conn->close();
}
