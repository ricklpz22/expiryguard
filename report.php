<?php
require __DIR__ . '/includes/db.php';
access('reports');

$start = $_GET['start'] ?? date('Y-m-d', strtotime('-30 days'));
$end = $_GET['end'] ?? date('Y-m-d');
$waste = db('SELECT * FROM expiryguard.fn_waste_report(?, ?) LIMIT 20', [$start, $end]);
$frequent = db('SELECT * FROM expiryguard.fn_frequently_at_risk(10)');
require __DIR__ . '/includes/header.php';
?>
<h1>Reports</h1>
<form class="d-flex flex-wrap gap-2 align-items-center mb-3">
  <input class="form-control w-auto" type="date" name="start" value="<?= h($start) ?>"><input class="form-control w-auto" type="date" name="end" value="<?= h($end) ?>"><button class="btn btn-green">Run</button>
</form>
<h2>Waste by product (top 20 by loss)</h2>
<div class="table-responsive bg-white border rounded mb-4"><table class="table table-hover align-middle mb-0">
  <tr><th>Category</th><th>Product</th><th>Disposed</th><th>Loss</th><th>Units moved</th><th>Waste %</th></tr>
  <?php foreach ($waste as $w): ?>
  <tr><td><?= h($w['category_name']) ?></td><td><?= h($w['product_name']) ?></td><td><?= h($w['units_disposed']) ?></td>
      <td>₱<?= number_format((float) $w['loss_value'], 2) ?></td><td><?= h($w['units_moved']) ?></td><td><?= h($w['waste_rate_pct']) ?></td></tr>
  <?php endforeach; ?>
</table></div>
<h2>Products most often at risk</h2>
<div class="table-responsive bg-white border rounded mb-4"><table class="table table-hover align-middle mb-0">
  <tr><th>Product</th><th>Alerts</th></tr>
  <?php foreach ($frequent as $f): ?><tr><td><?= h($f['product_name']) ?></td><td><?= h($f['alert_count']) ?></td></tr><?php endforeach; ?>
</table></div>
<?php require __DIR__ . '/includes/footer.php'; ?>
