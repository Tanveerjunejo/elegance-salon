<?php $pageTitle='Service Details'; require 'includes/header.php'; require 'includes/data.php'; require 'includes/banner.php'; ?>
<?php $st=$pdo->prepare('SELECT * FROM services WHERE id=?'); $st->execute([(int)($_GET['id']??0)]); $s=$st->fetch(); if(!$s){ header('Location: 404.php'); exit; } ?>
<section class="sec"><div class="container"><div class="row g-5 align-items-center">
 <div class="col-lg-6"><div style="height:460px;border-radius:14px;overflow:hidden"><?= img($s['image']?:'service'.(($s['id']-1)%6+1).'.jpg',$s['name']) ?></div></div>
 <div class="col-lg-6"><span class="eyebrow">Service</span><h2 class="h2"><?= e($s['name']) ?></h2><p class="mt-3"><?= e($s['description']) ?></p>
 <p><span class="price fs-4">Rs <?= number_format($s['price']) ?></span> &middot; <?= (int)$s['duration_min'] ?> minutes</p>
 <a class="btn btn-rose" href="book.php?service=<?= $s['id'] ?>">Book This Service</a></div></div></div></section>
<?php require 'includes/footer.php'; ?>
