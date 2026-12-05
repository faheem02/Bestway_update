<?php
/**
 * Bestway Wholesale Distribution - Purchase Return History (Debit Notes)
 * Complete log of returned medicines, debit notes, refunded amounts & supplier adjustments
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';

requireRole(['admin']);

// AJAX Endpoint: Fetch Return Details for Modal
if (isset($_GET['action']) && $_GET['action'] === 'get_details' && !empty($_GET['id'])) {
    header('Content-Type: application/json; charset=utf-8');
    $ret_id = intval($_GET['id']);
    $data = ['success' => false];

    if ($db_connected && $pdo && $ret_id > 0) {
        try {
            $stmt_ret = $pdo->prepare("
                SELECT pr.*, 
                       p.bill_no, 
                       p.purchase_date,
                       s.name as supplier_name, 
                       s.company_name as supplier_company,
                       s.phone as supplier_phone,
                       s.address as supplier_address,
                       u.username as created_by_name
                FROM purchase_returns pr
                LEFT JOIN purchases p ON p.id = pr.purchase_id
                LEFT JOIN suppliers s ON s.id = pr.supplier_id
                LEFT JOIN users u ON u.id = pr.created_by
                WHERE pr.id = ?
            ");
            $stmt_ret->execute([$ret_id]);
            $return = $stmt_ret->fetch(PDO::FETCH_ASSOC);

            if ($return) {
                $stmt_items = $pdo->prepare("
                    SELECT pri.*, 
                           COALESCE(NULLIF(prod.name, ''), 'Medicine') as product_name,
                           prod.product_code,
                           prod.stock_unit
                    FROM purchase_return_items pri
                    LEFT JOIN products prod ON prod.id = pri.product_id
                    WHERE pri.purchase_return_id = ?
                    ORDER BY pri.id ASC
                ");
                $stmt_items->execute([$ret_id]);
                $items = $stmt_items->fetchAll(PDO::FETCH_ASSOC);

                $return['items'] = $items;
                $data = ['success' => true, 'return' => $return];
            }
        } catch (Exception $e) {
            $data = ['success' => false, 'message' => $e->getMessage()];
        }
    }
    echo json_encode($data);
    exit;
}

// Handle Delete / Cancel Return Action (Revert Stock & Financial Balance)
$message = "";
$msg_type = "";
if (isset($_GET['action']) && $_GET['action'] === 'delete' && !empty($_GET['id'])) {
    $del_id = intval($_GET['id']);
    if ($db_connected && $pdo) {
        try {
            $pdo->beginTransaction();

            $stmt_ret = $pdo->prepare("SELECT * FROM purchase_returns WHERE id = ?");
            $stmt_ret->execute([$del_id]);
            $ret_data = $stmt_ret->fetch(PDO::FETCH_ASSOC);

            if ($ret_data) {
                // Fetch return items to revert stock back into warehouse
                $stmt_ritems = $pdo->prepare("SELECT product_id, batch_no, quantity, total_price FROM purchase_return_items WHERE purchase_return_id = ?");
                $stmt_ritems->execute([$del_id]);
                $ritems = $stmt_ritems->fetchAll(PDO::FETCH_ASSOC);

                $stmt_add_stock = $pdo->prepare("UPDATE products SET current_stock = current_stock + ? WHERE id = ?");

                foreach ($ritems as $ri) {
                    $stmt_add_stock->execute([$ri['quantity'], $ri['product_id']]);
                    if (!empty($ri['batch_no'])) {
                        // into one row only (a batch number can exist in two rows)
                        adjustBatchStock($pdo, $ri['product_id'], $ri['batch_no'], (int)$ri['quantity']);
                    }
                }

                $sup_id = intval($ret_data['supplier_id']);
                $ret_amt = floatval($ret_data['total_amount']);

                // Undo refund money from cash/bank
                if (function_exists('reverseReturnRefund')) {
                    reverseReturnRefund($pdo, $del_id, 'purchase_return');
                }
                if (($ret_data['payment_method'] ?? '') === 'Cash Refund' && !empty($ret_data['cash_account_id'])) {
                    $pdo->prepare("UPDATE cash_accounts SET balance = balance - ? WHERE id = ?")->execute([$ret_amt, (int)$ret_data['cash_account_id']]);
                } elseif (($ret_data['payment_method'] ?? '') === 'Bank Refund' && !empty($ret_data['bank_account_id'])) {
                    $pdo->prepare("UPDATE bank_accounts SET current_balance = current_balance - ? WHERE id = ?")->execute([$ret_amt, (int)$ret_data['bank_account_id']]);
                }

                // Delete items & return record
                $pdo->prepare("DELETE FROM purchase_return_items WHERE purchase_return_id = ?")->execute([$del_id]);
                $pdo->prepare("DELETE FROM purchase_returns WHERE id = ?")->execute([$del_id]);

                // Sync supplier ledger & balance
                if ($sup_id > 0) {
                    if (function_exists('syncSupplierLedger')) {
                        syncSupplierLedger($pdo, $sup_id);
                    } elseif (function_exists('updateSupplierBalance')) {
                        updateSupplierBalance($pdo, $sup_id);
                    }
                }

                $pdo->commit();
                $message = "Purchase Return #{$ret_data['return_no']} cancelled successfully. Returned stock and supplier balance have been restored.";
                $msg_type = "success";
            } else {
                throw new Exception("Purchase Return record not found.");
            }
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $message = "Error cancelling return: " . $e->getMessage();
            $msg_type = "danger";
        }
    }
}

// Filter Parameters
$search        = trim($_GET['search'] ?? '');
$supplier_id   = intval($_GET['supplier_id'] ?? 0);
$refund_method = trim($_GET['refund_method'] ?? '');
$status        = trim($_GET['status'] ?? '');
$start_date    = trim($_GET['start_date'] ?? '');
$end_date      = trim($_GET['end_date'] ?? '');

$where = ["1=1"];
$params = [];

if (!empty($search)) {
    $where[] = "(pr.return_no LIKE ? OR p.bill_no LIKE ? OR s.name LIKE ? OR s.company_name LIKE ? OR pr.reason LIKE ? OR EXISTS (
        SELECT 1 FROM purchase_return_items pri_s 
        JOIN products prod_s ON prod_s.id = pri_s.product_id 
        WHERE pri_s.purchase_return_id = pr.id 
          AND (prod_s.name LIKE ? OR pri_s.batch_no LIKE ?)
    ))";
    $term = "%$search%";
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
}

if ($supplier_id > 0) {
    $where[] = "pr.supplier_id = ?";
    $params[] = $supplier_id;
}

if (!empty($refund_method)) {
    $where[] = "pr.payment_method = ?";
    $params[] = $refund_method;
}

if (!empty($status)) {
    $where[] = "pr.status = ?";
    $params[] = $status;
}

if (!empty($start_date)) {
    $where[] = "pr.return_date >= ?";
    $params[] = $start_date;
}

if (!empty($end_date)) {
    $where[] = "pr.return_date <= ?";
    $params[] = $end_date;
}

$where_sql = implode(" AND ", $where);

// KPI Overview Metrics
$kpi_total_returns = 0;
$kpi_total_amount  = 0.0;
$kpi_total_items   = 0;
$kpi_month_amount  = 0.0;

if ($db_connected && $pdo) {
    try {
        $kpi_stmt = $pdo->query("
            SELECT 
                COUNT(DISTINCT pr.id) as total_count,
                COALESCE(SUM(pr.total_amount), 0) as total_amt,
                COALESCE(SUM(pri.quantity), 0) as total_qty,
                COALESCE(SUM(CASE WHEN pr.return_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN pr.total_amount ELSE 0 END), 0) as month_amt
            FROM purchase_returns pr
            LEFT JOIN purchase_return_items pri ON pri.purchase_return_id = pr.id
        ");
        $kpi = $kpi_stmt->fetch(PDO::FETCH_ASSOC);
        if ($kpi) {
            $kpi_total_returns = intval($kpi['total_count']);
            $kpi_total_amount  = floatval($kpi['total_amt']);
            $kpi_total_items   = intval($kpi['total_qty']);
            $kpi_month_amount  = floatval($kpi['month_amt']);
        }
    } catch (Exception $e) {}
}

// Pagination setup
$page = max(1, intval($_GET['page'] ?? 1));
$limit = 25;
$offset = ($page - 1) * $limit;
$total_rows = 0;
$total_pages = 1;
$returns_list = [];

if ($db_connected && $pdo) {
    try {
        // Count total matching records
        $count_stmt = $pdo->prepare("
            SELECT COUNT(DISTINCT pr.id) 
            FROM purchase_returns pr
            LEFT JOIN purchases p ON p.id = pr.purchase_id
            LEFT JOIN suppliers s ON s.id = pr.supplier_id
            WHERE $where_sql
        ");
        $count_stmt->execute($params);
        $total_rows = intval($count_stmt->fetchColumn());
        $total_pages = max(1, ceil($total_rows / $limit));

        // Fetch paginated returns list with item details
        $list_stmt = $pdo->prepare("
            SELECT pr.*, 
                   p.bill_no, 
                   p.purchase_date,
                   s.name as supplier_name, 
                   s.company_name as supplier_company,
                   s.phone as supplier_phone,
                   u.username as created_by_name,
                   COUNT(pri.id) as item_count,
                   COALESCE(SUM(pri.quantity), 0) as total_qty,
                   GROUP_CONCAT(CONCAT(prod.name, ' (', pri.quantity, ')') SEPARATOR ', ') as items_summary
            FROM purchase_returns pr
            LEFT JOIN purchases p ON p.id = pr.purchase_id
            LEFT JOIN suppliers s ON s.id = pr.supplier_id
            LEFT JOIN users u ON u.id = pr.created_by
            LEFT JOIN purchase_return_items pri ON pri.purchase_return_id = pr.id
            LEFT JOIN products prod ON prod.id = pri.product_id
            WHERE $where_sql
            GROUP BY pr.id
            ORDER BY pr.return_date DESC, pr.id DESC
            LIMIT $offset, $limit
        ");
        $list_stmt->execute($params);
        $returns_list = $list_stmt->fetchAll(PDO::FETCH_ASSOC);

    } catch (Exception $e) {}
}

// Fetch all active suppliers for filter dropdown
$suppliers_filter = [];
if ($db_connected && $pdo) {
    try {
        $suppliers_filter = $pdo->query("SELECT id, name, company_name FROM suppliers ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}
}

$page_title = "Purchase Return History";
$compact_page_heading = true;
$hide_topbar_title = true;
require_once __DIR__ . '/../../includes/header.php';
?>

<style>
    .kpi-card {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 14px;
        padding: 18px 20px;
        box-shadow: 0 1px 3px rgba(0,0,0,0.04);
        display: flex;
        align-items: center;
        gap: 16px;
        height: 100%;
        transition: transform 0.15s ease, box-shadow 0.15s ease;
    }
    .kpi-card:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(0,0,0,0.08);
    }
    .kpi-icon {
        width: 48px;
        height: 48px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.3rem;
        flex-shrink: 0;
    }
    .filter-card {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 14px;
        padding: 16px 20px;
        box-shadow: 0 1px 3px rgba(0,0,0,0.04);
        margin-bottom: 20px;
    }
    .catalog-card {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 16px;
        overflow: hidden;
        box-shadow: 0 1px 3px rgba(0,0,0,0.04);
    }
    .table thead th {
        background: #f8fafc;
        color: #475569;
        font-size: 0.76rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.03em;
        border-bottom: 2px solid #e2e8f0;
        padding: 12px 14px;
        vertical-align: middle;
        white-space: nowrap;
    }
    .table tbody td {
        padding: 12px 14px;
        vertical-align: middle;
        border-bottom: 1px solid #f1f5f9;
        font-size: 0.88rem;
    }
    .action-btn {
        width: 32px;
        height: 32px;
        border-radius: 8px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 0.85rem;
        color: #475569;
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        transition: all 0.15s ease;
        text-decoration: none;
        cursor: pointer;
        padding: 0;
    }
    .action-btn:hover {
        background: #f1f5f9;
        border-color: #cbd5e1;
        color: #1e293b;
    }
    .action-btn.btn-view {
        background: #f0f9ff;
        border-color: #bae6fd;
        color: #0284c7;
    }
    .action-btn.btn-view:hover {
        background: #0284c7;
        color: #ffffff !important;
    }
    .action-btn.btn-print {
        background: #f0fdf4;
        border-color: #bbf7d0;
        color: #16a34a;
    }
    .action-btn.btn-print:hover {
        background: #16a34a;
        color: #ffffff !important;
    }
    .action-btn.btn-edit {
        background: #fefce8;
        border-color: #fef08a;
        color: #d97706;
    }
    .action-btn.btn-edit:hover {
        background: #d97706;
        color: #ffffff !important;
    }
    .action-btn.btn-delete {
        background: #fef2f2;
        border-color: #fecaca;
        color: #dc2626;
    }
    .action-btn.btn-delete:hover {
        background: #dc2626;
        color: #ffffff !important;
    }
</style>

<div class="container-fluid px-3 py-3">

    <!-- Top Action Header -->
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
        <div>
            <h4 class="fw-bold mb-1 text-dark d-flex align-items-center gap-2">
                <i class="fas fa-undo-alt text-danger"></i> Purchase Return History (Debit Notes)
            </h4>
            <p class="text-muted small mb-0">Record and track all returned medicines to suppliers, debit notes, and inventory adjustments</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="purchase_return.php" class="btn btn-danger font-weight-bold px-3 shadow-sm rounded-3">
                <i class="fas fa-plus-circle mr-1"></i> + New Purchase Return
            </a>
            <a href="direct_purchase_return.php" class="btn btn-outline-danger font-weight-bold px-3 rounded-3">
                <i class="fas fa-truck-loading mr-1"></i> Direct Return (No Bill)
            </a>
            <a href="purchases.php" class="btn btn-outline-secondary font-weight-bold px-3 rounded-3">
                <i class="fas fa-list mr-1"></i> View Purchases
            </a>
            <?php if (!empty($returns_list)): ?>
                <a href="print_purchase_returns.php?<?= http_build_query($_GET) ?>" target="_blank" class="btn btn-outline-dark font-weight-bold px-3 rounded-3">
                    <i class="fas fa-print mr-1"></i> Print History
                </a>
            <?php endif; ?>
        </div>
    </div>

    <!-- Alert Notification Message -->
    <?php if (!empty($message)): ?>
        <div class="alert alert-<?= $msg_type === 'success' ? 'success' : 'danger' ?> alert-dismissible fade show rounded-3 shadow-sm mb-4" role="alert">
            <i class="fas fa-<?= $msg_type === 'success' ? 'check-circle' : 'exclamation-triangle' ?> mr-2"></i>
            <?= $message ?>
            <button type="button" class="close" data-dismiss="alert" aria-label="Close">
                <span aria-hidden="true">&times;</span>
            </button>
        </div>
    <?php endif; ?>

    <!-- KPI Summary Row -->
    <div class="row g-3 mb-4">
        <div class="col-xl-3 col-md-6 mb-3">
            <div class="kpi-card" style="border-left: 4px solid #ef4444 !important;">
                <div class="kpi-icon bg-danger-subtle text-danger" style="background:#fee2e2; color:#ef4444;">
                    <i class="fas fa-file-invoice-dollar"></i>
                </div>
                <div>
                    <span class="text-muted small d-block font-weight-bold text-uppercase" style="font-size:0.72rem;">Total Returns Value</span>
                    <h5 class="fw-bold mb-0 text-danger font-monospace">Rs. <?= number_format($kpi_total_amount, 2) ?></h5>
                    <span class="text-muted small" style="font-size:0.72rem;"><?= number_format($kpi_total_returns) ?> Debit Notes</span>
                </div>
            </div>
        </div>

        <div class="col-xl-3 col-md-6 mb-3">
            <div class="kpi-card" style="border-left: 4px solid #f59e0b !important;">
                <div class="kpi-icon bg-warning-subtle text-warning" style="background:#fef3c7; color:#f59e0b;">
                    <i class="fas fa-calendar-alt"></i>
                </div>
                <div>
                    <span class="text-muted small d-block font-weight-bold text-uppercase" style="font-size:0.72rem;">This Month Returns</span>
                    <h5 class="fw-bold mb-0 text-warning font-monospace">Rs. <?= number_format($kpi_month_amount, 2) ?></h5>
                    <span class="text-muted small" style="font-size:0.72rem;">Current Month Activity</span>
                </div>
            </div>
        </div>

        <div class="col-xl-3 col-md-6 mb-3">
            <div class="kpi-card" style="border-left: 4px solid #3b82f6 !important;">
                <div class="kpi-icon bg-primary-subtle text-primary" style="background:#dbeafe; color:#3b82f6;">
                    <i class="fas fa-boxes"></i>
                </div>
                <div>
                    <span class="text-muted small d-block font-weight-bold text-uppercase" style="font-size:0.72rem;">Returned Units</span>
                    <h5 class="fw-bold mb-0 text-primary font-monospace"><?= number_format($kpi_total_items) ?> Pcs</h5>
                    <span class="text-muted small" style="font-size:0.72rem;">Warehouse Stock Deducted</span>
                </div>
            </div>
        </div>

        <div class="col-xl-3 col-md-6 mb-3">
            <div class="kpi-card" style="border-left: 4px solid #10b981 !important;">
                <div class="kpi-icon bg-success-subtle text-success" style="background:#d1fae5; color:#10b981;">
                    <i class="fas fa-check-double"></i>
                </div>
                <div>
                    <span class="text-muted small d-block font-weight-bold text-uppercase" style="font-size:0.72rem;">Completed Returns</span>
                    <h5 class="fw-bold mb-0 text-success font-monospace"><?= number_format($kpi_total_returns) ?></h5>
                    <span class="text-muted small" style="font-size:0.72rem;">Supplier Accounts Adjusted</span>
                </div>
            </div>
        </div>
    </div>

    <!-- Filter & Search Card -->
    <div class="filter-card">
        <form method="GET" action="purchase_returns.php" class="row g-2 align-items-end">
            <!-- Search Keyword -->
            <div class="col-lg-3 col-md-6 mb-2">
                <label class="form-label small font-weight-bold text-muted mb-1">Search Keyword</label>
                <div class="input-group input-group-sm">
                    <div class="input-group-prepend">
                        <span class="input-group-text bg-white"><i class="fas fa-search text-muted"></i></span>
                    </div>
                    <input type="text" 
                           name="search" 
                           class="form-control" 
                           placeholder="Return #, Bill #, Supplier, Medicine..." 
                           value="<?= htmlspecialchars($search) ?>">
                </div>
            </div>

            <!-- Supplier Filter -->
            <div class="col-lg-2 col-md-6 mb-2">
                <label class="form-label small font-weight-bold text-muted mb-1">Supplier</label>
                <select name="supplier_id" class="form-control form-control-sm">
                    <option value="">All Suppliers</option>
                    <?php foreach ($suppliers_filter as $s): ?>
                        <option value="<?= $s['id'] ?>" <?= $supplier_id == $s['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($s['name']) ?> <?= !empty($s['company_name']) ? '('.htmlspecialchars($s['company_name']).')' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Refund Method -->
            <div class="col-lg-2 col-md-4 mb-2">
                <label class="form-label small font-weight-bold text-muted mb-1">Refund Method</label>
                <select name="refund_method" class="form-control form-control-sm">
                    <option value="">All Methods</option>
                    <option value="Adjust / Deduct Supplier Balance" <?= $refund_method === 'Adjust / Deduct Supplier Balance' ? 'selected' : '' ?>>Adjust Balance</option>
                    <option value="Cash Refund" <?= $refund_method === 'Cash Refund' ? 'selected' : '' ?>>Cash Refund</option>
                    <option value="Bank Refund" <?= $refund_method === 'Bank Refund' ? 'selected' : '' ?>>Bank Transfer</option>
                </select>
            </div>

            <!-- Date Range From -->
            <div class="col-lg-2 col-md-4 mb-2">
                <label class="form-label small font-weight-bold text-muted mb-1">From Date</label>
                <input type="date" name="start_date" class="form-control form-control-sm" value="<?= htmlspecialchars($start_date) ?>">
            </div>

            <!-- Date Range To -->
            <div class="col-lg-2 col-md-4 mb-2">
                <label class="form-label small font-weight-bold text-muted mb-1">To Date</label>
                <input type="date" name="end_date" class="form-control form-control-sm" value="<?= htmlspecialchars($end_date) ?>">
            </div>

            <!-- Buttons -->
            <div class="col-lg-1 col-md-12 mb-2 d-flex gap-1">
                <button type="submit" class="btn btn-sm btn-primary w-100 font-weight-bold" title="Filter Records">
                    <i class="fas fa-filter"></i>
                </button>
                <a href="purchase_returns.php" class="btn btn-sm btn-outline-secondary w-100" title="Reset Filters">
                    <i class="fas fa-redo"></i>
                </a>
            </div>
        </form>
    </div>

    <!-- Returns Data Table Card -->
    <div class="catalog-card">
        <div class="p-3 bg-white border-bottom d-flex justify-content-between align-items-center">
            <span class="font-weight-bold text-dark">
                <i class="fas fa-list text-primary mr-1"></i> Recorded Purchase Returns 
                <span class="badge badge-light border ml-1 font-monospace"><?= number_format($total_rows) ?> Total</span>
            </span>
            <span class="text-muted small">Showing <?= count($returns_list) ?> of <?= number_format($total_rows) ?> records</span>
        </div>

        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0" id="returnsTable">
                <thead>
                    <tr>
                        <th style="width: 45px;" class="text-center">#</th>
                        <th style="width: 140px;">Debit Note #</th>
                        <th style="width: 110px;">Return Date</th>
                        <th style="width: 130px;">Original Bill #</th>
                        <th style="min-width: 180px;">Supplier / Distributor</th>
                        <th style="min-width: 220px;">Returned Medicines</th>
                        <th style="width: 120px;" class="text-right">Total Refund</th>
                        <th style="width: 150px;" class="text-center">Refund Method</th>
                        <th style="width: 100px;" class="text-center">Status</th>
                        <th style="width: 125px;" class="text-center">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($returns_list)): ?>
                        <tr>
                            <td colspan="10" class="text-center py-5 text-muted">
                                <i class="fas fa-undo-alt fa-3x text-secondary opacity-50 mb-3 d-block"></i>
                                <h6 class="fw-bold text-dark">No Purchase Return Records Found</h6>
                                <p class="small text-muted mb-3">No purchase returns match the applied search filters.</p>
                                <a href="purchase_return.php" class="btn btn-sm btn-danger px-3 font-weight-bold">
                                    <i class="fas fa-plus-circle mr-1"></i> Create First Purchase Return
                                </a>
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php 
                        $sr = $offset;
                        foreach ($returns_list as $r): 
                            $sr++;
                            $ret_amt = floatval($r['total_amount']);
                            $items_preview = !empty($r['items_summary']) ? $r['items_summary'] : '';
                            $items_count = intval($r['item_count'] ?? 0);
                            $total_pcs = intval($r['total_qty'] ?? 0);
                        ?>
                            <tr>
                                <td class="text-center text-muted font-weight-bold"><?= $sr ?></td>
                                <td>
                                    <span class="badge badge-light border text-danger font-monospace px-2 py-1 font-weight-bold" style="font-size:0.82rem;">
                                        <?= htmlspecialchars($r['return_no']) ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="font-weight-bold text-dark">
                                        <?= date('d M Y', strtotime($r['return_date'])) ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if (!empty($r['bill_no'])): ?>
                                        <a href="view_purchase.php?id=<?= $r['purchase_id'] ?>" class="badge badge-light border text-primary font-monospace px-2 py-1 font-weight-bold" title="View Purchase Bill">
                                            <i class="fas fa-file-invoice mr-1"></i><?= htmlspecialchars($r['bill_no']) ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="badge badge-light border text-danger px-2 py-1 font-weight-bold" title="Returned without a purchase bill">
                                            <i class="fas fa-truck-loading mr-1"></i>Direct Return
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="font-weight-bold text-dark">
                                        <?= htmlspecialchars($r['supplier_name'] ?? 'Supplier') ?>
                                    </div>
                                    <?php if (!empty($r['supplier_company'])): ?>
                                        <div class="text-muted small" style="font-size: 0.72rem;">
                                            <i class="fas fa-industry mr-1 text-muted"></i><?= htmlspecialchars($r['supplier_company']) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="d-flex align-items-center gap-1 mb-1">
                                        <span class="badge badge-info px-2 py-0" style="font-size:0.72rem;">
                                            <?= $items_count ?> <?= $items_count == 1 ? 'Item' : 'Items' ?> (<?= $total_pcs ?> Pcs)
                                        </span>
                                    </div>
                                    <div class="text-truncate text-muted small" style="max-width: 280px; font-size: 0.76rem;" title="<?= htmlspecialchars($items_preview) ?>">
                                        <?= htmlspecialchars($items_preview ?: '—') ?>
                                    </div>
                                </td>
                                <td class="text-right">
                                    <span class="font-weight-bold text-danger font-monospace fs-6">
                                        Rs. <?= number_format($ret_amt, 2) ?>
                                    </span>
                                </td>
                                <td class="text-center">
                                    <?php
                                    $method = $r['payment_method'] ?? 'Adjust Balance';
                                    $method_badge = 'badge-secondary';
                                    if (strpos($method, 'Adjust') !== false) $method_badge = 'badge-primary';
                                    elseif (strpos($method, 'Cash') !== false) $method_badge = 'badge-success';
                                    elseif (strpos($method, 'Bank') !== false) $method_badge = 'badge-info';
                                    ?>
                                    <span class="badge <?= $method_badge ?> px-2 py-1 font-weight-bold" style="font-size:0.72rem;">
                                        <?= htmlspecialchars($method) ?>
                                    </span>
                                </td>
                                <td class="text-center">
                                    <span class="badge badge-success px-2 py-1 font-weight-bold" style="font-size:0.72rem;">
                                        <i class="fas fa-check-circle mr-1"></i>Completed
                                    </span>
                                </td>
                                <td class="text-center">
                                    <div class="d-flex justify-content-center align-items-center" style="gap: 5px;">
                                        <!-- View Details Modal Trigger -->
                                        <button type="button" 
                                                class="action-btn btn-view" 
                                                title="View Return Details" 
                                                onclick="openReturnDetailsModal(<?= $r['id'] ?>)">
                                            <i class="fas fa-eye"></i>
                                        </button>

                                        <!-- Print Debit Note Voucher -->
                                        <a href="print_purchase_return.php?id=<?= $r['id'] ?>" 
                                           target="_blank" 
                                           class="action-btn btn-print" 
                                           title="Print Debit Note Voucher">
                                            <i class="fas fa-print"></i>
                                        </a>

                                        <!-- Edit Return -->
                                        <a href="edit_purchase_return.php?id=<?= $r['id'] ?>" 
                                           class="action-btn btn-edit" 
                                           title="Edit Purchase Return">
                                            <i class="fas fa-edit"></i>
                                        </a>

                                        <!-- Cancel & Revert Stock -->
                                        <a href="purchase_returns.php?action=delete&id=<?= $r['id'] ?>" 
                                           class="action-btn btn-delete" 
                                           title="Cancel Return & Revert Stock"
                                           onclick="return confirm('⚠️ Are you sure you want to cancel Purchase Return #<?= htmlspecialchars($r['return_no']) ?>?\n\nThis will restore items back into stock and revert supplier balance.');">
                                            <i class="fas fa-trash-alt"></i>
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Pagination Footer -->
        <?php if ($total_pages > 1): ?>
            <div class="p-3 bg-white border-top d-flex flex-wrap justify-content-between align-items-center">
                <span class="text-muted small">Page <?= $page ?> of <?= $total_pages ?> (Total <?= number_format($total_rows) ?> records)</span>
                <nav aria-label="Returns page navigation">
                    <ul class="pagination pagination-sm mb-0">
                        <?php if ($page > 1): ?>
                            <li class="page-item">
                                <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $page - 1])) ?>">&laquo; Prev</a>
                            </li>
                        <?php endif; ?>

                        <?php for ($p_i = max(1, $page - 2); $p_i <= min($total_pages, $page + 2); $p_i++): ?>
                            <li class="page-item <?= $p_i == $page ? 'active' : '' ?>">
                                <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $p_i])) ?>"><?= $p_i ?></a>
                            </li>
                        <?php endfor; ?>

                        <?php if ($page < $total_pages): ?>
                            <li class="page-item">
                                <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $page + 1])) ?>">Next &raquo;</a>
                            </li>
                        <?php endif; ?>
                    </ul>
                </nav>
            </div>
        <?php endif; ?>
    </div>

</div>

<!-- Modal: Purchase Return Details Breakdown -->
<div class="modal fade" id="modalReturnDetails" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
        <div class="modal-content border-0 shadow-lg rounded-3">
            <div class="modal-header bg-danger text-white py-3">
                <h5 class="modal-title font-weight-bold d-flex align-items-center" id="mRetTitle">
                    <i class="fas fa-undo-alt mr-2"></i> Purchase Return Details
                </h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body p-4" id="mRetBody">
                <div class="text-center py-5 text-muted">
                    <i class="fas fa-spinner fa-spin fa-2x mb-2 text-danger"></i>
                    <p class="mb-0">Loading return details...</p>
                </div>
            </div>
            <div class="modal-footer bg-light p-3 d-flex justify-content-between">
                <button type="button" class="btn btn-secondary px-4 font-weight-bold rounded-3" data-dismiss="modal">Close</button>
                <div class="d-flex gap-2">
                    <a href="#" id="mRetEditBtn" class="btn btn-warning font-weight-bold px-3 rounded-3 text-dark">
                        <i class="fas fa-edit mr-1"></i> Edit Return
                    </a>
                    <a href="#" id="mRetPrintBtn" target="_blank" class="btn btn-primary font-weight-bold px-4 rounded-3 shadow-sm">
                        <i class="fas fa-print mr-1"></i> Print Debit Note
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function openReturnDetailsModal(returnId) {
    if (!returnId) return;

    $('#modalReturnDetails').modal('show');
    const body = document.getElementById('mRetBody');
    body.innerHTML = `
        <div class="text-center py-5 text-muted">
            <i class="fas fa-spinner fa-spin fa-2x mb-2 text-danger"></i>
            <p class="mb-0 font-weight-bold">Loading return details...</p>
        </div>
    `;

    document.getElementById('mRetPrintBtn').href = 'print_purchase_return.php?id=' + returnId;
    document.getElementById('mRetEditBtn').href = 'edit_purchase_return.php?id=' + returnId;

    fetch('purchase_returns.php?action=get_details&id=' + encodeURIComponent(returnId))
        .then(r => r.json())
        .then(data => {
            if (data.success && data.return) {
                const r = data.return;
                const items = r.items || [];
                let itemsRows = '';

                items.forEach((it, idx) => {
                    const price = parseFloat(it.purchase_price || 0);
                    const total = parseFloat(it.total_price || 0);
                    itemsRows += `
                        <tr>
                            <td class="text-center text-muted font-weight-bold">${idx + 1}</td>
                            <td>
                                <strong class="text-dark">${escapeHtml(it.product_name)}</strong>
                                ${it.product_code ? `<span class="badge badge-light border text-primary ml-1">${escapeHtml(it.product_code)}</span>` : ''}
                            </td>
                            <td>
                                <span class="badge badge-light border font-monospace font-weight-bold text-dark">
                                    ${escapeHtml(it.batch_no || 'DEFAULT')}
                                </span>
                            </td>
                            <td><span class="badge badge-light border text-secondary">${escapeHtml(it.return_condition || 'Good')}</span></td>
                            <td class="text-center font-weight-bold font-monospace">${parseInt(it.quantity || 0)} ${escapeHtml(it.stock_unit || 'Pcs')}</td>
                            <td class="text-right font-monospace">Rs. ${price.toFixed(2)}</td>
                            <td class="text-right font-weight-bold font-monospace text-danger">Rs. ${total.toFixed(2)}</td>
                        </tr>
                    `;
                });

                body.innerHTML = `
                    <div class="row g-2 mb-3 bg-light p-3 rounded border">
                        <div class="col-md-3 col-6 mb-2">
                            <span class="text-muted small d-block font-weight-bold text-uppercase" style="font-size:0.70rem;">Debit Note #</span>
                            <span class="font-weight-bold text-danger font-monospace fs-6">${escapeHtml(r.return_no)}</span>
                        </div>
                        <div class="col-md-3 col-6 mb-2">
                            <span class="text-muted small d-block font-weight-bold text-uppercase" style="font-size:0.70rem;">Return Date</span>
                            <span class="font-weight-bold text-dark">${escapeHtml(r.return_date)}</span>
                        </div>
                        <div class="col-md-3 col-6 mb-2">
                            <span class="text-muted small d-block font-weight-bold text-uppercase" style="font-size:0.70rem;">Original Bill #</span>
                            <span class="font-weight-bold text-primary font-monospace">${escapeHtml(r.bill_no || '—')}</span>
                        </div>
                        <div class="col-md-3 col-6 mb-2">
                            <span class="text-muted small d-block font-weight-bold text-uppercase" style="font-size:0.70rem;">Refund Method</span>
                            <span class="badge badge-primary px-2 py-1">${escapeHtml(r.payment_method || 'Adjust Balance')}</span>
                        </div>
                        <div class="col-md-6 col-12">
                            <span class="text-muted small d-block font-weight-bold text-uppercase" style="font-size:0.70rem;">Supplier Name & Company</span>
                            <strong class="text-dark">${escapeHtml(r.supplier_name || 'General Supplier')}</strong>
                            ${r.supplier_company ? `<span class="text-muted small"> (${escapeHtml(r.supplier_company)})</span>` : ''}
                        </div>
                        <div class="col-md-6 col-12">
                            <span class="text-muted small d-block font-weight-bold text-uppercase" style="font-size:0.70rem;">Reason / Return Remarks</span>
                            <span class="text-secondary small">${escapeHtml(r.reason || 'None provided')}</span>
                        </div>
                    </div>

                    <h6 class="font-weight-bold text-dark mb-2">
                        <i class="fas fa-boxes text-danger mr-1"></i> Returned Medicine Items (${items.length})
                    </h6>
                    <div class="table-responsive border rounded mb-3">
                        <table class="table table-sm table-hover mb-0 align-middle">
                            <thead class="bg-light text-uppercase text-muted small" style="font-size:0.72rem;">
                                <tr>
                                    <th style="width:35px;" class="text-center">#</th>
                                    <th>Medicine Name</th>
                                    <th>Batch #</th>
                                    <th>Condition</th>
                                    <th class="text-center">Qty</th>
                                    <th class="text-right">Unit Rate</th>
                                    <th class="text-right">Line Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${itemsRows || '<tr><td colspan="7" class="text-center py-3 text-muted">No items recorded</td></tr>'}
                            </tbody>
                        </table>
                    </div>

                    <div class="d-flex justify-content-between align-items-center bg-danger-subtle p-3 rounded" style="background:#fee2e2;">
                        <span class="font-weight-bold text-dark fs-6">Grand Total Refund Amount:</span>
                        <span class="font-weight-bold text-danger fs-5 font-monospace">Rs. ${parseFloat(r.total_amount || 0).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2})}</span>
                    </div>
                `;
            } else {
                body.innerHTML = `<div class="alert alert-danger m-3">Could not load return record details.</div>`;
            }
        })
        .catch(err => {
            body.innerHTML = `<div class="alert alert-danger m-3">Server or network error loading return details.</div>`;
        });
}

function escapeHtml(str) {
    if (!str) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
