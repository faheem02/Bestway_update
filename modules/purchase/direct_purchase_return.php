<?php
ob_start();
/**
 * Bestway Wholesale Distribution - Direct Purchase Return (Debit Note without a bill)
 * Return medicines to a supplier batch-wise without selecting a purchase bill.
 * Rate is taken automatically from the purchase bill the batch came in on (net of supplier discount).
 */
$page_title = "Direct Purchase Return";
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
requireRole(['admin']);

if (!function_exists('directReturnSourceInfo')) {
    /**
     * Where a batch came from and the rate it was bought at.
     * Prefers a purchase of this batch from the selected supplier, otherwise the latest purchase.
     * Rate = billed rate net of supplier/bill discount (same rule as bill-based returns),
     * falling back to the batch purchase price, then opening stock rate, then product purchase price.
     */
    function directReturnSourceInfo($pdo, $product_id, $batch_no, $supplier_id = 0) {
        $info = ['purchase_item_id' => null, 'bill_no' => '', 'source_supplier_id' => 0, 'source_supplier' => '', 'rate' => 0.0, 'rate_source' => ''];
        try {
            $st = $pdo->prepare("
                SELECT pi.id, pi.purchase_price, p.bill_no, p.supplier_id, s.name AS supplier_name
                FROM purchase_items pi
                JOIN purchases p ON p.id = pi.purchase_id
                LEFT JOIN suppliers s ON s.id = p.supplier_id
                WHERE pi.product_id = ? AND pi.batch_no = ?
                ORDER BY (p.supplier_id = ?) DESC, p.purchase_date DESC, pi.id DESC
                LIMIT 1
            ");
            $st->execute([(int)$product_id, (string)$batch_no, (int)$supplier_id]);
            if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                $info['purchase_item_id']   = (int)$row['id'];
                $info['bill_no']            = (string)$row['bill_no'];
                $info['source_supplier_id'] = (int)$row['supplier_id'];
                $info['source_supplier']    = (string)($row['supplier_name'] ?? '');
                // Same rate the bill-based return uses: the bill line's purchase rate, capped at the net billed rate
                $rate = (float)purchaseReturnUnitPrice($pdo, (int)$row['id'], (float)$row['purchase_price']);
                if ($rate > 0) {
                    $info['rate'] = $rate;
                    $info['rate_source'] = 'Bill ' . $row['bill_no'];
                    return $info;
                }
            }

            $st = $pdo->prepare("SELECT purchase_price FROM product_batches WHERE product_id = ? AND batch_no = ? LIMIT 1");
            $st->execute([(int)$product_id, (string)$batch_no]);
            $r = (float)$st->fetchColumn();
            if ($r > 0) { $info['rate'] = $r; $info['rate_source'] = 'Batch rate'; return $info; }

            $st = $pdo->prepare("SELECT purchase_rate FROM opening_stock_logs WHERE product_id = ? AND batch_no = ? ORDER BY id DESC LIMIT 1");
            $st->execute([(int)$product_id, (string)$batch_no]);
            $r = (float)$st->fetchColumn();
            if ($r > 0) { $info['rate'] = $r; $info['rate_source'] = 'Opening stock rate'; return $info; }

            $st = $pdo->prepare("SELECT purchase_price FROM products WHERE id = ? LIMIT 1");
            $st->execute([(int)$product_id]);
            $r = (float)$st->fetchColumn();
            if ($r > 0) { $info['rate'] = $r; $info['rate_source'] = 'Product purchase price'; }
        } catch (Exception $e) {}
        return $info;
    }
}

// ------------------------------------------------------------------
// AJAX: product search (products that have stock)
// ------------------------------------------------------------------
if (isset($_GET['action']) && $_GET['action'] === 'search_product') {
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/json');
    $q = trim($_GET['q'] ?? '');
    $res = [];
    if ($db_connected && $pdo && $q !== '') {
        try {
            $st = $pdo->prepare("
                SELECT id, name, product_code, generic_name, current_stock
                FROM products
                WHERE (name LIKE :l1 OR product_code LIKE :l2 OR generic_name LIKE :l3)
                  AND current_stock > 0
                ORDER BY CASE WHEN name LIKE :s1 THEN 1 WHEN product_code LIKE :s2 THEN 2 ELSE 3 END, name ASC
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
// AJAX: batches of a product with stock + auto rate
// ------------------------------------------------------------------
if (isset($_GET['action']) && $_GET['action'] === 'product_batches') {
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/json');
    $pid = intval($_GET['product_id'] ?? 0);
    $sid = intval($_GET['supplier_id'] ?? 0);
    $out = ['product_stock' => 0, 'batches' => []];
    if ($db_connected && $pdo && $pid > 0) {
        try {
            $st = $pdo->prepare("SELECT current_stock FROM products WHERE id = ?");
            $st->execute([$pid]);
            $out['product_stock'] = (int)$st->fetchColumn();

            // Some batch numbers exist in more than one row: show them once with their combined stock
            $st = $pdo->prepare("
                SELECT batch_no, MIN(expiry_date) AS expiry_date, SUM(current_stock) AS current_stock
                FROM product_batches
                WHERE product_id = ? AND current_stock > 0
                GROUP BY batch_no
                ORDER BY MIN(expiry_date) ASC, MIN(id) ASC
            ");
            $st->execute([$pid]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) {
                $src = directReturnSourceInfo($pdo, $pid, $b['batch_no'], $sid);
                $out['batches'][] = [
                    'batch_no'           => $b['batch_no'],
                    'expiry_date'        => $b['expiry_date'],
                    'batch_stock'        => (int)$b['current_stock'],
                    // never return more than the product itself shows in stock
                    'available'          => max(0, min((int)$b['current_stock'], $out['product_stock'])),
                    'rate'               => round($src['rate'], 2),
                    'rate_source'        => $src['rate_source'],
                    'bill_no'            => $src['bill_no'],
                    'source_supplier_id' => $src['source_supplier_id'],
                    'source_supplier'    => $src['source_supplier'],
                ];
            }
        } catch (Exception $e) {}
    }
    echo json_encode($out);
    exit;
}

$message  = "";
$msg_type = "";

// ------------------------------------------------------------------
// Edit mode: only for returns that are NOT linked to a purchase bill
// ------------------------------------------------------------------
$edit_id     = intval($_GET['edit'] ?? ($_POST['edit_id'] ?? 0));
$edit_return = null;
$edit_items  = [];
if ($edit_id > 0 && $db_connected && $pdo) {
    $st = $pdo->prepare("SELECT * FROM purchase_returns WHERE id = ?");
    $st->execute([$edit_id]);
    $edit_return = $st->fetch(PDO::FETCH_ASSOC);
    if (!$edit_return) {
        $edit_id = 0;
        $message = "Purchase return not found.";
        $msg_type = "danger";
    } elseif (intval($edit_return['purchase_id'] ?? 0) > 0) {
        // Bill-based return -> its own edit page
        header("Location: edit_purchase_return.php?id=" . $edit_id);
        exit;
    }
}

// ------------------------------------------------------------------
// Save (create or update) Direct Purchase Return
// ------------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['save_direct_return'])) {
    $supplier_id     = intval($_POST['supplier_id'] ?? 0);
    $return_date     = trim($_POST['return_date'] ?? date('Y-m-d'));
    $refund_type     = trim($_POST['refund_type'] ?? 'Adjust / Deduct Supplier Balance');
    $cash_account_id = !empty($_POST['cash_account_id']) ? intval($_POST['cash_account_id']) : null;
    $bank_account_id = !empty($_POST['bank_account_id']) ? intval($_POST['bank_account_id']) : null;
    $reason          = trim($_POST['reason'] ?? '');
    $items           = $_POST['items'] ?? [];

    $allowed_refunds = ['Adjust / Deduct Supplier Balance', 'Cash Refund', 'Bank Refund'];
    if (!in_array($refund_type, $allowed_refunds, true)) $refund_type = 'Adjust / Deduct Supplier Balance';
    if ($refund_type !== 'Cash Refund') $cash_account_id = null;
    if ($refund_type !== 'Bank Refund') $bank_account_id = null;
    if ($reason === '') $reason = 'Direct Purchase Return to Supplier';

    try {
        if (!$db_connected || !$pdo) throw new Exception("Database not connected.");
        if ($supplier_id <= 0) throw new Exception("Please select a supplier.");
        if ($refund_type === 'Bank Refund' && !$bank_account_id) throw new Exception("Please select a bank account.");
        if (empty($items) || !is_array($items)) throw new Exception("Please add at least one medicine to return.");

        $pdo->beginTransaction();

        $old_supplier_id = 0;
        if ($edit_id > 0) {
            // Lock and re-check the return being edited
            $st = $pdo->prepare("SELECT * FROM purchase_returns WHERE id = ? FOR UPDATE");
            $st->execute([$edit_id]);
            $old = $st->fetch(PDO::FETCH_ASSOC);
            if (!$old || intval($old['purchase_id'] ?? 0) > 0) throw new Exception("This return cannot be edited here.");
            $old_supplier_id = intval($old['supplier_id']);

            // 1. Put the previously returned stock back
            $st = $pdo->prepare("SELECT product_id, batch_no, quantity FROM purchase_return_items WHERE purchase_return_id = ?");
            $st->execute([$edit_id]);
            $st_add_p = $pdo->prepare("UPDATE products SET current_stock = current_stock + ? WHERE id = ?");
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $oi) {
                if ((int)$oi['product_id'] > 0) {
                    $st_add_p->execute([(int)$oi['quantity'], (int)$oi['product_id']]);
                    // one row only, even when the batch number exists in more than one row
                    if (!empty($oi['batch_no'])) adjustBatchStock($pdo, (int)$oi['product_id'], $oi['batch_no'], (int)$oi['quantity']);
                }
            }

            // 2. Undo the previous refund money (same as bill-based edit)
            reverseReturnRefund($pdo, $edit_id, 'purchase_return');
            if (($old['payment_method'] ?? '') === 'Cash Refund' && !empty($old['cash_account_id'])) {
                $pdo->prepare("UPDATE cash_accounts SET balance = balance - ? WHERE id = ?")->execute([(float)$old['total_amount'], (int)$old['cash_account_id']]);
            }
            $pdo->prepare("DELETE FROM purchase_return_items WHERE purchase_return_id = ?")->execute([$edit_id]);
        }

        // 3. Validate lines against current stock (batch-wise) and the bought rate
        $lines = [];
        $need  = []; // total qty per product|batch, to validate duplicated lines together
        foreach ($items as $it) {
            $pid  = intval($it['product_id'] ?? 0);
            $bno  = trim($it['batch_no'] ?? '');
            $qty  = intval($it['quantity'] ?? 0);
            $rate = round(floatval($it['price'] ?? 0), 2);
            $cond = trim($it['condition'] ?? 'Good');
            if ($pid <= 0 || $qty <= 0) continue;
            if ($bno === '') throw new Exception("Please select a batch for every medicine.");
            $lines[] = ['product_id' => $pid, 'batch_no' => $bno, 'quantity' => $qty, 'price' => $rate, 'condition' => $cond];
            $need[$pid . '|' . $bno] = ($need[$pid . '|' . $bno] ?? 0) + $qty;
        }
        if (empty($lines)) throw new Exception("Please enter a return quantity of 1 or more for at least one medicine.");

        $st_prod  = $pdo->prepare("SELECT name, current_stock FROM products WHERE id = ? FOR UPDATE");
        $st_batch = $pdo->prepare("SELECT SUM(current_stock) FROM product_batches WHERE product_id = ? AND batch_no = ? FOR UPDATE");
        $prod_need = [];
        foreach ($need as $key => $q) {
            [$pid, $bno] = explode('|', $key, 2);
            $st_prod->execute([(int)$pid]);
            $prod = $st_prod->fetch(PDO::FETCH_ASSOC);
            if (!$prod) throw new Exception("Medicine not found.");
            $st_batch->execute([(int)$pid, $bno]);
            $bstock = $st_batch->fetchColumn();
            if ($bstock === false || $bstock === null) throw new Exception("Batch '{$bno}' not found for '{$prod['name']}'.");
            if ($q > (int)$bstock) {
                throw new Exception("Return quantity ({$q}) for '{$prod['name']}' batch '{$bno}' is more than the batch stock (" . (int)$bstock . ").");
            }
            $prod_need[(int)$pid] = ($prod_need[(int)$pid] ?? 0) + $q;
            if ($prod_need[(int)$pid] > (int)$prod['current_stock']) {
                throw new Exception("Return quantity for '{$prod['name']}' is more than its current stock (" . (int)$prod['current_stock'] . ").");
            }
        }

        $total = 0.0;
        foreach ($lines as &$ln) {
            $src = directReturnSourceInfo($pdo, $ln['product_id'], $ln['batch_no'], $supplier_id);
            // Rate comes from the bill the batch was bought on; it may be lowered, never raised above it
            if ($src['rate'] > 0 && ($ln['price'] <= 0 || $ln['price'] > $src['rate'])) $ln['price'] = round($src['rate'], 2);
            if ($ln['price'] <= 0) throw new Exception("Rate not found for batch '{$ln['batch_no']}'. Please enter the rate.");
            $ln['purchase_item_id'] = $src['purchase_item_id'];
            $ln['total'] = round($ln['quantity'] * $ln['price'], 2);
            $total += $ln['total'];
        }
        unset($ln);
        $total = round($total, 2);

        $user_id = $_SESSION['user_id'] ?? 1;

        // 4. Header
        if ($edit_id > 0) {
            $pdo->prepare("UPDATE purchase_returns
                              SET supplier_id = ?, return_date = ?, total_amount = ?, reason = ?, payment_method = ?, cash_account_id = ?, bank_account_id = ?
                            WHERE id = ?")
                ->execute([$supplier_id, $return_date, $total, $reason, $refund_type, $cash_account_id, $bank_account_id, $edit_id]);
            $return_id = $edit_id;
            $return_no = $old['return_no'];
        } else {
            // Next debit note number (same series as bill-based returns)
            $return_no = "PRTN-" . date('Y') . "-0001";
            $last = $pdo->query("SELECT return_no FROM purchase_returns WHERE return_no REGEXP '^PRTN-[0-9]{4}-[0-9]+$' ORDER BY id DESC LIMIT 1")->fetchColumn();
            if ($last && preg_match('/PRTN-\d+-(\d+)/i', $last, $m)) {
                $return_no = "PRTN-" . date('Y') . "-" . str_pad(intval($m[1]) + 1, 4, '0', STR_PAD_LEFT);
            } else {
                $cnt = intval($pdo->query("SELECT COUNT(*) FROM purchase_returns")->fetchColumn()) + 1;
                $return_no = "PRTN-" . date('Y') . "-" . str_pad($cnt, 4, '0', STR_PAD_LEFT);
            }
            $pdo->prepare("INSERT INTO purchase_returns (
                                return_no, purchase_id, supplier_id, return_date, total_amount, reason,
                                status, created_by, payment_method, cash_account_id, bank_account_id
                           ) VALUES (?, NULL, ?, ?, ?, ?, 'Completed', ?, ?, ?, ?)")
                ->execute([$return_no, $supplier_id, $return_date, $total, $reason, $user_id, $refund_type, $cash_account_id, $bank_account_id]);
            $return_id = (int)$pdo->lastInsertId();
        }

        // 5. Items + stock out (product and the exact batch)
        $st_item = $pdo->prepare("INSERT INTO purchase_return_items (
                                      purchase_return_id, product_id, batch_no, quantity,
                                      purchase_price, total_price, purchase_item_id, return_condition
                                  ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $st_sub_p = $pdo->prepare("UPDATE products SET current_stock = current_stock - ? WHERE id = ?");
        foreach ($lines as $ln) {
            $st_item->execute([$return_id, $ln['product_id'], $ln['batch_no'], $ln['quantity'], $ln['price'], $ln['total'], $ln['purchase_item_id'], $ln['condition']]);
            $st_sub_p->execute([$ln['quantity'], $ln['product_id']]);
            // Taken row by row, so a batch number stored in two rows is not reduced twice
            adjustBatchStock($pdo, (int)$ln['product_id'], $ln['batch_no'], -(int)$ln['quantity']);
        }

        // 6. Money: cash account / cash book / bank book, then supplier ledger rebuild
        if ($refund_type === 'Cash Refund' && $cash_account_id) {
            $pdo->prepare("UPDATE cash_accounts SET balance = balance + ? WHERE id = ?")->execute([$total, $cash_account_id]);
        }
        recordReturnRefund($pdo, $return_id, $return_date, $refund_type, $total, $bank_account_id,
            "Direct Purchase Return #{$return_no} refund" . ($edit_id > 0 ? " (edited)" : ""), 'purchase_return');

        syncSupplierLedger($pdo, $supplier_id);
        if ($old_supplier_id > 0 && $old_supplier_id !== $supplier_id) syncSupplierLedger($pdo, $old_supplier_id);

        $pdo->commit();

        $_SESSION['flash_message'] = "Direct Purchase Return #{$return_no} " . ($edit_id > 0 ? "updated" : "saved") . " successfully. Stock deducted from the selected batches.";
        $_SESSION['flash_type'] = 'success';
        $_SESSION['flash_return_id'] = $return_id;
        while (ob_get_level() > 0) { ob_end_clean(); }
        header("Location: direct_purchase_return.php" . ($edit_id > 0 ? "?edit=" . $edit_id : ""));
        exit;
    } catch (Exception $e) {
        if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
        $message = "Error: " . htmlspecialchars($e->getMessage());
        $msg_type = "danger";
    }
}

// Flash after redirect
$flash_return_id = 0;
if (!empty($_SESSION['flash_message']) && empty($message)) {
    $message = htmlspecialchars($_SESSION['flash_message']);
    $msg_type = $_SESSION['flash_type'] ?? 'success';
    $flash_return_id = intval($_SESSION['flash_return_id'] ?? 0);
    unset($_SESSION['flash_message'], $_SESSION['flash_type'], $_SESSION['flash_return_id']);
}

// Reload edit data (after a save it reflects the new values)
if ($edit_id > 0 && $db_connected && $pdo) {
    $st = $pdo->prepare("SELECT * FROM purchase_returns WHERE id = ?");
    $st->execute([$edit_id]);
    $edit_return = $st->fetch(PDO::FETCH_ASSOC);
    $st = $pdo->prepare("SELECT pri.*, p.name AS product_name, p.product_code, p.current_stock AS product_stock,
                                pb.current_stock AS batch_stock, pb.expiry_date
                         FROM purchase_return_items pri
                         LEFT JOIN products p ON p.id = pri.product_id
                         LEFT JOIN product_batches pb ON pb.product_id = pri.product_id AND pb.batch_no = pri.batch_no
                         WHERE pri.purchase_return_id = ?
                         ORDER BY pri.id ASC");
    $st->execute([$edit_id]);
    $edit_items = $st->fetchAll(PDO::FETCH_ASSOC);
}

// Lists for the form
$suppliers = $cash_accounts = $bank_accounts = [];
if ($db_connected && $pdo) {
    try {
        $suppliers     = $pdo->query("SELECT id, name, company_name, current_balance FROM suppliers ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
        $cash_accounts = $pdo->query("SELECT id, account_name, balance FROM cash_accounts ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        $bank_accounts = $pdo->query("SELECT id, bank_name, account_title, account_number FROM bank_accounts WHERE status = 'Active' ORDER BY bank_name ASC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}
}

// Prefill values (edit or failed post)
$f_supplier = intval($_POST['supplier_id'] ?? ($edit_return['supplier_id'] ?? 0));
$f_date     = $_POST['return_date'] ?? ($edit_return['return_date'] ?? date('Y-m-d'));
$f_refund   = $_POST['refund_type'] ?? ($edit_return['payment_method'] ?? 'Adjust / Deduct Supplier Balance');
$f_cash     = intval($_POST['cash_account_id'] ?? ($edit_return['cash_account_id'] ?? 0));
$f_bank     = intval($_POST['bank_account_id'] ?? ($edit_return['bank_account_id'] ?? 0));
$f_reason   = $_POST['reason'] ?? ($edit_return['reason'] ?? '');

// Edit mode: this return's own qty is already out of stock -> offer it back as "available" for that batch
$add_back = [];
foreach ($edit_items as $ei) {
    $k = (int)$ei['product_id'] . '|' . $ei['batch_no'];
    $add_back[$k] = ($add_back[$k] ?? 0) + (int)$ei['quantity'];
}

// Lines to show in the table: posted lines after a failed save, otherwise the saved lines (edit mode)
$prefill_lines = [];
$posted_failed = (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['save_direct_return']) && $msg_type === 'danger');
if ($posted_failed && !empty($_POST['items']) && is_array($_POST['items']) && $db_connected && $pdo) {
    $st_pn = $pdo->prepare("SELECT name, product_code FROM products WHERE id = ?");
    foreach ($_POST['items'] as $pi) {
        $pid = intval($pi['product_id'] ?? 0);
        if ($pid <= 0) continue;
        $st_pn->execute([$pid]);
        $pn = $st_pn->fetch(PDO::FETCH_ASSOC) ?: ['name' => 'Medicine', 'product_code' => ''];
        $prefill_lines[] = [
            'product_id'   => $pid,
            'product_name' => $pn['name'],
            'product_code' => $pn['product_code'],
            'batch_no'     => trim($pi['batch_no'] ?? ''),
            'quantity'     => intval($pi['quantity'] ?? 0),
            'price'        => floatval($pi['price'] ?? 0),
            'condition'    => trim($pi['condition'] ?? 'Good'),
        ];
    }
} else {
    foreach ($edit_items as $ei) {
        $prefill_lines[] = [
            'product_id'   => (int)$ei['product_id'],
            'product_name' => $ei['product_name'] ?? 'Medicine',
            'product_code' => $ei['product_code'] ?? '',
            'batch_no'     => $ei['batch_no'],
            'quantity'     => (int)$ei['quantity'],
            'price'        => (float)$ei['purchase_price'],
            'condition'    => $ei['return_condition'] ?? 'Good',
        ];
    }
}

require_once __DIR__ . '/../../includes/header.php';
?>

<style>
    .page-title-badge {
        width: 48px; height: 48px; border-radius: 12px;
        background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%);
        color: #fff; display: flex; align-items: center; justify-content: center;
        font-size: 1.35rem; box-shadow: 0 4px 14px rgba(239, 68, 68, 0.25);
    }
    .return-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; box-shadow: 0 4px 24px rgba(15, 23, 42, 0.04); }
    .section-tag {
        font-size: 0.78rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.6px; color: #ef4444;
        display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px;
        background: rgba(239, 68, 68, 0.08); border-radius: 20px; margin-bottom: 12px;
    }
    .table-return th {
        background-color: #f8fafc; font-size: 0.78rem; font-weight: 700; text-transform: uppercase;
        letter-spacing: 0.5px; color: #475569; padding: 10px; border-bottom: 2px solid #e2e8f0; white-space: nowrap;
    }
    .table-return td { padding: 8px 10px; vertical-align: middle; border-bottom: 1px solid #f1f5f9; font-size: 0.9rem; }
    .dpr-search-box { position: relative; }
    .dpr-results {
        position: absolute; top: 100%; left: 0; right: 0; z-index: 1050; max-height: 320px; overflow-y: auto;
        background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; box-shadow: 0 10px 30px rgba(15, 23, 42, 0.12); margin-top: 4px;
    }
    .dpr-item { padding: 10px 14px; border-bottom: 1px solid #f1f5f9; cursor: pointer; }
    .dpr-item:last-child { border-bottom: none; }
    .dpr-item:hover, .dpr-item.active { background: #fff1f2; }
</style>

<!-- Top Title Bar -->
<div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
    <div class="d-flex align-items-center gap-3">
        <div class="page-title-badge"><i class="fa-solid fa-truck-loading"></i></div>
        <div>
            <h4 class="fw-bold mb-0 text-dark"><?= $edit_id > 0 ? 'Edit Direct Purchase Return' : 'Direct Purchase Return' ?></h4>
            <p class="text-muted small mb-0">Return medicines to a supplier batch-wise without a purchase bill. Rate comes from the bill the batch was bought on.</p>
        </div>
    </div>
    <div class="d-flex gap-2">
        <a href="purchase_return.php" class="btn btn-outline-secondary bg-white shadow-sm px-3 rounded-3">
            <i class="fa-solid fa-file-invoice me-1"></i> Return Against Bill
        </a>
        <a href="purchase_returns.php" class="btn btn-outline-danger bg-white shadow-sm px-3 rounded-3 fw-bold">
            <i class="fas fa-history me-1"></i> Return History
        </a>
    </div>
</div>

<?php if (!empty($message)): ?>
    <div class="alert alert-<?= $msg_type ?> alert-dismissible fade show border-0 shadow-sm rounded-3 d-flex align-items-center mb-4" role="alert">
        <i class="fa-solid <?= $msg_type === 'success' ? 'fa-check-circle text-success' : 'fa-exclamation-triangle text-danger' ?> fs-5 me-2"></i>
        <div class="fw-medium">
            <?= $message ?>
            <?php if ($flash_return_id > 0): ?>
                <a href="print_purchase_return.php?id=<?= $flash_return_id ?>" target="_blank" class="fw-bold text-dark text-decoration-underline ms-2"><i class="fa-solid fa-print"></i> Print Debit Note</a>
                <a href="purchase_returns.php" class="btn btn-sm btn-outline-success ms-2 fw-bold"><i class="fas fa-history"></i> View Return History</a>
            <?php endif; ?>
        </div>
        <button type="button" class="close ml-auto btn-close" data-dismiss="alert" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<form action="direct_purchase_return.php<?= $edit_id > 0 ? '?edit=' . $edit_id : '' ?>" method="POST" id="directReturnForm" autocomplete="off">
    <?php if ($edit_id > 0): ?>
        <input type="hidden" name="edit_id" value="<?= $edit_id ?>">
    <?php endif; ?>

    <div class="return-card p-4 p-md-5 mb-4">

        <!-- Step 1: Supplier -->
        <div class="mb-4 pb-3 border-bottom">
            <div class="section-tag"><i class="fas fa-truck mr-1"></i> STEP 1: SUPPLIER &amp; DATE</div>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label small fw-bold text-muted mb-1">Supplier <span class="text-danger">*</span></label>
                    <select name="supplier_id" id="dprSupplier" class="form-select" required>
                        <option value="">-- Select Supplier --</option>
                        <?php foreach ($suppliers as $s): ?>
                            <option value="<?= (int)$s['id'] ?>" <?= $f_supplier === (int)$s['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($s['name']) ?><?= !empty($s['company_name']) ? ' (' . htmlspecialchars($s['company_name']) . ')' : '' ?> — Bal: Rs. <?= number_format((float)$s['current_balance'], 2) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted mb-1">Debit Note #</label>
                    <input type="text" class="form-control font-monospace fw-bold bg-light text-danger" value="<?= $edit_id > 0 ? htmlspecialchars($edit_return['return_no'] ?? '') : 'Auto (on save)' ?>" readonly>
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-bold text-muted mb-1">Return Date <span class="text-danger">*</span></label>
                    <input type="date" name="return_date" class="form-control" value="<?= htmlspecialchars($f_date) ?>" required>
                </div>
            </div>
        </div>

        <!-- Step 2: Medicines -->
        <div class="mb-4">
            <div class="section-tag"><i class="fas fa-pills mr-1"></i> STEP 2: MEDICINES TO RETURN (BATCH-WISE)</div>

            <div class="dpr-search-box mb-3">
                <div class="input-group">
                    <span class="input-group-text bg-white text-danger"><i class="fa-solid fa-search"></i></span>
                    <input type="text" id="dprProductSearch" class="form-control fw-semibold" placeholder="Search medicine by name, code or generic name...">
                </div>
                <div id="dprProductResults" class="dpr-results d-none"></div>
            </div>

            <div class="table-responsive border rounded-3">
                <table class="table table-return mb-0">
                    <thead>
                        <tr>
                            <th>Medicine</th>
                            <th style="width: 260px;">Batch</th>
                            <th class="text-center" style="width: 90px;">Available</th>
                            <th class="text-center" style="width: 110px;">Return Qty</th>
                            <th class="text-end" style="width: 130px;">Rate</th>
                            <th class="text-end" style="width: 130px;">Amount</th>
                            <th style="width: 150px;">Condition</th>
                            <th style="width: 44px;"></th>
                        </tr>
                    </thead>
                    <tbody id="dprItemsBody">
                        <tr id="dprEmptyRow">
                            <td colspan="8" class="text-center text-muted py-4">
                                <i class="fa-solid fa-box-open fs-4 d-block mb-2 text-secondary"></i>
                                Select a supplier, then search and add the medicines being returned.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="small text-muted mt-2">
                <i class="fa-solid fa-info-circle me-1"></i>
                Rate is filled automatically from the purchase bill of that batch (after supplier discount). You can lower it if the supplier agreed to a lower rate, but not raise it above the bought rate.
            </div>
        </div>

        <!-- Step 3: Settlement -->
        <div class="row g-4 pt-3 border-top justify-content-between align-items-start">
            <div class="col-md-6">
                <label class="form-label small fw-bold text-muted mb-1">Return Reason / Remarks</label>
                <textarea name="reason" class="form-control" rows="3" placeholder="Expired stock claim, damaged packing, excess stock returned etc..."><?= htmlspecialchars($f_reason) ?></textarea>
            </div>
            <div class="col-md-5">
                <div class="p-3 border rounded bg-light">
                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted mb-1">Refund Method</label>
                        <select name="refund_type" id="dprRefundType" class="form-select fw-semibold">
                            <option value="Adjust / Deduct Supplier Balance" <?= $f_refund === 'Adjust / Deduct Supplier Balance' ? 'selected' : '' ?>>Adjust / Deduct Supplier Balance</option>
                            <option value="Cash Refund" <?= $f_refund === 'Cash Refund' ? 'selected' : '' ?>>Cash Refund (Received into Cash Account)</option>
                            <option value="Bank Refund" <?= $f_refund === 'Bank Refund' ? 'selected' : '' ?>>Bank Transfer Refund</option>
                        </select>
                    </div>
                    <div class="mb-3 d-none" id="dprCashBox">
                        <label class="form-label small fw-bold text-muted mb-1">Cash Account</label>
                        <select name="cash_account_id" class="form-select">
                            <?php foreach ($cash_accounts as $ca): ?>
                                <option value="<?= (int)$ca['id'] ?>" <?= $f_cash === (int)$ca['id'] ? 'selected' : '' ?>><?= htmlspecialchars($ca['account_name']) ?> (Bal: Rs. <?= number_format((float)$ca['balance'], 2) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3 d-none" id="dprBankBox">
                        <label class="form-label small fw-bold text-muted mb-1">Bank Account</label>
                        <select name="bank_account_id" class="form-select">
                            <?php foreach ($bank_accounts as $ba): ?>
                                <option value="<?= (int)$ba['id'] ?>" <?= $f_bank === (int)$ba['id'] ? 'selected' : '' ?>><?= htmlspecialchars($ba['bank_name']) ?> (<?= htmlspecialchars($ba['account_title']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="d-flex justify-content-between align-items-center pt-2 border-top">
                        <span class="fw-bold text-dark fs-6">Total Debit Note:</span>
                        <span class="fw-bold text-danger fs-5 font-monospace" id="dprGrandTotal">Rs. 0.00</span>
                    </div>
                    <div class="mt-4">
                        <button type="submit" name="save_direct_return" class="btn btn-danger w-100 fw-bold py-2 shadow-sm text-uppercase">
                            <i class="fas fa-check mr-1"></i> <?= $edit_id > 0 ? 'Update Return' : 'Confirm &amp; Save Return' ?>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</form>

<script>
(function() {
    const PREFILL = <?= json_encode($prefill_lines) ?>;
    const ADD_BACK = <?= json_encode((object)$add_back) ?>;
    const IS_EDIT = <?= $edit_id > 0 ? 'true' : 'false' ?>;
    const body = document.getElementById('dprItemsBody');
    const emptyRow = document.getElementById('dprEmptyRow');
    const supplierSel = document.getElementById('dprSupplier');
    const search = document.getElementById('dprProductSearch');
    const results = document.getElementById('dprProductResults');
    let rowSeq = 0;
    let searchTimer = null;

    function esc(s) {
        return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }
    function money(n) {
        return 'Rs. ' + (parseFloat(n) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    // ---------- Totals ----------
    function recalc() {
        let grand = 0;
        body.querySelectorAll('tr.dpr-row').forEach(tr => {
            const qtyEl = tr.querySelector('.dpr-qty');
            const rateEl = tr.querySelector('.dpr-rate');
            let qty = parseInt(qtyEl.value) || 0;
            const max = parseInt(qtyEl.max) || 0;
            if (qty < 0) { qty = 0; qtyEl.value = 0; }
            // cap only once the batch is loaded (max is set then)
            if (!qtyEl.disabled && qtyEl.max !== '' && qty > max) { qty = max; qtyEl.value = max; }
            let rate = parseFloat(rateEl.value) || 0;
            const maxRate = parseFloat(rateEl.dataset.maxRate) || 0;
            if (maxRate > 0 && rate > maxRate) { rate = maxRate; rateEl.value = maxRate.toFixed(2); }
            const amt = qty * rate;
            tr.querySelector('.dpr-amount').textContent = money(amt);
            grand += amt;
        });
        document.getElementById('dprGrandTotal').textContent = money(grand);
        emptyRow.classList.toggle('d-none', body.querySelectorAll('tr.dpr-row').length > 0);
    }

    // ---------- Batch handling ----------
    function applyBatch(tr) {
        const sel = tr.querySelector('.dpr-batch');
        const opt = sel.options[sel.selectedIndex];
        const qtyEl = tr.querySelector('.dpr-qty');
        const rateEl = tr.querySelector('.dpr-rate');
        const info = tr.querySelector('.dpr-batch-info');
        if (!opt || !opt.value) {
            tr.querySelector('.dpr-avail').textContent = '-';
            qtyEl.max = 0; qtyEl.value = 0; qtyEl.disabled = true;
            info.innerHTML = '';
            recalc();
            return;
        }
        const avail = parseInt(opt.dataset.available) || 0;
        const rate = parseFloat(opt.dataset.rate) || 0;
        tr.querySelector('.dpr-avail').textContent = avail;
        qtyEl.disabled = false;
        qtyEl.max = avail;
        if (!tr.dataset.keepQty) qtyEl.value = avail > 0 ? 1 : 0;
        delete tr.dataset.keepQty;
        if (!tr.dataset.keepRate) rateEl.value = rate > 0 ? rate.toFixed(2) : '';
        delete tr.dataset.keepRate;
        rateEl.dataset.maxRate = rate > 0 ? rate.toFixed(2) : '0';
        rateEl.readOnly = false;

        let html = opt.dataset.rateSource ? '<span class="text-success"><i class="fa-solid fa-tag me-1"></i>' + esc(opt.dataset.rateSource) + '</span>' : '<span class="text-danger">No bought rate found — enter rate</span>';
        const supId = parseInt(supplierSel.value) || 0;
        const srcSup = parseInt(opt.dataset.sourceSupplierId) || 0;
        if (srcSup > 0 && supId > 0 && srcSup !== supId) {
            html += '<br><span class="text-warning-emphasis"><i class="fa-solid fa-exclamation-triangle me-1"></i>Bought from ' + esc(opt.dataset.sourceSupplier) + '</span>';
        }
        info.innerHTML = html;
        recalc();
    }

    function loadBatches(tr, productId, preBatch) {
        const sel = tr.querySelector('.dpr-batch');
        sel.innerHTML = '<option value="">Loading batches...</option>';
        const sid = parseInt(supplierSel.value) || 0;
        return fetch('direct_purchase_return.php?action=product_batches&product_id=' + encodeURIComponent(productId) + '&supplier_id=' + sid)
            .then(r => r.json())
            .then(data => {
                const batches = (data && data.batches) ? data.batches : [];
                // Edit mode: qty of this return is already out of stock -> offer it back for its batch
                Object.keys(ADD_BACK).forEach(key => {
                    const sep = key.indexOf('|');
                    if (parseInt(key.slice(0, sep)) !== parseInt(productId)) return;
                    const bno = key.slice(sep + 1);
                    const extra = parseInt(ADD_BACK[key]) || 0;
                    const f = batches.find(b => b.batch_no === bno);
                    if (f) { f.available += extra; }
                    else { batches.push({ batch_no: bno, expiry_date: '', available: extra, rate: 0, rate_source: '', bill_no: '', source_supplier_id: 0, source_supplier: '' }); }
                });
                if (batches.length === 0) {
                    sel.innerHTML = '<option value="">No batch with stock</option>';
                    applyBatch(tr);
                    return;
                }
                sel.innerHTML = '<option value="">-- Select batch --</option>' + batches.map(b => {
                    const expYm = (b.expiry_date && b.expiry_date !== '0000-00-00') ? String(b.expiry_date).match(/^(\d{4})-(\d{2})/) : null;
                    const exp = expYm ? (' • Exp ' + expYm[2] + '/' + expYm[1]) : '';
                    return `<option value="${esc(b.batch_no)}" data-available="${b.available}" data-rate="${b.rate}"
                                data-rate-source="${esc(b.rate_source)}" data-source-supplier-id="${b.source_supplier_id}"
                                data-source-supplier="${esc(b.source_supplier)}">${esc(b.batch_no)} — Stock ${b.available}${esc(exp)}</option>`;
                }).join('');
                if (preBatch) {
                    sel.value = preBatch;
                } else {
                    // Prefer a batch bought from the selected supplier, else the first (earliest expiry)
                    const sid2 = parseInt(supplierSel.value) || 0;
                    const pref = batches.find(b => sid2 > 0 && parseInt(b.source_supplier_id) === sid2) || batches[0];
                    sel.value = pref.batch_no;
                }
                applyBatch(tr);
            })
            .catch(() => { sel.innerHTML = '<option value="">Failed to load batches</option>'; });
    }

    function addRow(p, pre) {
        const i = rowSeq++;
        const tr = document.createElement('tr');
        tr.className = 'dpr-row';
        tr.dataset.productId = p.id;
        tr.innerHTML = `
            <td>
                <strong class="text-dark d-block">${esc(p.name)}</strong>
                <small class="text-muted">${esc(p.product_code || '')}</small>
                <input type="hidden" name="items[${i}][product_id]" value="${parseInt(p.id)}">
            </td>
            <td>
                <select name="items[${i}][batch_no]" class="form-select form-select-sm dpr-batch" required></select>
                <div class="small mt-1 dpr-batch-info"></div>
            </td>
            <td class="text-center font-monospace dpr-avail">-</td>
            <td><input type="number" name="items[${i}][quantity]" class="form-control form-control-sm text-center fw-bold text-danger dpr-qty" min="1" value="0" disabled></td>
            <td><input type="number" step="0.01" min="0" name="items[${i}][price]" class="form-control form-control-sm text-end font-monospace dpr-rate" value=""></td>
            <td class="text-end font-monospace fw-bold dpr-amount">Rs. 0.00</td>
            <td>
                <select name="items[${i}][condition]" class="form-select form-select-sm">
                    <option value="Good">Good</option>
                    <option value="Damaged">Damaged</option>
                    <option value="Expired">Expired</option>
                    <option value="Near Expiry">Near Expiry</option>
                </select>
            </td>
            <td class="text-center">
                <button type="button" class="btn btn-sm btn-outline-danger dpr-remove" title="Remove"><i class="fa-solid fa-times"></i></button>
            </td>`;
        body.appendChild(tr);

        tr.querySelector('.dpr-batch').addEventListener('change', () => applyBatch(tr));
        tr.querySelector('.dpr-qty').addEventListener('input', recalc);
        tr.querySelector('.dpr-rate').addEventListener('change', recalc);
        tr.querySelector('.dpr-remove').addEventListener('click', () => { tr.remove(); recalc(); });

        if (pre) {
            tr.querySelector('select[name$="[condition]"]').value = pre.condition || 'Good';
            tr.dataset.keepQty = '1';
            tr.dataset.keepRate = '1';
            tr.querySelector('.dpr-qty').value = pre.quantity;
            tr.querySelector('.dpr-rate').value = parseFloat(pre.price).toFixed(2);
            loadBatches(tr, p.id, pre.batch_no).then(() => {
                // keep the saved rate as the ceiling if no bought rate is found
                const rateEl = tr.querySelector('.dpr-rate');
                if (!(parseFloat(rateEl.dataset.maxRate) > 0)) rateEl.dataset.maxRate = parseFloat(pre.price).toFixed(2);
                recalc();
            });
        } else {
            loadBatches(tr, p.id);
        }
        recalc();
    }

    // ---------- Product search ----------
    function runSearch(q) {
        if (q === '') { results.classList.add('d-none'); results.innerHTML = ''; return; }
        results.innerHTML = '<div class="p-3 text-muted small"><i class="fa-solid fa-spinner fa-spin me-1"></i> Searching...</div>';
        results.classList.remove('d-none');
        fetch('direct_purchase_return.php?action=search_product&q=' + encodeURIComponent(q))
            .then(r => r.json())
            .then(list => {
                results.innerHTML = '';
                if (!list || list.length === 0) {
                    results.innerHTML = '<div class="p-3 text-muted text-center small">No medicine with stock found.</div>';
                    return;
                }
                list.forEach((p, idx) => {
                    const d = document.createElement('div');
                    d.className = 'dpr-item d-flex justify-content-between align-items-center' + (idx === 0 ? ' active' : '');
                    d.innerHTML = `<div><strong class="text-dark d-block">${esc(p.name)}</strong>
                                   <small class="text-muted">${esc(p.product_code || '')}${p.generic_name ? ' • ' + esc(p.generic_name) : ''}</small></div>
                                   <span class="badge bg-light text-secondary border font-monospace">Stock: ${parseInt(p.current_stock) || 0}</span>`;
                    d.addEventListener('click', () => pickProduct(p));
                    results.appendChild(d);
                });
            })
            .catch(() => { results.innerHTML = '<div class="p-3 text-danger small">Search failed.</div>'; });
    }

    function pickProduct(p) {
        if (!(parseInt(supplierSel.value) > 0)) {
            alert('Please select the supplier first.');
            supplierSel.focus();
            return;
        }
        results.classList.add('d-none');
        search.value = '';
        addRow(p);
    }

    search.addEventListener('input', function() {
        clearTimeout(searchTimer);
        const q = this.value.trim();
        searchTimer = setTimeout(() => runSearch(q), 200);
    });
    search.addEventListener('keydown', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            const first = results.querySelector('.dpr-item.active');
            if (first && !results.classList.contains('d-none')) first.click();
        } else if (e.key === 'Escape') {
            results.classList.add('d-none');
        }
    });
    document.addEventListener('click', function(e) {
        if (!results.contains(e.target) && e.target !== search) results.classList.add('d-none');
    });

    // Supplier change: refresh "bought from" hints
    supplierSel.addEventListener('change', function() {
        body.querySelectorAll('tr.dpr-row').forEach(tr => {
            tr.dataset.keepQty = '1';
            tr.dataset.keepRate = '1';
            applyBatch(tr);
        });
    });

    // ---------- Refund method ----------
    const refundSel = document.getElementById('dprRefundType');
    function toggleRefund() {
        document.getElementById('dprCashBox').classList.toggle('d-none', refundSel.value !== 'Cash Refund');
        document.getElementById('dprBankBox').classList.toggle('d-none', refundSel.value !== 'Bank Refund');
    }
    refundSel.addEventListener('change', toggleRefund);
    toggleRefund();

    // ---------- Submit validation ----------
    document.getElementById('directReturnForm').addEventListener('submit', function(e) {
        recalc();
        if (!(parseInt(supplierSel.value) > 0)) { e.preventDefault(); alert('Please select a supplier.'); return; }
        const rows = body.querySelectorAll('tr.dpr-row');
        if (rows.length === 0) { e.preventDefault(); alert('Please add at least one medicine to return.'); return; }
        let totalQty = 0, bad = '';
        rows.forEach(tr => {
            const name = tr.querySelector('strong').textContent;
            const qty = parseInt(tr.querySelector('.dpr-qty').value) || 0;
            if (!tr.querySelector('.dpr-batch').value) bad = bad || ('Please select a batch for ' + name + '.');
            if (qty > 0 && !(parseFloat(tr.querySelector('.dpr-rate').value) > 0)) bad = bad || ('Please enter the rate for ' + name + '.');
            totalQty += qty;
        });
        if (bad) { e.preventDefault(); alert(bad); return; }
        if (totalQty <= 0) { e.preventDefault(); alert('Please enter a return quantity of 1 or more.'); return; }
        if (!confirm('Save this purchase return? Stock will be deducted from the selected batches.')) { e.preventDefault(); }
    });

    // ---------- Edit / failed-post prefill ----------
    PREFILL.forEach(l => addRow({ id: l.product_id, name: l.product_name, product_code: l.product_code }, l));
    recalc();
})();
</script>

<?php require_once __DIR__ . '/../../includes/footer.php';
if (ob_get_level()) { ob_end_flush(); }
