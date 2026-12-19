<?php $pageTitle='Gallery'; require 'includes/header.php'; require 'includes/data.php'; require 'includes/banner.php'; ?>
<section class="sec"><div class="container"><div class="gal">
<?php for($i=1;$i<=6;$i++) echo img("g$i.jpg","Gallery $i"); ?></div></div></section>
<?php require 'includes/footer.php'; ?>
