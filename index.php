<?php
require __DIR__ . '/includes/db.php';
access('dashboard');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['refresh'])) act('CALL expiryguard.sp_refresh_risk()', [], 'Risk scores refreshed');
    if (isset($_POST['ack'])) act('CALL expiryguard.sp_acknowledge_alert(?, ?)', [$_POST['ack'], $_SESSION['uid']], 'Alert acknowledged');
    redirect('/index.php');
}
$s = db('SELECT * FROM expiryguard.fn_dashboard_summary()')[0];
$alerts = db('SELECT * FROM expiryguard.fn_alerts(true, 20)');
require __DIR__ . '/includes/header.php';
?>
<h1>Dashboard</h1>
<div class="row g-3 mb-4">
  <?php foreach ([['High risk', $s['high_risk'], 'danger'], ['Moderate risk', $s['moderate_risk'], 'gold'],
                  ['Low risk', $s['low_risk'], 'green'], ['Expired on shelf', $s['expired_on_shelf'], 'secondary'],
                  ['Value at risk', '₱' . number_format((float) $s['value_at_risk']), 'gold'],
                  ['Open alerts', $s['open_alerts'], 'green']] as [$label, $value, $color]): ?>
  <div class="col-6 col-md-4 col-xl-2">
    <div class="card border-start border-4 border-<?= $color ?> h-100"><div class="card-body">
      <small class="text-muted"><?= $label ?></small><div class="stat"><?= h($value) ?></div>
    </div></div>
  </div>
  <?php endforeach; ?>
</div>
<div class="d-flex justify-content-between align-items-center mb-2">
  <h2>Open alerts</h2>
  <?php if (is_owner()): ?><form method="post"><button class="btn btn-green" name="refresh" value="1">Refresh risk scores</button></form><?php endif; ?>
</div>
<div class="table-responsive bg-white border rounded mb-4"><table class="table table-hover align-middle mb-0">
  <tr><th>Type</th><th>Details</th><th></th></tr>
  <?php foreach ($alerts as $a): ?>
  <tr>
    <td><span class="badge <?= badge($a['alert_type'] === 'EXPIRED' ? 'HIGH' : 'MODERATE') ?>"><?= h($a['alert_type']) ?></span></td>
    <td><?= h($a['message']) ?></td>
    <td><?php if (can_edit()): ?><form method="post"><button class="btn btn-green btn-sm" name="ack" value="<?= h($a['alert_id']) ?>">Acknowledge</button></form><?php endif; ?></td>
  </tr>
  <?php endforeach; if (!$alerts): ?><tr><td colspan="3">No open alerts.</td></tr><?php endif; ?>
</table></div>
<?php require __DIR__ . '/includes/footer.php'; ?>
