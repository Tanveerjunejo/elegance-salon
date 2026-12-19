<?php
$pageTitle = 'Contact Us';
require 'includes/header.php';
require 'includes/data.php';
require 'includes/banner.php';

$errs = [];
$ok = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    if (trim((string)($_POST['website'] ?? '')) !== '') {
        $errs['spam'] = 'Spam submission detected.';
    }
    if (!$errs && !empty($_SESSION['last_contact_ts']) && (time() - (int)$_SESSION['last_contact_ts']) < 30) {
        $errs['rate'] = 'Please wait 30 seconds before sending another message.';
    }
    if (!$errs) {
        $errs = validate($_POST, ['name' => 'name', 'email' => 'email', 'message' => 'message']);
    }
    if (!$errs) {
        $cName = substr(trim($_POST['name']), 0, 100);
        $cEmail = substr(trim($_POST['email']), 0, 120);
        $cMsg = trim($_POST['message']);
        $pdo->prepare("INSERT INTO feedback (user_id, type, name, email, rating, message, status, ip_address) VALUES (?, 'contact', ?, ?, NULL, ?, 'approved', ?)")
            ->execute([$_SESSION['user']['id'] ?? null, $cName, $cEmail, $cMsg, client_ip()]);
        $_SESSION['last_contact_ts'] = time();
        create_notification($pdo, null, 'admin', 'New Contact Inquiry', "{$cName} ({$cEmail}) sent a message.", 'feedback', 'feedback.php?type=contact');
        $ok = true;
    }
}

$salonName = get_setting($pdo, 'salon_name', SITE_NAME);
$salonAddress = get_setting($pdo, 'salon_address', 'Shop 12, DHA, Karachi');
$salonPhone = get_setting($pdo, 'salon_phone', '+92 3058418880');
$salonEmail = get_setting($pdo, 'salon_email', 'elegancesalon.official@gmail.com');
$salonMapUrl = get_setting($pdo, 'salon_map_url', '');

$devOrgName = get_setting($pdo, 'dev_org_name', '');
$devOrgEmail = get_setting($pdo, 'dev_org_email', '');
$devOrgAddress = get_setting($pdo, 'dev_org_address', '');
$devOrgPhone = get_setting($pdo, 'dev_org_phone', '');
$hasDevOrg = ($devOrgName !== '' || $devOrgEmail !== '' || $devOrgAddress !== '' || $devOrgPhone !== '');
?>
<section class="sec">
  <div class="container">
    <div class="row g-4">
      <div class="col-lg-5 d-flex flex-column gap-4">
        <div class="info-card h-auto">
          <span class="eyebrow">Salon Location</span>
          <h4>Visit <?= e($salonName) ?></h4>
          <p><?= e($salonAddress) ?></p>
          <h4>Call</h4>
          <p><?= e($salonPhone) ?></p>
          <h4>Email</h4>
          <p><?= e($salonEmail) ?></p>
          <h4>Hours</h4>
          <p class="<?= $salonMapUrl !== '' ? 'mb-2' : 'mb-0' ?>">Mon–Sat: 10am – 10pm<br>Sunday: Closed</p>
          <?php if ($salonMapUrl !== ''): ?>
            <a href="<?= e($salonMapUrl) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-line mt-1">View on Google Maps</a>
          <?php endif; ?>
        </div>

        <div class="info-card h-auto">
          <span class="eyebrow">Application-Developing Organization</span>
          <h4><?= $devOrgName !== '' ? e($devOrgName) : 'Application-Developing Organization' ?></h4>
          <?php if ($hasDevOrg): ?>
            <p class="mb-2"><strong>Physical Address:</strong><br><?= $devOrgAddress !== '' ? e($devOrgAddress) : '<span class="text-muted">Not configured</span>' ?></p>
            <p class="mb-2"><strong>Contact Number:</strong><br><?= $devOrgPhone !== '' ? e($devOrgPhone) : '<span class="text-muted">Not configured</span>' ?></p>
            <p class="mb-0"><strong>Email Address:</strong><br><?= $devOrgEmail !== '' ? e($devOrgEmail) : '<span class="text-muted">Not configured</span>' ?></p>
          <?php else: ?>
            <p class="small text-muted mb-0">
              Developing organization email address, physical address, and contact number have not been configured yet.
              An administrator can set these details under <strong>Admin Panel &rarr; Settings &amp; Tax</strong>.
            </p>
          <?php endif; ?>
        </div>
      </div>

      <div class="col-lg-7">
        <div class="info-card form-box">
          <span class="eyebrow">Get In Touch</span>
          <h3 class="mb-3">Send Us a Message</h3>
          <?= show_errs($errs) ?>
          <?php if ($ok): ?>
            <div class="alert alert-success">Thank you for reaching out. Your message has been received and we will reply soon.</div>
          <?php endif; ?>
          <form method="post" class="row g-3">
            <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
            <div class="d-none" aria-hidden="true">
              <label>Website</label>
              <input type="text" name="website" tabindex="-1" autocomplete="off" value="">
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-semibold">Your Name</label>
              <input class="form-control" name="name" placeholder="Your name" maxlength="60" autocomplete="name" value="<?= $ok ? '' : e($_POST['name'] ?? ($_SESSION['user']['name'] ?? '')) ?>" required <?= pat('name') ?>>
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-semibold">Your Email</label>
              <input class="form-control" type="email" name="email" placeholder="Your email" maxlength="120" autocomplete="email" value="<?= $ok ? '' : e($_POST['email'] ?? ($_SESSION['user']['email'] ?? '')) ?>" required <?= pat('email') ?>>
            </div>
            <div class="col-12">
              <label class="form-label small fw-semibold">Message</label>
              <textarea class="form-control" rows="6" name="message" placeholder="How can we help you? (at least 10 characters)" required minlength="10" maxlength="1000" <?= pat_ta('message') ?>><?= $ok ? '' : e($_POST['message'] ?? '') ?></textarea>
            </div>
            <div class="col-12">
              <button class="btn btn-rose">Send Message</button>
            </div>
          </form>
        </div>
      </div>
    </div>
  </div>
</section>
<?php require 'includes/footer.php'; ?>
