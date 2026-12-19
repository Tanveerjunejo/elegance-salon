<?php
$salonBannerPages = ['about.php', 'services.php', 'pricing.php', 'team.php', 'gallery.php', 'blog.php', 'contact.php', 'feedback.php'];
$hasSalonBanner = in_array(basename($_SERVER['SCRIPT_NAME'] ?? ''), $salonBannerPages, true);
?>
<section class="banner<?= $hasSalonBanner ? ' banner-salon-bg' : '' ?>"><div class="container text-center">
  <h1><?= e($pageTitle) ?></h1>
  <div class="crumb"><a href="<?= BASE_URL ?>/index.php">Home</a> &nbsp;/&nbsp; <?= e($pageTitle) ?></div>
</div></section>
