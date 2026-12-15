<?php $allowed = sections(); ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>ExpiryGuard</title>
  <link rel="stylesheet" href="/assets/bootstrap.min.css">
  <link rel="stylesheet" href="/assets/style.css">
</head>
<body>
<?php if (!empty($_SESSION['uid'])): ?>
<nav class="navbar navbar-expand-md navbar-dark navbar-eg">
  <div class="container">
    <span class="navbar-brand fw-bold">Expiry<span class="gold">Guard</span></span>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#menu" aria-label="Menu">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="menu">
      <ul class="navbar-nav me-auto">
        <?php foreach (SECTIONS as $name => $path): if (in_array($name, $allowed)): ?>
          <li class="nav-item"><a class="nav-link <?= $_SERVER['SCRIPT_NAME'] === $path ? 'active' : '' ?>" href="<?= $path ?>"><?= ucfirst($name) ?></a></li>
        <?php endif; endforeach; ?>
        <?php if (is_owner()): ?>
          <?php foreach (['/permissions.php' => 'Permissions', '/audit.php' => 'Audit'] as $path => $label): ?>
            <li class="nav-item"><a class="nav-link <?= $_SERVER['SCRIPT_NAME'] === $path ? 'active' : '' ?>" href="<?= $path ?>"><?= $label ?></a></li>
          <?php endforeach; ?>
        <?php endif; ?>
      </ul>
      <form method="post" action="/logout.php" class="d-flex align-items-center gap-2">
        <?= csrf_field() ?>
        <span class="badge text-bg-light"><?= h(role_label()) ?></span>
        <button class="btn btn-gold btn-sm">Logout (<?= h($_SESSION['username']) ?>)</button>
      </form>
    </div>
  </div>
</nav>
<?php endif; ?>
<main class="container py-4">
  <?php foreach ($_SESSION['flash'] ?? [] as [$type, $message]): ?>
    <div class="alert alert-<?= $type === 'error' ? 'danger' : 'success' ?> alert-dismissible fade show">
      <?= h($message) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
  <?php endforeach; unset($_SESSION['flash']); ?>
