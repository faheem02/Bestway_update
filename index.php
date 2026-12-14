<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';

// AJAX Endpoint for Clickable Quick Stats Modal
if (isset($_GET['ajax_stat'])) {
    header('Content-Type: application/json; charset=utf-8');
    if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true || !isAdmin()) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }

    $stat = trim($_GET['ajax_stat'] ?? '');
    $filter = trim($_GET['filter'] ?? '');
    $today_ajax = date('Y-m-d');
    $response = ['success' => false, 'rows' => [], 'summary' => []];

    if (!empty($pdo) && $db_connected) {
        try {
            if ($stat === 'products') {
                $cnt_row = $pdo->query("
                    SELECT
                        COUNT(*) AS all_cnt,
                        SUM(CASE WHEN current_stock > reorder_level THEN 1 ELSE 0 END) AS in_stock_cnt,
                        SUM(CASE WHEN current_stock > 0 AND current_stock <= reorder_level THEN 1 ELSE 0 END) AS low_stock_cnt,
                        SUM(CASE WHEN current_stock <= 0 THEN 1 ELSE 0 END) AS out_of_stock_cnt,
                        SUM(CASE WHEN current_stock <= reorder_level THEN 1 ELSE 0 END) AS alerts_cnt
                    FROM products
                    WHERE status = 'Active'
                ")->fetch(PDO::FETCH_ASSOC);

                $cond = "p.status = 'Active'";
                $order = "p.name ASC";
                if ($filter === 'low_stock') {
                    $cond .= " AND p.current_stock > 0 AND p.current_stock <= p.reorder_level";
                    $order = "p.current_stock ASC, p.name ASC";
                } elseif ($filter === 'out_of_stock') {
                    $cond .= " AND p.current_stock <= 0";
                    $order = "p.name ASC";
                } elseif ($filter === 'alerts') {
                    $cond .= " AND p.current_stock <= p.reorder_level";
                    $order = "p.current_stock ASC, p.name ASC";
                } elseif ($filter === 'in_stock') {
                    $cond .= " AND p.current_stock > p.reorder_level";
                    $order = "p.name ASC";
                }

                $stmt = $pdo->query("
                    SELECT p.id, p.product_code, p.name, p.current_stock, p.reorder_level,
                           COALESCE(NULLIF(p.trade_price, 0), p.purchase_price, 0) AS unit_price,
                           COALESCE(c.name, '-') AS company_name,
                           COALESCE(cat.name, '-') AS category_name
                    FROM products p
                    LEFT JOIN companies c ON p.company_id = c.id
                    LEFT JOIN categories cat ON p.category_id = cat.id
                    WHERE {$cond}
                    ORDER BY {$order}
                    LIMIT 500
                ");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as &$r) {
                    $stk = (int)$r['current_stock'];
                    $reo = (int)$r['reorder_level'];
                    $r['current_stock'] = $stk;
                    $r['reorder_level'] = $reo;
                    $r['unit_price'] = (float)$r['unit_price'];
                    $r['stock_state'] = ($stk <= 0) ? 'out_of_stock' : (($stk <= $reo) ? 'low_stock' : 'in_stock');
                }
                unset($r);

                $response = [
                    'success' => true,
                    'summary' => [
                        'all' => (int)($cnt_row['all_cnt'] ?? 0),
                        'in_stock' => (int)($cnt_row['in_stock_cnt'] ?? 0),
                        'low_stock' => (int)($cnt_row['low_stock_cnt'] ?? 0),
                        'out_of_stock' => (int)($cnt_row['out_of_stock_cnt'] ?? 0),
                        'alerts' => (int)($cnt_row['alerts_cnt'] ?? 0),
                    ],
                    'rows' => $rows,
                ];
            } elseif ($stat === 'today_expenses') {
                $stmt = $pdo->prepare("
                    SELECT e.id, e.voucher_no, e.expense_date,
                           COALESCE(NULLIF(ec.name, ''), NULLIF(e.expense_category, ''), 'General') AS category_name,
                           COALESCE(NULLIF(e.title, ''), NULLIF(e.description, ''), '-') AS description,
                           COALESCE(NULLIF(e.payee_name, ''), NULLIF(e.paid_to, ''), '-') AS payee_name,
                           COALESCE(NULLIF(e.payment_method, ''), 'Cash') AS payment_method,
                           e.amount
                    FROM expenses e
                    LEFT JOIN expense_categories ec ON e.category_id = ec.id
                    WHERE DATE(e.expense_date) = :today
                    ORDER BY e.id DESC
                ");
                $stmt->execute(['today' => $today_ajax]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $tot = 0.0; $cash = 0.0; $bank = 0.0;
                foreach ($rows as &$r) {
                    $amt = (float)$r['amount'];
                    $r['amount'] = $amt;
                    $tot += $amt;
                    if (strtolower($r['payment_method']) === 'cash') $cash += $amt;
                    else $bank += $amt;
                }
                unset($r);
                $response = [
                    'success' => true,
                    'summary' => ['total' => $tot, 'cash' => $cash, 'bank' => $bank, 'count' => count($rows), 'today' => $today_ajax],
                    'rows' => $rows,
                ];
            } elseif ($stat === 'supplier_payables') {
                $stmt = $pdo->query("
                    SELECT id, supplier_code, name, company_name, phone, current_balance
                    FROM suppliers
                    WHERE current_balance > 0
                    ORDER BY current_balance DESC, name ASC
                ");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $tot = 0.0;
                foreach ($rows as &$r) {
                    $r['current_balance'] = (float)$r['current_balance'];
                    $tot += $r['current_balance'];
                }
                unset($r);
                $response = [
                    'success' => true,
                    'summary' => ['total' => $tot, 'count' => count($rows)],
                    'rows' => $rows,
                ];
            } elseif ($stat === 'market_receivables') {
                $stmt = $pdo->query("
                    SELECT id, customer_code, name, shop_name, area, phone, current_balance
                    FROM customers
                    WHERE current_balance > 0
                    ORDER BY current_balance DESC, name ASC
                ");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $tot = 0.0;
                foreach ($rows as &$r) {
                    $r['current_balance'] = (float)$r['current_balance'];
                    $tot += $r['current_balance'];
                }
                unset($r);
                $response = [
                    'success' => true,
                    'summary' => ['total' => $tot, 'count' => count($rows)],
                    'rows' => $rows,
                ];
            }
        } catch (Exception $e) {
            $response = ['success' => false, 'message' => $e->getMessage()];
        }
    }

    echo json_encode($response, JSON_UNESCAPED_UNICODE);
    exit;
}

$page_title = "Wholesale Executive Dashboard";
require_once __DIR__ . '/includes/header.php';

// Initialize variables (Clean live data foundation)
$today = date('Y-m-d');
$today_sales = 0.00;
$today_cash_sales = 0.00;
$today_credit_sales = 0.00;
$today_purchases = 0.00;
$today_cash_purchases = 0.00;
$today_credit_purchases = 0.00;
$today_expenses = 0.00;
$today_cash_expenses = 0.00;
$today_bank_expenses = 0.00;
$total_receivables = 0.00;
$today_recovered = 0.00;
$total_payables = 0.00;
$cash_in_hand = 0.00;
$total_products_count = 0;
$low_stock_count = 0;
$out_of_stock_count = 0;
$low_stock_alert_total = 0;
$low_stock_products = [];
$near_expiry_count = 0;
$near_expiry_batches = [];
$recent_sales = [];
$top_routes = [];

// Prepare 7-day chart data
$sales_chart_labels = [];
$sales_chart_data = [];
$recovery_chart_data = [];

for ($i = 6; $i >= 0; $i--) {
    $date_ts = strtotime("-{$i} days");
    $day_sql = date('Y-m-d', $date_ts);
    $sales_chart_labels[] = ($i === 0) ? 'Today' : date('D, d M', $date_ts);
    $sales_chart_data[$day_sql] = 0.00;
    $recovery_chart_data[$day_sql] = 0.00;
}

// Fetch live database figures if connected
if (!empty($pdo) && $db_connected) {
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $bkid = currentBookerId($pdo);

    // 1. Today Sales
    try {
        if (isAdmin()) {
            $stmt = $pdo->prepare("SELECT COALESCE(SUM(grand_total), 0) as total, 
                                          COALESCE(SUM(paid_amount), 0) as cash_total,
                                          COALESCE(SUM(CASE WHEN paid_amount < grand_total THEN grand_total - paid_amount ELSE 0 END), 0) as credit_total
                                   FROM sales_invoices WHERE DATE(invoice_date) = :today");
            $stmt->execute(['today' => $today]);
        } else {
            $bk_sql = $bkid ? " OR booker_id = :bkid" : "";
            $stmt = $pdo->prepare("SELECT COALESCE(SUM(grand_total), 0) as total, 
                                          COALESCE(SUM(paid_amount), 0) as cash_total,
                                          COALESCE(SUM(CASE WHEN paid_amount < grand_total THEN grand_total - paid_amount ELSE 0 END), 0) as credit_total,
                                          COUNT(*) as invoice_count
                                   FROM sales_invoices 
                                   WHERE DATE(invoice_date) = :today AND (created_by = :uid {$bk_sql})");
            $params = ['today' => $today, 'uid' => $uid];
            if ($bkid) $params['bkid'] = $bkid;
            $stmt->execute($params);
        }
        if ($res = $stmt->fetch()) {
            $today_sales = (float)$res['total'];
            $today_cash_sales = (float)$res['cash_total'];
            $today_credit_sales = (float)$res['credit_total'];
            $today_invoices_count = (int)($res['invoice_count'] ?? 0);
        }
    } catch (Exception $e) {}

    // Customers count
    $total_customers_count = 0;
    try {
        $stmt_cust = $pdo->query("SELECT COUNT(*) as total FROM customers WHERE status = 1");
        if ($r = $stmt_cust->fetch()) {
            $total_customers_count = (int)$r['total'];
        }
    } catch (Exception $e) {}

    // Admin-only financial statistics
    if (isAdmin()) {
        // 2. Market Receivables (Customer Balances)
        try {
            $stmt = $pdo->query("SELECT COALESCE(SUM(current_balance), 0) as total FROM customers");
            if ($res = $stmt->fetch()) {
                $total_receivables = (float)$res['total'];
            }
        } catch (Exception $e) {}

        // Today Recovered
        try {
            $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) as total FROM customer_payments WHERE DATE(payment_date) = :today");
            $stmt->execute(['today' => $today]);
            if ($res = $stmt->fetch()) {
                $today_recovered = (float)$res['total'];
            }
        } catch (Exception $e) {}

        // 3. Today Purchases
        try {
            $stmt = $pdo->prepare("SELECT COALESCE(SUM(grand_total), 0) as total,
                                          COALESCE(SUM(CASE WHEN payment_type = 'Cash' THEN grand_total ELSE 0 END), 0) as cash_total,
                                          COALESCE(SUM(CASE WHEN payment_type != 'Cash' THEN grand_total ELSE 0 END), 0) as credit_total
                                   FROM purchases WHERE DATE(purchase_date) = :today");
            $stmt->execute(['today' => $today]);
            if ($res = $stmt->fetch()) {
                $today_purchases = (float)$res['total'];
                $today_cash_purchases = (float)$res['cash_total'];
                $today_credit_purchases = (float)$res['credit_total'];
            }
        } catch (Exception $e) {}

        // 4. Today Expenses
        try {
            $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) as total,
                                          COALESCE(SUM(CASE WHEN payment_method = 'Cash' THEN amount ELSE 0 END), 0) as cash_total,
                                          COALESCE(SUM(CASE WHEN payment_method != 'Cash' THEN amount ELSE 0 END), 0) as bank_total
                                   FROM expenses WHERE DATE(expense_date) = :today");
            $stmt->execute(['today' => $today]);
            if ($res = $stmt->fetch()) {
                $today_expenses = (float)$res['total'];
                $today_cash_expenses = (float)$res['cash_total'];
                $today_bank_expenses = (float)$res['bank_total'];
            }
        } catch (Exception $e) {}

        // 5. Supplier Payables
        try {
            $stmt = $pdo->query("SELECT COALESCE(SUM(current_balance), 0) as total FROM suppliers");
            if ($res = $stmt->fetch()) {
                $total_payables = (float)$res['total'];
            }
        } catch (Exception $e) {}

        // 6. Cash in Hand
        try {
            $has_cash_accounts = (int)$pdo->query("SELECT COUNT(*) FROM cash_accounts")->fetchColumn() > 0;
            if ($has_cash_accounts) {
                $stmt = $pdo->query("SELECT balance FROM cash_accounts WHERE is_default = 1 LIMIT 1");
                if ($res = $stmt->fetch()) {
                    $cash_in_hand = (float)$res['balance'];
                } else {
                    $stmt2 = $pdo->query("SELECT COALESCE(SUM(balance), 0) as total FROM cash_accounts");
                    if ($res2 = $stmt2->fetch()) {
                        $cash_in_hand = (float)$res2['total'];
                    }
                }
            } else {
                // No cash accounts set up: every cash movement is only in the Cash Book, so
                // Cash in Hand = all cash in (incl. opening) - all cash out. Was always 0 before.
                $cash_in_hand = (float)$pdo->query("SELECT COALESCE(SUM(CASE
                        WHEN transaction_type IN ('inflow', 'opening_balance') THEN amount
                        WHEN transaction_type = 'outflow' THEN -amount ELSE 0 END), 0) FROM cash_book")->fetchColumn();
            }
        } catch (Exception $e) {}
    }

    // 7. Total Active Products Count
    try {
        $stmt = $pdo->query("SELECT COUNT(*) as total FROM products WHERE status = 'Active'");
        if ($res = $stmt->fetch()) {
            $total_products_count = (int)$res['total'];
        }
    } catch (Exception $e) {}

    // 8. Low Stock & Out of Stock Products (Accurate Full Counts + Top 6 Preview)
    try {
        $stmt_cnt = $pdo->query("SELECT
                                    SUM(CASE WHEN current_stock > 0 AND current_stock <= reorder_level THEN 1 ELSE 0 END) as low_cnt,
                                    SUM(CASE WHEN current_stock <= 0 THEN 1 ELSE 0 END) as out_cnt,
                                    COUNT(*) as alert_total
                                 FROM products
                                 WHERE current_stock <= reorder_level AND status = 'Active'");
        if ($c_res = $stmt_cnt->fetch()) {
            $low_stock_count = (int)($c_res['low_cnt'] ?? 0);
            $out_of_stock_count = (int)($c_res['out_cnt'] ?? 0);
            $low_stock_alert_total = (int)($c_res['alert_total'] ?? 0);
        }

        $stmt = $pdo->query("SELECT p.*, c.name as company_name, cat.name as category_name 
                             FROM products p 
                             LEFT JOIN companies c ON p.company_id = c.id 
                             LEFT JOIN categories cat ON p.category_id = cat.id 
                             WHERE p.current_stock <= p.reorder_level AND p.status = 'Active'
                             ORDER BY p.current_stock ASC, p.name ASC LIMIT 6");
        $low_stock_products = $stmt->fetchAll();
    } catch (Exception $e) {}

    // 9. Near Expiry Batches (< 90 Days)
    try {
        $limit_date = date('Y-m-d', strtotime('+90 days'));
        $stmt = $pdo->prepare("SELECT b.*, p.name as product_name, c.name as company_name 
                               FROM product_batches b 
                               JOIN products p ON b.product_id = p.id 
                               LEFT JOIN companies c ON p.company_id = c.id 
                               WHERE b.expiry_date <= :limit_date AND b.expiry_date >= :today AND b.current_stock > 0 
                               ORDER BY b.expiry_date ASC LIMIT 5");
        $stmt->execute(['limit_date' => $limit_date, 'today' => $today]);
        $near_expiry_batches = $stmt->fetchAll();
        $near_expiry_count = count($near_expiry_batches);
    } catch (Exception $e) {}

    // 10. Recent Sales Invoices
    try {
        if (isAdmin()) {
            $stmt = $pdo->prepare("SELECT s.*, COALESCE(s.customer_name, c.name, 'Walk-in') as customer_name, c.shop_name, COALESCE(s.route_name, r.name, '') as route_name 
                                   FROM sales_invoices s 
                                   LEFT JOIN customers c ON s.customer_id = c.id 
                                   LEFT JOIN routes r ON s.route_id = r.id 
                                   ORDER BY s.id DESC LIMIT 6");
            $stmt->execute();
        } else {
            $bk_sql = $bkid ? " OR s.booker_id = :bkid" : "";
            $stmt = $pdo->prepare("SELECT s.*, COALESCE(s.customer_name, c.name, 'Walk-in') as customer_name, c.shop_name, COALESCE(s.route_name, r.name, '') as route_name 
                                   FROM sales_invoices s 
                                   LEFT JOIN customers c ON s.customer_id = c.id 
                                   LEFT JOIN routes r ON s.route_id = r.id 
                                   WHERE (s.created_by = :uid {$bk_sql})
                                   ORDER BY s.id DESC LIMIT 6");
            $params = ['uid' => $uid];
            if ($bkid) $params['bkid'] = $bkid;
            $stmt->execute($params);
        }
        $recent_sales = $stmt->fetchAll();
    } catch (Exception $e) {}

    // 11. 7-Day Sales & Recovery Data for Chart (Admin only)
    if (isAdmin()) {
        try {
            $seven_days_ago = date('Y-m-d', strtotime('-6 days'));
            $stmt = $pdo->prepare("SELECT DATE(invoice_date) as sdate, COALESCE(SUM(grand_total), 0) as total 
                                   FROM sales_invoices 
                                   WHERE DATE(invoice_date) >= :start_date 
                                   GROUP BY DATE(invoice_date)");
            $stmt->execute(['start_date' => $seven_days_ago]);
            while ($row = $stmt->fetch()) {
                if (isset($sales_chart_data[$row['sdate']])) {
                    $sales_chart_data[$row['sdate']] = (float)$row['total'];
                }
            }

            $stmt2 = $pdo->prepare("SELECT DATE(payment_date) as pdate, COALESCE(SUM(amount), 0) as total 
                                    FROM customer_payments 
                                    WHERE DATE(payment_date) >= :start_date 
                                    GROUP BY DATE(payment_date)");
            $stmt2->execute(['start_date' => $seven_days_ago]);
            while ($row2 = $stmt2->fetch()) {
                if (isset($recovery_chart_data[$row2['pdate']])) {
                    $recovery_chart_data[$row2['pdate']] = (float)$row2['total'];
                }
            }
        } catch (Exception $e) {}

        // 12. Route-wise Sales Share
        try {
            $stmt = $pdo->query("SELECT r.name as route_name, COALESCE(SUM(s.grand_total), 0) as total_sales 
                                 FROM sales_invoices s 
                                 JOIN routes r ON s.route_id = r.id 
                                 GROUP BY r.id, r.name 
                                 ORDER BY total_sales DESC LIMIT 5");
            $top_routes = $stmt->fetchAll();
        } catch (Exception $e) {}
    }
}

$chart_sales_values = array_values($sales_chart_data);
$chart_recovery_values = array_values($recovery_chart_data);

?>

      <!-- Greeting Bar -->
      <div class="greet-bar mb-4">
        <div class="greet-text">
          <h4 class="mb-1">Welcome back, <?= htmlspecialchars($_SESSION['user_fullname'] ?? 'Admin') ?>!</h4>
          <p class="mb-3 small" style="opacity:0.75;"><?= date('l, d F Y') ?> &mdash; Bestway Distribution Dashboard</p>
          <div>
            <a href="<?= BASE_URL ?>modules/sale/new_sale.php" class="btn btn-light btn-sm mr-2">
              <i class="fas fa-plus-circle mr-1"></i> New Sale
            </a>
            <?php if (isAdmin()): ?>
            <a href="<?= BASE_URL ?>modules/purchase/add_purchase.php" class="btn btn-light btn-sm">
              <i class="fas fa-cart-arrow-down mr-1"></i> Add Purchase
            </a>
            <?php else: ?>
            <a href="<?= BASE_URL ?>modules/sale/sales.php" class="btn btn-light btn-sm">
              <i class="fas fa-file-invoice mr-1"></i> Invoices
            </a>
            <?php endif; ?>
          </div>
        </div>
        <div class="greet-media">
          <img src="<?= BASE_URL ?>assets/images/dashboard_hero.jpg"
               alt="Bestway Distribution"
               class="greet-hero-img">
        </div>
      </div>

      <!-- KPI Stats Row -->
      <div class="row mb-4">
        <!-- Today Sales (Visible to All, scoped) -->
        <div class="<?= isAdmin() ? 'col-xl-3 col-md-6' : 'col-xl-4 col-md-6' ?> mb-3">
          <div class="card border-left-primary stat-card h-100">
            <div class="card-body py-3">
              <div class="d-flex align-items-center justify-content-between">
                <div>
                  <div class="stat-label">Today Sales</div>
                  <div class="stat-value text-primary"><?= format_currency($today_sales) ?></div>
                  <div class="stat-sub">Cash: <?= format_currency($today_cash_sales) ?> &bull; Credit: <?= format_currency($today_credit_sales) ?></div>
                </div>
                <div class="icon-circle icon-emerald">
                  <i class="fas fa-receipt"></i>
                </div>
              </div>
            </div>
          </div>
        </div>

        <?php if (isAdmin()): ?>
        <!-- Today Purchase (Admin only) -->
        <div class="col-xl-3 col-md-6 mb-3">
          <div class="card border-left-warning stat-card h-100">
            <div class="card-body py-3">
              <div class="d-flex align-items-center justify-content-between">
                <div>
                  <div class="stat-label">Today Purchase</div>
                  <div class="stat-value text-warning"><?= format_currency($today_purchases) ?></div>
                  <div class="stat-sub">Cash: <?= format_currency($today_cash_purchases) ?> &bull; Credit: <?= format_currency($today_credit_purchases) ?></div>
                </div>
                <div class="icon-circle icon-amber">
                  <i class="fas fa-cart-arrow-down"></i>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- Total Receivables (Admin only) -->
        <div class="col-xl-3 col-md-6 mb-3">
          <div class="card border-left-info stat-card h-100">
            <div class="card-body py-3">
              <div class="d-flex align-items-center justify-content-between">
                <div>
                  <div class="stat-label">Total Receivables</div>
                  <div class="stat-value text-info"><?= format_currency($total_receivables) ?></div>
                  <div class="stat-sub">Recovered Today: <?= format_currency($today_recovered) ?></div>
                </div>
                <div class="icon-circle icon-info">
                  <i class="fas fa-hand-holding-usd"></i>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- Cash in Hand (Admin only) -->
        <div class="col-xl-3 col-md-6 mb-3">
          <div class="card border-left-success stat-card h-100">
            <div class="card-body py-3">
              <div class="d-flex align-items-center justify-content-between">
                <div>
                  <div class="stat-label">Cash in Hand</div>
                  <div class="stat-value text-success"><?= format_currency($cash_in_hand) ?></div>
                  <div class="stat-sub">Payables: <?= format_currency($total_payables) ?></div>
                </div>
                <div class="icon-circle icon-cash">
                  <i class="fas fa-money-bill-alt"></i>
                </div>
              </div>
            </div>
          </div>
        </div>
        <?php else: ?>
        <!-- Salesman View: Today Invoices & Registered Customers -->
        <div class="col-xl-4 col-md-6 mb-3">
          <div class="card border-left-info stat-card h-100">
            <div class="card-body py-3">
              <div class="d-flex align-items-center justify-content-between">
                <div>
                  <div class="stat-label">Today Invoices</div>
                  <div class="stat-value text-info"><?= number_format($today_invoices_count ?? 0) ?></div>
                  <div class="stat-sub">Orders booked today</div>
                </div>
                <div class="icon-circle icon-info">
                  <i class="fas fa-receipt"></i>
                </div>
              </div>
            </div>
          </div>
        </div>

        <div class="col-xl-4 col-md-6 mb-3">
          <div class="card border-left-success stat-card h-100">
            <div class="card-body py-3">
              <div class="d-flex align-items-center justify-content-between">
                <div>
                  <div class="stat-label">Registered Customers</div>
                  <div class="stat-value text-success"><?= number_format($total_customers_count ?? 0) ?></div>
                  <div class="stat-sub">Active market buyers</div>
                </div>
                <div class="icon-circle icon-success">
                  <i class="fas fa-users"></i>
                </div>
              </div>
            </div>
          </div>
        </div>
        <?php endif; ?>
      </div>

      <!-- Quick Actions Row -->
      <div class="row mb-4">
        <div class="col-12">
          <div class="card">
            <div class="card-header">
              <h6 class="mb-0"><i class="fas fa-bolt text-warning mr-2"></i>Quick Actions</h6>
            </div>
            <div class="card-body py-3">
              <div class="row">
                <div class="col-6 col-sm-4 col-md-2 mb-2">
                  <a href="<?= BASE_URL ?>modules/sale/new_sale.php" class="chip-chip d-flex flex-column text-center">
                    <i class="fas fa-file-invoice mb-1"></i>
                    <span>New Invoice</span>
                  </a>
                </div>
                <div class="col-6 col-sm-4 col-md-2 mb-2">
                  <a href="<?= BASE_URL ?>modules/sale/sales.php" class="chip-chip d-flex flex-column text-center">
                    <i class="fas fa-list mb-1"></i>
                    <span>View Sales</span>
                  </a>
                </div>
                <?php if (isAdmin()): ?>
                <div class="col-6 col-sm-4 col-md-2 mb-2">
                  <a href="<?= BASE_URL ?>modules/reports/dsr.php" class="chip-chip d-flex flex-column text-center">
                    <i class="fas fa-calendar-check mb-1"></i>
                    <span>DSR Report</span>
                  </a>
                </div>
                <div class="col-6 col-sm-4 col-md-2 mb-2">
                  <a href="<?= BASE_URL ?>modules/purchase/add_purchase.php" class="chip-chip d-flex flex-column text-center">
                    <i class="fas fa-cart-arrow-down mb-1"></i>
                    <span>Add Purchase</span>
                  </a>
                </div>
                <div class="col-6 col-sm-4 col-md-2 mb-2">
                  <a href="<?= BASE_URL ?>modules/product/add_product.php" class="chip-chip d-flex flex-column text-center">
                    <i class="fas fa-box-open mb-1"></i>
                    <span>Add Product</span>
                  </a>
                </div>
                <div class="col-6 col-sm-4 col-md-2 mb-2">
                  <a href="<?= BASE_URL ?>modules/customer/receive_amount.php" class="chip-chip d-flex flex-column text-center">
                    <i class="fas fa-hand-holding-usd mb-1"></i>
                    <span>Receive Cash</span>
                  </a>
                </div>
                <?php else: ?>
                <div class="col-6 col-sm-4 col-md-3 mb-2">
                  <a href="<?= BASE_URL ?>modules/sale/new_sale.php" class="chip-chip d-flex flex-column text-center">
                    <i class="fas fa-plus-circle mb-1"></i>
                    <span>Create Order</span>
                  </a>
                </div>
                <div class="col-6 col-sm-4 col-md-3 mb-2">
                  <a href="<?= BASE_URL ?>modules/sale/sales.php" class="chip-chip d-flex flex-column text-center">
                    <i class="fas fa-receipt mb-1"></i>
                    <span>Sales History</span>
                  </a>
                </div>
                <div class="col-6 col-sm-4 col-md-3 mb-2">
                  <a href="<?= BASE_URL ?>modules/customer/customers.php" class="chip-chip d-flex flex-column text-center">
                    <i class="fas fa-users mb-1"></i>
                    <span>Customers</span>
                  </a>
                </div>
                <div class="col-6 col-sm-4 col-md-3 mb-2">
                  <a href="<?= BASE_URL ?>modules/customer/customers.php?add=1" class="chip-chip d-flex flex-column text-center">
                    <i class="fas fa-user-plus mb-1"></i>
                    <span>Add Customer</span>
                  </a>
                </div>
                <?php endif; ?>
              </div>
            </div>
          </div>
        </div>
      </div>

      <?php if (isAdmin()): ?>
      <!-- Charts Row (Admin only) -->
      <div class="row mb-4">
        <!-- 7-Day Sales Chart -->
        <div class="col-xl-8 mb-3">
          <div class="card h-100">
            <div class="card-header d-flex align-items-center justify-content-between">
              <h6 class="mb-0"><i class="fas fa-chart-bar text-primary mr-2"></i>7-Day Sales vs Recovery</h6>
              <span class="badge badge-primary">Weekly</span>
            </div>
            <div class="card-body">
              <div style="position:relative; height:260px;">
                <canvas id="salesRecoveryChart"></canvas>
              </div>
            </div>
          </div>
        </div>

        <!-- Stats Summary -->
        <div class="col-xl-4 mb-3">
          <div class="card h-100">
            <div class="card-header d-flex align-items-center justify-content-between">
              <h6 class="mb-0"><i class="fas fa-tachometer-alt text-success mr-2"></i>Quick Stats</h6>
              <small class="text-muted">Click to view details</small>
            </div>
            <div class="card-body p-0">
              <style>
                .quick-stat-item {
                  cursor: pointer;
                  transition: background-color 0.15s ease;
                  user-select: none;
                }
                .quick-stat-item:hover {
                  background-color: #f1f5f9;
                }
                .quick-stat-item .qs-chevron {
                  font-size: 0.72rem;
                  color: #94a3b8;
                  margin-left: 8px;
                  transition: transform 0.15s ease, color 0.15s ease;
                }
                .quick-stat-item:hover .qs-chevron {
                  transform: translateX(3px);
                  color: #334155;
                }
              </style>
              <div class="activity-list">
                <div class="activity-item quick-stat-item" role="button" tabindex="0" onclick="openQuickStatModal('products', 'all')" title="Click to view all active products">
                  <div class="activity-dot dot-in"><i class="fas fa-box"></i></div>
                  <div class="flex-grow-1">
                    <div class="activity-text">Total Products</div>
                    <div class="activity-date">Active in system</div>
                  </div>
                  <div class="activity-amount text-primary"><?= number_format($total_products_count) ?></div>
                  <i class="fas fa-chevron-right qs-chevron"></i>
                </div>
                <div class="activity-item quick-stat-item" role="button" tabindex="0" onclick="openQuickStatModal('products', 'low_stock')" title="Click to view low stock products">
                  <div class="activity-dot" style="background:#f59e0b;"><i class="fas fa-exclamation-triangle"></i></div>
                  <div class="flex-grow-1">
                    <div class="activity-text">Low Stock Items</div>
                    <div class="activity-date">Below reorder level</div>
                  </div>
                  <div class="activity-amount text-warning"><?= number_format($low_stock_count) ?></div>
                  <i class="fas fa-chevron-right qs-chevron"></i>
                </div>
                <div class="activity-item quick-stat-item" role="button" tabindex="0" onclick="openQuickStatModal('products', 'out_of_stock')" title="Click to view out of stock products">
                  <div class="activity-dot" style="background:#dc2626;"><i class="fas fa-times-circle"></i></div>
                  <div class="flex-grow-1">
                    <div class="activity-text">Out of Stock</div>
                    <div class="activity-date">Zero stock items</div>
                  </div>
                  <div class="activity-amount text-danger"><?= number_format($out_of_stock_count) ?></div>
                  <i class="fas fa-chevron-right qs-chevron"></i>
                </div>
                <div class="activity-item quick-stat-item" role="button" tabindex="0" onclick="openQuickStatModal('today_expenses')" title="Click to view today's expenses">
                  <div class="activity-dot dot-out"><i class="fas fa-file-invoice-dollar"></i></div>
                  <div class="flex-grow-1">
                    <div class="activity-text">Today Expenses</div>
                    <div class="activity-date">Cash + Bank</div>
                  </div>
                  <div class="activity-amount text-danger"><?= format_currency($today_expenses) ?></div>
                  <i class="fas fa-chevron-right qs-chevron"></i>
                </div>
                <div class="activity-item quick-stat-item" role="button" tabindex="0" onclick="openQuickStatModal('supplier_payables')" title="Click to view supplier payables breakdown">
                  <div class="activity-dot dot-in"><i class="fas fa-truck-loading"></i></div>
                  <div class="flex-grow-1">
                    <div class="activity-text">Supplier Payables</div>
                    <div class="activity-date">Outstanding balance</div>
                  </div>
                  <div class="activity-amount text-danger"><?= format_currency($total_payables) ?></div>
                  <i class="fas fa-chevron-right qs-chevron"></i>
                </div>
                <div class="activity-item quick-stat-item" role="button" tabindex="0" onclick="openQuickStatModal('market_receivables')" title="Click to view customer receivables breakdown">
                  <div class="activity-dot" style="background:#6366f1;"><i class="fas fa-university"></i></div>
                  <div class="flex-grow-1">
                    <div class="activity-text">Market Receivables</div>
                    <div class="activity-date">Customer balance due</div>
                  </div>
                  <div class="activity-amount text-primary"><?= format_currency($total_receivables) ?></div>
                  <i class="fas fa-chevron-right qs-chevron"></i>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
      <?php endif; ?>

      <!-- Tables Row -->
      <div class="row">
        <?php if (isAdmin()): ?>
        <!-- Low Stock Alert -->
        <div class="col-xl-6 mb-4">
          <div class="card h-100">
            <div class="card-header d-flex align-items-center justify-content-between">
              <h6 class="mb-0">
                <i class="fas fa-exclamation-triangle text-warning mr-2"></i>Low Stock Alert
                <?php if ($low_stock_alert_total > 0): ?>
                  <span class="badge badge-warning ml-1"><?= number_format($low_stock_alert_total) ?></span>
                <?php endif; ?>
              </h6>
              <div>
                <?php if ($low_stock_alert_total > 0): ?>
                  <button type="button" class="btn btn-outline-secondary btn-sm mr-1" onclick="openQuickStatModal('products', 'alerts')">
                    <i class="fas fa-list mr-1"></i> View All
                  </button>
                <?php endif; ?>
                <a href="<?= BASE_URL ?>modules/purchase/add_purchase.php" class="btn btn-warning btn-sm">
                  <i class="fas fa-cart-plus mr-1"></i> Order Stock
                </a>
              </div>
            </div>
            <div class="card-body p-0">
              <div class="table-responsive">
                <table class="table table-hover mb-0">
                  <thead>
                    <tr>
                      <th>Product</th>
                      <th>Company</th>
                      <th class="text-center">Stock</th>
                      <th class="text-center">Reorder</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php if (!empty($low_stock_products)): ?>
                      <?php foreach ($low_stock_products as $prod): ?>
                        <tr>
                          <td>
                            <strong><?= htmlspecialchars($prod['name']) ?></strong>
                          </td>
                          <td><span class="badge badge-info"><?= htmlspecialchars($prod['company_name'] ?? '-') ?></span></td>
                          <td class="text-center">
                            <?php if ((int)$prod['current_stock'] <= 0): ?>
                              <span class="badge badge-danger px-2 py-1">0 (Out)</span>
                            <?php else: ?>
                              <strong class="text-warning"><?= (int)$prod['current_stock'] ?></strong>
                            <?php endif; ?>
                          </td>
                          <td class="text-center text-muted"><?= $prod['reorder_level'] ?></td>
                        </tr>
                      <?php endforeach; ?>
                    <?php else: ?>
                      <tr>
                        <td colspan="4" class="text-center text-muted py-4">
                          <i class="fas fa-check-circle text-success fa-2x mb-2 d-block"></i>
                          All stock levels are optimal.
                        </td>
                      </tr>
                    <?php endif; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>
        <?php endif; ?>

        <!-- Recent Sales -->
        <div class="<?= isAdmin() ? 'col-xl-6' : 'col-xl-12' ?> mb-4">
          <div class="card h-100">
            <div class="card-header d-flex align-items-center justify-content-between">
              <h6 class="mb-0"><i class="fas fa-receipt text-primary mr-2"></i>Recent Invoices</h6>
              <a href="<?= BASE_URL ?>modules/sale/sales.php" class="btn btn-outline-primary btn-sm">View All</a>
            </div>
            <div class="card-body p-0">
              <div class="table-responsive">
                <table class="table table-hover mb-0">
                  <thead>
                    <tr>
                      <th>Invoice #</th>
                      <th>Customer</th>
                      <th class="text-right">Amount</th>
                      <th class="text-center">Print</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php if (!empty($recent_sales)): ?>
                      <?php foreach ($recent_sales as $sale): ?>
                        <tr>
                          <td><span class="badge badge-primary"><?= htmlspecialchars($sale['invoice_no']) ?></span></td>
                          <td>
                            <strong><?= htmlspecialchars($sale['customer_name']) ?></strong>
                            <?php if (!empty($sale['shop_name'])): ?>
                              <br><small class="text-muted"><?= htmlspecialchars($sale['shop_name']) ?></small>
                            <?php endif; ?>
                          </td>
                          <td class="text-right font-weight-bold"><?= format_currency($sale['grand_total']) ?></td>
                          <td class="text-center">
                            <a href="<?= BASE_URL ?>modules/sale/print_invoice.php?id=<?= $sale['id'] ?>" target="_blank" class="btn btn-sm btn-light border" title="Select Type & Print">
                              <i class="fas fa-print text-muted"></i>
                            </a>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                    <?php else: ?>
                      <tr>
                        <td colspan="4" class="text-center text-muted py-4">
                          <i class="fas fa-receipt fa-2x mb-2 d-block text-primary"></i>
                          No invoices yet.
                          <a href="<?= BASE_URL ?>modules/sale/new_sale.php" class="d-block mt-2 btn btn-primary btn-sm">Create Invoice</a>
                        </td>
                      </tr>
                    <?php endif; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>
      </div>

<?php if (isAdmin()): ?>
<!-- Quick Stats Detail Modal -->
<div class="modal fade" id="quickStatModal" tabindex="-1" role="dialog" aria-labelledby="quickStatModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-centered" role="document">
    <div class="modal-content border-0 shadow-lg">
      <div class="modal-header bg-light border-bottom py-3">
        <div>
          <h5 class="modal-title font-weight-bold mb-0" id="quickStatModalTitle">Quick Stat Details</h5>
          <small class="text-muted" id="quickStatModalSubtitle"></small>
        </div>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>
      <div class="modal-body p-3">
        <!-- Filter Tabs + Search Row -->
        <div class="d-flex flex-wrap align-items-center justify-content-between mb-3" style="gap: 10px;">
          <div id="quickStatModalTabs" class="d-flex flex-wrap" style="gap: 6px;"></div>
          <div class="input-group input-group-sm" style="max-width: 280px;">
            <div class="input-group-prepend">
              <span class="input-group-text bg-white"><i class="fas fa-search text-muted"></i></span>
            </div>
            <input type="text" id="quickStatSearchInput" class="form-control" placeholder="Search in list..." autocomplete="off">
          </div>
        </div>

        <!-- Summary Strip -->
        <div id="quickStatSummaryBar" class="mb-3 d-none"></div>

        <!-- Table Content -->
        <div class="table-responsive border rounded" style="max-height: 54vh; overflow-y: auto;">
          <table class="table table-hover table-sm mb-0" id="quickStatTable">
            <thead class="thead-light" id="quickStatThead" style="position: sticky; top: 0; z-index: 2;"></thead>
            <tbody id="quickStatTbody">
              <tr><td class="text-center py-4 text-muted">Loading...</td></tr>
            </tbody>
          </table>
        </div>
      </div>
      <div class="modal-footer bg-light py-2 d-flex justify-content-between align-items-center">
        <div class="small text-muted" id="quickStatFooterCount"></div>
        <div>
          <a href="#" id="quickStatExtraBtn" class="btn btn-warning btn-sm mr-1 d-none"></a>
          <a href="#" id="quickStatFullPageBtn" class="btn btn-primary btn-sm mr-1">
            <i class="fas fa-external-link-alt mr-1"></i> Open Full Page
          </a>
          <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Close</button>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Quick Stats Modal Script -->
<script>
(function () {
    const BASE_URL = <?= json_encode(BASE_URL) ?>;
    let currentRows = [];
    let currentStatType = '';
    let currentFilter = '';

    function esc(str) {
        return String(str == null ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function fmtRs(val) {
        return 'Rs. ' + Number(val || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function renderRows(searchTerm) {
        const tbody = document.getElementById('quickStatTbody');
        const footerCount = document.getElementById('quickStatFooterCount');
        const q = (searchTerm || '').trim().toLowerCase();

        const filtered = q === '' ? currentRows : currentRows.filter(function (row) {
            return Object.values(row).some(function (v) {
                return String(v == null ? '' : v).toLowerCase().indexOf(q) !== -1;
            });
        });

        footerCount.textContent = 'Showing ' + filtered.length + ' of ' + currentRows.length + ' record(s)';

        if (!filtered.length) {
            const colCount = document.querySelectorAll('#quickStatThead th').length || 5;
            tbody.innerHTML = '<tr><td colspan="' + colCount + '" class="text-center py-4 text-muted">' +
                '<i class="fas fa-inbox fa-2x mb-2 d-block text-secondary"></i>No matching records found.</td></tr>';
            return;
        }

        let html = '';
        if (currentStatType === 'products') {
            filtered.forEach(function (r, idx) {
                let statusBadge = '<span class="badge badge-success px-2 py-1">In Stock</span>';
                let stockClass = 'text-success';
                if (r.stock_state === 'out_of_stock') {
                    statusBadge = '<span class="badge badge-danger px-2 py-1">Out of Stock</span>';
                    stockClass = 'text-danger';
                } else if (r.stock_state === 'low_stock') {
                    statusBadge = '<span class="badge badge-warning px-2 py-1">Low Stock</span>';
                    stockClass = 'text-warning';
                }
                html += '<tr>' +
                    '<td class="text-center text-muted">' + (idx + 1) + '</td>' +
                    '<td><strong class="text-dark">' + esc(r.name) + '</strong>' +
                    (r.product_code ? '<br><small class="text-muted">' + esc(r.product_code) + '</small>' : '') + '</td>' +
                    '<td><span class="badge badge-light border">' + esc(r.company_name) + '</span></td>' +
                    '<td><small class="text-muted">' + esc(r.category_name) + '</small></td>' +
                    '<td class="text-center font-weight-bold ' + stockClass + '">' + Number(r.current_stock).toLocaleString() + '</td>' +
                    '<td class="text-center text-muted">' + Number(r.reorder_level).toLocaleString() + '</td>' +
                    '<td class="text-center">' + statusBadge + '</td>' +
                    '<td class="text-center text-nowrap">' +
                        '<a href="' + BASE_URL + 'modules/product/product_batches.php?product_id=' + r.id + '" class="btn btn-xs btn-outline-info py-0 px-2 mr-1" title="View Batches"><i class="fas fa-layer-group"></i></a>' +
                        '<a href="' + BASE_URL + 'modules/product/edit_product.php?id=' + r.id + '" class="btn btn-xs btn-outline-secondary py-0 px-2" title="Edit Product"><i class="fas fa-edit"></i></a>' +
                    '</td>' +
                '</tr>';
            });
        } else if (currentStatType === 'today_expenses') {
            filtered.forEach(function (r, idx) {
                const isCash = String(r.payment_method || '').toLowerCase() === 'cash';
                const pmBadge = isCash
                    ? '<span class="badge badge-success">Cash</span>'
                    : '<span class="badge badge-info">' + esc(r.payment_method) + '</span>';
                html += '<tr>' +
                    '<td class="text-center text-muted">' + (idx + 1) + '</td>' +
                    '<td class="font-weight-bold text-primary">' + esc(r.voucher_no || ('EXP-' + r.id)) + '</td>' +
                    '<td><span class="badge badge-light border">' + esc(r.category_name) + '</span></td>' +
                    '<td>' + esc(r.description) + '</td>' +
                    '<td>' + esc(r.payee_name) + '</td>' +
                    '<td class="text-center">' + pmBadge + '</td>' +
                    '<td class="text-right font-weight-bold text-danger">' + fmtRs(r.amount) + '</td>' +
                '</tr>';
            });
        } else if (currentStatType === 'supplier_payables') {
            filtered.forEach(function (r, idx) {
                html += '<tr>' +
                    '<td class="text-center text-muted">' + (idx + 1) + '</td>' +
                    '<td><strong class="text-dark">' + esc(r.name) + '</strong>' +
                    (r.supplier_code ? '<br><small class="text-muted">' + esc(r.supplier_code) + '</small>' : '') + '</td>' +
                    '<td>' + esc(r.company_name || '-') + '</td>' +
                    '<td>' + esc(r.phone || '-') + '</td>' +
                    '<td class="text-right font-weight-bold text-danger">' + fmtRs(r.current_balance) + '</td>' +
                    '<td class="text-center text-nowrap">' +
                        '<a href="' + BASE_URL + 'modules/supplier/supplier_ledger.php?id=' + r.id + '" class="btn btn-xs btn-outline-info py-0 px-2 mr-1" title="Supplier Ledger"><i class="fas fa-book mr-1"></i>Ledger</a>' +
                        '<a href="' + BASE_URL + 'modules/supplier/pay_amount.php?supplier_id=' + r.id + '" class="btn btn-xs btn-outline-danger py-0 px-2" title="Pay Supplier"><i class="fas fa-money-bill-wave mr-1"></i>Pay</a>' +
                    '</td>' +
                '</tr>';
            });
        } else if (currentStatType === 'market_receivables') {
            filtered.forEach(function (r, idx) {
                html += '<tr>' +
                    '<td class="text-center text-muted">' + (idx + 1) + '</td>' +
                    '<td><strong class="text-dark">' + esc(r.name) + '</strong>' +
                    (r.shop_name && r.shop_name !== r.name ? '<br><small class="text-muted">' + esc(r.shop_name) + '</small>' : '') + '</td>' +
                    '<td>' + esc(r.area || '-') + '</td>' +
                    '<td>' + esc(r.phone || '-') + '</td>' +
                    '<td class="text-right font-weight-bold text-primary">' + fmtRs(r.current_balance) + '</td>' +
                    '<td class="text-center text-nowrap">' +
                        '<a href="' + BASE_URL + 'modules/customer/customer_ledger.php?id=' + r.id + '" class="btn btn-xs btn-outline-info py-0 px-2 mr-1" title="Customer Ledger"><i class="fas fa-book-open mr-1"></i>Ledger</a>' +
                        '<a href="' + BASE_URL + 'modules/customer/receive_amount.php?customer_id=' + r.id + '" class="btn btn-xs btn-outline-success py-0 px-2" title="Receive Payment"><i class="fas fa-hand-holding-usd mr-1"></i>Receive</a>' +
                    '</td>' +
                '</tr>';
            });
        }

        tbody.innerHTML = html;
    }

    window.openQuickStatModal = function (statType, filter) {
        currentStatType = statType;
        currentFilter = filter || '';
        currentRows = [];

        const titleEl = document.getElementById('quickStatModalTitle');
        const subEl = document.getElementById('quickStatModalSubtitle');
        const tabsEl = document.getElementById('quickStatModalTabs');
        const summaryEl = document.getElementById('quickStatSummaryBar');
        const theadEl = document.getElementById('quickStatThead');
        const tbodyEl = document.getElementById('quickStatTbody');
        const searchEl = document.getElementById('quickStatSearchInput');
        const fullBtn = document.getElementById('quickStatFullPageBtn');
        const extraBtn = document.getElementById('quickStatExtraBtn');

        searchEl.value = '';
        tabsEl.innerHTML = '';
        summaryEl.innerHTML = '';
        summaryEl.classList.add('d-none');
        extraBtn.classList.add('d-none');

        if (statType === 'products') {
            const titles = {
                all: ['<i class="fas fa-box text-primary mr-2"></i>All Active Products', 'Complete inventory stock status overview'],
                in_stock: ['<i class="fas fa-check-circle text-success mr-2"></i>In Stock Products', 'Products above reorder level'],
                low_stock: ['<i class="fas fa-exclamation-triangle text-warning mr-2"></i>Low Stock Products', 'Products below or at reorder level (stock > 0)'],
                out_of_stock: ['<i class="fas fa-times-circle text-danger mr-2"></i>Out of Stock Products', 'Products currently at zero stock'],
                alerts: ['<i class="fas fa-bell text-danger mr-2"></i>Stock Alerts (Low & Out of Stock)', 'All products needing reorder or restock']
            };
            const t = titles[currentFilter] || titles.all;
            titleEl.innerHTML = t[0];
            subEl.textContent = t[1];
            theadEl.innerHTML = '<tr>' +
                '<th class="text-center" style="width:42px;">#</th>' +
                '<th>Product Name</th>' +
                '<th>Company</th>' +
                '<th>Category</th>' +
                '<th class="text-center">Current Stock</th>' +
                '<th class="text-center">Reorder</th>' +
                '<th class="text-center">Status</th>' +
                '<th class="text-center">Actions</th>' +
            '</tr>';

            let fullUrl = BASE_URL + 'modules/product/view_product_list.php';
            if (currentFilter === 'low_stock' || currentFilter === 'alerts') fullUrl += '?stock_status=low_stock';
            else if (currentFilter === 'out_of_stock') fullUrl += '?stock_status=out_of_stock';
            else if (currentFilter === 'in_stock') fullUrl += '?stock_status=in_stock';
            fullBtn.href = fullUrl;
            fullBtn.innerHTML = '<i class="fas fa-external-link-alt mr-1"></i> Open Products Page';

            extraBtn.href = BASE_URL + 'modules/purchase/add_purchase.php';
            extraBtn.innerHTML = '<i class="fas fa-cart-plus mr-1"></i> Order Stock';
            extraBtn.classList.remove('d-none');
        } else if (statType === 'today_expenses') {
            titleEl.innerHTML = '<i class="fas fa-file-invoice-dollar text-danger mr-2"></i>Today Expenses Breakdown';
            subEl.textContent = 'All cash & bank expenses recorded today (' + <?= json_encode(date('d M Y')) ?> + ')';
            theadEl.innerHTML = '<tr>' +
                '<th class="text-center" style="width:42px;">#</th>' +
                '<th>Voucher #</th>' +
                '<th>Category</th>' +
                '<th>Description</th>' +
                '<th>Payee / Paid To</th>' +
                '<th class="text-center">Method</th>' +
                '<th class="text-right">Amount</th>' +
            '</tr>';
            const todayStr = <?= json_encode($today) ?>;
            fullBtn.href = BASE_URL + 'modules/expense/expenses.php?from_date=' + todayStr + '&to_date=' + todayStr;
            fullBtn.innerHTML = '<i class="fas fa-external-link-alt mr-1"></i> Open Expenses Page';

            extraBtn.href = BASE_URL + 'modules/expense/add_expense.php';
            extraBtn.innerHTML = '<i class="fas fa-plus mr-1"></i> Add Expense';
            extraBtn.classList.remove('d-none');
        } else if (statType === 'supplier_payables') {
            titleEl.innerHTML = '<i class="fas fa-truck-loading text-danger mr-2"></i>Supplier Payables Breakdown';
            subEl.textContent = 'Suppliers with outstanding payable balance';
            theadEl.innerHTML = '<tr>' +
                '<th class="text-center" style="width:42px;">#</th>' +
                '<th>Supplier</th>' +
                '<th>Company</th>' +
                '<th>Phone</th>' +
                '<th class="text-right">Payable Balance</th>' +
                '<th class="text-center">Actions</th>' +
            '</tr>';
            fullBtn.href = BASE_URL + 'modules/supplier/suppliers.php';
            fullBtn.innerHTML = '<i class="fas fa-external-link-alt mr-1"></i> Open Suppliers Page';

            extraBtn.href = BASE_URL + 'modules/supplier/pay_amount.php';
            extraBtn.innerHTML = '<i class="fas fa-money-bill-wave mr-1"></i> Pay Supplier';
            extraBtn.classList.remove('d-none');
        } else if (statType === 'market_receivables') {
            titleEl.innerHTML = '<i class="fas fa-university text-primary mr-2"></i>Market Receivables Breakdown';
            subEl.textContent = 'Customers with outstanding balance due';
            theadEl.innerHTML = '<tr>' +
                '<th class="text-center" style="width:42px;">#</th>' +
                '<th>Customer / Shop</th>' +
                '<th>Area</th>' +
                '<th>Phone</th>' +
                '<th class="text-right">Balance Due</th>' +
                '<th class="text-center">Actions</th>' +
            '</tr>';
            fullBtn.href = BASE_URL + 'modules/customer/customers.php';
            fullBtn.innerHTML = '<i class="fas fa-external-link-alt mr-1"></i> Open Customers Page';

            extraBtn.href = BASE_URL + 'modules/customer/receive_amount.php';
            extraBtn.innerHTML = '<i class="fas fa-hand-holding-usd mr-1"></i> Receive Cash';
            extraBtn.classList.remove('d-none');
        }

        const colCount = document.querySelectorAll('#quickStatThead th').length || 5;
        tbodyEl.innerHTML = '<tr><td colspan="' + colCount + '" class="text-center py-4 text-muted"><i class="fas fa-spinner fa-spin mr-2"></i>Loading details...</td></tr>';
        document.getElementById('quickStatFooterCount').textContent = '';

        if (window.jQuery && jQuery('#quickStatModal').modal) {
            jQuery('#quickStatModal').modal('show');
        }

        const url = BASE_URL + 'index.php?ajax_stat=' + encodeURIComponent(statType) +
            (currentFilter ? '&filter=' + encodeURIComponent(currentFilter) : '');

        fetch(url, { credentials: 'same-origin' })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (!data || !data.success) {
                    tbodyEl.innerHTML = '<tr><td colspan="' + colCount + '" class="text-center py-4 text-danger">Failed to load data.</td></tr>';
                    return;
                }

                currentRows = data.rows || [];

                if (statType === 'products' && data.summary) {
                    const s = data.summary;
                    const tabDefs = [
                        { key: 'alerts', label: 'All Alerts', count: s.alerts, activeCls: 'btn-dark', idleCls: 'btn-outline-dark' },
                        { key: 'low_stock', label: 'Low Stock', count: s.low_stock, activeCls: 'btn-warning', idleCls: 'btn-outline-warning' },
                        { key: 'out_of_stock', label: 'Out of Stock', count: s.out_of_stock, activeCls: 'btn-danger', idleCls: 'btn-outline-danger' },
                        { key: 'in_stock', label: 'In Stock', count: s.in_stock, activeCls: 'btn-success', idleCls: 'btn-outline-success' },
                        { key: 'all', label: 'All Active', count: s.all, activeCls: 'btn-primary', idleCls: 'btn-outline-primary' }
                    ];
                    tabsEl.innerHTML = tabDefs.map(function (tb) {
                        const isAct = (currentFilter || 'all') === tb.key;
                        return '<button type="button" class="btn btn-sm ' + (isAct ? tb.activeCls : tb.idleCls) + '" onclick="openQuickStatModal(\'products\', \'' + tb.key + '\')">' +
                            tb.label + ' <span class="badge badge-light ml-1">' + Number(tb.count || 0).toLocaleString() + '</span></button>';
                    }).join('');
                } else if (statType === 'today_expenses' && data.summary) {
                    summaryEl.classList.remove('d-none');
                    summaryEl.innerHTML =
                        '<div class="d-flex flex-wrap" style="gap:8px;">' +
                        '<span class="badge badge-danger p-2">Total: ' + fmtRs(data.summary.total) + '</span>' +
                        '<span class="badge badge-success p-2">Cash: ' + fmtRs(data.summary.cash) + '</span>' +
                        '<span class="badge badge-info p-2">Bank/Other: ' + fmtRs(data.summary.bank) + '</span>' +
                        '</div>';
                } else if (statType === 'supplier_payables' && data.summary) {
                    summaryEl.classList.remove('d-none');
                    summaryEl.innerHTML =
                        '<div class="d-flex flex-wrap" style="gap:8px;">' +
                        '<span class="badge badge-danger p-2">Total Payable: ' + fmtRs(data.summary.total) + '</span>' +
                        '<span class="badge badge-secondary p-2">Suppliers with Due: ' + Number(data.summary.count || 0).toLocaleString() + '</span>' +
                        '</div>';
                } else if (statType === 'market_receivables' && data.summary) {
                    summaryEl.classList.remove('d-none');
                    summaryEl.innerHTML =
                        '<div class="d-flex flex-wrap" style="gap:8px;">' +
                        '<span class="badge badge-primary p-2">Total Receivable: ' + fmtRs(data.summary.total) + '</span>' +
                        '<span class="badge badge-secondary p-2">Customers with Due: ' + Number(data.summary.count || 0).toLocaleString() + '</span>' +
                        '</div>';
                }

                renderRows(searchEl.value);
            })
            .catch(function () {
                tbodyEl.innerHTML = '<tr><td colspan="' + colCount + '" class="text-center py-4 text-danger">Error loading data.</td></tr>';
            });
    };

    document.addEventListener('DOMContentLoaded', function () {
        const searchEl = document.getElementById('quickStatSearchInput');
        if (searchEl) {
            searchEl.addEventListener('input', function () {
                renderRows(this.value);
            });
        }
        document.querySelectorAll('.quick-stat-item').forEach(function (el) {
            el.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    el.click();
                }
            });
        });
    });
})();
</script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@3.9.1/dist/chart.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var chartCanvas = document.getElementById('salesRecoveryChart');
    if (!chartCanvas) return;
    var ctx1 = chartCanvas.getContext('2d');
    new Chart(ctx1, {
        type: 'bar',
        data: {
            labels: <?= json_encode($sales_chart_labels) ?>,
            datasets: [
                {
                    label: 'Sales (Rs.)',
                    data: <?= json_encode($chart_sales_values) ?>,
                    backgroundColor: 'rgba(16, 185, 129, 0.8)',
                    borderColor: '#10b981',
                    borderWidth: 1,
                    borderRadius: 4
                },
                {
                    label: 'Recovery (Rs.)',
                    data: <?= json_encode($chart_recovery_values) ?>,
                    backgroundColor: 'rgba(14, 165, 233, 0.7)',
                    borderColor: '#0ea5e9',
                    borderWidth: 1,
                    borderRadius: 4
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    position: 'top',
                    labels: { font: { family: 'Poppins' }, boxWidth: 12, padding: 12 }
                },
                tooltip: {
                    callbacks: {
                        label: function(ctx) {
                            return ' ' + ctx.dataset.label + ': Rs. ' + Number(ctx.raw).toLocaleString();
                        }
                    }
                }
            },
            scales: {
                x: { grid: { display: false } },
                y: {
                    beginAtZero: true,
                    ticks: {
                        callback: function(v) {
                            if (v >= 1000) return 'Rs ' + (v/1000) + 'k';
                            return 'Rs ' + v;
                        }
                    }
                }
            }
        }
    });
});
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
