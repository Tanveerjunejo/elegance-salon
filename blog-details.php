<?php $pageTitle='Blog Details'; require 'includes/header.php';
$st=$pdo->prepare('SELECT * FROM blog_posts WHERE id=?'); $st->execute([(int)($_GET['id']??0)]); $b=$st->fetch(); if(!$b){ header('Location: 404.php'); exit; } require 'includes/banner.php'; ?>
<section class="sec"><div class="container" style="max-width:820px"><div style="height:400px;border-radius:14px;overflow:hidden"><?= img($b['image']?:'b'.(($b['id']-1)%3+1).'.jpg',$b['title']) ?></div>
<span class="meta d-block mt-4"><?= e($b['category']) ?> &middot; <?= date('d M Y',strtotime($b['published_at'])) ?></span><h2 class="h2 my-3"><?= e($b['title']) ?></h2><p><?= nl2br(e($b['body'])) ?></p><a class="more" href="blog.php">&larr; Back to blog</a></div></section>
<?php require 'includes/footer.php'; ?>
