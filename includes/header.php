<?php
require_once __DIR__ . '/auth.php';
$B = BASE_URL;
$hdrAddr = get_setting($pdo, 'salon_address', 'Shop 12, DHA, Karachi');
$hdrPhone = get_setting($pdo, 'salon_phone', '+92 3058418880');
$hdrEmail = get_setting($pdo, 'salon_email', 'elegancesalon.official@gmail.com');
$hdrName = get_setting($pdo, 'salon_name', SITE_NAME);
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle ?? $hdrName) ?> | <?= e($hdrName) ?></title>
<meta name="description" content="<?= e($hdrName) ?> in <?= e($hdrAddr) ?> - hair, skin, nails, bridal makeup and spa treatments. Book your appointment online.">
<meta name="theme-color" content="#C58B91">
<link rel="icon" type="image/png" href="<?= $B ?>/assets/img/logo.png">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600;700&family=Poppins:wght@400;500;600&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/aos@2.3.4/dist/aos.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/swiper@11.1.4/swiper-bundle.min.css" rel="stylesheet">
<link href="<?= $B ?>/assets/css/style.css?v=<?= @filemtime(__DIR__ . '/../assets/css/style.css') ?: 1 ?>" rel="stylesheet">
</head><body>
<a class="skip-link" href="#main">Skip to content</a>
<div class="topbar"><div class="container d-flex justify-content-between">
  <span><?= e($hdrAddr) ?> &nbsp;|&nbsp; <?= e($hdrPhone) ?> &nbsp;|&nbsp; <?= e($hdrEmail) ?></span>
  <span class="d-none d-md-inline">Mon–Sat: 10am – 10pm</span></div></div>
<header class="site-header" id="hdr"><div class="container d-flex align-items-center justify-content-between">
  <a class="logo" href="<?= $B ?>/index.php">
    <img src="<?= $B ?>/assets/img/logo.png" alt="<?= e($hdrName) ?>" class="logo-img" style="height:55px;width:auto;max-height:55px;object-fit:contain;display:block;">
  </a>
  <nav class="main-nav" id="mainNav">
    <?php foreach (['index.php'=>'Home','about.php'=>'About','services.php'=>'Services','pricing.php'=>'Pricing','team.php'=>'Team','gallery.php'=>'Gallery','blog.php'=>'Blog','contact.php'=>'Contact','feedback.php'=>'Feedback'] as $f=>$l): ?>
      <a href="<?= $B.'/'.$f ?>"<?= basename($_SERVER['SCRIPT_NAME'] ?? '') === $f ? ' class="active" aria-current="page"' : '' ?>><?= $l ?></a>
    <?php endforeach; ?>
    <a class="d-sm-none btn btn-rose mt-2 text-center" href="<?= $B ?>/book.php">Book Appointment</a>
    <?php if (is_logged_in()): ?>
      <div class="d-lg-none border-top pt-3 mt-3">
        <div class="small text-muted mb-2">Signed in as <b><?= e($_SESSION['user']['name']) ?></b></div>
        <a href="<?= dashboard_for($_SESSION['user']['role']) ?>">Dashboard</a>
        <a href="<?= $B ?>/logout.php" class="text-danger">Log out</a>
      </div>
    <?php else: ?>
      <div class="d-lg-none border-top pt-3 mt-3">
        <a href="<?= $B ?>/login.php">Log in</a>
        <a href="<?= $B ?>/register.php">Create Account</a>
      </div>
    <?php endif; ?>
  </nav>
  <div class="d-flex align-items-center gap-2 gap-sm-3">
    <?php if (is_logged_in()): ?>
      <div class="dropdown d-none d-lg-inline-block">
        <a class="btn btn-sm btn-outline-secondary dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false" style="border-radius:20px;padding:.4rem .85rem;font-size:.85rem;">
          👤 <?= e(explode(' ', $_SESSION['user']['name'])[0]) ?>
        </a>
        <ul class="dropdown-menu dropdown-menu-end shadow-sm border-0" style="font-size:.88rem;border-radius:10px;min-width:180px;">
          <li class="px-3 py-1 small text-muted border-bottom mb-1"><?= e($_SESSION['user']['name']) ?><br><span class="badge bg-light text-dark text-capitalize"><?= e($_SESSION['user']['role']) ?></span></li>
          <li><a class="dropdown-item py-2" href="<?= dashboard_for($_SESSION['user']['role']) ?>">Dashboard</a></li>
          <?php if ($_SESSION['user']['role'] === 'customer'): ?>
            <li><a class="dropdown-item py-2" href="<?= $B ?>/book.php">Book Appointment</a></li>
          <?php endif; ?>
          <li><hr class="dropdown-divider my-1"></li>
          <li><a class="dropdown-item py-2 text-danger" href="<?= $B ?>/logout.php">Log out</a></li>
        </ul>
      </div>
    <?php else: ?>
      <a class="small d-none d-lg-inline text-muted" href="<?= $B ?>/login.php">Log in</a>
      <a class="btn btn-sm btn-line d-none d-lg-inline-block" href="<?= $B ?>/register.php" style="padding:.35rem .85rem;font-size:.85rem;">Sign up</a>
    <?php endif; ?>
    <a class="btn btn-rose d-none d-sm-inline-block" href="<?= $B ?>/book.php">Book Appointment</a>
    <button class="burger d-lg-none" id="burger" aria-label="Menu"><span></span><span></span></button>
  </div>
</div></header>
<div id="main" tabindex="-1"></div>
