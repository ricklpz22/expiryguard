<?php
require __DIR__ . '/includes/db.php';
access(null, true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $procedure = ['grant' => 'sp_grant_access', 'revoke' => 'sp_revoke_access'][$_POST['action'] ?? ''] ?? null;
    if ($procedure) {
        act("CALL expiryguard.$procedure(?, ?)", [$_POST['section'], $_SESSION['uid']],
            "Access to '{$_POST['section']}': {$_POST['action']} done");
    }
    redirect('/permissions.php');
}
$rows = db('SELECT * FROM expiryguard.fn_manager_permissions()');
require __DIR__ . '/includes/header.php';
?>
<h1>Permissions</h1>
<p>Choose which parts of the database the manager (<b>manager01</b>) can read. Each change runs a real PostgreSQL GRANT or REVOKE.</p>
<div class="table-responsive bg-white border rounded mb-4"><table class="table table-hover align-middle mb-0">
  <thead><tr><th>Section</th><th>What it unlocks</th><th>Status</th><th>Granted by</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($rows as $p): $on = $p['is_granted']; ?>
  <tr>
    <td><?= h($p['section']) ?></td><td class="wrap"><?= h($p['description']) ?></td>
    <td><span class="badge <?= badge($on ? 'LOW' : '') ?>"><?= $on ? 'Granted' : 'No access' ?></span></td>
    <td><?= $on ? h($p['granted_by'] . ', ' . substr($p['granted_at'], 0, 16)) : '-' ?></td>
    <td>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="section" value="<?= h($p['section']) ?>">
        <button name="action" value="<?= $on ? 'revoke' : 'grant' ?>" class="btn btn-sm <?= $on ? 'btn-danger' : 'btn-green' ?>"><?= $on ? 'Revoke' : 'Grant' ?></button>
      </form>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody>
</table></div>
<?php require __DIR__ . '/includes/footer.php'; ?>
