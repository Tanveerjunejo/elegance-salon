<?php
$pageTitle = 'Feedback';
require 'includes/header.php';
require 'includes/data.php';
require 'includes/banner.php';

$ok = false;
$errs = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  csrf_check();
  $ip = client_ip();

  if (trim((string)($_POST['website'] ?? '')) !== '') {
    $errs['spam'] = 'Invalid submission.';
  }

  if (!$errs && !empty($_SESSION['last_feedback_ts']) && (time() - (int)$_SESSION['last_feedback_ts']) < 30) {
    $errs['rate'] = 'Please wait at least 30 seconds before submitting another review.';
  }
  if (!$errs) {
    try {
      $rlSt = $pdo->prepare("SELECT COUNT(*) FROM feedback WHERE type = 'feedback' AND ip_address = ? AND created_at > DATE_SUB(NOW(), INTERVAL 10 MINUTE)");
      $rlSt->execute([$ip]);
      if ((int)$rlSt->fetchColumn() >= 3) {
        $errs['rate'] = 'Too many feedback submissions from your network. Please try again later.';
      }
    } catch (Throwable $e) {}
  }

  if (!$errs) {
    $errs = validate($_POST, ['name' => 'name', 'email' => '?email', 'message' => 'message']);
    if (!in_array((int)($_POST['rating'] ?? 0), [1, 2, 3, 4, 5], true)) {
      $errs['rating'] = 'Choose a rating from 1 to 5 stars';
    }
  }

  if (!$errs) {
    $fbName = substr(trim($_POST['name'] ?? ''), 0, 100);
    $fbEmail = trim((string)($_POST['email'] ?? ''));
    $fbRating = max(1, min(5, (int)($_POST['rating'] ?? 5)));
    $fbMsg = trim((string)($_POST['message'] ?? ''));

    $dupSt = $pdo->prepare("SELECT COUNT(*) FROM feedback WHERE type = 'feedback' AND name = ? AND message = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)");
    $dupSt->execute([$fbName, $fbMsg]);
    if ((int)$dupSt->fetchColumn() > 0) {
      $errs['duplicate'] = 'You have already submitted this feedback recently.';
    } else {
      $pdo->prepare("INSERT INTO feedback (user_id, type, name, email, rating, message, status, ip_address) VALUES (?, 'feedback', ?, ?, ?, ?, 'pending', ?)")
          ->execute([
            $_SESSION['user']['id'] ?? null,
            $fbName,
            $fbEmail !== '' ? substr($fbEmail, 0, 120) : null,
            $fbRating,
            $fbMsg,
            $ip,
          ]);
      $_SESSION['last_feedback_ts'] = time();
      create_notification($pdo, null, 'admin', 'New Feedback Pending Moderation', "{$fbName} submitted a {$fbRating}-star review.", 'feedback', 'feedback.php?status=pending');
      $ok = true;
    }
  }
}

$formName = $ok ? '' : trim((string)($_POST['name'] ?? ($_SESSION['user']['name'] ?? '')));
$formEmail = $ok ? '' : trim((string)($_POST['email'] ?? ($_SESSION['user']['email'] ?? '')));
$formRating = $ok ? 5 : (int)($_POST['rating'] ?? 5);
if ($formRating < 1 || $formRating > 5) $formRating = 5;
$formMsg = $ok ? '' : trim((string)($_POST['message'] ?? ''));
?>
<section class="sec">
  <div class="container">
    <div class="row justify-content-center">
      <div class="col-lg-7 col-md-9">
        <div class="info-card form-box">
          <div class="mb-3">
            <span class="eyebrow">Share Experience</span>
            <h3 class="mb-0">Leave Your Feedback</h3>
          </div>
          <?= show_errs($errs) ?>
          <?php if ($ok): ?>
            <div class="alert alert-success">Thank you for your feedback! Your review has been submitted and will appear publicly once approved by our team.</div>
          <?php endif; ?>
          <form method="post" class="row g-3">
            <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
            <div class="d-none" aria-hidden="true">
              <label>Website</label>
              <input type="text" name="website" tabindex="-1" autocomplete="off" value="">
            </div>
            <div class="col-md-5">
              <label class="form-label small fw-semibold">Your Name</label>
              <input class="form-control" name="name" placeholder="Your name" maxlength="60" autocomplete="name" value="<?= e($formName) ?>" required <?= pat('name') ?>>
            </div>
            <div class="col-md-4">
              <label class="form-label small fw-semibold">Email (optional)</label>
              <input class="form-control" type="email" name="email" placeholder="name@example.com" maxlength="120" autocomplete="email" value="<?= e($formEmail) ?>" <?= pat('email') ?>>
            </div>
            <div class="col-md-3">
              <label class="form-label small fw-semibold">Rating</label>
              <select class="form-select" name="rating" id="fbRatingSelect">
                <?php for ($i = 5; $i >= 1; $i--): ?>
                  <option value="<?= $i ?>" <?= $formRating === $i ? 'selected' : '' ?>><?= $i ?> <?= $i === 1 ? 'star' : 'stars' ?></option>
                <?php endfor; ?>
              </select>
            </div>
            <div class="col-12">
              <div class="d-flex align-items-center gap-2">
                <span class="small text-muted">Quick star select:</span>
                <div id="starPicker" class="d-inline-flex gap-1" role="group" aria-label="Star rating">
                  <?php for ($s = 1; $s <= 5; $s++): ?>
                    <button type="button" class="btn btn-sm p-0 border-0 bg-transparent star-pick-btn" data-val="<?= $s ?>" style="font-size:1.4rem;line-height:1;color:<?= $s <= $formRating ? 'var(--rose)' : '#d2c7c3' ?>;">&#9733;</button>
                  <?php endfor; ?>
                </div>
              </div>
            </div>
            <div class="col-12">
              <label class="form-label small fw-semibold">Your Review</label>
              <textarea class="form-control" rows="5" name="message" placeholder="How was your visit? (at least 10 characters)" required minlength="10" maxlength="1000" <?= pat_ta('message') ?>><?= e($formMsg) ?></textarea>
            </div>
            <div class="col-12">
              <button class="btn btn-rose">Submit Feedback</button>
            </div>
          </form>
        </div>
      </div>
    </div>
  </div>
</section>
<script>
(function(){
  const sel = document.getElementById('fbRatingSelect');
  const btns = document.querySelectorAll('.star-pick-btn');
  if (!sel || !btns.length) return;
  function paint(val) {
    btns.forEach(b => {
      b.style.color = (+b.dataset.val <= +val) ? 'var(--rose)' : '#d2c7c3';
    });
  }
  btns.forEach(b => b.addEventListener('click', () => {
    sel.value = b.dataset.val;
    paint(b.dataset.val);
  }));
  sel.addEventListener('change', () => paint(sel.value));
})();
</script>
<?php require 'includes/footer.php'; ?>
