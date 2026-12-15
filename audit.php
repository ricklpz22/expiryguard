<?php
require __DIR__ . '/includes/db.php';
access(null, true);

$allRows = db('SELECT * FROM expiryguard.fn_access_audit(100)');
$aPages = max((int) ceil(count($allRows) / PAGE_SIZE), 1);
$aPage = min(max((int) ($_GET['apage'] ?? 1), 1), $aPages);
$rows = array_slice($allRows, ($aPage - 1) * PAGE_SIZE, PAGE_SIZE);

$allTrail = db('SELECT * FROM expiryguard.fn_audit_trail(100)');
$tPages = max((int) ceil(count($allTrail) / PAGE_SIZE), 1);
$tPage = min(max((int) ($_GET['tpage'] ?? 1), 1), $tPages);
$trail = array_slice($allTrail, ($tPage - 1) * PAGE_SIZE, PAGE_SIZE);
require __DIR__ . '/includes/header.php';
?>
<h1>Access audit</h1>
<p>Every access the owner gave to, or took from, the manager. Recorded automatically by a database trigger.</p>
<div class="table-responsive bg-white border rounded mb-4"><table class="table table-hover align-middle mb-0">
  <thead><tr><th>When</th><th>Action</th><th>Section</th><th>Manager</th><th>Changed by (owner)</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $a): ?>
  <tr>
    <td><?= h(substr($a['logged_at'], 0, 19)) ?></td>
    <td><span class="badge <?= badge($a['action'] === 'GRANT' ? 'LOW' : 'HIGH') ?>"><?= h($a['action']) ?></span></td>
    <td><?= h($a['section']) ?></td><td><?= h($a['manager'] ?: '-') ?></td><td><?= h($a['owner'] ?: '-') ?></td>
  </tr>
  <?php endforeach; if (!$rows): ?><tr><td colspan="5">No access changes yet.</td></tr><?php endif; ?>
  </tbody>
</table></div>
<?= render_pager($aPage, $aPages, 'tpage=' . $tPage, 'apage') ?>
<h2>Data audit trail (products &amp; batches)</h2>
<p>Recent inserts, updates, and deletes recorded automatically by database triggers.</p>
<div class="table-responsive bg-white border rounded mb-4"><table class="table table-hover align-middle mb-0">
  <thead><tr><th>When</th><th>Table</th><th>Operation</th><th>Record ID</th><th>Changed by</th></tr></thead>
  <tbody>
  <?php foreach ($trail as $t): ?>
  <tr>
    <td><?= h(substr($t['changed_at'], 0, 19)) ?></td>
    <td><?= h($t['table_name']) ?></td>
    <td><span class="badge <?= badge($t['operation'] === 'DELETE' ? 'HIGH' : ($t['operation'] === 'INSERT' ? 'LOW' : 'MODERATE')) ?>"><?= h($t['operation']) ?></span></td>
    <td><?= h($t['record_id']) ?></td>
    <td><?= h($t['changed_by'] ?: '-') ?></td>
  </tr>
  <?php endforeach; if (!$trail): ?><tr><td colspan="5">No data changes recorded yet.</td></tr><?php endif; ?>
  </tbody>
</table></div>
<?= render_pager($tPage, $tPages, 'apage=' . $aPage, 'tpage') ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
