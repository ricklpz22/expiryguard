<?php
require __DIR__ . '/includes/db.php';
access('products');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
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
    redirect('/products.php');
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
require __DIR__ . '/includes/header.php';
?>
<h1>Products</h1>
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
  <span class="small text-muted"><?= count($rows) ?> products</span>
</form>
<?php if (is_owner()): ?>
<form method="post" class="card card-body d-flex flex-row flex-wrap gap-2 align-items-center mb-3">
  <h2><?= $item ? 'Edit' : 'Add' ?> product</h2>
  <?php if ($item): ?><input type="hidden" name="id" value="<?= h($item['product_id']) ?>"><?php endif; ?>
  <input class="form-control w-auto" name="sku" placeholder="SKU" value="<?= h($item['sku'] ?? '') ?>" <?= $item ? 'readonly' : 'required' ?>>
  <input class="form-control w-auto" name="name" placeholder="Name" value="<?= h($item['product_name'] ?? '') ?>" required>
  <select class="form-select w-auto" name="category_id">
    <?php foreach ($cats as $c): ?>
    <option value="<?= h($c['category_id']) ?>" <?= $item && $item['category_id'] == $c['category_id'] ? 'selected' : '' ?>><?= h($c['category_name']) ?></option>
    <?php endforeach; ?>
  </select>
  <input class="form-control w-auto" name="cost" type="number" step="0.01" min="0" placeholder="Cost" value="<?= h($item['unit_cost'] ?? '') ?>" required>
  <input class="form-control w-auto" name="price" type="number" step="0.01" min="0" placeholder="Price" value="<?= h($item['unit_price'] ?? '') ?>" required>
  <input class="form-control w-auto" name="reorder" type="number" min="0" placeholder="Reorder level" value="<?= h($item['reorder_level'] ?? 20) ?>" required>
  <?php if ($item): ?><label><input class="form-check-input me-1" type="checkbox" name="active" <?= $item['is_active'] ? 'checked' : '' ?>> Active</label><?php endif; ?>
  <button class="btn btn-green">Save</button><?php if ($item): ?><a href="/products.php" class="btn btn-outline-secondary">Cancel</a><?php endif; ?>
</form>
<?php endif; ?>
<div class="table-responsive bg-white border rounded mb-4"><table class="table table-hover align-middle mb-0">
  <tr><th>SKU</th><th>Name</th><th>Category</th><th>Price</th><th>On hand</th><th>Nearest expiry</th><th>Risk</th><?php if (is_owner()): ?><th>Actions</th><?php endif; ?></tr>
  <?php foreach ($rows as $p): ?>
  <tr>
    <td><?= h($p['sku']) ?></td><td><?= h($p['product_name']) ?></td><td><?= h($p['category_name']) ?></td>
    <td>₱<?= h($p['unit_price']) ?></td><td><?= h($p['total_on_hand']) ?></td><td><?= h($p['nearest_expiry'] ?: '-') ?></td>
    <td><span class="badge <?= badge($p['highest_risk']) ?>"><?= h($p['highest_risk']) ?></span></td>
    <?php if (is_owner()): ?>
    <td><div class="d-flex gap-2 align-items-center">
      <form method="get"><input type="hidden" name="edit" value="<?= h($p['product_id']) ?>"><button class="btn btn-gold btn-sm">Edit</button></form>
      <form method="post" data-confirm="Delete this product?"><button class="btn btn-danger btn-sm" name="delete" value="<?= h($p['product_id']) ?>">Delete</button></form>
    </div></td>
    <?php endif; ?>
  </tr>
  <?php endforeach; if (!$rows): ?><tr><td colspan="8">No products match your filters.</td></tr><?php endif; ?>
</table></div>
<?php require __DIR__ . '/includes/footer.php'; ?>