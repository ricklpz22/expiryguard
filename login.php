<?php
require __DIR__ . '/includes/db.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $username = $_POST['username'] ?? '';
    $pass = $_POST['password'] ?? '';
    $user = USERS[$username] ?? null;
    if ($user && $pass !== '') {
        try {
            db_connect($user[1], $pass);
            session_regenerate_id(true);
            $_SESSION = ['uid' => $user[0], 'db_user' => $user[1], 'db_pass' => $pass, 'username' => $username];
            redirect('/index.php');
        } catch (PDOException $e) {
            if (!str_contains(strtolower($e->getMessage()), 'authentication failed')
                && !in_array((string) $e->getCode(), ['28P01', '28000'], true)) {
                throw $e;
            }
        }
    }
    flash('Invalid username or password', 'error');
}
require __DIR__ . '/includes/header.php';
?>
<form method="post" class="card card-body d-flex flex-column gap-3 mx-auto mt-5" style="max-width:380px">
  <?= csrf_field() ?>
  <h1 class="brand text-center">Expiry<span>Guard</span></h1>
  <p class="text-center text-muted mb-0">Expiry risk scoring and alerts</p>
  <input class="form-control" name="username" placeholder="Username (owner01, staff01, manager01)" required autofocus>
  <div class="input-group">
    <input class="form-control" id="loginPassword" name="password" type="password" placeholder="Password" required>
    <button class="btn btn-outline-secondary" type="button" data-toggle-password="loginPassword">Show</button>
  </div>
  <button class="btn btn-green">Log in</button>
</form>
<?php require __DIR__ . '/includes/footer.php'; ?>
