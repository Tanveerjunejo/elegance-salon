<?php
require '../includes/auth.php';
require_role(['admin']);

function csv_safe_cell($val): string
{
    $s = (string)($val ?? '');
    if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $s;
    }
    return $s;
}

$from = (isset($_GET['from']) && rx_ok('date', $_GET['from'])) ? $_GET['from'] : date('Y-m-d', strtotime('-6 months'));
$to = (isset($_GET['to']) && rx_ok('date', $_GET['to'])) ? $_GET['to'] : date('Y-m-d');
$period = $_GET['period'] ?? 'monthly';
if ($from > $to) {
    [$from, $to] = [$to, $from];
}

if (($_GET['export'] ?? '') === 'csv') {
    $type = $_GET['type'] ?? 'appointments';
    $allowedTypes = ['appointments', 'payments', 'product_sales', 'staff', 'inventory', 'usage', 'purchase_orders'];
    if (!in_array($type, $allowedTypes, true)) {
        http_response_code(400);
        die('Invalid export type.');
    }

    if (ob_get_level() > 0) {
        ob_clean();
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="elegance-' . $type . '-' . $from . '-to-' . $to . '.csv"');
    $out = fopen('php://output', 'w');

    if ($type === 'appointments') {
        fputcsv($out, ['ID', 'Date', 'Time', 'Customer', 'Service', 'Stylist', 'Status', 'Payment Status', 'Price', 'Discount', 'Tax', 'Total']);
        $st = $pdo->prepare(
            "SELECT a.id, a.appt_date, a.appt_time, c.full_name cust, s.name svc, su.full_name stylist,
                    a.status, a.payment_status, a.price, a.discount, a.tax_amount,
                    GREATEST(0, a.price - a.discount) + a.tax_amount AS total
             FROM appointments a
             JOIN users c ON c.id = a.customer_id
             JOIN services s ON s.id = a.service_id
             JOIN staff t ON t.id = a.staff_id
             JOIN users su ON su.id = t.user_id
             WHERE a.appt_date BETWEEN ? AND ?
             ORDER BY a.appt_date DESC, a.appt_time DESC"
        );
        $st->execute([$from, $to]);
        foreach ($st->fetchAll() as $r) {
            fputcsv($out, array_map('csv_safe_cell', [
                $r['id'], $r['appt_date'], substr($r['appt_time'], 0, 5), $r['cust'], $r['svc'],
                $r['stylist'], $r['status'], $r['payment_status'], $r['price'], $r['discount'], $r['tax_amount'], $r['total'],
            ]));
        }
    } elseif ($type === 'payments') {
        fputcsv($out, ['Payment ID', 'Paid At', 'Appointment ID', 'Customer', 'Service', 'Method', 'Status', 'Amount', 'Txn Ref', 'Bank']);
        $st = $pdo->prepare(
            "SELECT p.id, p.paid_at, p.appointment_id, c.full_name cust, s.name svc, p.method, p.status, p.amount, p.transaction_ref, p.bank_name
             FROM payments p
             JOIN appointments a ON a.id = p.appointment_id
             JOIN users c ON c.id = a.customer_id
             JOIN services s ON s.id = a.service_id
             WHERE DATE(p.paid_at) BETWEEN ? AND ?
             ORDER BY p.paid_at DESC"
        );
        $st->execute([$from, $to]);
        foreach ($st->fetchAll() as $r) {
            fputcsv($out, array_map('csv_safe_cell', [
                $r['id'], $r['paid_at'], $r['appointment_id'], $r['cust'], $r['svc'],
                $r['method'], $r['status'], $r['amount'], $r['transaction_ref'], $r['bank_name'],
            ]));
        }
    } elseif ($type === 'product_sales') {
        fputcsv($out, ['Invoice No', 'Created At', 'Customer', 'Phone', 'Subtotal', 'Discount', 'Tax', 'Total', 'Paid', 'Method', 'Status']);
        $st = $pdo->prepare(
            "SELECT invoice_no, created_at, customer_name, customer_phone, subtotal, discount, tax_amount, total_amount, paid_amount, payment_method, payment_status
             FROM product_sales
             WHERE DATE(created_at) BETWEEN ? AND ?
             ORDER BY created_at DESC"
        );
        $st->execute([$from, $to]);
        foreach ($st->fetchAll() as $r) {
            fputcsv($out, array_map('csv_safe_cell', array_values($r)));
        }
    } elseif ($type === 'staff') {
        fputcsv($out, ['Staff Name', 'Title', 'Paid Completed Jobs', 'Verified Revenue', 'Commission %', 'Commission Earned']);
        $st = $pdo->prepare(
            "SELECT u.full_name, s.title, SUM(IF(a.payment_status='paid',1,0)) jobs,
                    COALESCE(SUM(IF(a.payment_status='paid', a.price - a.discount, 0)), 0) rev,
                    s.commission_pct,
                    COALESCE(SUM(IF(a.payment_status='paid', (a.price - a.discount) * s.commission_pct / 100, 0)), 0) comm
             FROM staff s
             JOIN users u ON u.id = s.user_id
             LEFT JOIN appointments a ON a.staff_id = s.id AND a.status = 'completed' AND a.appt_date BETWEEN ? AND ?
             GROUP BY s.id
             ORDER BY rev DESC"
        );
        $st->execute([$from, $to]);
        foreach ($st->fetchAll() as $r) {
            fputcsv($out, array_map('csv_safe_cell', [
                $r['full_name'], $r['title'], (int)$r['jobs'], number_format((float)$r['rev'], 2, '.', ''),
                $r['commission_pct'], number_format((float)$r['comm'], 2, '.', ''),
            ]));
        }
    } elseif ($type === 'inventory') {
        fputcsv($out, ['SKU', 'Item', 'Category', 'Supplier', 'Qty', 'Reorder Level', 'Purchase Price', 'Selling Price', 'Stock Value', 'Status']);
        $rows = $pdo->query(
            "SELECT i.sku, i.name, ic.name cat, sp.name supplier, i.quantity, i.reorder_level, i.purchase_price, i.selling_price
             FROM inventory i
             JOIN inv_categories ic ON ic.id = i.category_id
             JOIN suppliers sp ON sp.id = i.supplier_id
             ORDER BY i.name"
        )->fetchAll();
        foreach ($rows as $r) {
            $val = (int)$r['quantity'] * (float)$r['purchase_price'];
            $status = (int)$r['quantity'] <= (int)$r['reorder_level'] ? 'LOW' : 'OK';
            fputcsv($out, array_map('csv_safe_cell', [
                $r['sku'], $r['name'], $r['cat'], $r['supplier'], $r['quantity'], $r['reorder_level'],
                $r['purchase_price'], $r['selling_price'], number_format($val, 2, '.', ''), $status,
            ]));
        }
    } elseif ($type === 'usage') {
        fputcsv($out, ['Usage ID', 'Used At', 'Item', 'Qty Used', 'Note']);
        $st = $pdo->prepare(
            "SELECT su.id, su.used_at, i.name, su.qty, su.note
             FROM stock_usage su
             JOIN inventory i ON i.id = su.item_id
             WHERE DATE(su.used_at) BETWEEN ? AND ?
             ORDER BY su.used_at DESC"
        );
        $st->execute([$from, $to]);
        foreach ($st->fetchAll() as $r) {
            fputcsv($out, array_map('csv_safe_cell', [
                $r['id'], $r['used_at'], $r['name'], $r['qty'], $r['note'],
            ]));
        }
    } elseif ($type === 'purchase_orders') {
        fputcsv($out, ['PO ID', 'Created At', 'Item', 'Supplier', 'Qty', 'Unit Cost', 'Total Cost', 'Status', 'Received At']);
        $rows = $pdo->query(
            "SELECT p.id, p.created_at, i.name, sp.name supplier, p.qty, p.unit_cost, (p.qty * p.unit_cost) total_cost, p.status, p.received_at
             FROM purchase_orders p
             JOIN inventory i ON i.id = p.item_id
             JOIN suppliers sp ON sp.id = i.supplier_id
             ORDER BY p.created_at DESC"
        )->fetchAll();
        foreach ($rows as $r) {
            fputcsv($out, array_map('csv_safe_cell', array_values($r)));
        }
    }

    fclose($out);
    log_activity($pdo, 'report_export_csv', 'report', null, "Exported {$type} CSV ({$from} to {$to})");
    exit;
}

require '../includes/admin_layout.php';
require '../includes/reports_section.php';

a_head('Reports & Analytics', ['admin']);
render_admin_reports($pdo, true, $from, $to, $period);
a_foot();
