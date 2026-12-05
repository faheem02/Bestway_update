<?php
/**
 * Bestway Wholesale Distribution - Item Wise Sale Report
 *
 * Shows aggregate sale amounts grouped per product (item-wise),
 * filterable by date range, area / route, salesman and order booker.
 */
$page_title = "Item Wise Sale Report";
$compact_page_heading = true;
$hide_topbar_title = true;
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/header.php';

requireRole(['admin']);

// ---- Filters ----
$start_date   = isset($_GET['start_date']) ? trim($_GET['start_date']) : date('Y-m-01');
$end_date     = isset($_GET['end_date']) ? trim($_GET['end_date']) : date('Y-m-d');
$area         = trim($_GET['area'] ?? '');
$salesman_id  = (int)($_GET['salesman_id'] ?? 0);

// ---- Build WHERE clause ----
$where_clauses = ["1=1"];
$params = [];
$types  = "";

if (!empty($start_date)) {
    $where_clauses[] = "si.invoice_date >= ?";
    $params[] = $start_date;
    $types .= "s";
}
if (!empty($end_date)) {
    $where_clauses[] = "si.invoice_date <= ?";
    $params[] = $end_date;
    $types .= "s";
}
if ($area !== '') {
    $where_clauses[] = "(LOWER(si.route_name) = LOWER(?) OR LOWER(c.area) = LOWER(?))";
    $params[] = $area;
    $params[] = $area;
    $types .= "ss";
}
if ($salesman_id > 0) {
    $where_clauses[] = "si.booker_id = ?";
    $params[] = $salesman_id;
    $types .= "i";
}

$where_sql = implode(" AND ", $where_clauses);

$summary = [
    'total_products' => 0, 'total_invoices' => 0, 'total_qty' => 0,
    'total_bonus' => 0, 'total_gross' => 0, 'total_discount' => 0, 'total_net' => 0,
    'total_cost' => 0, 'total_margin' => 0,
];

// SQL expression to determine accurate unit cost price:
// 1. Inward net unit cost from actual purchase bills (purchase_items: total_price / (qty + bonus))
// 2. Batch purchase price (if batch tracked)
// 3. Product purchase_price (when lower than trade_price)
// 4. Default wholesale cost (trade_price * 0.85, representing standard 15% wholesale distribution margin)
// Batch-wise costing: the cost of the batch each line was sold from, stored at sale time.
// NULL = not recorded (older sale). Never estimated from other batches or a % of TP.
ensureSaleItemCostColumn($pdo);
$cost_unit_expr = "NULLIF(it.cost_price, 0)";
$net_expr       = "COALESCE(it.total_price, it.total_amount, it.unit_price * it.quantity)";
$costed_net_expr = "CASE WHEN it.cost_price > 0 THEN {$net_expr} ELSE 0 END";

$pi_cost_join = "LEFT JOIN (
    SELECT product_id, 
           ROUND(SUM(total_price) / SUM(quantity + bonus_quantity), 2) as net_cost
    FROM purchase_items
    GROUP BY product_id
    HAVING net_cost > 0
) pi_cost ON pi_cost.product_id = p.id";

// ---- Summary metrics ----
$summary_sql = "SELECT
    COUNT(DISTINCT COALESCE(p.id, it.product_id)) AS total_products,
    COUNT(DISTINCT si.id) AS total_invoices,
    COALESCE(SUM(it.quantity), 0) AS total_qty,
    COALESCE(SUM(it.bonus_quantity), 0) AS total_bonus,
    COALESCE(SUM(it.unit_price * it.quantity), 0) AS total_gross,
    COALESCE(SUM(it.unit_price * it.quantity) - SUM(COALESCE(it.total_price, it.total_amount, it.unit_price * it.quantity)), 0) AS total_discount,
    COALESCE(SUM(COALESCE(it.total_price, it.total_amount, it.unit_price * it.quantity)), 0) AS total_net,
    COALESCE(SUM(it.quantity * {$cost_unit_expr}), 0) AS total_cost,
    COALESCE(SUM({$costed_net_expr}), 0) AS costed_net,
    COALESCE(SUM({$net_expr}) - SUM({$costed_net_expr}), 0) AS uncosted_net,
    COALESCE(SUM({$costed_net_expr}) - SUM(COALESCE(it.quantity * {$cost_unit_expr}, 0)), 0) AS total_margin
FROM sale_items it
JOIN sales_invoices si ON it.invoice_id = si.id
LEFT JOIN products p ON p.id = it.product_id
LEFT JOIN product_batches pb ON pb.id = it.batch_id
LEFT JOIN customers c ON c.id = si.customer_id
{$pi_cost_join}
WHERE {$where_sql}";

$stmt_sum = $conn->prepare($summary_sql);
if (!empty($params)) {
    $stmt_sum->bind_param($types, ...$params);
}
$stmt_sum->execute();
$summary_res = $stmt_sum->get_result()->fetch_assoc();
$stmt_sum->close();
if ($summary_res) { $summary = array_merge($summary, array_map('floatval', $summary_res)); }

// ---- Item-wise aggregates ----
$list_sql = "SELECT
    COALESCE(p.id, it.product_id) AS product_id,
    COALESCE(p.product_code, '') AS product_code,
    COALESCE(NULLIF(it.item_name, ''), p.name, 'Item') AS item_name,
    COUNT(DISTINCT si.id) AS invoice_count,
    SUM(it.quantity) AS total_qty,
    SUM(COALESCE(it.bonus_quantity, 0)) AS total_bonus,
    ROUND(AVG(it.unit_price), 2) AS avg_unit_price,
    ROUND(SUM(it.quantity * {$cost_unit_expr}) / NULLIF(SUM(CASE WHEN it.cost_price > 0 THEN it.quantity ELSE 0 END), 0), 2) AS avg_cost_price,
    COALESCE(SUM({$costed_net_expr}), 0) AS costed_net,
    SUM(it.unit_price * it.quantity) AS gross_amount,
    SUM(COALESCE(it.total_price, it.total_amount, it.unit_price * it.quantity)) AS net_amount,
    COALESCE(SUM(it.quantity * {$cost_unit_expr}), 0) AS total_cost,
    (SUM({$costed_net_expr}) - COALESCE(SUM(it.quantity * {$cost_unit_expr}), 0)) AS margin_amount
FROM sale_items it
JOIN sales_invoices si ON it.invoice_id = si.id
LEFT JOIN products p ON p.id = it.product_id
LEFT JOIN product_batches pb ON pb.id = it.batch_id
LEFT JOIN customers c ON c.id = si.customer_id
{$pi_cost_join}
WHERE {$where_sql}
GROUP BY product_id, item_name, p.product_code
ORDER BY net_amount DESC, total_qty DESC";

$stmt_list = $conn->prepare($list_sql);
if (!empty($params)) {
    $stmt_list->bind_param($types, ...$params);
}
$stmt_list->execute();
$sales_items = $stmt_list->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt_list->close();

// ---- Fetch Sales Returns matching the filter criteria ----
$ret_where = ["sr.status = 'Completed'"];
$ret_params = [];
$ret_types  = "";

if (!empty($start_date)) {
    $ret_where[] = "COALESCE(si.invoice_date, sr.return_date) >= ?";
    $ret_params[] = $start_date;
    $ret_types .= "s";
}
if (!empty($end_date)) {
    $ret_where[] = "COALESCE(si.invoice_date, sr.return_date) <= ?";
    $ret_params[] = $end_date;
    $ret_types .= "s";
}
if ($area !== '') {
    $ret_where[] = "(LOWER(COALESCE(si.route_name, '')) = LOWER(?) OR LOWER(COALESCE(c.area, '')) = LOWER(?))";
    $ret_params[] = $area;
    $ret_params[] = $area;
    $ret_types .= "ss";
}
if ($salesman_id > 0) {
    $ret_where[] = "(si.booker_id = ? OR sr.created_by = ?)";
    $ret_params[] = $salesman_id;
    $ret_params[] = $salesman_id;
    $ret_types .= "ii";
}

$ret_where_sql = implode(" AND ", $ret_where);

$ret_sql = "
    SELECT 
        sri.product_id,
        COALESCE(p.product_code, '') AS product_code,
        COALESCE(p.name, 'Item') AS product_name,
        COALESCE(SUM(sri.quantity), 0) AS returned_qty,
        COALESCE(SUM(sri.total_price), 0) AS returned_amount,
        COALESCE(SUM(sri.quantity * COALESCE((SELECT MAX(x.cost_price) FROM sale_items x WHERE x.invoice_id = si.id AND x.product_id = sri.product_id AND x.cost_price > 0), 0)), 0) AS returned_cost,
        COALESCE(SUM(CASE WHEN (SELECT MAX(x.cost_price) FROM sale_items x WHERE x.invoice_id = si.id AND x.product_id = sri.product_id AND x.cost_price > 0) IS NOT NULL THEN sri.total_price ELSE 0 END), 0) AS returned_costed_amount
    FROM sale_returns sr
    JOIN sale_return_items sri ON (sri.return_id = sr.id OR sri.sale_return_id = sr.id)
    LEFT JOIN sales_invoices si ON (si.id = sr.sale_id OR (sr.sale_id IS NOT NULL AND si.id = sr.invoice_id))
    LEFT JOIN products p ON p.id = sri.product_id
    -- No product_batches join here: the same batch_no can exist more than once per product,
    -- which multiplied each return line (returned qty/amount/cost counted 2-3 times).
    LEFT JOIN customers c ON c.id = COALESCE(si.customer_id, sr.customer_id)
    WHERE {$ret_where_sql}
    GROUP BY sri.product_id, p.product_code, p.name
";

$stmt_r = $conn->prepare($ret_sql);
if (!empty($ret_params)) {
    $stmt_r->bind_param($ret_types, ...$ret_params);
}
$stmt_r->execute();
$returns_raw = $stmt_r->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt_r->close();

$returns_by_product = [];
$total_returned_qty = 0;
$total_returned_amount = 0;
$total_returned_cost = 0;
$total_returned_costed_amount = 0; // returns whose original sale line has a batch cost

foreach ($returns_raw as $rr) {
    $r_pid = (int)$rr['product_id'];
    $returns_by_product[$r_pid] = [
        'qty'          => (float)$rr['returned_qty'],
        'amount'       => (float)$rr['returned_amount'],
        'cost'         => (float)$rr['returned_cost'],
        'costed_amount'=> (float)$rr['returned_costed_amount'],
        'product_name' => $rr['product_name'],
        'product_code' => $rr['product_code'],
    ];
    $total_returned_qty    += (float)$rr['returned_qty'];
    $total_returned_amount += (float)$rr['returned_amount'];
    $total_returned_cost   += (float)$rr['returned_cost'];
    $total_returned_costed_amount += (float)$rr['returned_costed_amount'];
}

// Adjust Summary Metrics with Returns (guaranteed non-negative)
$summary['total_returned_qty']    = $total_returned_qty;
$summary['total_returned_amount'] = $total_returned_amount;
$summary['total_returned_cost']   = $total_returned_cost;

$summary['net_sold_qty']          = max(0.0, $summary['total_qty'] - $total_returned_qty);
$summary['net_sales_amount']      = max(0.0, $summary['total_net'] - $total_returned_amount);
$summary['net_cost_amount']       = max(0.0, $summary['total_cost'] - $total_returned_cost);
// Margin only over lines whose batch cost is recorded (older uncosted sales are excluded, not guessed)
$summary['net_margin_amount']     = max(0.0, (float)($summary['costed_net'] ?? 0) - $total_returned_costed_amount) - $summary['net_cost_amount'];
$summary['uncosted_net']          = (float)($summary['uncosted_net'] ?? 0);

// Merge Sales & Returns per Product
$final_items = [];

foreach ($sales_items as $si) {
    $pid = (int)$si['product_id'];

    $ret = $returns_by_product[$pid] ?? ['qty' => 0, 'amount' => 0, 'cost' => 0, 'costed_amount' => 0];
    $sold_q  = (float)$si['total_qty'];
    $ret_q   = (float)$ret['qty'];
    $net_q   = max(0.0, $sold_q - $ret_q);

    $gross_amt = (float)$si['gross_amount'];
    $disc_amt  = (float)($si['gross_amount'] - $si['net_amount']);
    $ret_amt   = (float)$ret['amount'];
    $net_amt   = max(0.0, (float)$si['net_amount'] - $ret_amt);

    $ret_cost  = (float)$ret['cost'];
    $net_cost  = max(0.0, (float)$si['total_cost'] - $ret_cost);
    $cost_known = ((float)$si['costed_net'] > 0);
    $margin    = $cost_known ? (max(0.0, (float)$si['costed_net'] - (float)$ret['costed_amount']) - $net_cost) : 0.0;

    $final_items[] = [
        'product_id'      => $pid,
        'item_name'       => $si['item_name'],
        'product_code'    => $si['product_code'],
        'invoice_count'   => (int)$si['invoice_count'],
        'sold_qty'        => $sold_q,
        'returned_qty'    => $ret_q,
        'net_qty'         => $net_q,
        'bonus_qty'       => (float)$si['total_bonus'],
        'avg_rate'        => (float)$si['avg_unit_price'],
        'avg_cost'        => (float)$si['avg_cost_price'],
        'gross_amount'    => $gross_amt,
        'discount_amount' => $disc_amt,
        'returned_amount' => $ret_amt,
        'net_amount'      => $net_amt,
        'margin_amount'   => $margin,
        'cost_known'      => $cost_known,
    ];
}

// ---- Filter dropdowns ----
$area_options   = [];
$salesmen_list  = [];
$bookers_list   = [];

if ($pdo) {
    try {
        $a1 = $pdo->query("SELECT name FROM areas WHERE status = 1 ORDER BY name ASC")->fetchAll(PDO::FETCH_COLUMN);
        $a2 = $pdo->query("SELECT name FROM routes WHERE status = 'Active' ORDER BY name ASC")->fetchAll(PDO::FETCH_COLUMN);
        $a3 = $pdo->query("SELECT DISTINCT route_name FROM sales_invoices WHERE route_name IS NOT NULL AND route_name != '' ORDER BY route_name ASC")->fetchAll(PDO::FETCH_COLUMN);
        $area_options = array_values(array_unique(array_filter(array_merge($a1 ?: [], $a2 ?: [], $a3 ?: []))));
        sort($area_options);

        $salesmen_list = $pdo->query("SELECT id, full_name FROM employees WHERE employee_type = 'salesman' AND status = 1 ORDER BY full_name ASC")->fetchAll(PDO::FETCH_ASSOC);
        if (empty($salesmen_list)) {
            $salesmen_list = $pdo->query("SELECT id, full_name FROM employees WHERE employee_type = 'salesman' AND status = 1 ORDER BY full_name ASC")->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Exception $e) {}
}
?>

<div class="content-wrapper p-3 p-md-4">
<?php
$report_title       = "Item Wise Sale Report";
$report_subtitle    = "Product-Wise Sales & Revenue Summary";
$report_period      = date('d M Y', strtotime($start_date)) . " to " . date('d M Y', strtotime($end_date));
$report_filename    = "item_wise_sale_" . date('Ymd');
$report_orientation = "landscape";
?>

    <!-- Header Actions -->
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2 d-print-none">
        <div>
            <h4 class="fw-bold mb-1"><i class="fa-solid fa-cubes text-primary me-2"></i>Item Wise Sale Report</h4>
            <span class="text-muted small">Product-wise sale quantity, gross, discount, sales returns, net amounts and profit margin.</span>
        </div>
        <div class="d-flex gap-2">
            <button onclick="window.print()" class="btn btn-outline-secondary btn-sm shadow-sm">
                <i class="fa-solid fa-print me-1"></i> Print Report
            </button>
            <button onclick="exportReportToPDF('#printableReportArea', '<?php echo $report_filename; ?>', 'landscape')" class="btn btn-outline-danger btn-sm shadow-sm">
                <i class="fa-solid fa-file-pdf me-1"></i> Export PDF
            </button>
            <button onclick="exportTableToCSV('item_wise_sale_<?php echo date('Ymd'); ?>.csv')" class="btn btn-outline-success btn-sm shadow-sm">
                <i class="fa-solid fa-file-excel me-1"></i> Export CSV
            </button>
        </div>
    </div>

    <!-- Printable Report Container -->
    <div id="printableReportArea">
        <?php require __DIR__ . '/../../includes/report_header.php'; ?>

    <!-- Summary Cards -->
    <div class="row g-3 mb-4 row-cols-1 row-cols-sm-2 row-cols-md-3 row-cols-lg-5">
        <div class="col">
            <div class="card border-0 shadow-sm rounded-3 h-100">
                <div class="card-body p-3 d-flex justify-content-between align-items-center">
                    <div>
                        <span class="text-muted small fw-bold text-uppercase">Products Sold</span>
                        <h4 class="fw-bold mb-0 text-dark"><?= number_format(count($final_items)) ?></h4>
                        <span class="small text-muted">Invoices: <?= number_format($summary['total_invoices']) ?></span>
                    </div>
                    <div class="p-3 bg-primary-subtle text-primary rounded-circle"><i class="fa-solid fa-boxes fs-4"></i></div>
                </div>
            </div>
        </div>
        <div class="col">
            <div class="card border-0 shadow-sm rounded-3 h-100">
                <div class="card-body p-3 d-flex justify-content-between align-items-center">
                    <div>
                        <span class="text-muted small fw-bold text-uppercase">Net Sold Qty</span>
                        <h4 class="fw-bold mb-0 text-dark"><?= number_format($summary['net_sold_qty']) ?> <small class="text-muted font-weight-normal">(+<?= number_format($summary['total_bonus']) ?>)</small></h4>
                        <span class="small text-muted">Sold: <?= number_format($summary['total_qty']) ?> | <span class="text-danger fw-semibold">Ret: <?= ($summary['total_returned_qty'] > 0 ? '-' : '') . number_format($summary['total_returned_qty']) ?></span></span>
                    </div>
                    <div class="p-3 bg-info-subtle text-info rounded-circle"><i class="fa-solid fa-pills fs-4"></i></div>
                </div>
            </div>
        </div>
        <div class="col">
            <div class="card border-0 shadow-sm rounded-3 h-100">
                <div class="card-body p-3 d-flex justify-content-between align-items-center">
                    <div>
                        <span class="text-muted small fw-bold text-uppercase">Gross Sales</span>
                        <h4 class="fw-bold mb-0 text-primary">Rs. <?= number_format($summary['total_gross'], 2) ?></h4>
                        <span class="small text-warning fw-semibold">Disc: Rs. <?= number_format($summary['total_discount'], 2) ?></span>
                    </div>
                    <div class="p-3 bg-secondary-subtle text-secondary rounded-circle"><i class="fa-solid fa-chart-line fs-4"></i></div>
                </div>
            </div>
        </div>
        <div class="col">
            <div class="card border-0 shadow-sm rounded-3 h-100">
                <div class="card-body p-3 d-flex justify-content-between align-items-center">
                    <div>
                        <span class="text-muted small fw-bold text-uppercase">Net Sales</span>
                        <h4 class="fw-bold mb-0 text-dark">Rs. <?= number_format($summary['net_sales_amount'], 2) ?></h4>
                        <span class="small text-danger fw-semibold">Returns: <?= ($summary['total_returned_amount'] > 0 ? '-Rs. ' : 'Rs. ') . number_format($summary['total_returned_amount'], 2) ?></span>
                    </div>
                    <div class="p-3 bg-warning-subtle text-warning rounded-circle"><i class="fa-solid fa-money-bill-wave fs-4"></i></div>
                </div>
            </div>
        </div>
        <div class="col">
            <div class="card border-0 shadow-sm rounded-3 h-100">
                <div class="card-body p-3 d-flex justify-content-between align-items-center">
                    <div>
                        <span class="text-muted small fw-bold text-uppercase">Total Profit / Margin</span>
                        <?php 
                        $margin_color = $summary['net_margin_amount'] >= 0 ? 'text-success' : 'text-danger';
                        ?>
                        <h4 class="fw-bold mb-0 <?= $margin_color ?>">Rs. <?= number_format($summary['net_margin_amount'], 2) ?></h4>
                        <?php if (($summary['uncosted_net'] ?? 0) > 0): ?>
                        <span class="small text-warning d-block">Excludes Rs. <?= number_format($summary['uncosted_net'], 2) ?> sales with cost missing</span>
                        <?php endif; ?>
                        <span class="small text-muted fw-semibold">Cost: Rs. <?= number_format($summary['net_cost_amount'], 2) ?></span>
                    </div>
                    <div class="p-3 bg-success-subtle text-success rounded-circle"><i class="fa-solid fa-hand-holding-dollar fs-4"></i></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Filter Card -->
    <div class="card border-0 shadow-sm mb-4 d-print-none">
        <div class="card-body p-3">
            <form method="GET" class="row g-2 align-items-end" id="filterForm">
                <div class="col-md-2 col-sm-6">
                    <label class="form-label small fw-semibold mb-1">Date From</label>
                    <input type="date" name="start_date" class="form-control form-control-sm" value="<?php echo htmlspecialchars($start_date); ?>">
                </div>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label small fw-semibold mb-1">Date To</label>
                    <input type="date" name="end_date" class="form-control form-control-sm" value="<?php echo htmlspecialchars($end_date); ?>">
                </div>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label small fw-semibold mb-1">Area / Route</label>
                    <select name="area" class="form-select form-select-sm">
                        <option value="">All Areas</option>
                        <?php foreach ($area_options as $a): ?>
                            <option value="<?= htmlspecialchars($a) ?>" <?= ($area === $a) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($a) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2 col-sm-6">
                    <label class="form-label small fw-semibold mb-1">Salesman</label>
                    <select name="salesman_id" class="form-select form-select-sm">
                        <option value="">All Salesmen</option>
                        <?php foreach ($salesmen_list as $sm): ?>
                            <option value="<?= $sm['id'] ?>" <?= ($salesman_id == $sm['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($sm['full_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2 col-sm-6 d-flex gap-2">
                    <button type="submit" class="btn btn-primary btn-sm flex-fill">
                        <i class="fa-solid fa-filter me-1"></i> Filter
                    </button>
                    <a href="item_wise_sale.php" class="btn btn-light btn-sm border" title="Reset Filters">
                        <i class="fa-solid fa-undo"></i>
                    </a>
                </div>
            </form>
        </div>
    </div>

    <!-- Item Wise Table Card -->
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3 border-0 d-flex justify-content-between align-items-center">
            <h6 class="fw-bold mb-0 text-dark">
                <i class="fa-solid fa-cubes text-primary me-2"></i>Product Sales &amp; Return Breakdown (<?= count($final_items) ?> Items)
            </h6>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0" id="itemWiseTable">
                <thead class="table-light">
                    <tr class="text-muted small text-uppercase">
                        <th>#</th>
                        <th>Item Name</th>
                        <th>Code</th>
                        <th class="text-center">Invoices</th>
                        <th class="text-center">Sold Qty</th>
                        <th class="text-center">Ret Qty</th>
                        <th class="text-center">Net Qty</th>
                        <th class="text-center">Bonus</th>
                        <th class="text-end">Avg Rate</th>
                        <th class="text-end">Avg Cost</th>
                        <th class="text-end">Gross Amount</th>
                        <th class="text-end">Discount</th>
                        <th class="text-end">Return Amount</th>
                        <th class="text-end">Net Amount</th>
                        <th class="text-end">Profit / Margin</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($final_items)): ?>
                        <?php $idx = 1; foreach ($final_items as $row): 
                            $row_margin = (float)($row['margin_amount'] ?? 0);
                            $margin_text_color = $row_margin >= 0 ? 'text-success' : 'text-danger';
                        ?>
                            <tr>
                                <td class="text-muted fw-bold"><?= $idx++ ?></td>
                                <td class="fw-semibold text-dark">
                                    <?= htmlspecialchars($row['item_name']) ?>
                                </td>
                                <td><span class="badge bg-light text-dark border font-monospace"><?= htmlspecialchars($row['product_code'] ?: '-') ?></span></td>
                                <td class="text-center"><?= number_format($row['invoice_count']) ?></td>
                                <td class="text-center text-muted"><?= number_format($row['sold_qty']) ?></td>
                                <td class="text-center">
                                    <?php if ($row['returned_qty'] > 0): ?>
                                        <span class="badge bg-danger-subtle text-danger border border-danger-subtle font-monospace">-<?= number_format($row['returned_qty']) ?></span>
                                    <?php else: ?>
                                        <span class="text-muted">0</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center fw-bold text-dark"><?= number_format($row['net_qty']) ?></td>
                                <td class="text-center text-muted"><?= number_format($row['bonus_qty']) ?></td>
                                <td class="text-end text-muted">Rs. <?= number_format($row['avg_rate'], 2) ?></td>
                                <td class="text-end text-muted"><?= !empty($row['cost_known']) ? 'Rs. ' . number_format($row['avg_cost'], 2) : '<span class="text-warning">Cost missing</span>' ?></td>
                                <td class="text-end text-dark">Rs. <?= number_format($row['gross_amount'], 2) ?></td>
                                <td class="text-end text-warning">Rs. <?= number_format($row['discount_amount'], 2) ?></td>
                                <td class="text-end">
                                    <?php if ($row['returned_amount'] > 0): ?>
                                        <span class="text-danger fw-semibold font-monospace">-Rs. <?= number_format($row['returned_amount'], 2) ?></span>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end fw-bold text-dark">Rs. <?= number_format($row['net_amount'], 2) ?></td>
                                <td class="text-end fw-bold <?= $margin_text_color ?>"><?= !empty($row['cost_known']) ? 'Rs. ' . number_format($row_margin, 2) : '<span class="text-warning">Cost missing</span>' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="15" class="text-center py-5 text-muted">
                                <i class="fa-solid fa-box-open fs-2 mb-2 d-block text-secondary opacity-50"></i>
                                No sale items found for the selected criteria.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
                <?php if (!empty($final_items)): ?>
                <?php 
                $tot_margin_color = $summary['net_margin_amount'] >= 0 ? 'text-success' : 'text-danger';
                ?>
                <tfoot class="table-light fw-bold">
                    <tr>
                        <td colspan="4" class="text-end">Totals:</td>
                        <td class="text-center"><?= number_format($summary['total_qty']) ?></td>
                        <td class="text-center text-danger">
                            <?php if ($summary['total_returned_qty'] > 0): ?>
                                -<?= number_format($summary['total_returned_qty']) ?>
                            <?php else: ?>
                                0
                            <?php endif; ?>
                        </td>
                        <td class="text-center text-dark"><?= number_format($summary['net_sold_qty']) ?></td>
                        <td class="text-center text-muted"><?= number_format($summary['total_bonus']) ?></td>
                        <td class="text-end text-muted">-</td>
                        <td class="text-end text-muted">-</td>
                        <td class="text-end">Rs. <?= number_format($summary['total_gross'], 2) ?></td>
                        <td class="text-end text-warning">Rs. <?= number_format($summary['total_discount'], 2) ?></td>
                        <td class="text-end text-danger">
                            <?php if ($summary['total_returned_amount'] > 0): ?>
                                -Rs. <?= number_format($summary['total_returned_amount'], 2) ?>
                            <?php else: ?>
                                -
                            <?php endif; ?>
                        </td>
                        <td class="text-end text-dark">Rs. <?= number_format($summary['net_sales_amount'], 2) ?></td>
                        <td class="text-end <?= $tot_margin_color ?>">Rs. <?= number_format($summary['net_margin_amount'], 2) ?></td>
                    </tr>
                </tfoot>
                <?php endif; ?>
            </table>
        </div>
    </div>
    </div> <!-- End #printableReportArea -->
</div> <!-- End .content-wrapper -->

<script>
function exportTableToCSV(filename) {
    let csv = [];
    let rows = document.querySelectorAll("#itemWiseTable tr");
    for (let i = 0; i < rows.length; i++) {
        let row = [], cols = rows[i].querySelectorAll("td, th");
        let limit = cols.length - (rows[i].querySelector(".d-print-none") ? 1 : 0);
        for (let j = 0; j < limit; j++) {
            let text = cols[j].innerText.replace(/(\r\n|\n|\r)/gm, "").trim();
            text = text.replace(/"/g, '""');
            row.push('"' + text + '"');
        }
        csv.push(row.join(","));
    }
    let csvFile = new Blob([csv.join("\n")], {type: "text/csv"});
    let downloadLink = document.createElement("a");
    downloadLink.download = filename;
    downloadLink.href = window.URL.createObjectURL(csvFile);
    downloadLink.style.display = "none";
    document.body.appendChild(downloadLink);
    downloadLink.click();
    document.body.removeChild(downloadLink);
}

function exportReportToPDF(selector, filename, orientation) {
    const el = document.querySelector(selector);
    if (!el) return;
    const opts = { margin: [10, 10, 10, 10], filename: filename + '.pdf', image: {type: 'jpeg', quality: 0.95}, html2canvas: {scale: 2}, jsPDF: {unit: 'mm', format: 'a4', orientation: orientation || 'landscape'} };
    if (typeof html2pdf === 'undefined') {
        const s = document.createElement('script');
        s.src = '<?= BASE_URL ?>assets/js/html2pdf.bundle.min.js';
        s.onload = () => html2pdf().set(opts).from(el).save();
        document.body.appendChild(s);
    } else {
        html2pdf().set(opts).from(el).save();
    }
}
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>