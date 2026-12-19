<?php $pageTitle='Video Gallery'; require 'includes/header.php'; require 'includes/data.php'; require 'includes/banner.php'; ?>
<section class="sec"><div class="container"><div class="row g-4"><?php foreach(['Salon Tour'=>'tour','Facial Treatment'=>'facial','Hair Styling'=>'hair'] as $v=>$file): ?><div class="col-md-4"><div class="card-s zoom"><div class="pic" style="position:relative"><?= img('video.jpg',$v) ?><a class="play" href="#" data-video="<?= BASE_URL ?>/assets/video/<?= $file ?>.mp4" data-poster="<?= BASE_URL ?>/assets/img/video.jpg" style="width:64px;height:64px;font-size:1.1rem" aria-label="Play <?= e($v) ?>">&#9654;</a></div><div class="body"><h4><?= $v ?></h4></div></div></div><?php endforeach; ?></div>
</div></section>
<?php require 'includes/footer.php'; ?>
