<?php
require __DIR__ . '/includes/db.php';
access('transactions');

$pid = ($_GET['product'] ?? '') !== '' ? (int) $_GET['product'] : null;
$type = ($_GET['type'] ?? '') ?: null;
$page = max((int) ($_GET['page'] ?? 1), 1);
$total = (int) db('SELECT expiryguard.fn_transaction_count(?, ?) AS n', [$pid, $type])[0]['n'];
$pages = max((int) ceil($total / PAGE_SIZE), 1);
$page = min($page, $pages);
$rows = db('SELECT * FROM expiryguard.fn_transactions(?, ?, ?, ?)', [$pid, $type, PAGE_SIZE, ($page - 1) * PAGE_SIZE]);
$products = product_options();
$qs = 'product=' . $pid . '&type=' . urlencode((string) $type);
require __DIR__ . '/includes/header.php';
?>
<h1>Transactions</h1>
<form class="d-flex flex-wrap gap-2 align-items-center mb-3">
  <select class="form-select w-auto" name="product" data-autosubmit>
    <option value="">All products</option>
    <?php foreach ($products as $p): ?><option value="<?= h($p['product_id']) ?>" <?= $p['product_id'] == $pid ? 'selected' : '' ?>><?= h($p['product_name']) ?></option><?php endforeach; ?>
  </select>
  <select class="form-select w-auto" name="type" data-autosubmit>
    <option value="">All types</option>
    <?php foreach (['STOCK_IN', 'SOLD', 'MARKDOWN', 'DISPOSAL'] as $t): ?><option <?= $t === $type ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?>
  </select>
  <button class="btn btn-green">Filter</button>
  <a href="/transactions.php" class="btn btn-outline-secondary">Reset</a>
  <span class="small text-muted"><?= number_format($total) ?> transactions</span>
</form>
<div class="table-responsive bg-white border rounded mb-4"><table class="table table-hover align-middle mb-0">
  <thead><tr><th>ID</th><th>Date</th><th>Product</th><th>Batch</th><th>Type</th><th>Qty</th><th>By</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $t): ?>
  <tr>
    <td><?= h($t['txn_id']) ?></td><td><?= h(substr($t['txn_date'], 0, 16)) ?></td><td class="wrap"><?= h($t['product_name']) ?></td>
    <td><?= h($t['batch_id']) ?></td><td><span class="badge <?= badge($t['txn_type']) ?>"><?= h($t['txn_type']) ?></span></td><td><?= h($t['quantity']) ?></td><td><?= h($t['performed_by'] ?: '-') ?></td>
  </tr>
  <?php endforeach; if (!$rows): ?><tr><td colspan="7">No transactions found.</td></tr><?php endif; ?>
  </tbody>
</table></div>
<?= render_pager($page, $pages, $qs) ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
