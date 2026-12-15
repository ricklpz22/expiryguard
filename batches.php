<?php
require __DIR__ . '/includes/db.php';
access('batches');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $f = $_POST;
    $uid = $_SESSION['uid'];
    if (isset($f['receive'])) {
        act('CALL expiryguard.sp_receive_batch(?,?,?,?,NULL)', [$f['product_id'], $f['qty'], $f['expiry'], $uid], 'Batch received');
    } elseif (isset($f['out'])) {
        act('CALL expiryguard.sp_record_stock_out(?,?,?,?)', [$f['out'], $f['type'], $f['qty'], $uid], 'Stock updated');
    } elseif (isset($f['delete'])) {
        act('CALL expiryguard.sp_delete_batch(?, ?)', [$f['delete'], $uid], 'Batch deleted');
    }
    redirect('/batches.php');
}
$days = ($_GET['days'] ?? '') !== '' ? (int) $_GET['days'] : null;
$rows = db('SELECT * FROM expiryguard.fn_fefo_list(NULL, ?, 100)', [$days]);
$products = db('SELECT product_id, product_name FROM expiryguard.fn_search_products()');
require __DIR__ . '/includes/header.php';
?>
<h1>Batches (FEFO)</h1>
<?php if (can_edit()): ?>
<form method="post" class="card card-body d-flex flex-row flex-wrap gap-2 align-items-center mb-3">
  <h2>Receive stock</h2>
  <select class="form-select w-auto" name="product_id"><?php foreach ($products as $p): ?><option value="<?= h($p['product_id']) ?>"><?= h($p['product_name']) ?></option><?php endforeach; ?></select>
  <input class="form-control w-auto" name="qty" type="number" min="1" placeholder="Quantity" required>
  <input class="form-control w-auto" name="expiry" type="date" required>
  <button class="btn btn-green" name="receive" value="1">Add batch</button>
</form>
<?php endif; ?>
<form class="d-flex flex-wrap gap-2 align-items-center mb-3">
  <label>Expiring within <input class="form-control w-auto" name="days" type="number" min="0" value="<?= h($days) ?>" placeholder="all"> days</label>
  <button class="btn btn-green">Filter</button>
</form>
<div class="table-responsive bg-white border rounded mb-4"><table class="table table-hover align-middle mb-0">
  <tr><th>#</th><th>Product</th><th>Qty</th><th>Expiry</th><th>Days left</th><th>Risk</th><?php if (can_edit()): ?><th>Record stock out</th><?php endif; ?><?php if (is_owner()): ?><th></th><?php endif; ?></tr>
  <?php foreach ($rows as $b): ?>
  <tr>
    <td><?= h($b['batch_id']) ?></td><td><?= h($b['product_name']) ?></td><td><?= h($b['qty_on_hand']) ?></td>
    <td><?= h($b['expiry_date']) ?></td><td><?= h($b['days_left']) ?></td>
    <td><span class="badge <?= badge(h($b['risk_level'])) ?>"><?= h($b['risk_level']) ?> <?= h($b['risk_score']) ?></span></td>
    <?php if (can_edit()): ?>
    <td><form method="post" class="d-flex gap-2">
      <select class="form-select w-auto" name="type"><option>SOLD</option><option>MARKDOWN</option><option>DISPOSAL</option></select>
      <input class="form-control w-auto" style="max-width:6rem" name="qty" type="number" min="1" value="1"><button class="btn btn-green btn-sm" name="out" value="<?= h($b['batch_id']) ?>">Save</button>
    </form></td>
    <?php endif; ?>
    <?php if (is_owner()): ?>
    <td><form method="post" data-confirm="Delete this batch?"><button class="btn btn-danger btn-sm" name="delete" value="<?= h($b['batch_id']) ?>">Delete</button></form></td>
    <?php endif; ?>
  </tr>
  <?php endforeach; ?>
</table></div>
<?php require __DIR__ . '/includes/footer.php'; ?>
