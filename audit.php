<?php
require __DIR__ . '/includes/db.php';
access(null, true);

$rows = db('SELECT * FROM expiryguard.fn_access_audit(100)');
require __DIR__ . '/includes/header.php';
?>
<h1>Access audit</h1>
<p>Every access the owner gave to, or took from, the manager. Recorded automatically by a database trigger.</p>
<div class="table-responsive bg-white border rounded mb-4"><table class="table table-hover align-middle mb-0">
  <tr><th>When</th><th>Action</th><th>Section</th><th>Manager</th><th>Changed by (owner)</th></tr>
  <?php foreach ($rows as $a): ?>
  <tr>
    <td><?= h(substr($a['logged_at'], 0, 19)) ?></td>
    <td><span class="badge <?= badge($a['action'] === 'GRANT' ? 'LOW' : 'HIGH') ?>"><?= h($a['action']) ?></span></td>
    <td><?= h($a['section']) ?></td><td><?= h($a['manager'] ?: '-') ?></td><td><?= h($a['owner'] ?: '-') ?></td>
  </tr>
  <?php endforeach; if (!$rows): ?><tr><td colspan="5">No access changes yet.</td></tr><?php endif; ?>
</table></div>
<?php require __DIR__ . '/includes/footer.php'; ?>
