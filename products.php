<?php
require __DIR__ . '/includes/db.php';
access('products');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $f = $_POST;
    $uid = $_SESSION['uid'];
    if (isset($f['delete'])) {
        act('CALL expiryguard.sp_delete_product(?, ?)', [$f['delete'], $uid], 'Product deleted');
    } else {
        $common = [$f['name'], $f['category_id'], $f['cost'], $f['price'], $f['reorder']];
        if (!empty($f['id'])) {
            act('CALL expiryguard.sp_update_product(?,?,?,?,?,?,?,?)',
                [$f['id'], ...$common, isset($f['active']) ? 't' : 'f', $uid], 'Product updated');
        } else {
            act('CALL expiryguard.sp_add_product(?,?,?,?,?,?,?,NULL)', [$f['sku'], ...$common, $uid], 'Product added');
        }
    }
    $params = array_filter([
        'q' => trim($_GET['q'] ?? ''),
        'category' => $_GET['category'] ?? '',
        'risk' => $_GET['risk'] ?? '',
    ], fn($v) => $v !== '');
    redirect('/products.php' . ($params ? '?' . http_build_query($params) : ''));
}
$q = trim($_GET['q'] ?? '');
$category = ($_GET['category'] ?? '') !== '' ? (int) $_GET['category'] : null;
$risk = in_array($_GET['risk'] ?? '', ['HIGH', 'MODERATE', 'LOW']) ? $_GET['risk'] : null;
$item = null;
if (is_owner() && !empty($_GET['edit'])) {
    $item = db('SELECT * FROM expiryguard.fn_get_product(?)', [(int) $_GET['edit']])[0] ?? null;
}
$term = $q !== '' ? $q : null;
try {
    $rows = db('SELECT * FROM expiryguard.fn_search_products(?, ?, ?)', [$term, $category, $risk]);
} catch (PDOException $e) {
    // 42883 = function does not exist: the database was loaded before the risk filter (12_product_filters.sql).
    // Fall back to the older 2-argument function and apply the risk filter here instead.
    if ($e->getCode() !== '42883') throw $e;
    $rows = db('SELECT * FROM expiryguard.fn_search_products(?, ?)', [$term, $category]);
    if ($risk !== null) $rows = array_values(array_filter($rows, fn($r) => $r['highest_risk'] === $risk));
}
$cats = db('SELECT * FROM expiryguard.fn_categories()');
$total = count($rows);
$pages = max((int) ceil($total / PAGE_SIZE), 1);
$page = min(max((int) ($_GET['page'] ?? 1), 1), $pages);
$rows = array_slice($rows, ($page - 1) * PAGE_SIZE, PAGE_SIZE);
$qs = http_build_query(array_filter(['q' => $q, 'category' => $category, 'risk' => $risk], fn($v) => $v !== '' && $v !== null));
require __DIR__ . '/includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h1 class="mb-0">Products</h1>
  <?php if (is_owner() && !$item): ?>
    <button class="btn btn-green" type="button" data-bs-toggle="collapse" data-bs-target="#productForm" aria-expanded="false">+ Add product</button>
  <?php endif; ?>
</div>
<form class="d-flex flex-wrap gap-2 align-items-center mb-3">
  <input class="form-control w-auto" name="q" value="<?= h($q) ?>" placeholder="Search name or SKU">
  <select class="form-select w-auto" name="category">
    <option value="">All categories</option>
    <?php foreach ($cats as $c): ?>
    <option value="<?= h($c['category_id']) ?>" <?= $category === (int) $c['category_id'] ? 'selected' : '' ?>><?= h($c['category_name']) ?></option>
    <?php endforeach; ?>
  </select>
  <select class="form-select w-auto" name="risk">
    <option value="">All risk levels</option>
    <?php foreach (['HIGH' => 'High risk', 'MODERATE' => 'Moderate risk', 'LOW' => 'Low risk'] as $value => $label): ?>
    <option value="<?= $value ?>" <?= $risk === $value ? 'selected' : '' ?>><?= $label ?></option>
    <?php endforeach; ?>
  </select>
  <button class="btn btn-green">Search</button>
  <a href="/products.php" class="btn btn-outline-secondary">Reset</a>
  <span class="small text-muted"><?= number_format($total) ?> products</span>
</form>
<?php if (is_owner()): ?>
<div class="collapse <?= $item ? 'show' : '' ?> mb-3" id="productForm">
  <form method="post" class="card card-body">
    <?= csrf_field() ?>
    <h2 class="mb-3"><?= $item ? 'Edit' : 'Add' ?> product</h2>
    <?php if ($item): ?><input type="hidden" name="id" value="<?= h($item['product_id']) ?>"><?php endif; ?>
    <div class="row g-2 align-items-end">
      <div class="col-6 col-md-2">
        <label class="form-label small mb-1" for="prodSku">SKU</label>
        <input class="form-control" id="prodSku" name="sku" placeholder="SKU-0091" value="<?= h($item['sku'] ?? '') ?>" <?= $item ? 'readonly' : 'required' ?>>
      </div>
      <div class="col-12 col-md-3">
        <label class="form-label small mb-1" for="prodName">Name</label>
        <input class="form-control" id="prodName" name="name" placeholder="Product name" value="<?= h($item['product_name'] ?? '') ?>" required>
      </div>
      <div class="col-6 col-md-2">
        <label class="form-label small mb-1" for="prodCat">Category</label>
        <select class="form-select" id="prodCat" name="category_id">
          <?php foreach ($cats as $c): ?>
          <option value="<?= h($c['category_id']) ?>" <?= $item && $item['category_id'] == $c['category_id'] ? 'selected' : '' ?>><?= h($c['category_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-4 col-md-1">
        <label class="form-label small mb-1" for="prodCost">Cost (₱)</label>
        <input class="form-control" id="prodCost" name="cost" type="number" step="0.01" min="0" value="<?= h($item['unit_cost'] ?? '') ?>" required>
      </div>
      <div class="col-4 col-md-1">
        <label class="form-label small mb-1" for="prodPrice">Price (₱)</label>
        <input class="form-control" id="prodPrice" name="price" type="number" step="0.01" min="0" value="<?= h($item['unit_price'] ?? '') ?>" required>
      </div>
      <div class="col-4 col-md-1">
        <label class="form-label small mb-1" for="prodReorder">Reorder</label>
        <input class="form-control" id="prodReorder" name="reorder" type="number" min="0" value="<?= h($item['reorder_level'] ?? 20) ?>" required>
      </div>
      <div class="col-12 col-md-2 d-flex gap-2 align-items-center">
        <?php if ($item): ?><label class="form-check-label me-1"><input class="form-check-input me-1" type="checkbox" name="active" <?= $item['is_active'] ? 'checked' : '' ?>> Active</label><?php endif; ?>
        <button class="btn btn-green">Save</button>
        <?php if ($item): ?><a href="/products.php" class="btn btn-outline-secondary">Cancel</a><?php endif; ?>
      </div>
    </div>
  </form>
</div>
<?php endif; ?>
<div class="table-responsive bg-white border rounded mb-4"><table class="table table-hover align-middle mb-0">
  <thead><tr><th>SKU</th><th>Name</th><th>Category</th><th>Price</th><th>On hand</th><th>Nearest expiry</th><th>Risk</th><?php if (is_owner()): ?><th>Actions</th><?php endif; ?></tr></thead>
  <tbody>
  <?php foreach ($rows as $p): ?>
  <tr>
    <td><?= h($p['sku']) ?></td><td class="wrap"><?= h($p['product_name']) ?></td><td><?= h($p['category_name']) ?></td>
    <td>₱<?= h($p['unit_price']) ?></td><td><?= h($p['total_on_hand']) ?></td><td><?= h($p['nearest_expiry'] ?: '-') ?></td>
    <td><span class="badge <?= badge($p['highest_risk']) ?>"><?= h($p['highest_risk']) ?></span></td>
    <?php if (is_owner()): ?>
    <td><div class="d-flex gap-2 align-items-center">
      <form method="get"><input type="hidden" name="edit" value="<?= h($p['product_id']) ?>"><button class="btn btn-gold btn-sm">Edit</button></form>
      <form method="post" data-confirm="Delete this product?"><?= csrf_field() ?><button class="btn btn-danger btn-sm" name="delete" value="<?= h($p['product_id']) ?>">Delete</button></form>
    </div></td>
    <?php endif; ?>
  </tr>
  <?php endforeach; if (!$rows): ?><tr><td colspan="<?= is_owner() ? 8 : 7 ?>">No products match your filters.</td></tr><?php endif; ?>
  </tbody>
</table></div>
<?= render_pager($page, $pages, $qs) ?>
<?php require __DIR__ . '/includes/footer.php'; ?>