<?php
$nlKey = (string)($_GET['nl'] ?? '');
$nlMap = ['ok' => ['success', 'Thank you for subscribing!'], 'exists' => ['info', 'This email is already subscribed.'],
          'invalid' => ['danger', 'Please enter a valid email address.'], 'slow' => ['warning', 'Please wait a few seconds and try again.']];
$nlMsg = $nlMap[$nlKey] ?? null;
$thisPage = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php');
?>
<section class="newsletter" id="newsletter"><div class="container text-center">
  <span class="eyebrow">Newsletter</span><h2>Beauty notes, once a month</h2>
  <p>Offers, new treatments and skincare tips. No spam.</p>
  <?php if ($nlMsg): ?><div class="alert alert-<?= $nlMsg[0] ?> d-inline-block py-2 px-3 small" role="status"><?= e($nlMsg[1]) ?></div><?php endif; ?>
  <form class="nl-form" method="post" action="<?= BASE_URL ?>/api/newsletter.php">
    <input type="hidden" name="csrf" value="<?= csrf_token() ?>">
    <input type="hidden" name="return" value="<?= e($thisPage) ?>">
    <div class="d-none" aria-hidden="true"><input type="text" name="website" tabindex="-1" autocomplete="off"></div>
    <input type="email" name="email" placeholder="Your email address" maxlength="120" required <?= pat('email') ?>><button class="btn btn-rose">Subscribe</button></form>
</div></section>
<footer class="site-footer"><div class="container"><div class="row g-5 py-5">
  <div class="col-lg-4"><a class="logo light footer-logo" href="<?= BASE_URL ?>/index.php" aria-label="<?= e(SITE_NAME) ?> Home">
    <img src="<?= BASE_URL ?>/assets/img/logo.png" alt="<?= e(SITE_NAME) ?>">
  </a>
    <p class="mt-3">A calm place for hair, skin, nails and spa care, run by stylists who listen first.</p>
    <div class="social">
      <a class="social-fb" href="https://www.facebook.com/elegancesalon.official" target="_blank" rel="noopener noreferrer" aria-label="Facebook" title="Facebook">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M14 13.5h2.5l1-4H14v-2c0-1.03 0-2 2-2h1.5V2.14c-.326-.043-1.557-.14-2.857-.14C11.928 2 10 3.657 10 6.7v2.8H7v4h3V22h4v-8.5z"/></svg>
      </a>
      <a class="social-li" href="https://www.linkedin.com/company/elegancesalon-official" target="_blank" rel="noopener noreferrer" aria-label="LinkedIn" title="LinkedIn">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M6.94 5a2 2 0 1 1-4-.002 2 2 0 0 1 4 .002zM7 8.48H3V21h4V8.48zm6.32 0H9.34V21h3.94v-6.57c0-3.66 4.77-4 4.77 0V21H22v-7.93c0-6.17-7.06-5.94-8.72-2.91l.04-1.68z"/></svg>
      </a>
      <a class="social-ig" href="https://www.instagram.com/elegancesalon.official" target="_blank" rel="noopener noreferrer" aria-label="Instagram" title="Instagram">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="2" width="20" height="20" rx="5" ry="5"/><path d="M16 11.37A4 4 0 1 1 12.63 8 4 4 0 0 1 16 11.37z"/><line x1="17.5" y1="6.5" x2="17.51" y2="6.5"/></svg>
      </a>
    </div></div>
  <div class="col-6 col-lg-2"><h5>Quick Links</h5><ul>
    <li><a href="<?= BASE_URL ?>/about.php">About</a></li><li><a href="<?= BASE_URL ?>/pricing.php">Pricing</a></li>
    <li><a href="<?= BASE_URL ?>/team.php">Team</a></li><li><a href="<?= BASE_URL ?>/blog.php">Blog</a></li><li><a href="<?= BASE_URL ?>/contact.php">Contact</a></li><li><a href="<?= BASE_URL ?>/faq.php">FAQ</a></li><li><a href="<?= BASE_URL ?>/video-gallery.php">Videos</a></li><li><a href="<?= BASE_URL ?>/feedback.php">Feedback</a></li></ul></div>
  <div class="col-6 col-lg-3"><h5>Our Services</h5><ul>
    <li>Hair Styling</li><li>Facial Treatments</li><li>Manicure &amp; Pedicure</li><li>Body Massage</li><li>Bridal Makeup</li></ul></div>
  <div class="col-lg-3"><h5>Contact</h5><ul>
    <li><?= e(get_setting($pdo, 'salon_address', 'Shop 12, DHA, Karachi')) ?></li><li><?= e(get_setting($pdo, 'salon_phone', '+92 3058418880')) ?></li><li><?= e(get_setting($pdo, 'salon_email', 'elegancesalon.official@gmail.com')) ?></li><li>Mon–Sat: 10am – 10pm<br>Sunday: Closed</li></ul></div>
</div></div><div class="copy">&copy; <?= date('Y') ?> <?= e(get_setting($pdo, 'salon_name', SITE_NAME)) ?>. All rights reserved.</div></footer>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/aos@2.3.4/dist/aos.js"></script>
<script src="https://cdn.jsdelivr.net/npm/swiper@11.1.4/swiper-bundle.min.js"></script>
<?php if (!empty($GLOBALS['needsHeroLibs'])): ?>
<script src="https://cdn.jsdelivr.net/npm/gsap@3.12.5/dist/gsap.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/three.js/r128/three.min.js"></script>
<?php endif; ?>
<?php if (!in_array($thisPage, ['book.php', 'login.php', 'register.php', 'forgot-password.php', 'reset-password.php', 'verify-email.php'], true)): ?>
<a class="fab-book d-sm-none" href="<?= BASE_URL ?>/book.php">Book Now</a>
<?php endif; ?>
<script>
function togglePwd(btn) {
  var wrap = btn.closest('.password-wrap');
  if (!wrap) return;
  var input = wrap.querySelector('input');
  if (!input) return;
  var eyeOpen = btn.querySelector('.eye-open');
  var eyeClosed = btn.querySelector('.eye-closed');
  if (input.type === 'password') {
    input.type = 'text';
    btn.setAttribute('aria-label', 'Hide password');
    btn.setAttribute('aria-pressed', 'true');
    if (eyeOpen) eyeOpen.classList.add('d-none');
    if (eyeClosed) eyeClosed.classList.remove('d-none');
  } else {
    input.type = 'password';
    btn.setAttribute('aria-label', 'Show password');
    btn.setAttribute('aria-pressed', 'false');
    if (eyeOpen) eyeOpen.classList.remove('d-none');
    if (eyeClosed) eyeClosed.classList.add('d-none');
  }
}
</script>
<script src="<?= BASE_URL ?>/assets/js/forms.js?v=<?= @filemtime(__DIR__ . '/../assets/js/forms.js') ?: 1 ?>"></script>
<script src="<?= BASE_URL ?>/assets/js/main.js?v=<?= @filemtime(__DIR__ . '/../assets/js/main.js') ?: 1 ?>"></script>
</body></html>
