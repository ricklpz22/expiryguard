<?php
require __DIR__ . '/includes/db.php';
access('reports');

$start = $_GET['start'] ?? date('Y-m-d', strtotime('-30 days'));
$end = $_GET['end'] ?? date('Y-m-d');
$waste = db('SELECT * FROM expiryguard.fn_waste_report(?, ?) LIMIT 20', [$start, $end]);
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="waste_report_' . preg_replace('/[^0-9-]/', '', $start) . '_to_' . preg_replace('/[^0-9-]/', '', $end) . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Category', 'Product', 'Disposed', 'Loss', 'Units moved', 'Waste %']);
    foreach ($waste as $w) {
        fputcsv($out, [$w['category_name'], $w['product_name'], $w['units_disposed'], $w['loss_value'], $w['units_moved'], $w['waste_rate_pct']]);
    }
    fclose($out);
    exit;
}
$frequent = db('SELECT * FROM expiryguard.fn_frequently_at_risk(10)');
$totDisposed = array_sum(array_column($waste, 'units_disposed'));
$totLoss = array_sum(array_map(fn($w) => (float) $w['loss_value'], $waste));
$totMoved = array_sum(array_column($waste, 'units_moved'));
require __DIR__ . '/includes/header.php';
?>
<h1>Reports</h1>
<form class="d-flex flex-wrap gap-2 align-items-center mb-2">
  <input class="form-control w-auto" type="date" name="start" value="<?= h($start) ?>">
  <input class="form-control w-auto" type="date" name="end" value="<?= h($end) ?>">
  <button class="btn btn-green">Run</button>
  <a href="?start=<?= h(urlencode($start)) ?>&end=<?= h(urlencode($end)) ?>&export=csv" class="btn btn-outline-secondary">Download CSV</a>
</form>
<div class="d-flex flex-wrap gap-1 mb-3">
  <?php foreach ([7 => 'Last 7d', 30 => 'Last 30d', 90 => 'Last 90d'] as $d => $label):
    $sDate = date('Y-m-d', strtotime("-$d days")); $eDate = date('Y-m-d'); ?>
    <a href="?start=<?= $sDate ?>&end=<?= $eDate ?>" class="btn btn-sm <?= ($start === $sDate && $end === $eDate) ? 'btn-green' : 'btn-outline-secondary' ?>"><?= $label ?></a>
  <?php endforeach; ?>
</div>
<h2 class="mb-2">Waste by product (top 20 by loss)</h2>
<div class="table-responsive bg-white border rounded mb-4"><table class="table table-hover align-middle mb-0">
  <thead><tr><th>Category</th><th>Product</th><th>Disposed</th><th>Loss</th><th>Units moved</th><th>Waste %</th></tr></thead>
  <tbody>
  <?php foreach ($waste as $w): ?>
  <tr><td><?= h($w['category_name']) ?></td><td class="wrap"><?= h($w['product_name']) ?></td><td><?= number_format((int) $w['units_disposed']) ?></td>
      <td>₱<?= number_format((float) $w['loss_value'], 2) ?></td><td><?= number_format((int) $w['units_moved']) ?></td><td><?= h($w['waste_rate_pct']) ?>%</td></tr>
  <?php endforeach; if (!$waste): ?><tr><td colspan="6">No waste or stock-out records in this date range.</td></tr><?php endif; ?>
  </tbody>
  <?php if ($waste): ?>
  <tfoot><tr class="fw-bold table-light"><td colspan="2">Total (top <?= count($waste) ?>)</td><td><?= number_format($totDisposed) ?></td><td>₱<?= number_format($totLoss, 2) ?></td><td><?= number_format($totMoved) ?></td><td></td></tr></tfoot>
  <?php endif; ?>
</table></div>
<h2 class="mb-2">Products most often at risk</h2>
<div class="table-responsive bg-white border rounded mb-4"><table class="table table-hover align-middle mb-0">
  <thead><tr><th>Product</th><th>Alerts</th></tr></thead>
  <tbody>
  <?php foreach ($frequent as $f): ?><tr><td class="wrap"><?= h($f['product_name']) ?></td><td><?= number_format((int) $f['alert_count']) ?></td></tr><?php endforeach; if (!$frequent): ?><tr><td colspan="2">No risk alerts recorded yet.</td></tr><?php endif; ?>
  </tbody>
</table></div>
<?php require __DIR__ . '/includes/footer.php'; ?>
