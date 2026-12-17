<?php
ob_start();
/**
 * Bestway Wholesale Distribution - Product Stock Adjustment
 * Correct stock batch-wise (damaged / expired / lost / count correction / found extra)
 * and keep a full adjustment history. Stock only — no ledger / cash entries.
 */
$page_title = "Stock Adjustment";
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
requireRole(['admin']);

$ADJ_REASONS = [
    'Decrease' => ['Damaged / Broken', 'Expired', 'Lost / Theft', 'Count Correction (Less Found)', 'Sample / Free Given', 'Other'],
    'Increase' => ['Count Correction (Extra Found)', 'Found / Recovered', 'Other'],
];

if (!function_exists('ensureStockAdjustmentsTable')) {
    function ensureStockAdjustmentsTable($pdo) {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS stock_adjustments (
                id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
                adjustment_no VARCHAR(30) NOT NULL,
                adjustment_date DATE NOT NULL,
                product_id INT(11) NOT NULL,
                batch_id INT(11) NULL,
                batch_no VARCHAR(100) NULL,
                adjustment_type ENUM('Increase','Decrease') NOT NULL,
                quantity INT(11) NOT NULL,
                reason VARCHAR(100) NOT NULL,
                remarks TEXT NULL,
                unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0.00,
                total_value DECIMAL(14,2) NOT NULL DEFAULT 0.00,
                product_stock_before INT(11) NOT NULL DEFAULT 0,
                product_stock_after INT(11) NOT NULL DEFAULT 0,
                batch_stock_before INT(11) NOT NULL DEFAULT 0,
                batch_stock_after INT(11) NOT NULL DEFAULT 0,
                created_by INT(11) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_adjustment_no (adjustment_no),
                KEY idx_product (product_id),
                KEY idx_date (adjustment_date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }
}

if ($db_connected && $pdo) {
    try { ensureStockAdjustmentsTable($pdo); } catch (Exception $e) {}
}

// ------------------------------------------------------------------
// AJAX: product search
// ------------------------------------------------------------------
if (isset($_GET['action']) && $_GET['action'] === 'search_product') {
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/json');
    $q = trim($_GET['q'] ?? '');
    $res = [];
    if ($db_connected && $pdo && $q !== '') {
        try {
            $st = $pdo->prepare("
                SELECT p.id, p.name, p.product_code, p.generic_name, p.current_stock, p.stock_unit,
                       COALESCE((SELECT SUM(b.current_stock) FROM product_batches b WHERE b.product_id = p.id), 0) AS batch_total
                FROM products p
                WHERE p.name LIKE :l1 OR p.product_code LIKE :l2 OR p.generic_name LIKE :l3
                ORDER BY CASE WHEN p.name LIKE :s1 THEN 1 WHEN p.product_code LIKE :s2 THEN 2 ELSE 3 END, p.name ASC
                LIMIT 30
            ");
            $st->execute([':l1' => "%$q%", ':l2' => "%$q%", ':l3' => "%$q%", ':s1' => "$q%", ':s2' => "$q%"]);
            $res = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) { $res = []; }
    }
    echo json_encode($res);
    exit;
}

// ------------------------------------------------------------------
// AJAX: batch rows of a product (each row separately — same batch no can be two lots)
// ------------------------------------------------------------------
if (isset($_GET['action']) && $_GET['action'] === 'product_batches') {
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/json');
    $pid = intval($_GET['product_id'] ?? 0);
    $out = ['product' => null, 'batches' => []];
    if ($db_connected && $pdo && $pid > 0) {
        try {
            $st = $pdo->prepare("SELECT id, name, product_code, current_stock, stock_unit, purchase_price FROM products WHERE id = ?");
            $st->execute([$pid]);
            $out['product'] = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            $st = $pdo->prepare("SELECT id, batch_no, expiry_date, current_stock, purchase_price, status
                                 FROM product_batches WHERE product_id = ?
                                 ORDER BY (current_stock > 0) DESC, expiry_date ASC, id ASC");
            $st->execute([$pid]);
            $out['batches'] = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {}
    }
    echo json_encode($out);
    exit;
}

$message  = "";
$msg_type = "";

// ------------------------------------------------------------------
// Save adjustment
// ------------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['save_adjustment'])) {
    $product_id = intval($_POST['product_id'] ?? 0);
    $batch_id   = intval($_POST['batch_id'] ?? 0);
    $type       = trim($_POST['adjustment_type'] ?? '');
    $qty        = intval($_POST['quantity'] ?? 0);
    $reason     = trim($_POST['reason'] ?? '');
    $remarks    = trim($_POST['remarks'] ?? '');
    $adj_date   = trim($_POST['adjustment_date'] ?? date('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $adj_date)) $adj_date = date('Y-m-d');

    try {
        if (!$db_connected || !$pdo) throw new Exception("Database not connected.");
        if (!isset($ADJ_REASONS[$type])) throw new Exception("Please choose Increase or Decrease.");
        if ($product_id <= 0) throw new Exception("Please select a product.");
        if ($batch_id <= 0) throw new Exception("Please select a batch.");
        if ($qty <= 0) throw new Exception("Quantity must be 1 or more.");
        if (!in_array($reason, $ADJ_REASONS[$type], true)) throw new Exception("Please select a valid reason.");
        if ($reason === 'Other' && $remarks === '') throw new Exception("Please write remarks when the reason is 'Other'.");

        $pdo->beginTransaction();

        $st = $pdo->prepare("SELECT id, name, current_stock, purchase_price FROM products WHERE id = ? FOR UPDATE");
        $st->execute([$product_id]);
        $prod = $st->fetch(PDO::FETCH_ASSOC);
        if (!$prod) throw new Exception("Product not found.");

        $st = $pdo->prepare("SELECT id, batch_no, current_stock, purchase_price FROM product_batches WHERE id = ? AND product_id = ? FOR UPDATE");
        $st->execute([$batch_id, $product_id]);
        $batch = $st->fetch(PDO::FETCH_ASSOC);
        if (!$batch) throw new Exception("Batch not found for this product.");

        $p_before = (int)$prod['current_stock'];
        $b_before = (int)$batch['current_stock'];
        if ($type === 'Decrease') {
            if ($qty > $b_before) throw new Exception("Cannot decrease {$qty}: batch '{$batch['batch_no']}' has only {$b_before} in stock.");
            if ($qty > $p_before) throw new Exception("Cannot decrease {$qty}: '{$prod['name']}' shows only {$p_before} in stock.");
            $p_after = $p_before - $qty;
            $b_after = $b_before - $qty;
        } else {
            $p_after = $p_before + $qty;
            $b_after = $b_before + $qty;
        }

        // Value at this batch's cost (batch-wise costing), else product purchase price
        $unit_cost = (float)$batch['purchase_price'] > 0 ? (float)$batch['purchase_price'] : (float)$prod['purchase_price'];
        $total_value = round($unit_cost * $qty, 2);

        // Exact row (by id) — never every row that shares the batch number
        $pdo->prepare("UPDATE products SET current_stock = ? WHERE id = ?")->execute([$p_after, $product_id]);
        $pdo->prepare("UPDATE product_batches SET current_stock = ? WHERE id = ?")->execute([$b_after, $batch_id]);

        $next = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM stock_adjustments")->fetchColumn();
        $adj_no = 'ADJ-' . str_pad($next, 4, '0', STR_PAD_LEFT);
        $chk = $pdo->prepare("SELECT COUNT(*) FROM stock_adjustments WHERE adjustment_no = ?");
        while (true) {
            $chk->execute([$adj_no]);
            if ((int)$chk->fetchColumn() === 0) break;
            $next++;
            $adj_no = 'ADJ-' . str_pad($next, 4, '0', STR_PAD_LEFT);
        }

        $pdo->prepare("INSERT INTO stock_adjustments (
                           adjustment_no, adjustment_date, product_id, batch_id, batch_no, adjustment_type, quantity,
                           reason, remarks, unit_cost, total_value,
                           product_stock_before, product_stock_after, batch_stock_before, batch_stock_after, created_by
                       ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$adj_no, $adj_date, $product_id, $batch_id, $batch['batch_no'], $type, $qty,
                       $reason, $remarks !== '' ? $remarks : null, $unit_cost, $total_value,
                       $p_before, $p_after, $b_before, $b_after, $_SESSION['user_id'] ?? null]);
        $adj_id = (int)$pdo->lastInsertId();

        if (function_exists('logActivity')) {
            try { logActivity($pdo, 'Stock Adjustment', 'product', $adj_id, "{$adj_no}: {$type} {$qty} of {$prod['name']} (batch {$batch['batch_no']}) - {$reason}"); } catch (Exception $e) {}
        }

        $pdo->commit();
        $_SESSION['flash_message'] = "Stock adjustment {$adj_no} saved: {$type} {$qty} of {$prod['name']} (batch {$batch['batch_no']}). Product stock {$p_before} → {$p_after}.";
        $_SESSION['flash_type'] = 'success';
        while (ob_get_level() > 0) { ob_end_clean(); }
        header("Location: stock_adjustment.php");
        exit;
    } catch (Exception $e) {
        if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
        $message = "Error: " . htmlspecialchars($e->getMessage());
        $msg_type = "danger";
    }
}

// ------------------------------------------------------------------
// Delete (reverse) an adjustment
// ------------------------------------------------------------------
if (isset($_GET['action']) && $_GET['action'] === 'delete' && !empty($_GET['id']) && $db_connected && $pdo) {
    $del_id = intval($_GET['id']);
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare("SELECT * FROM stock_adjustments WHERE id = ? FOR UPDATE");
        $st->execute([$del_id]);
        $adj = $st->fetch(PDO::FETCH_ASSOC);
        if (!$adj) throw new Exception("Adjustment not found.");

        $qty = (int)$adj['quantity'];
        $st = $pdo->prepare("SELECT name, current_stock FROM products WHERE id = ? FOR UPDATE");
        $st->execute([(int)$adj['product_id']]);
        $prod = $st->fetch(PDO::FETCH_ASSOC);
        if (!$prod) throw new Exception("Product of this adjustment no longer exists.");

        $batch = null;
        if (!empty($adj['batch_id'])) {
            $st = $pdo->prepare("SELECT id, current_stock FROM product_batches WHERE id = ? FOR UPDATE");
            $st->execute([(int)$adj['batch_id']]);
            $batch = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        if ($adj['adjustment_type'] === 'Increase') {
            // Undo an increase = take the units back out; they must still be there
            if ((int)$prod['current_stock'] < $qty || ($batch && (int)$batch['current_stock'] < $qty)) {
                throw new Exception("Cannot delete {$adj['adjustment_no']}: the {$qty} units added have already been sold or used.");
            }
            $pdo->prepare("UPDATE products SET current_stock = current_stock - ? WHERE id = ?")->execute([$qty, (int)$adj['product_id']]);
            if ($batch) $pdo->prepare("UPDATE product_batches SET current_stock = current_stock - ? WHERE id = ?")->execute([$qty, (int)$batch['id']]);
        } else {
            $pdo->prepare("UPDATE products SET current_stock = current_stock + ? WHERE id = ?")->execute([$qty, (int)$adj['product_id']]);
            if ($batch) $pdo->prepare("UPDATE product_batches SET current_stock = current_stock + ? WHERE id = ?")->execute([$qty, (int)$batch['id']]);
        }

        $pdo->prepare("DELETE FROM stock_adjustments WHERE id = ?")->execute([$del_id]);
        if (function_exists('logActivity')) {
            try { logActivity($pdo, 'Stock Adjustment Deleted', 'product', $del_id, "{$adj['adjustment_no']} reversed: {$adj['adjustment_type']} {$qty} of {$prod['name']}"); } catch (Exception $e) {}
        }
        $pdo->commit();
        $_SESSION['flash_message'] = "Adjustment {$adj['adjustment_no']} deleted and stock reversed.";
        $_SESSION['flash_type'] = 'success';
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['flash_message'] = "Error: " . $e->getMessage();
        $_SESSION['flash_type'] = 'danger';
    }
    $back = $_GET;
    unset($back['action'], $back['id']);
    while (ob_get_level() > 0) { ob_end_clean(); }
    header("Location: stock_adjustment.php" . (!empty($back) ? '?' . http_build_query($back) : ''));
    exit;
}

if (!empty($_SESSION['flash_message']) && empty($message)) {
    $message  = htmlspecialchars($_SESSION['flash_message']);
    $msg_type = $_SESSION['flash_type'] ?? 'success';
    unset($_SESSION['flash_message'], $_SESSION['flash_type']);
}

// ------------------------------------------------------------------
// History with filters
// ------------------------------------------------------------------
$f_search = trim($_GET['search'] ?? '');
$f_type   = trim($_GET['type'] ?? '');
$f_from   = trim($_GET['date_from'] ?? '');
$f_to     = trim($_GET['date_to'] ?? '');

$where = ["1=1"];
$params = [];
if ($f_search !== '') {
    $where[] = "(sa.adjustment_no LIKE ? OR p.name LIKE ? OR p.product_code LIKE ? OR sa.batch_no LIKE ? OR sa.reason LIKE ? OR sa.remarks LIKE ?)";
    for ($i = 0; $i < 6; $i++) $params[] = "%$f_search%";
}
if (in_array($f_type, ['Increase', 'Decrease'], true)) { $where[] = "sa.adjustment_type = ?"; $params[] = $f_type; }
if ($f_from !== '') { $where[] = "sa.adjustment_date >= ?"; $params[] = $f_from; }
if ($f_to !== '')   { $where[] = "sa.adjustment_date <= ?"; $params[] = $f_to; }
$where_sql = implode(' AND ', $where);

$per_page = 30;
$page = max(1, intval($_GET['page'] ?? 1));
$offset = ($page - 1) * $per_page;
$history = [];
$total_rows = 0;
$sum = ['inc_qty' => 0, 'inc_val' => 0, 'dec_qty' => 0, 'dec_val' => 0];
if ($db_connected && $pdo) {
    try {
        $st = $pdo->prepare("SELECT COUNT(*),
                                    COALESCE(SUM(CASE WHEN sa.adjustment_type='Increase' THEN sa.quantity END),0),
                                    COALESCE(SUM(CASE WHEN sa.adjustment_type='Increase' THEN sa.total_value END),0),
                                    COALESCE(SUM(CASE WHEN sa.adjustment_type='Decrease' THEN sa.quantity END),0),
                                    COALESCE(SUM(CASE WHEN sa.adjustment_type='Decrease' THEN sa.total_value END),0)
                             FROM stock_adjustments sa LEFT JOIN products p ON p.id = sa.product_id
                             WHERE $where_sql");
        $st->execute($params);
        $r = $st->fetch(PDO::FETCH_NUM);
        $total_rows = (int)$r[0];
        $sum = ['inc_qty' => (int)$r[1], 'inc_val' => (float)$r[2], 'dec_qty' => (int)$r[3], 'dec_val' => (float)$r[4]];

        $st = $pdo->prepare("SELECT sa.*, p.name AS product_name, p.product_code, p.stock_unit, u.full_name AS user_name
                             FROM stock_adjustments sa
                             LEFT JOIN products p ON p.id = sa.product_id
                             LEFT JOIN users u ON u.id = sa.created_by
                             WHERE $where_sql
                             ORDER BY sa.adjustment_date DESC, sa.id DESC
                             LIMIT $per_page OFFSET $offset");
        $st->execute($params);
        $history = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}
}
$total_pages = max(1, (int)ceil($total_rows / $per_page));

$post_type = $_POST['adjustment_type'] ?? 'Decrease';

// After a failed save, re-select the product and batch the user had chosen
$posted_product = null;
$posted_batch_id = 0;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $msg_type === 'danger' && intval($_POST['product_id'] ?? 0) > 0 && $db_connected && $pdo) {
    try {
        $st = $pdo->prepare("SELECT id, name, product_code, generic_name, current_stock, stock_unit FROM products WHERE id = ?");
        $st->execute([intval($_POST['product_id'])]);
        $posted_product = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        $posted_batch_id = intval($_POST['batch_id'] ?? 0);
    } catch (Exception $e) {}
}

require_once __DIR__ . '/../../includes/header.php';
?>

<style>
    .page-title-badge {
        width: 48px; height: 48px; border-radius: 12px;
        background: linear-gradient(135deg, #10b981 0%, #059669 100%);
        color: #fff; display: flex; align-items: center; justify-content: center;
        font-size: 1.3rem; box-shadow: 0 4px 14px rgba(16, 185, 129, 0.25);
    }
    .adj-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; box-shadow: 0 4px 24px rgba(15, 23, 42, 0.04); }
    .section-tag {
        font-size: 0.78rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.6px; color: #059669;
        display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px;
        background: rgba(16, 185, 129, 0.1); border-radius: 20px; margin-bottom: 12px;
    }
    .type-toggle .btn { min-width: 150px; font-weight: 700; cursor: pointer; margin-bottom: 0; }
    .type-toggle input:checked + .btn-outline-danger { background: #dc3545; border-color: #dc3545; color: #fff; }
    .type-toggle input:checked + .btn-outline-success { background: #10b981; border-color: #10b981; color: #fff; }
    .adj-search-box { position: relative; }
    .adj-results {
        position: absolute; top: 100%; left: 0; right: 0; z-index: 1050; max-height: 320px; overflow-y: auto;
        background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; box-shadow: 0 10px 30px rgba(15, 23, 42, 0.12); margin-top: 4px;
    }
    .adj-item { padding: 10px 14px; border-bottom: 1px solid #f1f5f9; cursor: pointer; }
    .adj-item:last-child { border-bottom: none; }
    .adj-item:hover, .adj-item.active { background: #ecfdf5; }
    .stock-box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; padding: 12px 14px; }
    .stock-box .num { font-family: monospace; font-size: 1.25rem; font-weight: 700; }
    .table-adj th {
        background: #f8fafc; font-size: 0.75rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.4px;
        color: #475569; padding: 10px; border-bottom: 2px solid #e2e8f0; white-space: nowrap;
    }
    .table-adj td { padding: 9px 10px; vertical-align: middle; border-bottom: 1px solid #f1f5f9; font-size: 0.88rem; }
    .sum-tile { border: 1px solid #e2e8f0; border-radius: 12px; padding: 10px 14px; background: #fff; }
</style>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
    <div class="d-flex align-items-center gap-3">
        <div class="page-title-badge"><i class="fas fa-balance-scale"></i></div>
        <div>
            <h4 class="fw-bold mb-0 text-dark">Stock Adjustment</h4>
            <p class="text-muted small mb-0">Correct product stock batch-wise for damaged, expired, lost or miscounted items. Every change is kept in the history below.</p>
        </div>
    </div>
    <a href="#adjHistory" class="btn btn-outline-success bg-white shadow-sm px-3 rounded-3 fw-bold">
        <i class="fas fa-history me-1"></i> Adjustment History
    </a>
</div>

<?php if (!empty($message)): ?>
    <div class="alert alert-<?= $msg_type ?> alert-dismissible fade show border-0 shadow-sm rounded-3 d-flex align-items-center mb-4" role="alert">
        <i class="fas <?= $msg_type === 'success' ? 'fa-check-circle text-success' : 'fa-exclamation-triangle text-danger' ?> me-2 mr-2"></i>
        <div class="fw-medium"><?= $message ?></div>
        <button type="button" class="close ml-auto btn-close" data-dismiss="alert" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<!-- New Adjustment -->
<form method="POST" action="stock_adjustment.php" id="adjForm" autocomplete="off" class="adj-card p-4 p-md-5 mb-4">
    <input type="hidden" name="product_id" id="adjProductId" value="">

    <div class="section-tag"><i class="fas fa-plus-circle"></i> NEW ADJUSTMENT</div>

    <div class="row g-3 mb-3">
        <div class="col-lg-7">
            <label class="form-label small fw-bold text-muted mb-1">Adjustment Type <span class="text-danger">*</span></label>
            <div class="btn-group type-toggle w-100" role="group">
                <input type="radio" class="btn-check d-none" name="adjustment_type" id="typeDec" value="Decrease" <?= $post_type !== 'Increase' ? 'checked' : '' ?>>
                <label class="btn btn-outline-danger" for="typeDec"><i class="fas fa-minus-circle mr-1"></i> Decrease Stock</label>
                <input type="radio" class="btn-check d-none" name="adjustment_type" id="typeInc" value="Increase" <?= $post_type === 'Increase' ? 'checked' : '' ?>>
                <label class="btn btn-outline-success" for="typeInc"><i class="fas fa-plus-circle mr-1"></i> Increase Stock</label>
            </div>
        </div>
        <div class="col-lg-5">
            <label class="form-label small fw-bold text-muted mb-1">Date <span class="text-danger">*</span></label>
            <input type="date" name="adjustment_date" class="form-control" value="<?= htmlspecialchars($_POST['adjustment_date'] ?? date('Y-m-d')) ?>" required>
        </div>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-lg-7">
            <label class="form-label small fw-bold text-muted mb-1">Product <span class="text-danger">*</span></label>
            <div class="adj-search-box">
                <div class="input-group">
                    <span class="input-group-text bg-white text-success"><i class="fas fa-search"></i></span>
                    <input type="text" id="adjProductSearch" class="form-control fw-semibold" placeholder="Search product by name, code or generic name...">
                </div>
                <div id="adjProductResults" class="adj-results d-none"></div>
            </div>
            <div id="adjProductSelected" class="small fw-semibold text-success mt-1"></div>
        </div>
        <div class="col-lg-5">
            <label class="form-label small fw-bold text-muted mb-1">Batch <span class="text-danger">*</span></label>
            <select name="batch_id" id="adjBatch" class="form-select" required disabled>
                <option value="">Select a product first</option>
            </select>
        </div>
    </div>

    <div class="row g-3 mb-3 d-none" id="adjStockRow">
        <div class="col-md-3"><div class="stock-box"><div class="small text-muted fw-bold">Product Stock</div><div class="num" id="sbProduct">-</div></div></div>
        <div class="col-md-3"><div class="stock-box"><div class="small text-muted fw-bold">Selected Batch Stock</div><div class="num" id="sbBatch">-</div></div></div>
        <div class="col-md-3"><div class="stock-box"><div class="small text-muted fw-bold">Batch Rate</div><div class="num" id="sbRate">-</div></div></div>
        <div class="col-md-3"><div class="stock-box"><div class="small text-muted fw-bold">After Adjustment</div><div class="num" id="sbAfter">-</div><div class="small text-muted" id="sbAfterBatch"></div></div></div>
        <div class="col-12 d-none" id="sbMismatch">
            <div class="alert alert-warning py-2 mb-0 small">
                <i class="fas fa-exclamation-triangle mr-1"></i>
                Product stock (<strong id="mmProduct"></strong>) and the total of its batches (<strong id="mmBatches"></strong>) are different. The adjustment changes both by the same quantity.
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <label class="form-label small fw-bold text-muted mb-1">Quantity <span class="text-danger">*</span></label>
            <input type="number" name="quantity" id="adjQty" class="form-control fw-bold text-center" min="1" step="1" value="<?= intval($_POST['quantity'] ?? 0) ?: '' ?>" required>
            <div class="small text-muted mt-1" id="adjQtyHint"></div>
        </div>
        <div class="col-md-4">
            <label class="form-label small fw-bold text-muted mb-1">Reason <span class="text-danger">*</span></label>
            <select name="reason" id="adjReason" class="form-select" required></select>
        </div>
        <div class="col-md-5">
            <label class="form-label small fw-bold text-muted mb-1">Remarks <span class="text-muted fw-normal" id="remarksHint">(optional)</span></label>
            <input type="text" name="remarks" id="adjRemarks" class="form-control" maxlength="500" placeholder="e.g. 3 strips broken during unloading" value="<?= htmlspecialchars($_POST['remarks'] ?? '') ?>">
        </div>
    </div>

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 pt-3 border-top">
        <div class="fw-bold">Adjustment Value: <span class="font-monospace fs-5" id="adjValue">Rs. 0.00</span></div>
        <button type="submit" name="save_adjustment" class="btn btn-success px-5 fw-bold shadow-sm text-uppercase">
            <i class="fas fa-check mr-1"></i> Save Adjustment
        </button>
    </div>
</form>

<!-- History -->
<div class="adj-card p-4 mb-4" id="adjHistory">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div class="section-tag mb-0"><i class="fas fa-history"></i> ADJUSTMENT HISTORY</div>
        <div class="small text-muted"><?= number_format($total_rows) ?> record(s)</div>
    </div>

    <form method="GET" action="stock_adjustment.php#adjHistory" class="row g-2 align-items-end mb-3">
        <div class="col-md-4">
            <label class="form-label small fw-bold text-muted mb-1">Search</label>
            <input type="text" name="search" class="form-control form-control-sm" placeholder="ADJ no, product, batch, reason..." value="<?= htmlspecialchars($f_search) ?>">
        </div>
        <div class="col-md-2">
            <label class="form-label small fw-bold text-muted mb-1">Type</label>
            <select name="type" class="form-select form-select-sm">
                <option value="">All</option>
                <option value="Decrease" <?= $f_type === 'Decrease' ? 'selected' : '' ?>>Decrease</option>
                <option value="Increase" <?= $f_type === 'Increase' ? 'selected' : '' ?>>Increase</option>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small fw-bold text-muted mb-1">From</label>
            <input type="date" name="date_from" class="form-control form-control-sm" value="<?= htmlspecialchars($f_from) ?>">
        </div>
        <div class="col-md-2">
            <label class="form-label small fw-bold text-muted mb-1">To</label>
            <input type="date" name="date_to" class="form-control form-control-sm" value="<?= htmlspecialchars($f_to) ?>">
        </div>
        <div class="col-md-2 d-flex gap-2">
            <button type="submit" class="btn btn-sm btn-success w-100 fw-bold"><i class="fas fa-filter"></i> Filter</button>
            <a href="stock_adjustment.php#adjHistory" class="btn btn-sm btn-outline-secondary" title="Reset"><i class="fas fa-undo"></i></a>
        </div>
    </form>

    <div class="row g-2 mb-3">
        <div class="col-md-6"><div class="sum-tile d-flex justify-content-between"><span class="text-danger fw-bold"><i class="fas fa-minus-circle mr-1"></i> Decreased</span><span class="font-monospace fw-bold"><?= number_format($sum['dec_qty']) ?> units &bull; Rs. <?= number_format($sum['dec_val'], 2) ?></span></div></div>
        <div class="col-md-6"><div class="sum-tile d-flex justify-content-between"><span class="text-success fw-bold"><i class="fas fa-plus-circle mr-1"></i> Increased</span><span class="font-monospace fw-bold"><?= number_format($sum['inc_qty']) ?> units &bull; Rs. <?= number_format($sum['inc_val'], 2) ?></span></div></div>
    </div>

    <div class="table-responsive border rounded-3">
        <table class="table table-adj mb-0">
            <thead>
                <tr>
                    <th>ADJ #</th>
                    <th>Date</th>
                    <th style="min-width: 200px;">Product</th>
                    <th>Batch</th>
                    <th class="text-center">Type</th>
                    <th class="text-center">Qty</th>
                    <th class="text-center">Product Stock</th>
                    <th class="text-center">Batch Stock</th>
                    <th class="text-end">Value</th>
                    <th>Reason</th>
                    <th>By</th>
                    <th class="text-center">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($history)): ?>
                    <tr><td colspan="12" class="text-center text-muted py-5"><i class="fas fa-box-open fa-2x d-block mb-2 text-secondary"></i>No stock adjustments found.</td></tr>
                <?php else: foreach ($history as $h): $inc = $h['adjustment_type'] === 'Increase'; ?>
                    <tr>
                        <td class="font-monospace fw-bold text-nowrap"><?= htmlspecialchars($h['adjustment_no']) ?></td>
                        <td class="text-nowrap"><?= date('d M Y', strtotime($h['adjustment_date'])) ?></td>
                        <td>
                            <div class="fw-semibold text-dark"><?= htmlspecialchars($h['product_name'] ?? 'Deleted product') ?></div>
                            <small class="text-muted"><?= htmlspecialchars($h['product_code'] ?? '') ?></small>
                        </td>
                        <td class="font-monospace"><?= htmlspecialchars($h['batch_no'] ?? '-') ?></td>
                        <td class="text-center"><span class="badge <?= $inc ? 'badge-success bg-success' : 'badge-danger bg-danger' ?> text-white"><?= $inc ? 'Increase' : 'Decrease' ?></span></td>
                        <td class="text-center font-monospace fw-bold <?= $inc ? 'text-success' : 'text-danger' ?>"><?= $inc ? '+' : '-' ?><?= (int)$h['quantity'] ?></td>
                        <td class="text-center font-monospace text-nowrap"><?= (int)$h['product_stock_before'] ?> → <strong><?= (int)$h['product_stock_after'] ?></strong></td>
                        <td class="text-center font-monospace text-nowrap"><?= (int)$h['batch_stock_before'] ?> → <strong><?= (int)$h['batch_stock_after'] ?></strong></td>
                        <td class="text-end font-monospace text-nowrap">Rs. <?= number_format((float)$h['total_value'], 2) ?></td>
                        <td>
                            <div><?= htmlspecialchars($h['reason']) ?></div>
                            <?php if (!empty($h['remarks'])): ?><small class="text-muted"><?= htmlspecialchars($h['remarks']) ?></small><?php endif; ?>
                        </td>
                        <td class="small text-muted text-nowrap"><?= htmlspecialchars($h['user_name'] ?? '-') ?></td>
                        <td class="text-center">
                            <a href="stock_adjustment.php?<?= htmlspecialchars(http_build_query(array_merge($_GET, ['action' => 'delete', 'id' => $h['id']]))) ?>"
                               class="btn btn-sm btn-outline-danger"
                               title="Delete & reverse stock"
                               onclick="return confirm('Delete <?= htmlspecialchars($h['adjustment_no']) ?>? The stock change will be reversed.');">
                                <i class="fas fa-trash-alt"></i>
                            </a>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($total_pages > 1): ?>
        <nav class="mt-3">
            <ul class="pagination pagination-sm justify-content-center mb-0">
                <?php for ($p = 1; $p <= $total_pages; $p++): ?>
                    <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                        <a class="page-link" href="stock_adjustment.php?<?= htmlspecialchars(http_build_query(array_merge($_GET, ['page' => $p]))) ?>#adjHistory"><?= $p ?></a>
                    </li>
                <?php endfor; ?>
            </ul>
        </nav>
    <?php endif; ?>
</div>

<script>
(function() {
    const REASONS = <?= json_encode($ADJ_REASONS) ?>;
    const POSTED_REASON = <?= json_encode($_POST['reason'] ?? '') ?>;
    const POSTED_PRODUCT = <?= json_encode($posted_product) ?>;
    const POSTED_BATCH = <?= (int)$posted_batch_id ?>;
    const search = document.getElementById('adjProductSearch');
    const results = document.getElementById('adjProductResults');
    const batchSel = document.getElementById('adjBatch');
    const qtyEl = document.getElementById('adjQty');
    const reasonSel = document.getElementById('adjReason');
    let product = null;
    let timer = null;

    const esc = s => String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    const money = n => 'Rs. ' + (parseFloat(n) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const type = () => document.querySelector('input[name="adjustment_type"]:checked').value;

    function fillReasons() {
        const keep = reasonSel.value || POSTED_REASON;
        reasonSel.innerHTML = '<option value="">-- Select reason --</option>' + REASONS[type()].map(r => `<option value="${esc(r)}">${esc(r)}</option>`).join('');
        if (REASONS[type()].includes(keep)) reasonSel.value = keep;
        toggleRemarks();
    }
    function toggleRemarks() {
        const need = reasonSel.value === 'Other';
        document.getElementById('adjRemarks').required = need;
        document.getElementById('remarksHint').textContent = need ? '(required)' : '(optional)';
    }

    function refresh() {
        const opt = batchSel.options[batchSel.selectedIndex];
        const has = product && opt && opt.value;
        document.getElementById('adjStockRow').classList.toggle('d-none', !product);
        if (!product) return;
        const pStock = parseInt(product.current_stock) || 0;
        document.getElementById('sbProduct').textContent = pStock + ' ' + (product.stock_unit || '');
        const bStock = has ? parseInt(opt.dataset.stock) || 0 : 0;
        const rate = has ? parseFloat(opt.dataset.rate) || 0 : 0;
        document.getElementById('sbBatch').textContent = has ? bStock : '-';
        document.getElementById('sbRate').textContent = has ? money(rate) : '-';
        const q = parseInt(qtyEl.value) || 0;
        const dec = type() === 'Decrease';
        if (has) {
            const maxDec = Math.min(bStock, pStock);
            qtyEl.max = dec ? maxDec : '';
            document.getElementById('adjQtyHint').textContent = dec ? ('Max ' + maxDec) : '';
            const pAfter = dec ? pStock - q : pStock + q;
            const bAfter = dec ? bStock - q : bStock + q;
            document.getElementById('sbAfter').textContent = pAfter;
            document.getElementById('sbAfter').className = 'num ' + (dec ? 'text-danger' : 'text-success');
            document.getElementById('sbAfterBatch').textContent = 'Batch: ' + bAfter;
            document.getElementById('adjValue').textContent = (dec ? '- ' : '+ ') + money(q * rate);
            document.getElementById('adjValue').className = 'font-monospace fs-5 ' + (dec ? 'text-danger' : 'text-success');
        } else {
            document.getElementById('sbAfter').textContent = '-';
            document.getElementById('sbAfterBatch').textContent = '';
            document.getElementById('adjValue').textContent = 'Rs. 0.00';
        }
        const bt = parseInt(product.batch_total);
        const mm = !isNaN(bt) && bt !== pStock;
        document.getElementById('sbMismatch').classList.toggle('d-none', !mm);
        if (mm) { document.getElementById('mmProduct').textContent = pStock; document.getElementById('mmBatches').textContent = bt; }
    }

    function loadBatches(pid, preBatch) {
        batchSel.disabled = true;
        batchSel.innerHTML = '<option value="">Loading batches...</option>';
        fetch('stock_adjustment.php?action=product_batches&product_id=' + encodeURIComponent(pid))
            .then(r => r.json())
            .then(data => {
                if (data.product) { product.current_stock = data.product.current_stock; product.stock_unit = data.product.stock_unit; }
                const list = data.batches || [];
                product.batch_total = list.reduce((a, b) => a + (parseInt(b.current_stock) || 0), 0);
                if (list.length === 0) {
                    batchSel.innerHTML = '<option value="">No batch found — add stock via Opening Stock first</option>';
                    refresh();
                    return;
                }
                const counts = {};
                list.forEach(b => { counts[b.batch_no] = (counts[b.batch_no] || 0) + 1; });
                batchSel.innerHTML = '<option value="">-- Select batch --</option>' + list.map(b => {
                    const expYm = (b.expiry_date && b.expiry_date !== '0000-00-00') ? String(b.expiry_date).match(/^(\d{4})-(\d{2})/) : null;
                    const exp = expYm ? (' • Exp ' + expYm[2] + '/' + expYm[1]) : '';
                    const lot = counts[b.batch_no] > 1 ? ' • Rate ' + parseFloat(b.purchase_price || 0).toFixed(2) : '';
                    return `<option value="${b.id}" data-stock="${parseInt(b.current_stock) || 0}" data-rate="${parseFloat(b.purchase_price) || 0}">${esc(b.batch_no)} — Stock ${parseInt(b.current_stock) || 0}${esc(exp)}${esc(lot)}</option>`;
                }).join('');
                batchSel.disabled = false;
                const withStock = list.filter(b => parseInt(b.current_stock) > 0);
                if (preBatch && list.some(b => parseInt(b.id) === preBatch)) batchSel.value = preBatch;
                else if (list.length === 1) batchSel.value = list[0].id;
                else if (withStock.length === 1) batchSel.value = withStock[0].id;
                refresh();
            })
            .catch(() => { batchSel.innerHTML = '<option value="">Failed to load batches</option>'; });
    }

    function pick(p, preBatch) {
        product = p;
        document.getElementById('adjProductId').value = p.id;
        search.value = p.name;
        document.getElementById('adjProductSelected').textContent = 'Selected: ' + p.name + (p.product_code ? ' (' + p.product_code + ')' : '');
        results.classList.add('d-none');
        loadBatches(p.id, preBatch || 0);
    }

    function runSearch(q) {
        if (q === '') { results.classList.add('d-none'); return; }
        results.innerHTML = '<div class="p-3 text-muted small"><i class="fas fa-spinner fa-spin mr-1"></i> Searching...</div>';
        results.classList.remove('d-none');
        fetch('stock_adjustment.php?action=search_product&q=' + encodeURIComponent(q))
            .then(r => r.json())
            .then(list => {
                results.innerHTML = '';
                if (!list.length) { results.innerHTML = '<div class="p-3 text-muted text-center small">No product found.</div>'; return; }
                list.forEach((p, i) => {
                    const d = document.createElement('div');
                    d.className = 'adj-item d-flex justify-content-between align-items-center' + (i === 0 ? ' active' : '');
                    d.innerHTML = `<div><strong class="text-dark d-block">${esc(p.name)}</strong><small class="text-muted">${esc(p.product_code || '')}${p.generic_name ? ' • ' + esc(p.generic_name) : ''}</small></div>
                                   <span class="badge bg-light text-secondary border font-monospace">Stock: ${parseInt(p.current_stock) || 0}</span>`;
                    d.addEventListener('click', () => pick(p));
                    results.appendChild(d);
                });
            })
            .catch(() => { results.innerHTML = '<div class="p-3 text-danger small">Search failed.</div>'; });
    }

    search.addEventListener('input', function() {
        if (product && this.value !== product.name) {
            product = null;
            document.getElementById('adjProductId').value = '';
            document.getElementById('adjProductSelected').textContent = '';
            batchSel.innerHTML = '<option value="">Select a product first</option>';
            batchSel.disabled = true;
            refresh();
        }
        clearTimeout(timer);
        const q = this.value.trim();
        timer = setTimeout(() => runSearch(q), 200);
    });
    search.addEventListener('keydown', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            const first = results.querySelector('.adj-item.active');
            if (first && !results.classList.contains('d-none')) first.click();
        } else if (e.key === 'Escape') results.classList.add('d-none');
    });
    document.addEventListener('click', e => { if (!results.contains(e.target) && e.target !== search) results.classList.add('d-none'); });

    batchSel.addEventListener('change', refresh);
    qtyEl.addEventListener('input', refresh);
    reasonSel.addEventListener('change', toggleRemarks);
    document.querySelectorAll('input[name="adjustment_type"]').forEach(r => r.addEventListener('change', () => { fillReasons(); refresh(); }));

    document.getElementById('adjForm').addEventListener('submit', function(e) {
        const q = parseInt(qtyEl.value) || 0;
        const opt = batchSel.options[batchSel.selectedIndex];
        if (!product) { e.preventDefault(); alert('Please select a product.'); return; }
        if (!opt || !opt.value) { e.preventDefault(); alert('Please select a batch.'); return; }
        if (q <= 0) { e.preventDefault(); alert('Please enter a quantity of 1 or more.'); return; }
        if (type() === 'Decrease') {
            const max = Math.min(parseInt(opt.dataset.stock) || 0, parseInt(product.current_stock) || 0);
            if (q > max) { e.preventDefault(); alert('Cannot decrease more than ' + max + '.'); return; }
        }
        if (!reasonSel.value) { e.preventDefault(); alert('Please select a reason.'); return; }
        const t = type() === 'Decrease' ? 'DECREASE' : 'INCREASE';
        if (!confirm(t + ' ' + q + ' of ' + product.name + ' (batch ' + opt.text.split(' — ')[0] + ')?')) e.preventDefault();
    });

    fillReasons();
    if (POSTED_PRODUCT) pick(POSTED_PRODUCT, POSTED_BATCH);
})();
</script>

<?php require_once __DIR__ . '/../../includes/footer.php';
if (ob_get_level()) { ob_end_flush(); }
