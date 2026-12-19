<?php
require '../includes/auth.php';
require_once '../includes/appointments_helper.php';
require_role(['admin', 'receptionist', 'customer']);

$id = (int)($_GET['id'] ?? 0);
$saleId = (int)($_GET['sale_id'] ?? 0);
$role = $_SESSION['user']['role'];
$isSale = $saleId > 0;
$sale = null;
$saleItems = [];
$a = null;
$payments = [];
$paidCompleted = 0.0;
$paidPending = 0.0;

if ($isSale) {
    $sSt = $pdo->prepare('SELECT ps.*, u.email cust_email FROM product_sales ps LEFT JOIN users u ON u.id = ps.customer_id WHERE ps.id = ?');
    $sSt->execute([$saleId]);
    $sale = $sSt->fetch();
    if (!$sale || !(in_array($role, ['admin', 'receptionist'], true) || ($role === 'customer' && !empty($sale['customer_id']) && (int)$sale['customer_id'] === (int)$_SESSION['user']['id']))) {
        http_response_code(403);
        die('Not allowed');
    }
    $itSt = $pdo->prepare('SELECT * FROM product_sale_items WHERE sale_id = ? ORDER BY id ASC');
    $itSt->execute([$saleId]);
    $saleItems = $itSt->fetchAll();
    $paySt = $pdo->prepare('SELECT * FROM product_sale_payments WHERE sale_id = ? ORDER BY paid_at ASC, id ASC');
    $paySt->execute([$saleId]);
    $payments = $paySt->fetchAll();
    foreach ($payments as $p) {
        if ($p['status'] === 'completed') $paidCompleted += (float)$p['amount'];
        elseif ($p['status'] === 'pending') $paidPending += (float)$p['amount'];
    }
    $totals = [
        'subtotal' => (float)$sale['subtotal'],
        'discount' => (float)$sale['discount'],
        'taxable' => max(0.0, (float)$sale['subtotal'] - (float)$sale['discount']),
        'tax_pct' => (float)$sale['tax_pct'],
        'tax_amount' => (float)$sale['tax_amount'],
        'total' => (float)$sale['total_amount'],
    ];
    $balance = $sale['payment_status'] === 'refunded' ? 0.0 : max(0.0, round($totals['total'] - $paidCompleted, 2));
    $invCode = $sale['invoice_no'];
    $invStatus = $sale['payment_status'];
    $custName = $sale['customer_name'];
    $custPhone = $sale['customer_phone'] ?? '';
    $custEmail = $sale['cust_email'] ?? '';
} else {
    $st = $pdo->prepare(
        "SELECT a.*, u.full_name cust, u.email, u.phone, s.name svc,
                COALESCE(NULLIF(a.duration_min, 0), s.duration_min, 60) dur,
                su.full_name stylist
         FROM appointments a
         JOIN users u ON u.id = a.customer_id
         JOIN services s ON s.id = a.service_id
         JOIN staff t ON t.id = a.staff_id
         JOIN users su ON su.id = t.user_id
         WHERE a.id = ?"
    );
    $st->execute([$id]);
    $a = $st->fetch();

    if (!$a || !(in_array($role, ['admin', 'receptionist'], true) || ($role === 'customer' && (int)$a['customer_id'] === (int)$_SESSION['user']['id']))) {
        http_response_code(403);
        die('Not allowed');
    }

    $paySt = $pdo->prepare('SELECT * FROM payments WHERE appointment_id = ? ORDER BY paid_at ASC, id ASC');
    $paySt->execute([$id]);
    $payments = $paySt->fetchAll();

    foreach ($payments as $p) {
        if ($p['status'] === 'completed') {
            $paidCompleted += (float)$p['amount'];
        } elseif ($p['status'] === 'pending') {
            $paidPending += (float)$p['amount'];
        }
    }

    $totals = compute_invoice_totals((float)$a['price'], (float)$a['discount'], (float)$a['tax_pct']);
    $balance = max(0.0, round($totals['total'] - $paidCompleted, 2));
    $invCode = 'INV-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT);
    $invStatus = $a['payment_status'] ?? ($balance <= 0 ? 'paid' : ($paidCompleted > 0 ? 'partial' : 'unpaid'));
    $custName = $a['cust'];
    $custPhone = $a['phone'] ?? '';
    $custEmail = $a['email'] ?? '';
}

$salonName = get_setting($pdo, 'salon_name', SITE_NAME);
$salonAddress = get_setting($pdo, 'salon_address', 'Shop 12, DHA, Karachi');
$salonPhone = get_setting($pdo, 'salon_phone', '+92 3058418880');
$taxLabel = get_setting($pdo, 'tax_label', 'Sales Tax (GST)');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Invoice <?= e($invCode) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Courier+Prime:wght@400;700&family=Poppins:wght@400;600;700&display=swap" rel="stylesheet">
<style>
  body {
    background-color: #f1f3f6;
    font-family: 'Poppins', Arial, sans-serif;
    color: #111;
    margin: 0;
    padding: 20px 10px;
  }

  .receipt-wrapper {
    max-width: 400px;
    margin: 0 auto;
    background: #ffffff;
    padding: 25px 20px;
    border-radius: 6px;
    box-shadow: 0 4px 18px rgba(0,0,0,0.08);
    font-family: 'Courier Prime', 'Courier New', monospace;
    font-size: 13px;
    line-height: 1.45;
    color: #000;
  }

  .text-center { text-align: center; }

  .brand-title {
    font-family: 'Poppins', sans-serif;
    font-size: 22px;
    font-weight: 700;
    letter-spacing: 1px;
    color: #8C5663;
    margin-bottom: 2px;
    text-transform: uppercase;
  }

  .brand-subtitle {
    font-size: 11px;
    letter-spacing: 0.5px;
    color: #555;
    margin-bottom: 4px;
  }

  .brand-contact {
    font-size: 11px;
    color: #333;
    line-height: 1.35;
  }

  .receipt-heading {
    font-size: 14px;
    font-weight: 700;
    letter-spacing: 1px;
    margin: 6px 0 2px 0;
  }

  .dashed-sep {
    border-top: 1px dashed #222;
    margin: 10px 0;
    width: 100%;
  }

  .double-sep {
    border-top: 2px dashed #000;
    margin: 10px 0;
    width: 100%;
  }

  .info-line {
    margin: 2px 0;
    font-size: 12px;
    word-break: break-word;
  }

  .section-label {
    font-weight: 700;
    font-size: 11px;
    letter-spacing: 0.8px;
    color: #444;
    margin-bottom: 3px;
  }

  .calc-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 12.5px;
    margin: 3px 0;
  }

  .calc-row.bold {
    font-weight: 700;
    font-size: 13.5px;
  }

  .calc-row.total {
    font-size: 14px;
    font-weight: 700;
    padding: 3px 0;
  }

  .status-pill {
    display: inline-block;
    border: 1px solid #000;
    padding: 1px 8px;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 1px;
    margin-top: 4px;
  }

  .barcode-display {
    font-family: 'Courier New', monospace;
    font-size: 17px;
    letter-spacing: 4px;
    font-weight: 700;
    margin: 8px 0 4px;
  }

  .footer-msg {
    font-size: 11px;
    line-height: 1.4;
    color: #333;
  }

  .action-buttons {
    max-width: 400px;
    margin: 15px auto 0 auto;
    display: flex;
    gap: 10px;
    justify-content: center;
  }

  @media print {
    @page {
      size: 80mm auto;
      margin: 0;
    }

    body {
      background: #ffffff !important;
      padding: 0 !important;
      margin: 0 !important;
      color: #000 !important;
    }

    .noprint { display: none !important; }

    .receipt-wrapper {
      box-shadow: none !important;
      border: none !important;
      border-radius: 0 !important;
      width: 100% !important;
      max-width: 100% !important;
      padding: 4mm 2mm !important;
      margin: 0 !important;
    }

    .dashed-sep, .double-sep { border-color: #000 !important; }
    .brand-title { color: #000 !important; }
  }
</style>
</head>
<body>

<div class="receipt-wrapper" id="inv">
  <div class="text-center">
    <div class="brand-title"><?= e($salonName) ?></div>
    <div class="brand-subtitle">LUXURY BEAUTY &amp; SPA</div>
    <div class="brand-contact">
      <?= e($salonAddress) ?><br>
      Tel: <?= e($salonPhone) ?>
    </div>
  </div>

  <div class="dashed-sep"></div>

  <div class="text-center">
    <div class="receipt-heading"><?= $isSale ? 'PRODUCT SALE INVOICE' : 'TAX RECEIPT / INVOICE' ?></div>
    <div class="info-line"><strong><?= e($invCode) ?></strong></div>
    <div class="info-line">Issued: <?= $isSale ? date('d M Y, h:i A', strtotime($sale['created_at'])) : date('d M Y, h:i A') ?></div>
    <div class="status-pill"><?= strtoupper(e($invStatus)) ?></div>
  </div>

  <div class="dashed-sep"></div>

  <div class="text-center">
    <div class="section-label">[ BILLED TO ]</div>
    <div class="info-line"><strong><?= e($custName) ?></strong></div>
    <?php if ($custPhone !== ''): ?>
      <div class="info-line"><?= e($custPhone) ?></div>
    <?php endif; ?>
    <?php if ($custEmail !== ''): ?>
      <div class="info-line"><?= e($custEmail) ?></div>
    <?php endif; ?>
  </div>

  <div class="dashed-sep"></div>

  <?php if ($isSale): ?>
    <div>
      <div class="section-label text-center">[ PRODUCTS PURCHASED ]</div>
      <?php foreach ($saleItems as $it): ?>
        <div class="calc-row">
          <span><?= e($it['product_name']) ?> &times; <?= (int)$it['qty'] ?> @ <?= price_fmt($it['unit_price']) ?></span>
          <span><?= price_fmt($it['line_total']) ?></span>
        </div>
      <?php endforeach; ?>
    </div>
  <?php else: ?>
    <div class="text-center">
      <div class="section-label">[ SERVICE DETAILS ]</div>
      <div class="info-line" style="font-size: 13.5px; font-weight: 700;"><?= e($a['svc']) ?></div>
      <div class="info-line">Stylist: <?= e($a['stylist']) ?></div>
      <div class="info-line">Slot: <?= e($a['appt_date']) ?> <?= substr($a['appt_time'], 0, 5) ?> (<?= (int)$a['dur'] ?> min)</div>
      <div class="info-line">Rate: <?= price_fmt($totals['subtotal']) ?></div>
    </div>
  <?php endif; ?>

  <div class="dashed-sep"></div>

  <div>
    <div class="calc-row">
      <span>Subtotal:</span>
      <span><?= price_fmt($totals['subtotal']) ?></span>
    </div>
    <?php if ($totals['discount'] > 0): ?>
    <div class="calc-row">
      <span>Discount:</span>
      <span>- <?= price_fmt($totals['discount']) ?></span>
    </div>
    <div class="calc-row">
      <span>Taxable Amount:</span>
      <span><?= price_fmt($totals['taxable']) ?></span>
    </div>
    <?php endif; ?>
    <div class="calc-row">
      <span><?= e($taxLabel) ?> (<?= e(number_format($totals['tax_pct'], 2)) ?>%):</span>
      <span><?= price_fmt($totals['tax_amount']) ?></span>
    </div>

    <div class="dashed-sep" style="margin: 6px 0;"></div>

    <div class="calc-row total">
      <span>FINAL TOTAL:</span>
      <span><?= price_fmt($totals['total']) ?></span>
    </div>

    <div class="calc-row">
      <span>Amount Paid:</span>
      <span><?= price_fmt($paidCompleted) ?></span>
    </div>
    <?php if ($paidPending > 0): ?>
    <div class="calc-row">
      <span>Pending Verification:</span>
      <span><?= price_fmt($paidPending) ?></span>
    </div>
    <?php endif; ?>

    <div class="dashed-sep" style="margin: 6px 0;"></div>

    <div class="calc-row bold">
      <span>BALANCE DUE:</span>
      <span><?= price_fmt($balance) ?></span>
    </div>
  </div>

  <?php if ($payments): ?>
    <div class="dashed-sep"></div>
    <div class="text-center">
      <div class="section-label">[ PAYMENT TRANSACTIONS ]</div>
      <?php foreach ($payments as $p):
          $mLabel = $p['method'] === 'online_transfer' ? 'ONLINE TRANSFER' : strtoupper($p['method']);
      ?>
        <div class="info-line">
          <?= date('d-M-Y H:i', strtotime($p['paid_at'])) ?> &middot; <?= price_fmt($p['amount']) ?> (<?= e($mLabel) ?>)
          <?php if ($p['status'] !== 'completed'): ?> [<?= strtoupper(e($p['status'])) ?>]<?php endif; ?>
          <?php if (!empty($p['transaction_ref'])): ?><br><small>Ref: <?= e($p['transaction_ref']) ?><?= !empty($p['bank_name']) ? ' (' . e($p['bank_name']) . ')' : '' ?></small><?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <div class="double-sep"></div>

  <div class="text-center">
    <div class="barcode-display">*<?= e(str_replace('-', '', $invCode)) ?>*</div>
    <div class="footer-msg mt-2">
      <div>Thank you for visiting!</div>
      <div>Please visit us again</div>
      <div style="font-size: 10px; color: #666; margin-top: 4px;">*** COMPUTER GENERATED RECEIPT ***</div>
    </div>
  </div>
</div>

<div class="action-buttons noprint">
  <button class="btn btn-dark btn-sm px-3" onclick="window.print()">Print Receipt</button>
  <button class="btn btn-secondary btn-sm px-3" id="pdf">Download PDF</button>
  <button class="btn btn-light btn-sm px-3 border" onclick="window.close(); history.back();">Close</button>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
<script>
document.getElementById("pdf").onclick = () => {
  const el = document.getElementById("inv");
  const opt = {
    margin: [5, 5, 5, 5],
    filename: "receipt-<?= e($invCode) ?>.pdf",
    image: { type: 'jpeg', quality: 0.98 },
    html2canvas: { scale: 3, useCORS: true },
    jsPDF: { unit: 'mm', format: [80, 220], orientation: 'portrait' }
  };
  html2pdf().set(opt).from(el).save();
};
</script>
</body>
</html>
