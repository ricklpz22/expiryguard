<?php
require __DIR__ . '/includes/db.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = USERS[$_POST['username'] ?? ''] ?? null;
    if ($user && hash_equals(password($user[1]), $_POST['password'] ?? '')) {
        session_regenerate_id(true);
        $_SESSION = ['uid' => $user[0], 'db_user' => $user[1], 'username' => $_POST['username']];
        redirect('/index.php');
    }
    flash('Invalid username or password', 'error');
}
require __DIR__ . '/includes/header.php';
?>
<form method="post" class="card card-body d-flex flex-column gap-3 mx-auto mt-5" style="max-width:380px">
  <h1 class="brand text-center">Expiry<span>Guard</span></h1>
  <p class="text-center text-muted mb-0">Expiry risk scoring and alerts</p>
  <input class="form-control" name="username" placeholder="Username (owner01, staff01)" required autofocus>
  <input class="form-control" name="password" type="password" placeholder="Password" required>
  <button class="btn btn-green">Log in</button>
</form>
<?php require __DIR__ . '/includes/footer.php'; ?>
