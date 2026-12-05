<?php
/**
 * Purchase Returns History - Printable Report
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';

requireRole(['admin']);

$search        = trim($_GET['search'] ?? '');
$supplier_id   = intval($_GET['supplier_id'] ?? 0);
$refund_method = trim($_GET['refund_method'] ?? '');
$status        = trim($_GET['status'] ?? '');
$start_date    = trim($_GET['start_date'] ?? '');
$end_date      = trim($_GET['end_date'] ?? '');

$where = ["1=1"];
$params = [];

if (!empty($search)) {
    $where[] = "(pr.return_no LIKE ? OR p.bill_no LIKE ? OR s.name LIKE ? OR s.company_name LIKE ? OR pr.reason LIKE ?)";
    $like = "%$search%";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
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

// Company Information
$biz_name = 'Bestway Distribution';
$biz_tag  = 'Authorized Pharmaceutical Wholesalers & Distributors';
$biz_addr = 'Flate #01 Majid Haleema Sadia road Gate #01 Al Rehman Garden Ph 2 Sharaqpur Road Sheikhupura';
$biz_ph   = '0329-9339000';

$supplier_name_selected = '';
$returns_list = [];

if ($db_connected && $pdo) {
    try {
        $c_settings = $pdo->query("SELECT * FROM company_settings LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($c_settings) {
            $biz_name = $c_settings['business_name'] ?: $biz_name;
            $biz_tag  = $c_settings['tagline'] ?: $biz_tag;
            $biz_addr = $c_settings['address'] ?: $biz_addr;
            $biz_ph   = $c_settings['phone'] ?: $biz_ph;
        }

        if ($supplier_id > 0) {
            $s_stmt = $pdo->prepare("SELECT name, company_name FROM suppliers WHERE id = ?");
            $s_stmt->execute([$supplier_id]);
            $s_row = $s_stmt->fetch(PDO::FETCH_ASSOC);
            if ($s_row) {
                $supplier_name_selected = $s_row['name'] . (!empty($s_row['company_name']) ? " ({$s_row['company_name']})" : "");
            }
        }

        $stmt_returns = $pdo->prepare("
            SELECT pr.*,
                   p.bill_no,
                   p.purchase_date,
                   s.name as supplier_name,
                   s.company_name as supplier_company,
                   COUNT(pri.id) as item_count,
                   COALESCE(SUM(pri.quantity), 0) as total_units_returned,
                   GROUP_CONCAT(DISTINCT CONCAT(COALESCE(prod.name, 'Medicine'), ' (', pri.quantity, ')') SEPARATOR ', ') as returned_summary
            FROM purchase_returns pr
            LEFT JOIN purchases p ON p.id = pr.purchase_id
            LEFT JOIN suppliers s ON s.id = pr.supplier_id
            LEFT JOIN purchase_return_items pri ON pri.purchase_return_id = pr.id
            LEFT JOIN products prod ON prod.id = pri.product_id
            WHERE $where_sql
            GROUP BY pr.id
            ORDER BY pr.return_date DESC, pr.id DESC
        ");
        $stmt_returns->execute($params);
        $returns_list = $stmt_returns->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        die("Error fetching returns: " . $e->getMessage());
    }
}

// Totals
$total_amount = 0;
$total_units = 0;
foreach ($returns_list as $row) {
    $total_amount += floatval($row['total_amount'] ?? 0);
    $total_units  += intval($row['total_units_returned'] ?? 0);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Purchase Returns Report - <?= htmlspecialchars($biz_name) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <style>
        body {
            background-color: #f8fafc;
            color: #0f172a;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            font-size: 12px;
            margin: 0;
            padding: 20px;
        }
        .print-container {
            max-width: 1100px;
            margin: 0 auto;
            background: #ffffff;
            padding: 28px 32px;
            border-radius: 8px;
            box-shadow: 0 4px 16px rgba(0,0,0,0.06);
        }
        .report-header {
            border-bottom: 2px solid #0f172a;
            padding-bottom: 12px;
            margin-bottom: 14px;
        }
        .table-report {
            width: 100%;
            border-collapse: collapse;
            font-size: 11.5px;
        }
        .table-report th {
            background-color: #fee2e2 !important;
            color: #991b1b;
            font-weight: 700;
            text-transform: uppercase;
            font-size: 10.5px;
            padding: 7px 8px;
            border: 1px solid #fca5a5;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .table-report td {
            padding: 6px 8px;
            border: 1px solid #e2e8f0;
            vertical-align: middle;
        }
        .table-report tr:nth-child(even) td {
            background-color: #fef2f2 !important;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .table-report tfoot th {
            background-color: #fee2e2 !important;
            color: #991b1b;
            font-weight: 800;
            font-size: 11px;
            padding: 8px;
            border: 1px solid #f87171;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .no-print {
            display: flex;
            gap: 8px;
            justify-content: flex-end;
            margin-bottom: 16px;
        }
        @media print {
            body {
                background: #ffffff;
                padding: 0;
            }
            .print-container {
                box-shadow: none;
                padding: 0;
                max-width: 100%;
            }
            .no-print {
                display: none !important;
            }
        }
    </style>
</head>
<body>

<div class="print-container">
    <div class="no-print">
        <button onclick="window.print()" class="btn btn-sm btn-primary font-weight-bold px-3">
            <i class="fas fa-print me-1"></i> Print
        </button>
        <button onclick="window.close()" class="btn btn-sm btn-outline-secondary px-3">
            <i class="fas fa-times me-1"></i> Close
        </button>
    </div>

    <div class="report-header">
        <div class="d-flex justify-content-between align-items-start">
            <div>
                <h3 class="fw-bold mb-1" style="color: #b91c1c;"><?= htmlspecialchars($biz_name) ?></h3>
                <div class="text-muted small"><?= htmlspecialchars($biz_tag) ?></div>
                <div class="text-muted small"><?= htmlspecialchars($biz_addr) ?> | Ph: <?= htmlspecialchars($biz_ph) ?></div>
            </div>
            <div class="text-end">
                <span class="badge bg-danger fs-6 px-3 py-2 text-uppercase">Purchase Returns Report</span>
                <div class="small text-muted mt-2">Generated: <?= date('d M Y, h:i A') ?></div>
            </div>
        </div>

        <!-- Filter info -->
        <div class="mt-3 pt-2 border-top d-flex flex-wrap gap-3 small text-muted">
            <?php if (!empty($supplier_name_selected)): ?>
                <div><strong>Supplier:</strong> <?= htmlspecialchars($supplier_name_selected) ?></div>
            <?php endif; ?>
            <?php if (!empty($refund_method)): ?>
                <div><strong>Refund Method:</strong> <?= htmlspecialchars($refund_method) ?></div>
            <?php endif; ?>
            <?php if (!empty($start_date) || !empty($end_date)): ?>
                <div><strong>Date Range:</strong> <?= !empty($start_date) ? date('d-M-Y', strtotime($start_date)) : 'Start' ?> to <?= !empty($end_date) ? date('d-M-Y', strtotime($end_date)) : 'Today' ?></div>
            <?php endif; ?>
            <?php if (!empty($search)): ?>
                <div><strong>Search:</strong> "<?= htmlspecialchars($search) ?>"</div>
            <?php endif; ?>
            <div><strong>Total Records:</strong> <?= count($returns_list) ?></div>
        </div>
    </div>

    <table class="table-report">
        <thead>
            <tr>
                <th style="width: 40px;" class="text-center">Sr#</th>
                <th style="width: 100px;">Debit Note #</th>
                <th style="width: 85px;">Date</th>
                <th style="width: 95px;">Original Bill</th>
                <th>Supplier / Company</th>
                <th>Returned Medicines Summary</th>
                <th style="width: 60px;" class="text-center">Units</th>
                <th style="width: 110px;">Refund Method</th>
                <th style="width: 100px;" class="text-end">Amount (Rs.)</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($returns_list)): ?>
                <tr>
                    <td colspan="9" class="text-center py-4 text-muted">No purchase return records found matching your filter criteria.</td>
                </tr>
            <?php else: ?>
                <?php $sr = 1; foreach ($returns_list as $row): ?>
                    <tr>
                        <td class="text-center"><?= $sr++ ?></td>
                        <td class="fw-bold" style="color: #b91c1c; font-family: monospace;"><?= htmlspecialchars($row['return_no']) ?></td>
                        <td><?= date('d-M-Y', strtotime($row['return_date'])) ?></td>
                        <td><?= !empty($row['bill_no']) ? htmlspecialchars($row['bill_no']) : '<span class="text-muted">Direct Return</span>' ?></td>
                        <td>
                            <strong><?= htmlspecialchars($row['supplier_name'] ?? 'N/A') ?></strong>
                            <?php if (!empty($row['supplier_company'])): ?>
                                <br><small class="text-muted"><?= htmlspecialchars($row['supplier_company']) ?></small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <small class="text-dark"><?= htmlspecialchars($row['returned_summary'] ?? '-') ?></small>
                            <?php if (!empty($row['reason'])): ?>
                                <br><small class="text-muted fst-italic">Reason: <?= htmlspecialchars($row['reason']) ?></small>
                            <?php endif; ?>
                        </td>
                        <td class="text-center fw-bold"><?= number_format($row['total_units_returned']) ?></td>
                        <td><small><?= htmlspecialchars($row['payment_method'] ?? 'N/A') ?></small></td>
                        <td class="text-end fw-bold" style="color: #b91c1c;">Rs. <?= number_format($row['total_amount'], 2) ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
        <tfoot>
            <tr>
                <th colspan="6" class="text-end">Total (<?= count($returns_list) ?> Returns):</th>
                <th class="text-center"><?= number_format($total_units) ?></th>
                <th></th>
                <th class="text-end">Rs. <?= number_format($total_amount, 2) ?></th>
            </tr>
        </tfoot>
    </table>

    <div class="mt-4 pt-3 border-top text-muted small d-flex justify-content-between">
        <div>Bestway Management System | Confidential Financial Audit Report</div>
        <div>Page 1 of 1</div>
    </div>
</div>

<script>
window.addEventListener('load', function() {
    // Automatically trigger print dialog if requested
    const urlParams = new URLSearchParams(window.location.search);
    if (urlParams.get('autoprint') === '1') {
        window.print();
    }
});
</script>
</body>
</html>
