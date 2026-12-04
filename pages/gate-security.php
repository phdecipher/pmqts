<?php
require_once __DIR__ . '/../config/app.php';
require_login();
require_access('gatepass');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/notifications.php';
require_once __DIR__ . '/../config/gate-pass.php';

gate_pass_ensure_schema($conn);
$userId = (int) $_SESSION['user_id'];
$csrfToken = csrf_token();
$canAct = has_role('security_personnel');
$self = APP_BASE_URL . '/pages/gate-security.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
    http_response_code(400);
    exit('Invalid form token. Refresh the page and try again.');
  }
  $action = $_POST['action'] ?? '';
  $passId = (int) filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT);
  $redirect = $self;
  if (!$canAct) {
    set_flash('Only Security Personnel can verify gate passes.', 'danger');
  } elseif (in_array($action, ['exit', 'return'], true)) {
    $statement = $conn->prepare('SELECT token FROM tbl_gate_passes WHERE id = ?');
    $statement->bind_param('i', $passId);
    $statement->execute();
    $row = $statement->get_result()->fetch_assoc();
    $pass = $row ? gate_pass_find($conn, 'token', $row['token']) : null;
    if (!$pass) {
      set_flash('Gate pass not found.', 'danger');
    } else {
      $redirect .= '?token=' . $pass['token'];
      $now = date('Y-m-d H:i:s');
      $link = 'pages/gate-pass.php?id=' . (int) $pass['requisition_id'];
      if ($action === 'exit') {
        if ($pass['borrow_until'] && $now > $pass['borrow_until']) {
          set_flash('This pass has expired. The approved period has ended.', 'danger');
        } elseif ($pass['borrow_from'] && date('Y-m-d') < date('Y-m-d', strtotime($pass['borrow_from']))) {
          set_flash('This pass is not valid yet. Date of use is ' . date('M j, Y', strtotime($pass['borrow_from'])) . '.', 'danger');
        } else {
          $statement = $conn->prepare("UPDATE tbl_gate_passes SET status = 'Out', out_by = ?, out_at = ? WHERE id = ? AND status = 'Issued'");
          $statement->bind_param('isi', $userId, $now, $passId);
          $statement->execute();
          if ($statement->affected_rows === 1) {
            set_flash('Exit verified. ' . $pass['pass_number'] . ' is now off campus.');
            $msg = $pass['pass_number'] . ' (' . $pass['req_number'] . ') left campus for ' . $pass['destination'] . '.';
            notify_user($conn, (int) $pass['requester_id'], 'Equipment left campus', $msg, $link, 'bi-box-arrow-up-right');
            notify_role($conn, 'property_custodian', 'Equipment left campus', $msg, $link, 'bi-box-arrow-up-right', $userId);
          } else {
            set_flash('This pass was already processed.', 'warning');
          }
        }
      } else {
        $statement = $conn->prepare("UPDATE tbl_gate_passes SET status = 'Returned', in_by = ?, in_at = ? WHERE id = ? AND status = 'Out'");
        $statement->bind_param('isi', $userId, $now, $passId);
        $statement->execute();
        if ($statement->affected_rows === 1) {
          set_flash('Return recorded for ' . $pass['pass_number'] . '.');
          $msg = $pass['pass_number'] . ' (' . $pass['req_number'] . ') is back on campus.';
          notify_user($conn, (int) $pass['requester_id'], 'Equipment returned to campus', $msg, $link, 'bi-box-arrow-in-down-left');
          notify_role($conn, 'property_custodian', 'Equipment returned to campus', $msg, $link, 'bi-box-arrow-in-down-left', $userId);
        } else {
          set_flash('Only passes that are off campus can be marked returned.', 'warning');
        }
      }
    }
  }
  header('Location: ' . $redirect);
  exit();
}

$flash = take_flash();
$token = preg_replace('/[^a-f0-9]/i', '', (string) ($_GET['token'] ?? ''));
$number = trim((string) ($_GET['pass'] ?? ''));
$pass = null;
if (strlen($token) === 64) {
  $pass = gate_pass_find($conn, 'token', strtolower($token));
} elseif ($number !== '') {
  $pass = gate_pass_find($conn, 'pass_number', strtoupper($number));
}
$lookupFailed = ($token !== '' || $number !== '') && !$pass;
$items = $pass ? gate_pass_items($conn, (int) $pass['requisition_id']) : [];
$fmt = static fn($v) => $v ? date('M j, Y g:i A', strtotime((string) $v)) : '—';

$log = $conn->query("SELECT g.id, g.pass_number, g.token, g.destination, g.status, g.issued_at, g.out_at, g.in_at, r.req_number, u.full_name AS requester
  FROM tbl_gate_passes g INNER JOIN tbl_requisitions r ON r.id = g.requisition_id INNER JOIN tbl_users u ON u.id = r.requester_id
  ORDER BY FIELD(g.status, 'Out', 'Issued', 'Returned'), g.issued_at DESC LIMIT 100")->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta content="width=device-width, initial-scale=1.0" name="viewport">
  <base href="<?= h(APP_BASE_URL) ?>/">
  <title>Gate Pass - PMQTS</title>
  <link href="assets/img/favicon.png" rel="icon">
  <link href="https://fonts.googleapis.com/css?family=Open+Sans:300,400,600,700|Nunito:300,400,600,700|Poppins:300,400,500,600,700" rel="stylesheet">
  <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
  <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
  <link href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>" rel="stylesheet">
  <link href="assets/css/responsive.css" rel="stylesheet">
  <script src="assets/js/responsive.js" defer></script>
  <style>
    .scanner-box { width: 100%; min-height: 360px; background: #2e3135; border-radius: 12px; position: relative; overflow: hidden; }
    #gpReader { width: 100%; height: 100%; }
    #gpReader__dashboard { display: none !important; }
    #gpReader video { width: 100% !important; height: 100% !important; object-fit: cover; }
    .camera-overlay { position: absolute; inset: 0; background: rgba(0, 0, 0, .25); z-index: 2; pointer-events: none; }
    .qr-frame { position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); width: 220px; height: 220px; z-index: 5; pointer-events: none; }
    .frame-corner { position: absolute; width: 40px; height: 40px; border-color: #fff; border-style: solid; }
    .frame-top-left { top: 0; left: 0; border-width: 4px 0 0 4px; }
    .frame-top-right { top: 0; right: 0; border-width: 4px 4px 0 0; }
    .frame-bottom-left { bottom: 0; left: 0; border-width: 0 0 4px 4px; }
    .frame-bottom-right { bottom: 0; right: 0; border-width: 0 4px 4px 0; }
    .upload-area { min-height: 150px; border: 2px dashed #cfd6df; background: #fafbfc; border-radius: 10px; display: flex; flex-direction: column; align-items: center; justify-content: center; cursor: pointer; text-align: center; transition: .2s; }
    .upload-area:hover, .upload-area.is-over { background: #f1f5f9; border-color: #0d6efd; }
    .gp-label { color: #6c7a8c; font-size: .72rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; }
  </style>
</head>
<body>
<?php include __DIR__ . '/../includes/header.php'; include __DIR__ . '/../includes/navbar.php'; ?>
<main id="main" class="main">
<div class="container-fluid">
  <div class="pagetitle">
    <h1>Gate Pass</h1>
    <nav><ol class="breadcrumb"><li class="breadcrumb-item"><a href="pages/dashboard.php">Home</a></li><li class="breadcrumb-item active">Gate Pass</li></ol></nav>
  </div>

  <?php if ($flash): ?>
    <div class="alert alert-<?= h($flash['type']) ?> alert-dismissible fade show" role="alert">
      <?= h($flash['message']) ?>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
  <?php endif; ?>

  <section class="section">
    <div class="row g-3">
      <div class="col-lg-5">
        <?php if (!$pass): ?>
        <div class="card p-2">
          <div class="scanner-box">
            <div id="gpReader"></div>
            <div class="camera-overlay"></div>
            <div id="gpStartPrompt" class="position-absolute top-0 start-0 w-100 h-100 d-flex flex-column align-items-center justify-content-center text-center text-white p-3" style="z-index:6;background:#2e3135">
              <i class="bi bi-camera-video display-5 mb-2"></i>
              <div class="fw-semibold mb-1">Scan a gate pass</div>
              <div class="small opacity-75 mb-3">Allow camera access when your browser asks.</div>
              <button type="button" class="btn btn-primary" id="gpStartBtn"><i class="bi bi-qr-code-scan me-1"></i>Start camera</button>
            </div>
            <div class="qr-frame">
              <div class="frame-corner frame-top-left"></div>
              <div class="frame-corner frame-top-right"></div>
              <div class="frame-corner frame-bottom-left"></div>
              <div class="frame-corner frame-bottom-right"></div>
            </div>
          </div>
          <div class="px-2 pt-2">
            <div class="small text-danger d-none" id="gpScanError"></div>
          </div>
        </div>
        <?php else: ?>
        <div class="card"><div class="card-body pt-3"><a class="btn btn-primary w-100" href="pages/gate-security.php"><i class="bi bi-qr-code-scan me-1"></i>Scan another pass</a><div class="small text-danger mt-2 d-none" id="gpScanError"></div></div></div>
        <?php endif; ?>
        <div class="card mt-3">
          <div class="card-body pt-3">
            <h5 class="card-title">Upload QR image or PDF</h5>
            <label for="gpUploadInput" id="gpDrop" class="upload-area p-3 w-100">
              <i class="bi bi-cloud-arrow-up text-primary display-5 mb-1"></i>
              <div class="fw-bold text-dark">Click to upload</div>
              <div class="small text-muted">or drag and drop · JPG, PNG, PDF</div>
            </label>
            <input type="file" id="gpUploadInput" accept="image/*,application/pdf,.pdf" hidden>
            <div id="gpFileReader" style="position:absolute;left:-9999px;top:0;width:300px"></div>
          </div>
        </div>
        <div class="card mt-3">
          <div class="card-body pt-3">
            <h5 class="card-title">Pass number</h5>
            <form method="get" class="input-group">
              <input class="form-control" name="pass" value="<?= h($number) ?>" placeholder="GP-20261202-ABC123" autocomplete="off">
              <button class="btn btn-primary"><i class="bi bi-search"></i></button>
            </form>
          </div>
        </div>
      </div>

      <div class="col-lg-7">
        <div class="card">
          <div class="card-body pt-3">
            <?php if ($pass): ?>
              <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                <div>
                  <h5 class="card-title p-0 mb-1"><?= h($pass['pass_number']) ?></h5>
                  <div class="small text-muted"><?= h($pass['req_number']) ?></div>
                </div>
                <span class="badge <?= h(gate_pass_badge($pass['status'])) ?>"><?= h(gate_pass_status_text($pass['status'])) ?></span>
              </div>
              <div class="row g-3 mb-3">
                <div class="col-sm-6"><div class="gp-label">Destination</div><div class="fw-semibold"><?= h($pass['destination']) ?></div></div>
                <div class="col-sm-6"><div class="gp-label">Requested by</div><div class="fw-semibold"><?= h($pass['requester']) ?></div></div>
                <div class="col-12"><div class="gp-label">Date of use</div><div class="fw-semibold"><?= $pass['borrow_until'] ? ($pass['borrow_from'] ? h($fmt($pass['borrow_from'])) . ' to ' : 'Until ') . h($fmt($pass['borrow_until'])) : '—' ?></div></div>
                <div class="col-sm-6"><div class="gp-label">Released by</div><div><?= h($pass['issuer'] ?: '—') ?> · <?= h($fmt($pass['issued_at'])) ?></div></div>
                <?php if ($pass['out_at']): ?><div class="col-sm-6"><div class="gp-label">Exit</div><div><?= h($pass['out_name'] ?: '—') ?> · <?= h($fmt($pass['out_at'])) ?></div></div><?php endif; ?>
                <?php if ($pass['in_at']): ?><div class="col-sm-6"><div class="gp-label">Return</div><div><?= h($pass['in_name'] ?: '—') ?> · <?= h($fmt($pass['in_at'])) ?></div></div><?php endif; ?>
              </div>
              <div class="table-responsive mb-3">
                <table class="table table-sm align-middle mb-0">
                  <thead class="table-light"><tr><th>Item</th><th>Asset tags</th><th class="text-end">Qty</th></tr></thead>
                  <tbody>
                    <?php foreach ($items as $item): ?>
                      <tr><td><?= h($item['item_name']) ?></td><td class="font-monospace small"><?= h($item['tags'] ?: '—') ?></td><td class="text-end"><?= (int) $item['quantity'] ?></td></tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
              <?php if ($canAct && in_array($pass['status'], ['Issued', 'Out'], true)): ?>
                <form method="post">
                  <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                  <input type="hidden" name="id" value="<?= (int) $pass['id'] ?>">
                  <?php if ($pass['status'] === 'Issued'): ?>
                    <button class="btn btn-primary w-100" name="action" value="exit"><i class="bi bi-box-arrow-up-right me-1"></i>Verify exit</button>
                  <?php else: ?>
                    <button class="btn btn-success w-100" name="action" value="return"><i class="bi bi-box-arrow-in-down-left me-1"></i>Record return</button>
                  <?php endif; ?>
                </form>
              <?php endif; ?>
            <?php elseif ($lookupFailed): ?>
              <div class="text-center text-muted py-4"><i class="bi bi-x-circle display-6 d-block mb-2 text-danger"></i>No gate pass found.</div>
            <?php else: ?>
              <div class="text-center text-muted py-4"><i class="bi bi-qr-code-scan display-6 d-block mb-2"></i>Scan or enter a pass number.</div>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>

    <div class="card mt-3">
      <div class="card-body pt-3">
        <h5 class="card-title">Pass log</h5>
        <div class="table-responsive">
          <table class="table table-hover align-middle" data-paginate>
            <thead><tr><th>Pass</th><th>Requester</th><th>Destination</th><th>Out</th><th>Returned</th><th>Status</th></tr></thead>
            <tbody>
              <?php foreach ($log as $row): ?>
                <tr>
                  <td><a href="pages/gate-security.php?token=<?= h($row['token']) ?>" class="fw-semibold"><?= h($row['pass_number']) ?></a><div class="small text-muted"><?= h($row['req_number']) ?></div></td>
                  <td><?= h($row['requester']) ?></td>
                  <td><?= h($row['destination']) ?></td>
                  <td class="small"><?= h($fmt($row['out_at'])) ?></td>
                  <td class="small"><?= h($fmt($row['in_at'])) ?></td>
                  <td><span class="badge <?= h(gate_pass_badge($row['status'])) ?>"><?= h(gate_pass_status_text($row['status'])) ?></span></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$log): ?><tr><td colspan="6" class="text-center text-muted py-4">No gate passes yet.</td></tr><?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </section>
</div>
</main>
<script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
<script src="assets/js/main.js"></script>
<script src="assets/js/table-pagination.js"></script>
<script src="assets/vendor/qr/html5-qrcode.min.js"></script>
<script src="assets/vendor/qr/jsQR.min.js"></script>
<script>
  (() => {
    const err = document.getElementById('gpScanError');
    const camera = document.getElementById('gpReader');
    let scanner = null;
    let handled = false;
    const extract = (text) => {
      const hex = /[a-f0-9]{64}/i.exec(text);
      return hex ? hex[0].toLowerCase() : null;
    };
    const showError = (message) => { err.textContent = message; err.classList.remove('d-none'); };
    const go = (token) => { handled = true; window.location.href = 'pages/gate-security.php?token=' + token; };
    const stop = () => (scanner && scanner.isScanning) ? scanner.stop().catch(() => {}) : Promise.resolve();
    const startCamera = () => {
      err.classList.add('d-none');
      document.getElementById('gpStartPrompt').classList.add('d-none');
      scanner = new Html5Qrcode('gpReader');
      scanner.start({ facingMode: 'environment' }, { fps: 10, qrbox: { width: 220, height: 220 } }, (text) => {
        if (handled) return;
        const token = extract(text);
        if (token) { stop().then(() => go(token)); } else { showError('This is not a gate pass QR code.'); }
      }, () => {}).catch(() => {
        document.getElementById('gpStartPrompt').classList.remove('d-none');
        showError(window.isSecureContext ? 'Camera unavailable. Allow camera access, or upload the pass.' : 'The camera only works over HTTPS or localhost. Upload the pass instead.');
      });
    };
    if (camera && typeof Html5Qrcode !== 'undefined') {
      document.getElementById('gpStartBtn').addEventListener('click', startCamera);
    }
    const upload = document.getElementById('gpUploadInput');
    const drop = document.getElementById('gpDrop');
    const loadScript = (src) => new Promise((ok, fail) => { const s = document.createElement('script'); s.src = src; s.onload = ok; s.onerror = fail; document.head.appendChild(s); });
    const pdfPages = async function* (file) {
      if (!window.pdfjsLib) await loadScript('assets/vendor/qr/pdf.min.js');
      pdfjsLib.GlobalWorkerOptions.workerSrc = 'assets/vendor/qr/pdf.worker.min.js';
      const pdf = await pdfjsLib.getDocument({ data: await file.arrayBuffer() }).promise;
      for (let n = 1; n <= Math.min(pdf.numPages, 5); n++) {
        const page = await pdf.getPage(n);
        const viewport = page.getViewport({ scale: 3 });
        const canvas = document.createElement('canvas');
        canvas.width = viewport.width;
        canvas.height = viewport.height;
        await page.render({ canvasContext: canvas.getContext('2d'), viewport }).promise;
        const blob = await new Promise((res) => canvas.toBlob(res, 'image/png'));
        yield new File([blob], 'page' + n + '.png', { type: 'image/png' });
      }
    };
    const toCanvas = async (file) => {
      const bitmap = await createImageBitmap(file);
      const canvas = document.createElement('canvas');
      canvas.width = bitmap.width;
      canvas.height = bitmap.height;
      canvas.getContext('2d').drawImage(bitmap, 0, 0);
      return canvas;
    };
    // Tries the image at several sizes, with a white margin, since QR codes are easily lost in large pages.
    const decodeCanvas = (source) => {
      for (const scale of [1, 0.6, 0.4, 0.25, 1.6]) {
        const longest = Math.max(source.width, source.height) * scale;
        const factor = Math.min(scale, 2400 / Math.max(source.width, source.height));
        if (longest < 80) continue;
        const pad = Math.round(Math.max(source.width, source.height) * factor * 0.08);
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(source.width * factor) + pad * 2;
        canvas.height = Math.round(source.height * factor) + pad * 2;
        const ctx = canvas.getContext('2d', { willReadFrequently: true });
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.drawImage(source, pad, pad, canvas.width - pad * 2, canvas.height - pad * 2);
        const data = ctx.getImageData(0, 0, canvas.width, canvas.height);
        const code = jsQR(data.data, data.width, data.height, { inversionAttempts: 'attemptBoth' });
        const token = code && extract(code.data);
        if (token) return token;
      }
      return null;
    };
    // Same approach as the QR Scanner page (html5-qrcode scanFile), with jsQR as a fallback for PDFs and large images.
    const readFile = async (file) => {
      err.classList.add('d-none');
      drop.classList.add('opacity-50');
      try {
        await stop();
        const fileScanner = new Html5Qrcode('gpFileReader');
        const isPdf = file.type === 'application/pdf' || /\.pdf$/i.test(file.name);
        for await (const image of (isPdf ? pdfPages(file) : [file])) {
          let token = null;
          try { token = extract(await fileScanner.scanFile(image, true)); } catch (e) { /* fall back */ }
          if (!token) { try { token = decodeCanvas(await toCanvas(image)); } catch (e) { /* next page */ } }
          if (token) { go(token); return; }
        }
        showError('No gate pass QR code found in that file.');
      } catch (e) {
        showError('Could not read that file. Enter the pass number instead.');
      }
      drop.classList.remove('opacity-50');
    };
    drop.addEventListener('dragover', (e) => { e.preventDefault(); drop.classList.add('is-over'); });
    drop.addEventListener('dragleave', () => drop.classList.remove('is-over'));
    drop.addEventListener('drop', (e) => {
      e.preventDefault();
      drop.classList.remove('is-over');
      if (e.dataTransfer.files[0]) readFile(e.dataTransfer.files[0]);
    });
    upload.addEventListener('change', () => {
      const file = upload.files[0];
      upload.value = '';
      if (file) readFile(file);
    });
  })();
</script>
</body>
</html>
