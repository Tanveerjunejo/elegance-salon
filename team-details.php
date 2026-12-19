<?php $pageTitle='Team Details'; require 'includes/header.php';
$st=$pdo->prepare('SELECT s.*,u.full_name FROM staff s JOIN users u ON u.id=s.user_id WHERE s.id=?'); $st->execute([(int)($_GET['id']??0)]); $t=$st->fetch(); if(!$t){ header('Location: 404.php'); exit; }
$sv=$pdo->prepare('SELECT sv.id,sv.name FROM staff_services ss JOIN services sv ON sv.id=ss.service_id WHERE ss.staff_id=? ORDER BY sv.name'); $sv->execute([$t['id']]); $sv=$sv->fetchAll(); require 'includes/banner.php'; ?>
<section class="sec"><div class="container"><div class="row g-5 align-items-center"><div class="col-lg-4"><div style="height:480px;border-radius:14px;overflow:hidden"><?= img($t['photo']?:'team'.(($t['id']-1)%4+1).'.jpg',$t['full_name']) ?></div></div>
<div class="col-lg-8"><span class="eyebrow"><?= e($t['title']) ?></span><h2 class="h2"><?= e($t['full_name']) ?></h2><p class="mt-3"><?= e($t['bio']) ?></p>
<?php if($sv): ?><h5 class="mt-4">Services</h5><ul class="ticks p-0"><?php foreach($sv as $s): ?><li><a href="service-details.php?id=<?= $s['id'] ?>"><?= e($s['name']) ?></a></li><?php endforeach; ?></ul><?php endif; ?><a class="btn btn-rose mt-3" href="book.php">Book Appointment</a></div></div></div></section>
<?php require 'includes/footer.php'; ?>
