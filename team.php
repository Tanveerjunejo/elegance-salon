<?php $pageTitle='Our Team'; require 'includes/header.php'; require 'includes/banner.php';
$team=$pdo->query('SELECT s.id,s.title,s.photo,u.full_name FROM staff s JOIN users u ON u.id=s.user_id WHERE s.is_active=1 ORDER BY s.id')->fetchAll(); ?>
<section class="sec"><div class="container"><div class="row g-4 team"><?php foreach($team as $i=>$t): ?><div class="col-sm-6 col-lg-3"><a class="card-s zoom d-block" href="team-details.php?id=<?= $t['id'] ?>"><div class="pic"><?= img($t['photo']?:'team'.(($i%4)+1).'.jpg',$t['full_name']) ?></div><div class="body"><h4><?= e($t['full_name']) ?></h4><span class="small"><?= e($t['title']) ?></span></div></a></div><?php endforeach; ?></div></div></section>
<?php require 'includes/footer.php'; ?>
