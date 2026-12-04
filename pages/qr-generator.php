<?php
require_once __DIR__ . '/../config/app.php';
require_login();
require_access('inventory');
require_once __DIR__ . '/../config/db.php';

$assetRows = $conn->query("SELECT id, asset_tag, qr_token, asset_name, category, location, status FROM tbl_inventory WHERE status <> 'Retired' ORDER BY asset_name, asset_tag")->fetch_all(MYSQLI_ASSOC);
foreach ($assetRows as &$asset) {
  if (empty($asset['qr_token'])) {
    $asset['qr_token'] = bin2hex(random_bytes(32));
    $tokenUpdate = $conn->prepare('UPDATE tbl_inventory SET qr_token = ? WHERE id = ? AND qr_token IS NULL');
    $tokenUpdate->bind_param('si', $asset['qr_token'], $asset['id']);
    $tokenUpdate->execute();
  }
}
unset($asset);
$categories = array_values(array_unique(array_column($assetRows, 'category')));
$selectedId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta content="width=device-width, initial-scale=1.0" name="viewport">
  <base href="<?= h(APP_BASE_URL) ?>/">
  <title>QR Labels - PMQTS</title>
  <link href="assets/img/favicon.png" rel="icon">
  <link href="https://fonts.googleapis.com" rel="preconnect">
  <link href="https://fonts.googleapis.com/css?family=Open+Sans:300,400,600,700|Nunito:300,400,600,700|Poppins:300,400,600,700" rel="stylesheet">
  <link href="assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
  <link href="assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
  <link href="assets/css/style.css" rel="stylesheet">
  <link href="assets/css/responsive.css" rel="stylesheet">
  <style>
    .qr-stat { display: flex; align-items: center; gap: .75rem; min-height: 76px; padding: .75rem 1rem; border: 1px solid #e3e6ea; border-radius: .5rem; background: #fff; }
    .qr-stat > i { width: 40px; height: 40px; flex: 0 0 40px; display: grid; place-items: center; border-radius: 50%; background: #eaf2ff; color: #4154f1; font-size: 1.15rem; }
    .qr-stat-num { color: #012970; font-size: 1.35rem; font-weight: 700; line-height: 1.1; }
    .qr-stat-cap { color: #6c757d; font-size: .75rem; }
    .qr-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; margin-bottom: 1rem; }
    .qr-toolbar .grow { flex: 1 1 240px; max-width: 360px; }
    .qr-toolbar-end { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; margin-left: auto; }
    .qr-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: .85rem; }
    .qr-card { position: relative; display: flex; flex-direction: column; align-items: center; gap: .2rem; padding: .9rem .8rem .8rem; border: 1px solid #e3e6ea; border-radius: .8rem; background: #fff; text-align: center; cursor: pointer; transition: border-color .15s, box-shadow .15s; }
    .qr-card:hover { border-color: #b9c9f5; box-shadow: 0 2px 8px rgba(65,84,241,.12); }
    .qr-card.is-selected { border-color: #4154f1; box-shadow: 0 0 0 2px rgba(65,84,241,.25); }
    .qr-card[hidden] { display: none; }
    .qr-check { position: absolute; top: .55rem; left: .55rem; width: 24px; height: 24px; margin: 0; cursor: pointer; }
    .qr-check input { position: absolute; inset: 0; opacity: 0; cursor: pointer; }
    .qr-check span { display: grid; place-items: center; width: 100%; height: 100%; border: 2px solid #b9c9f5; border-radius: .4rem; background: #fff; color: transparent; font-size: .9rem; transition: all .15s; }
    .qr-check input:checked + span { border-color: #4154f1; background: #4154f1; color: #fff; }
    .qr-check input:focus-visible + span { box-shadow: 0 0 0 .2rem rgba(65,84,241,.25); }
    .qr-cat-icon { position: absolute; top: .55rem; right: .55rem; width: 36px; height: 36px; display: grid; place-items: center; border-radius: 50%; background: #4154f1; color: #fff; font-size: 1.15rem; box-shadow: 0 2px 6px rgba(0,0,0,.18); }
    .qr-cat-icon.cat-furniture { background: #b45309; }
    .qr-cat-icon.cat-fixtures { background: #d97706; }
    .qr-cat-icon.cat-equipment { background: #0d6efd; }
    .qr-thumb { width: 130px; height: 130px; display: grid; place-items: center; border: 1px solid #eef0f3; border-radius: .6rem; background: #f8fafc; color: #adb5bd; }
    .qr-thumb img { width: 100%; height: 100%; padding: 6px; border-radius: .6rem; }
    .qr-card-name { width: 100%; margin-top: .4rem; overflow: hidden; color: #012970; font-weight: 600; line-height: 1.25; text-overflow: ellipsis; white-space: nowrap; }
    .qr-card-tag { padding: .05rem .5rem; border-radius: 999px; background: #eaf2ff; color: #4154f1; font-family: monospace; font-size: .72rem; font-weight: 600; }
    .qr-card-meta { width: 100%; overflow: hidden; color: #6c757d; font-size: .75rem; text-overflow: ellipsis; white-space: nowrap; }
    .qr-card-tools { display: flex; gap: .25rem; margin-top: .4rem; }
    .qr-tool { width: 30px; height: 30px; display: grid; place-items: center; padding: 0; border: 0; border-radius: .5rem; background: transparent; color: #5b6b7f; }
    .qr-tool:hover { background: #eef2f7; color: #012970; }
    .qr-empty { padding: 2.5rem 1rem; border: 1px dashed #d5dae3; border-radius: .8rem; color: #adb5bd; text-align: center; }
    .qr-bar { position: sticky; bottom: 1rem; z-index: 5; display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: .5rem .75rem; margin-top: 1rem; padding: .6rem 1rem; border: 1px solid #e3e6ea; border-radius: 999px; background: #fff; box-shadow: 0 8px 28px rgba(1,41,112,.15); }
    .qr-bar-count { color: #012970; font-weight: 700; white-space: nowrap; }
    .qr-link { padding: 0; border: 0; background: none; color: #4154f1; font-size: .85rem; font-weight: 600; }
    .qr-link:hover { text-decoration: underline; }
    .qr-head-icon { width: 44px; height: 44px; flex: 0 0 44px; display: grid; place-items: center; border-radius: 50%; background: #eaf2ff; color: #4154f1; font-size: 1.25rem; }
    .qr-sticker { display: flex; flex-direction: column; align-items: center; gap: .25rem; padding: .75rem; border: 1.5px dashed #b9c9f5; border-radius: .9rem; background: #fff; text-align: center; break-inside: avoid; }
    .qr-sticker-brand { color: #4154f1; font-size: .6rem; font-weight: 700; letter-spacing: .14em; }
    .qr-sticker img { display: block; width: 100%; height: auto; }
    .qr-sticker-name { width: 100%; overflow: hidden; color: #012970; font-size: .85rem; font-weight: 700; line-height: 1.2; text-overflow: ellipsis; white-space: nowrap; }
    .qr-sticker-tag { color: #4154f1; font-family: monospace; font-size: .75rem; font-weight: 700; }
    .qr-sticker-meta { width: 100%; overflow: hidden; color: #6c757d; font-size: .65rem; text-overflow: ellipsis; white-space: nowrap; }
    .qr-sheet { display: grid; grid-template-columns: repeat(auto-fill, var(--sticker-w, 50mm)); gap: 4mm; justify-content: start; }
    .qr-sheet .qr-sticker { width: var(--sticker-w, 50mm); }
    .qr-single { width: 240px; margin: 0 auto; }
    .qr-options { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem 1.25rem; padding: .7rem .85rem; border: 1px solid #e3e6ea; border-radius: .7rem; background: #f6f9ff; }
    .qr-preview { max-height: 46vh; margin-top: 1rem; padding: .25rem; overflow: auto; }
    #printRoot { display: none; }
    @media print {
      @page { margin: 10mm; }
      body.is-printing > *:not(#printRoot) { display: none !important; }
      body.is-printing #printRoot { display: block !important; }
      body.is-printing .qr-sticker { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    }
    @media (max-width: 575.98px) {
      .qr-stat { min-height: 90px; flex-direction: column; justify-content: center; gap: .25rem; padding: .5rem .2rem; text-align: center; }
      .qr-bar { border-radius: 1rem; }
    }
  </style>
</head>
<body>
<?php include __DIR__ . '/../includes/header.php'; include __DIR__ . '/../includes/navbar.php'; ?>
<main id="main" class="main">
  <div class="pagetitle">
    <h1>QR Labels</h1>
    <nav><ol class="breadcrumb"><li class="breadcrumb-item"><a href="pages/dashboard.php">Home</a></li><li class="breadcrumb-item active">QR Labels</li></ol></nav>
  </div>

  <section class="section">
    <?php if (!$assetRows): ?>
      <div class="card"><div class="card-body text-center py-5">
        <i class="bi bi-box-seam display-4 text-muted"></i>
        <h2 class="h5 mt-3">No assets available</h2>
        <p class="text-muted">Add assets to inventory before generating QR labels.</p>
        <a class="btn btn-primary" href="pages/inventory.php">Open Inventory</a>
      </div></div>
    <?php else: ?>
      <div class="row g-3 mb-3">
        <div class="col-4"><div class="qr-stat"><i class="bi bi-qr-code"></i><div><div class="qr-stat-num"><?= count($assetRows) ?></div><div class="qr-stat-cap">Labels</div></div></div></div>
        <div class="col-4"><div class="qr-stat"><i class="bi bi-tags"></i><div><div class="qr-stat-num"><?= count($categories) ?></div><div class="qr-stat-cap">Categories</div></div></div></div>
        <div class="col-4"><div class="qr-stat"><i class="bi bi-check2-square"></i><div><div class="qr-stat-num" id="statSelected">0</div><div class="qr-stat-cap">Selected</div></div></div></div>
      </div>

      <div class="qr-toolbar">
        <div class="input-group grow">
          <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
          <input type="search" id="qrSearch" class="form-control" placeholder="Search assets…" aria-label="Search assets">
        </div>
        <select id="qrCategory" class="form-select" style="width:auto" aria-label="Filter by category">
          <option value="">All categories</option>
          <?php foreach ($categories as $cat): ?><option value="<?= h(strtolower($cat)) ?>"><?= h($cat) ?></option><?php endforeach; ?>
        </select>
        <div class="qr-toolbar-end">
          <button type="button" class="btn btn-outline-primary" id="qrPrintAll"><i class="bi bi-file-earmark-pdf me-1"></i> Print all</button>
        </div>
      </div>

      <div class="qr-grid" id="qrGrid">
        <?php foreach ($assetRows as $asset): ?>
          <?php $search = strtolower($asset['asset_name'] . ' ' . $asset['asset_tag'] . ' ' . $asset['location'] . ' ' . $asset['category']); ?>
          <div class="qr-card<?= $selectedId === (int) $asset['id'] ? ' is-selected' : '' ?>" data-search="<?= h($search) ?>" data-cat="<?= h(strtolower($asset['category'])) ?>" data-token="<?= h($asset['qr_token']) ?>" data-tag="<?= h($asset['asset_tag']) ?>" data-name="<?= h($asset['asset_name']) ?>" data-location="<?= h($asset['location']) ?>" data-status="<?= h($asset['status']) ?>">
            <label class="qr-check" title="Select"><input type="checkbox" class="qr-pick" aria-label="Select <?= h($asset['asset_name']) ?>" <?= $selectedId === (int) $asset['id'] ? 'checked' : '' ?>><span><i class="bi bi-check-lg"></i></span></label>
            <?php $catKey = strtolower($asset['category']); $catIcon = ['furniture' => 'bi-bookshelf', 'fixtures' => 'bi-lightbulb', 'equipment' => 'bi-tools'][$catKey] ?? 'bi-box-seam'; ?>
            <span class="qr-cat-icon cat-<?= h($catKey) ?>" title="<?= h($asset['category']) ?>"><i class="bi <?= $catIcon ?>"></i></span>
            <div class="qr-thumb"><i class="bi bi-qr-code fs-2"></i></div>
            <div class="qr-card-name" title="<?= h($asset['asset_name']) ?>"><?= h($asset['asset_name']) ?></div>
            <span class="qr-card-tag"><?= h($asset['asset_tag']) ?></span>
            <div class="qr-card-meta" title="<?= h($asset['location']) ?>"><?= h($asset['location']) ?></div>
            <div class="qr-card-tools">
              <button type="button" class="qr-tool qr-view" title="View label" aria-label="View label for <?= h($asset['asset_name']) ?>"><i class="bi bi-arrows-fullscreen"></i></button>
              <button type="button" class="qr-tool qr-download" title="Download QR" aria-label="Download QR for <?= h($asset['asset_name']) ?>"><i class="bi bi-download"></i></button>
              <a class="qr-tool qr-open" title="Open asset" aria-label="Open <?= h($asset['asset_name']) ?>" href="pages/asset.php?token=<?= h(rawurlencode($asset['qr_token'])) ?>" target="_blank"><i class="bi bi-box-arrow-up-right"></i></a>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="qr-empty" id="qrNoMatch" hidden><i class="bi bi-search d-block fs-2 mb-2"></i>No assets match your search.</div>

      <div class="qr-bar" id="qrBar">
        <span class="qr-bar-count"><span id="barCount">0</span> selected</span>
        <button type="button" class="qr-link" id="qrSelectAll">Select all shown</button>
        <button type="button" class="qr-link" id="qrClear">Clear</button>
        <button type="button" class="btn btn-primary btn-sm rounded-pill" id="qrPrintSelected" disabled><i class="bi bi-file-earmark-pdf me-1"></i> Print selected</button>
      </div>
    <?php endif; ?>
  </section>

  <div class="modal fade" id="labelModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content">
        <div class="modal-header border-0 pb-0">
          <div class="d-flex align-items-center gap-3"><div class="qr-head-icon"><i class="bi bi-qr-code"></i></div><div><h5 class="modal-title mb-0">QR label</h5><div class="small text-muted">Scan to open this asset</div></div></div>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body"><div class="qr-single" id="labelHolder"></div></div>
        <div class="modal-footer border-0 pt-0 justify-content-center">
          <button type="button" class="btn btn-primary" id="labelPrint"><i class="bi bi-printer me-1"></i> Print</button>
          <button type="button" class="btn btn-outline-primary" id="labelDownload"><i class="bi bi-download me-1"></i> Download</button>
        </div>
      </div>
    </div>
  </div>

  <div class="modal fade" id="sheetModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
      <div class="modal-content">
        <div class="modal-header border-0 pb-0">
          <div class="d-flex align-items-center gap-3"><div class="qr-head-icon"><i class="bi bi-file-earmark-pdf"></i></div><div><h5 class="modal-title mb-0">Printable QR stickers</h5><div class="small text-muted"><span id="sheetCount">0</span> sticker(s)</div></div></div>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body">
          <div class="qr-options">
            <div class="d-flex align-items-center gap-2"><label class="form-label mb-0 fw-semibold" for="sheetSize">Size</label>
              <select class="form-select form-select-sm" id="sheetSize" style="width:auto"><option value="35mm">Small</option><option value="50mm" selected>Medium</option><option value="65mm">Large</option></select></div>
            <div class="form-check mb-0"><input class="form-check-input" type="checkbox" id="sheetLocation" checked><label class="form-check-label" for="sheetLocation">Show location</label></div>
          </div>
          <div class="qr-preview"><div class="qr-sheet" id="sheetPreview"></div></div>
        </div>
        <div class="modal-footer border-0 pt-0">
          <span class="small text-muted me-auto"><i class="bi bi-info-circle me-1"></i>Choose “Save as PDF” in the print window.</span>
          <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Close</button>
          <button type="button" class="btn btn-primary" id="sheetPrint"><i class="bi bi-file-earmark-pdf me-1"></i> Print / Save PDF</button>
        </div>
      </div>
    </div>
  </div>

  <div id="printRoot"></div>
</main>
<script src="assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js" referrerpolicy="no-referrer"></script>
<script src="assets/js/main.js"></script>
<script>
(() => {
  const grid = document.getElementById('qrGrid');
  if (!grid) return;
  const root = document.getElementById('printRoot');
  document.body.appendChild(root);
  const cards = [...grid.querySelectorAll('.qr-card')];
  const cache = new Map();

  const assetUrl = (token) => {
    const url = new URL('pages/asset.php', document.baseURI);
    url.searchParams.set('token', token);
    return url.toString();
  };
  // Draws the QR off-screen and keeps it as a PNG so it prints reliably.
  const qrImage = (token) => {
    if (cache.has(token)) return cache.get(token);
    if (typeof QRCode === 'undefined') return '';
    const holder = document.createElement('div');
    new QRCode(holder, { text: assetUrl(token), width: 360, height: 360, colorDark: '#102a43', colorLight: '#ffffff', correctLevel: QRCode.CorrectLevel.M });
    const canvas = holder.querySelector('canvas');
    const src = canvas ? canvas.toDataURL('image/png') : (holder.querySelector('img') || {}).src || '';
    cache.set(token, src);
    return src;
  };
  const data = (card) => ({ token: card.dataset.token, tag: card.dataset.tag, name: card.dataset.name, location: card.dataset.location });

  // Thumbnails are drawn as they scroll into view.
  const drawThumb = (card) => {
    const src = qrImage(card.dataset.token);
    const thumb = card.querySelector('.qr-thumb');
    if (!src) { thumb.title = 'QR library could not be loaded.'; return; }
    const img = document.createElement('img');
    img.alt = 'QR code for ' + card.dataset.tag;
    img.src = src;
    thumb.replaceChildren(img);
  };
  if ('IntersectionObserver' in window) {
    const observer = new IntersectionObserver((entries) => {
      entries.forEach((entry) => {
        if (!entry.isIntersecting) return;
        observer.unobserve(entry.target);
        drawThumb(entry.target);
      });
    }, { rootMargin: '200px' });
    cards.forEach((card) => observer.observe(card));
  } else {
    cards.forEach(drawThumb);
  }

  const sticker = ({ token, tag, name, location }, showLocation) => {
    const node = document.createElement('div');
    node.className = 'qr-sticker';
    const add = (className, text) => { const part = document.createElement('div'); part.className = className; part.textContent = text; node.appendChild(part); return part; };
    add('qr-sticker-brand', 'PMQTS');
    const img = document.createElement('img');
    img.alt = 'QR code for ' + tag;
    img.src = qrImage(token);
    node.appendChild(img);
    add('qr-sticker-name', name).title = name;
    add('qr-sticker-tag', tag);
    if (showLocation && location) add('qr-sticker-meta', location);
    return node;
  };

  const printNode = (node) => {
    root.replaceChildren(node);
    document.body.classList.add('is-printing');
    const cleanup = () => { document.body.classList.remove('is-printing'); root.replaceChildren(); window.removeEventListener('afterprint', cleanup); };
    window.addEventListener('afterprint', cleanup);
    const loaded = [...root.querySelectorAll('img')].map((img) => (img.complete ? Promise.resolve() : new Promise((done) => { img.onload = img.onerror = done; })));
    Promise.all(loaded).then(() => window.print());
  };

  // Selection
  const picked = () => cards.filter((card) => card.querySelector('.qr-pick').checked);
  const shown = () => cards.filter((card) => !card.hidden);
  const refresh = () => {
    const chosen = picked();
    cards.forEach((card) => card.classList.toggle('is-selected', card.querySelector('.qr-pick').checked));
    document.getElementById('barCount').textContent = chosen.length;
    document.getElementById('statSelected').textContent = chosen.length;
    document.getElementById('qrPrintSelected').disabled = chosen.length === 0;
  };
  grid.addEventListener('change', (event) => { if (event.target.classList.contains('qr-pick')) refresh(); });
  grid.addEventListener('click', (event) => {
    if (event.target.closest('.qr-check, .qr-tool')) return;
    const card = event.target.closest('.qr-card');
    if (!card) return;
    const box = card.querySelector('.qr-pick');
    box.checked = !box.checked;
    refresh();
  });
  document.getElementById('qrSelectAll').addEventListener('click', () => { shown().forEach((card) => { card.querySelector('.qr-pick').checked = true; }); refresh(); });
  document.getElementById('qrClear').addEventListener('click', () => { cards.forEach((card) => { card.querySelector('.qr-pick').checked = false; }); refresh(); });

  // Search and filter
  const search = document.getElementById('qrSearch');
  const category = document.getElementById('qrCategory');
  const noMatch = document.getElementById('qrNoMatch');
  const apply = () => {
    const q = search.value.trim().toLowerCase();
    let count = 0;
    cards.forEach((card) => {
      const ok = card.dataset.search.includes(q) && (!category.value || card.dataset.cat === category.value);
      card.hidden = !ok;
      if (ok) count++;
    });
    noMatch.hidden = count > 0;
  };
  search.addEventListener('input', apply);
  category.addEventListener('change', apply);

  // Single label
  const labelModal = document.getElementById('labelModal');
  const holder = document.getElementById('labelHolder');
  let current = null;
  const download = (info) => {
    const src = qrImage(info.token);
    if (!src) return;
    const link = document.createElement('a');
    link.href = src;
    link.download = 'PMQTS-' + info.tag + '.png';
    link.click();
  };
  grid.addEventListener('click', (event) => {
    const view = event.target.closest('.qr-view');
    const save = event.target.closest('.qr-download');
    if (view) {
      current = data(view.closest('.qr-card'));
      holder.replaceChildren(sticker(current, true));
      bootstrap.Modal.getOrCreateInstance(labelModal).show();
    }
    if (save) download(data(save.closest('.qr-card')));
  });
  document.getElementById('labelPrint').addEventListener('click', () => {
    const copy = sticker(current, true);
    copy.style.width = '70mm';
    printNode(copy);
  });
  document.getElementById('labelDownload').addEventListener('click', () => current && download(current));

  // Sticker sheet (all or selected)
  const sheetModal = document.getElementById('sheetModal');
  const preview = document.getElementById('sheetPreview');
  let sheetCards = [];
  const buildSheet = () => {
    document.getElementById('sheetCount').textContent = sheetCards.length;
    preview.style.setProperty('--sticker-w', document.getElementById('sheetSize').value);
    const showLocation = document.getElementById('sheetLocation').checked;
    if (typeof QRCode === 'undefined') {
      preview.innerHTML = '<span class="text-danger small">QR library could not be loaded. Check your internet connection.</span>';
      return;
    }
    preview.replaceChildren(...sheetCards.map((card) => sticker(data(card), showLocation)));
  };
  const openSheet = (list) => {
    sheetCards = list;
    buildSheet();
    bootstrap.Modal.getOrCreateInstance(sheetModal).show();
  };
  document.getElementById('qrPrintAll').addEventListener('click', () => openSheet(cards));
  document.getElementById('qrPrintSelected').addEventListener('click', () => openSheet(picked()));
  document.getElementById('sheetSize').addEventListener('change', buildSheet);
  document.getElementById('sheetLocation').addEventListener('change', buildSheet);
  document.getElementById('sheetPrint').addEventListener('click', () => {
    const copy = preview.cloneNode(true);
    copy.removeAttribute('id');
    printNode(copy);
  });

  refresh();
})();
</script>
</body>
</html>
