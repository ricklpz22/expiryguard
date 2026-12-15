<?php
require __DIR__ . '/includes/db.php';
access('batches');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $f = $_POST;
    $uid = $_SESSION['uid'];
    if (isset($f['receive'])) {
        act('CALL expiryguard.sp_receive_batch(?,?,?,?,NULL)', [$f['product_id'], $f['qty'], $f['expiry'], $uid], 'Batch received');
    } elseif (isset($f['out'])) {
        act('CALL expiryguard.sp_record_stock_out(?,?,?,?)', [$f['out'], $f['type'], $f['qty'], $uid], 'Stock updated');
    } elseif (isset($f['update_expiry'])) {
        act('CALL expiryguard.sp_update_batch_expiry(?,?,?)', [$f['update_expiry'], $f['new_expiry'], $uid], 'Batch expiry updated');
    } elseif (isset($f['delete'])) {
        act('CALL expiryguard.sp_delete_batch(?, ?)', [$f['delete'], $uid], 'Batch deleted');
    }
    $params = array_filter(['product' => $_GET['product'] ?? '', 'days' => $_GET['days'] ?? ''], fn($v) => $v !== '');
    redirect('/batches.php' . ($params ? '?' . http_build_query($params) : ''));
}
$pid = ($_GET['product'] ?? '') !== '' ? (int) $_GET['product'] : null;
$days = ($_GET['days'] ?? '') !== '' ? (int) $_GET['days'] : null;
$page = max((int) ($_GET['page'] ?? 1), 1);
try {
    $total = (int) db('SELECT expiryguard.fn_fefo_count(?, ?) AS n', [$pid, $days])[0]['n'];
    $pages = max((int) ceil($total / PAGE_SIZE), 1);
    $page = min($page, $pages);
    $rows = db('SELECT * FROM expiryguard.fn_fefo_list(?, ?, ?, ?)', [$pid, $days, PAGE_SIZE, ($page - 1) * PAGE_SIZE]);
} catch (PDOException $e) {
    if ($e->getCode() !== '42883') throw $e;
    $all = db('SELECT * FROM expiryguard.fn_fefo_list(?, ?, 100)', [$pid, $days]);
    $total = count($all);
    $pages = max((int) ceil($total / PAGE_SIZE), 1);
    $page = min($page, $pages);
    $rows = array_slice($all, ($page - 1) * PAGE_SIZE, PAGE_SIZE);
}
$qs = http_build_query(array_filter(['product' => $pid, 'days' => $days], fn($v) => $v !== null));
$products = product_options();
require __DIR__ . '/includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h1 class="mb-0">Batches (FEFO)</h1>
  <?php if (can_edit()): ?>
    <button class="btn btn-green" type="button" data-bs-toggle="collapse" data-bs-target="#receiveForm" aria-expanded="false">+ Receive stock</button>
  <?php endif; ?>
</div>
<?php if (can_edit()): ?>
<div class="collapse mb-3" id="receiveForm">
  <form method="post" class="card card-body">
    <?= csrf_field() ?>
    <h2 class="mb-3">Receive stock</h2>
    <div class="row g-2 align-items-end">
      <div class="col-12 col-md-5">
        <label class="form-label small mb-1" for="batchProduct">Product</label>
        <select class="form-select" id="batchProduct" name="product_id"><?php foreach ($products as $p): ?><option value="<?= h($p['product_id']) ?>"><?= h($p['product_name']) ?></option><?php endforeach; ?></select>
      </div>
      <div class="col-6 col-md-2">
        <label class="form-label small mb-1" for="batchQty">Quantity</label>
        <input class="form-control" id="batchQty" name="qty" type="number" min="1" placeholder="100" required>
      </div>
      <div class="col-6 col-md-3">
        <label class="form-label small mb-1" for="batchExpiry">Expiry date</label>
        <input class="form-control" id="batchExpiry" name="expiry" type="date" required>
      </div>
      <div class="col-12 col-md-2">
        <button class="btn btn-green w-100" name="receive" value="1">Add batch</button>
      </div>
    </div>
  </form>
</div>
<?php endif; ?>
<form class="d-flex flex-wrap gap-2 align-items-center mb-2">
  <select class="form-select w-auto" name="product" data-autosubmit>
    <option value="">All products</option>
    <?php foreach ($products as $p): ?><option value="<?= h($p['product_id']) ?>" <?= $p['product_id'] == $pid ? 'selected' : '' ?>><?= h($p['product_name']) ?></option><?php endforeach; ?>
  </select>
  <label class="d-flex align-items-center gap-2">Expiring within <input class="form-control w-auto" style="max-width:5.5rem" name="days" type="number" min="0" value="<?= h($days) ?>" placeholder="all"> days</label>
  <button class="btn btn-green">Filter</button>
  <a href="/batches.php" class="btn btn-outline-secondary">Reset</a>
  <span class="small text-muted"><?= number_format($total) ?> batches</span>
</form>
<div class="d-flex flex-wrap gap-1 mb-3">
  <?php $pq = $pid !== null ? 'product=' . $pid . '&' : ''; ?>
  <?php foreach (['' => 'All', '0' => 'Expired', '3' => '&le; 3d', '7' => '&le; 7d', '30' => '&le; 30d'] as $dVal => $dLabel):
    $active = ($dVal === '' && $days === null) || ($dVal !== '' && $days === (int) $dVal);
    $href = '/batches.php' . ($dVal !== '' ? '?' . $pq . 'days=' . $dVal : ($pid !== null ? '?product=' . $pid : '')); ?>
    <a href="<?= $href ?>" class="btn btn-sm <?= $active ? 'btn-green' : 'btn-outline-secondary' ?>"><?= $dLabel ?></a>
  <?php endforeach; ?>
</div>
<div class="table-responsive bg-white border rounded mb-4"><table class="table table-hover align-middle mb-0">
  <thead><tr><th>#</th><th>Product</th><th>Qty</th><th>Expiry</th><th>Days left</th><th>Risk</th><?php if (can_edit()): ?><th>Record stock out</th><?php endif; ?><?php if (is_owner()): ?><th>Actions</th><?php endif; ?></tr></thead>
  <tbody>
  <?php foreach ($rows as $b): ?>
  <tr>
    <td><?= h($b['batch_id']) ?></td><td class="wrap"><?= h($b['product_name']) ?></td><td><?= h($b['qty_on_hand']) ?></td>
    <td><?= h($b['expiry_date']) ?></td><td><?= h($b['days_left']) ?></td>
    <td><span class="badge <?= badge($b['risk_level']) ?>"><?= h($b['risk_level']) ?> <?= h($b['risk_score']) ?></span></td>
    <?php if (can_edit()): ?>
    <td><form method="post" class="d-flex gap-2">
      <?= csrf_field() ?>
      <select class="form-select w-auto" name="type"><option>SOLD</option><option>MARKDOWN</option><option>DISPOSAL</option></select>
      <input class="form-control w-auto" style="max-width:6rem" name="qty" type="number" min="1" value="1"><button class="btn btn-green btn-sm" name="out" value="<?= h($b['batch_id']) ?>">Save</button>
    </form></td>
    <?php endif; ?>
    <?php if (is_owner()): ?>
    <td><div class="d-flex gap-2 align-items-center">
      <button type="button" class="btn btn-gold btn-sm" data-bs-toggle="modal" data-bs-target="#expiryModal"
              data-batch-id="<?= h($b['batch_id']) ?>" data-product-name="<?= h($b['product_name']) ?>" data-expiry="<?= h($b['expiry_date']) ?>">Expiry</button>
      <form method="post" data-confirm="Delete this batch?"><?= csrf_field() ?><button class="btn btn-danger btn-sm" name="delete" value="<?= h($b['batch_id']) ?>">Delete</button></form>
    </div></td>
    <?php endif; ?>
  </tr>
  <?php endforeach; if (!$rows): ?><tr><td colspan="<?= 6 + (can_edit() ? 1 : 0) + (is_owner() ? 1 : 0) ?>">No batches match your filters.</td></tr><?php endif; ?>
  </tbody>
</table></div>
<?= render_pager($page, $pages, $qs) ?>
<?php if (is_owner()): ?>
<div class="modal fade" id="expiryModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-sm modal-dialog-centered">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <div class="modal-header">
        <h2 class="modal-title fs-5">Update expiry <span id="expiryModalBatchLabel" class="small text-muted"></span></h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <input type="hidden" name="update_expiry" id="expiryModalBatchId">
        <label class="form-label small mb-1" for="expiryModalDate">New expiry date</label>
        <input class="form-control" id="expiryModalDate" name="new_expiry" type="date" required>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-green btn-sm">Save</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
