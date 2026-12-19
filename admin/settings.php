<?php
require '../includes/admin_layout.php';
require_once '../includes/sms.php';
require_once '../includes/google_calendar.php';
require_role(['admin']);

$errs = [];
$smtpDebug = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (isset($_POST['test_smtp'])) {
        $recipient = trim((string)($_POST['test_email'] ?? ''));
        if (!rx_ok('email', $recipient)) {
            $errs['test_email'] = 'Enter a valid recipient email address.';
        } else {
            $mailError = null;
            $smtpDebug = '';
            $sent = mail_send(
                $recipient,
                'SMTP Test Email - ' . SITE_NAME,
                'This is a test email from ' . SITE_NAME . '. If you received it, your SMTP configuration is working correctly.',
                false,
                $mailError,
                $smtpDebug,
                true
            );
            if ($sent) {
                flash('Test email accepted by the SMTP server and sent to ' . $recipient . '. Check the inbox (and Spam folder).');
                log_activity($pdo, 'smtp_test', 'settings', null, 'SMTP test email delivered');
                redirect_to('settings.php');
            }
            $errs['test_email'] = $mailError ?: 'SMTP delivery failed.';
            log_activity($pdo, 'smtp_test', 'settings', null, 'SMTP test email failed');
        }
    } else {
    $errs = validate($_POST, [
        'tax_rate' => 'percent',
        'tax_label' => 'title',
        'salon_name' => 'title',
        'salon_address' => 'address',
        'salon_phone' => 'contact_phone',
        'salon_email' => 'email',
        'salon_map_url' => '?url',
        'dev_org_name' => '?title',
        'dev_org_email' => '?email',
        'dev_org_address' => '?address',
        'dev_org_phone' => '?contact_phone',
    ]);

    if (!$errs) {
        set_setting($pdo, 'tax_rate', number_format((float)$_POST['tax_rate'], 2, '.', ''));
        set_setting($pdo, 'tax_label', trim($_POST['tax_label']));
        set_setting($pdo, 'salon_name', trim($_POST['salon_name']));
        set_setting($pdo, 'salon_address', trim($_POST['salon_address']));
        set_setting($pdo, 'salon_phone', trim($_POST['salon_phone']));
        set_setting($pdo, 'salon_email', trim($_POST['salon_email']));
        $mapUrl = trim((string)($_POST['salon_map_url'] ?? ''));
        if ($mapUrl !== '' && !preg_match('~^https?://~i', $mapUrl)) {
            $mapUrl = '';
        }
        set_setting($pdo, 'salon_map_url', $mapUrl);
        set_setting($pdo, 'dev_org_name', trim((string)($_POST['dev_org_name'] ?? '')));
        set_setting($pdo, 'dev_org_email', trim((string)($_POST['dev_org_email'] ?? '')));
        set_setting($pdo, 'dev_org_address', trim((string)($_POST['dev_org_address'] ?? '')));
        set_setting($pdo, 'dev_org_phone', trim((string)($_POST['dev_org_phone'] ?? '')));
        log_activity($pdo, 'settings_updated', 'settings', null, 'Updated salon, tax, and organization settings');
        flash('Settings saved successfully.');
        redirect_with_tab('settings.php');
    }
    }
}

$taxRate = get_setting($pdo, 'tax_rate', '13.00');
$taxLabel = get_setting($pdo, 'tax_label', 'Sales Tax (GST)');
$salonName = get_setting($pdo, 'salon_name', SITE_NAME);
$salonAddress = get_setting($pdo, 'salon_address', 'Shop 12, DHA, Karachi');
$salonPhone = get_setting($pdo, 'salon_phone', '+92 3058418880');
$salonEmail = get_setting($pdo, 'salon_email', 'elegancesalon.official@gmail.com');
$salonMapUrl = get_setting($pdo, 'salon_map_url', '');

$devOrgName = get_setting($pdo, 'dev_org_name', '');
$devOrgEmail = get_setting($pdo, 'dev_org_email', '');
$devOrgAddress = get_setting($pdo, 'dev_org_address', '');
$devOrgPhone = get_setting($pdo, 'dev_org_phone', '');

$mailStatus = mail_config_status();
$smtpConfigured = $mailStatus['configured'];
$smsStatus = sms_gateway_status();
$gConfigured = google_is_configured();
$gConn = google_connection_info($pdo, (int)$_SESSION['user']['id']);

a_head('Settings & Tax', ['admin']);
echo show_errs($errs);
?>
<div class="row g-4">
  <div class="col-lg-6">
    <div class="cardx">
      <h5>Invoice Tax, Salon &amp; Developer Organization Details</h5>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
        <div class="row g-2 mb-3">
          <div class="col-6">
            <label class="form-label">Default Tax Percentage (%)</label>
            <input class="form-control" name="tax_rate" value="<?= e($_POST['tax_rate'] ?? $taxRate) ?>" required <?= pat('percent') ?>>
          </div>
          <div class="col-6">
            <label class="form-label">Tax Label on Invoices</label>
            <input class="form-control" name="tax_label" value="<?= e($_POST['tax_label'] ?? $taxLabel) ?>" required <?= pat('title') ?>>
          </div>
        </div>
        <div class="mb-2">
          <label class="form-label">Salon Name</label>
          <input class="form-control" name="salon_name" value="<?= e($_POST['salon_name'] ?? $salonName) ?>" required <?= pat('title') ?>>
        </div>
        <div class="mb-2">
          <label class="form-label">Salon Address</label>
          <input class="form-control" name="salon_address" value="<?= e($_POST['salon_address'] ?? $salonAddress) ?>" required <?= pat('address') ?>>
        </div>
        <div class="row g-2 mb-3">
          <div class="col-6">
            <label class="form-label">Salon Phone</label>
            <input class="form-control" name="salon_phone" value="<?= e($_POST['salon_phone'] ?? $salonPhone) ?>" required maxlength="25" <?= pat('contact_phone') ?>>
          </div>
          <div class="col-6">
            <label class="form-label">Salon Email</label>
            <input class="form-control" type="email" name="salon_email" value="<?= e($_POST['salon_email'] ?? $salonEmail) ?>" required <?= pat('email') ?>>
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label">Google Maps Location URL (optional)</label>
          <input class="form-control" type="url" name="salon_map_url" value="<?= e($_POST['salon_map_url'] ?? $salonMapUrl) ?>" placeholder="https://maps.google.com/?q=..." maxlength="255" <?= pat('url') ?>>
        </div>

        <hr class="my-3">
        <h6 class="mb-2">Application-Developing Organization (Shown on Contact Us)</h6>
        <p class="small text-muted mb-2">Per Aptech eProject requirements, configure the developing organization's contact details displayed on <code>contact.php</code>.</p>
        <div class="mb-2">
          <label class="form-label">Organization / Team Name</label>
          <input class="form-control" name="dev_org_name" value="<?= e($_POST['dev_org_name'] ?? $devOrgName) ?>" placeholder="e.g. Your Aptech Center / Dev Team Name" <?= pat('title') ?>>
        </div>
        <div class="row g-2 mb-2">
          <div class="col-6">
            <label class="form-label">Organization Email</label>
            <input class="form-control" type="email" name="dev_org_email" value="<?= e($_POST['dev_org_email'] ?? $devOrgEmail) ?>" placeholder="support@organization.example" <?= pat('email') ?>>
          </div>
          <div class="col-6">
            <label class="form-label">Organization Contact Number</label>
            <input class="form-control" name="dev_org_phone" value="<?= e($_POST['dev_org_phone'] ?? $devOrgPhone) ?>" placeholder="+92 300 1234567" maxlength="25" <?= pat('contact_phone') ?>>
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label">Organization Physical Address</label>
          <input class="form-control" name="dev_org_address" value="<?= e($_POST['dev_org_address'] ?? $devOrgAddress) ?>" placeholder="Physical street address" <?= pat('address') ?>>
        </div>

        <button class="btn btn-rose">Save Settings</button>
      </form>
    </div>
  </div>

  <div class="col-lg-6">
    <div class="cardx">
      <h5>External Integration Status</h5>
      <div class="mb-3 pb-3 border-bottom">
        <div class="d-flex justify-content-between align-items-center">
          <strong>SMS Gateway</strong>
          <span class="badge bg-<?= $smsStatus['configured'] ? 'success' : 'warning text-dark' ?>">
            <?= $smsStatus['configured'] ? 'Configured (' . e($smsStatus['provider']) . ')' : 'Not Configured' ?>
          </span>
        </div>
        <div class="small text-muted mt-1"><?= e($smsStatus['reason']) ?>. Configure <code>SMS_PROVIDER</code> and API keys in <code>.env</code> (see <code>.env.example</code> &amp; <code>config/sms.php</code>).</div>
      </div>

      <div class="mb-3 pb-3 border-bottom">
        <div class="d-flex justify-content-between align-items-center">
          <strong>Google Calendar OAuth 2.0</strong>
          <span class="badge bg-<?= $gConfigured ? 'success' : 'warning text-dark' ?>">
            <?= $gConfigured ? 'Credentials Set' : 'Not Configured' ?>
          </span>
        </div>
        <div class="small text-muted mt-1">
          <?php if ($gConfigured): ?>
            Redirect URI: <code><?= e(google_redirect_uri()) ?></code><br>
            Admin account status: <?= $gConn ? '<span class="text-success">Connected (' . e($gConn['google_email'] ?: 'Google') . ')</span>' : 'Not connected (<a href="calendar.php">connect on Calendar</a>)' ?>
          <?php else: ?>
            Set <code>GOOGLE_CLIENT_ID</code> and <code>GOOGLE_CLIENT_SECRET</code> in <code>.env</code> (see <code>config/google.php</code>).
          <?php endif; ?>
        </div>
      </div>

      <div class="mb-3 pb-3 border-bottom">
        <div class="d-flex justify-content-between align-items-center">
          <strong>SMTP Email (PHPMailer)</strong>
          <span class="badge bg-<?= $smtpConfigured ? 'success' : 'warning text-dark' ?>">
            <?= $smtpConfigured ? 'Ready to send' : 'Not configured (Local Log Mode)' ?>
          </span>
        </div>
        <?php if ($smtpConfigured): ?>
          <div class="small text-muted mt-1">
            Server <code><?= e($mailStatus['host']) ?>:<?= (int)$mailStatus['port'] ?></code> &middot; <?= e($mailStatus['secure']) ?> &middot;
            login <code><?= e($mailStatus['user']) ?></code> &middot; from <code><?= e($mailStatus['from']) ?></code>
          </div>
        <?php else: ?>
          <div class="alert alert-warning small mt-2 mb-2 py-2">
            <strong>No email is being sent yet.</strong> Emails are only written to <code>storage/mail.log</code>.
            <ul class="mb-1 mt-1 ps-3">
              <?php foreach ($mailStatus['problems'] as $prob): ?><li><?= e($prob) ?></li><?php endforeach; ?>
            </ul>
            Open the <code>.env</code> file in the project folder, fill the <code>MAIL_*</code> lines, save, then press <em>Send Test Email</em>.
          </div>
        <?php endif; ?>
        <form method="post" class="mt-2">
          <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
          <input type="hidden" name="test_smtp" value="1">
          <label class="form-label small mb-1" for="smtpTestTo">Send a test email to</label>
          <div class="input-group input-group-sm">
            <input class="form-control" id="smtpTestTo" type="email" name="test_email" maxlength="120" placeholder="recipient@example.com" value="<?= e($_POST['test_email'] ?? $_SESSION['user']['email'] ?? '') ?>" required <?= pat('email') ?>>
            <button class="btn btn-outline-secondary">Send Test Email</button>
          </div>
          <div class="small text-muted mt-1">The SMTP password is never shown or included in the test message.</div>
        </form>
        <?php if ($smtpDebug !== ''): ?>
          <details class="mt-2" open>
            <summary class="small fw-semibold">SMTP conversation (passwords hidden)</summary>
            <pre class="small bg-light border rounded p-2 mt-1 mb-0" style="max-height:220px;overflow:auto;white-space:pre-wrap"><?= e($smtpDebug) ?></pre>
          </details>
        <?php endif; ?>
      </div>

      <div>
        <div class="d-flex justify-content-between align-items-center">
          <strong>CRON Endpoint Security</strong>
          <span class="badge bg-<?= CRON_KEY !== '' && strlen(CRON_KEY) >= 12 ? 'success' : 'warning text-dark' ?>">
            <?= CRON_KEY !== '' && strlen(CRON_KEY) >= 12 ? 'Key Configured' : 'CLI Only (No Web Key)' ?>
          </span>
        </div>
        <div class="small text-muted mt-1">
          Run <code>php cron_reminders.php</code> via Windows Task Scheduler / cron, or configure a strong <code>CRON_KEY</code> in <code>.env</code> for authenticated HTTP triggers.
        </div>
      </div>
    </div>
  </div>
</div>
<?php a_foot(); ?>
