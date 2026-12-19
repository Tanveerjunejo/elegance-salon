<?php $pageTitle='Home'; $GLOBALS['needsHeroLibs'] = true; require 'includes/header.php';

$services = $pdo->query("SELECT s.* FROM services s JOIN categories c ON c.id=s.category_id WHERE s.is_available=1 AND c.gender='women' ORDER BY s.id LIMIT 4")->fetchAll();
$all = $pdo->query("SELECT s.id,s.name,c.name cat FROM services s JOIN categories c ON c.id=s.category_id WHERE s.is_available=1 AND c.gender='women' ORDER BY c.name,s.name")->fetchAll();
$teamRows = $pdo->query("SELECT s.id, u.full_name, s.title, s.photo FROM staff s JOIN users u ON u.id=s.user_id ORDER BY s.id LIMIT 3")->fetchAll();
$team = array_map(fn($r) => [$r['full_name'], $r['title'], $r['photo'], (int)$r['id']], $teamRows);
$plans=array_map(fn($r)=>[$r['name'],$r['price'],array_values(array_filter(array_map('trim',preg_split('~\R~',$r['features'])))),$r['is_featured'],$r['id']],$pdo->query('SELECT * FROM packages ORDER BY sort_order LIMIT 3')->fetchAll());
$blog=array_map(fn($r)=>[$r['category'],date('d M Y',strtotime($r['published_at'])),$r['title'],$r['id'],$r['image']],$pdo->query('SELECT * FROM blog_posts ORDER BY published_at DESC LIMIT 3')->fetchAll());

$reviewsDb = $pdo->query("SELECT name, message, rating FROM feedback WHERE type='feedback' AND status='approved' AND rating >= 4 ORDER BY created_at DESC LIMIT 6")->fetchAll();
$reviews = $reviewsDb
    ? array_map(fn($r) => [$r['name'], $r['message'], (int)$r['rating']], $reviewsDb)
    : [['Fatima R.','The facial was the most relaxing hour I have had in months. Staff were warm and never rushed.',5],['Zainab A.','Booked my bridal makeup here. It lasted all day and looked natural in photos.',5],['Maria S.','Clean, calm and professional. My hair colour came out exactly as discussed.',5]];
?>
<section class="hero"><video class="hero-bg" autoplay muted loop playsinline preload="none" poster="<?= BASE_URL ?>/assets/img/video.jpg"><source src="<?= BASE_URL ?>/assets/video/hero.mp4" type="video/mp4"></video><div id="hero3d"></div><div class="circle float-a"><img src="<?= BASE_URL ?>/assets/img/hero-circle.png" alt="Elegance Salon Products" class="circle-hero-img"></div><span class="deco d2 float-b"></span>
<div class="container"><div class="row align-items-center">
  <div class="col-lg-5 hero-copy" style="position:relative;z-index:3">
    <span class="eyebrow">Beauty, Spa &amp; Wellness</span>
    <h1>The Home<br>of Care</h1>
    <p>Hair, skin, nails and spa treatments in a calm space, with specialists who listen before they start.</p>
    <div class="btns"><a class="btn btn-rose" href="services.php">Explore Services</a><a class="btn btn-line" href="book.php">Book Appointment</a></div>
  </div>
  <div class="col-lg-7"><div class="hero-img"></div></div>
</div></div></section> 

<section class="sec cream"><div class="container"><div class="row align-items-center g-5">
  <div class="col-lg-6" data-aos="fade-right"><div class="about-imgs"><div class="main"><?= img('about-main.jpg','Our salon') ?></div><div class="sub"><?= img('about2.jpg','Spa detail') ?></div></div></div>
  <div class="col-lg-6" data-aos="fade-left"><span class="eyebrow">Welcome to Elegance</span>
    <h2 class="h2 mb-3">Care that feels like a pause</h2>
    <p>For over ten years we have helped Karachi look and feel its best. Every visit starts with a short consultation, so the treatment fits you.</p>
    <ul class="ticks p-0 my-4"><li>Trained, certified specialists</li><li>Hygienic, single-use tools</li><li>Premium skincare and hair products</li></ul>
    <a class="btn btn-rose" href="about.php">About Us</a></div>
</div></div></section>

<section class="sec"><div class="container">
  <div class="sec-head"><span class="eyebrow">Our Services</span><h2 class="h2">Signature Beauty Treatments</h2><a class="more" href="services.php">View All Services</a></div>
  <div class="row g-4">
  <?php foreach ($services as $i=>$s): ?><div class="col-sm-6 col-lg-3" data-aos="fade-up" data-aos-delay="<?= $i*80 ?>">
    <a class="card-s zoom d-block" href="service-details.php?id=<?= (int)$s['id'] ?>"><div class="pic"><?= img($s['image']?:'service'.($i+1).'.jpg',$s['name']) ?></div>
    <div class="body"><h4><?= e($s['name']) ?></h4><p class="small mb-2"><?= e($s['description']) ?></p>
    <span class="price">From Rs <?= number_format($s['price']) ?></span><br><span class="more">View Details</span></div></a></div><?php endforeach; ?>
  </div></div></section>

<section class="promo"><div class="container" data-aos="zoom-in"><span class="eyebrow">Special Treatment</span>
  <h2>Bridal Glow Package</h2><p>Skin prep, hair and makeup for the big day. Book before 31 December and get 15% off.</p>
  <a class="btn btn-rose" href="book.php">Book Now</a></div></section>

<section class="sec">
  <div class="container">
    <div class="row align-items-center g-5">
    <div class="col-lg-5" data-aos="fade-right">
    <div class="why-img-wrap" style="height:520px;border-radius:16px;overflow:hidden;border:4px solid var(--rose);box-shadow:0 0 0 6px var(--blush),0 20px 50px rgba(197,139,145,.3)"><?= img('treatment-room.jpg','Treatment room') ?></div>
  </div>
  <div class="col-lg-7" data-aos="fade-left"><span class="eyebrow">Why Choose Us</span><h2 class="h2 mb-4">Details that make the difference</h2>
    <?php foreach ([['E','Expert specialists','Every stylist is trained and certified in their area.'],['H','Hygiene first','Sanitised stations and single-use tools for every client.'],['P','Premium products','We use skin- and hair-safe professional brands.']] as $f): ?>
    <div class="feat">
      <div class="ico"><?= $f[0] ?>
    </div>
    <div><h4 class="mb-1"><?= $f[1] ?></h4><p class="mb-0"><?= $f[2] ?></p></div>
  </div><?php endforeach; ?>
    <div class="row mt-4"><?php foreach ([[12,'Years'],[5000,'Clients'],[18,'Specialists'],[40,'Treatments']] as $s): ?><div class="col-6 col-md-3 stat"><b data-n="<?= $s[0] ?>">0</b><?= $s[1] ?></div><?php endforeach; ?></div>
  </div></div></div></section>

<section class="sec cream"><div class="container"><div class="sec-head"><span class="eyebrow">Our Specialists</span><h2 class="h2">Meet the team</h2></div>
  <div class="row g-4 team"><?php foreach ($team as $i=>$t): ?><div class="col-sm-6 col-lg-4" data-aos="fade-up" data-aos-delay="<?= $i*80 ?>">
    <a class="card-s zoom d-block" href="<?= $t[3] ? 'team-details.php?id='.(int)$t[3] : 'team.php' ?>"><div class="pic"><?= img($t[2]?:'team'.($i+1).'.jpg',$t[0]) ?></div>
    <div class="body"><h4><?= e($t[0]) ?></h4><span class="small"><?= e($t[1]) ?></span></div></a></div><?php endforeach; ?></div></div></section>

<section class="sec"><div class="container"><div class="sec-head"><span class="eyebrow">Pricing &amp; Packages</span><h2 class="h2">Choose your package</h2></div>
  <div class="row g-4 align-items-center"><?php foreach ($plans as $i=>$p): ?><div class="col-md-4" data-aos="fade-up">
    <div class="plan <?= $p[3]?'feat-p':'' ?>"><h3><?= e($p[0]) ?></h3><div class="amt">Rs <?= number_format($p[1]) ?></div>
    <ul><?php foreach ($p[2] as $li): ?><li><?= e($li) ?></li><?php endforeach; ?></ul><a class="btn btn-rose" href="book.php">Book Now</a></div></div><?php endforeach; ?></div></div></section>

<section class="sec light"><div class="container"><div class="sec-head"><span class="eyebrow">Salon Experience</span><h2 class="h2">Take a look inside</h2></div>
  <div class="video" data-aos="zoom-in">
    <video src="<?= BASE_URL ?>/assets/video/salon1.mp4?v=3" autoplay muted loop playsinline controls preload="auto"></video>
  </div></div></section>

<section class="sec"><div class="container"><div class="sec-head"><span class="eyebrow">Gallery</span><h2 class="h2">Our work</h2></div>
  <div class="gal"><?php for($i=1;$i<=6;$i++) echo img("g$i.jpg","Gallery $i"); ?></div></div></section>

<section class="sec cream"><div class="container"><div class="sec-head"><span class="eyebrow">Testimonials</span><h2 class="h2">Kind words from clients</h2></div>
  <div class="swiper t-swiper"><div class="swiper-wrapper"><?php foreach ($reviews as $i=>$r): ?><div class="swiper-slide" style="height:auto"><div class="t-card">
    <div class="stars mb-2"><?= str_repeat('★', $r[2] ?? 5) ?></div><p><?= e($r[1]) ?></p><div class="d-flex align-items-center gap-3 mt-3"><div class="av"><?= img('t'.(($i%3)+1).'.jpg',$r[0]) ?></div><b style="color:var(--ink)"><?= e($r[0]) ?></b></div></div></div><?php endforeach; ?></div>
  <div class="swiper-pagination"></div></div></div></section>

<section class="sec book" id="appointment"><div class="container"><div class="row justify-content-center"><div class="col-lg-9"><div class="book-box">
  <div class="text-center mb-4"><span class="eyebrow">Appointment</span><h2 class="h2">Book your visit</h2></div>
  <form method="get" action="book.php" class="row g-3">
    <div class="col-md-6"><select class="form-select" name="service" required><option value="">Select service</option><?php foreach ($all as $s): ?><option value="<?= $s['id'] ?>"><?= e($s['cat'].' - '.$s['name']) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-6"><input class="form-control" type="date" name="date" min="<?= date('Y-m-d') ?>"></div>
    <div class="col-12 text-center"><button class="btn btn-rose">Continue to Booking</button>
    <p class="small mt-3 mb-0">You will choose your stylist and time on the next step.</p></div>
  </form></div></div></div></div></section>

<section class="sec"><div class="container"><div class="sec-head"><span class="eyebrow">Latest Blog</span><h2 class="h2">Beauty &amp; wellness notes</h2></div>
  <div class="row g-4"><?php foreach ($blog as $i=>$b): ?><div class="col-md-4" data-aos="fade-up"><a href="blog-details.php?id=<?= (int)$b[3] ?>" class="card-s zoom d-block"><div class="pic"><?= img($b[4]?:'b'.($i+1).'.jpg',$b[2]) ?></div>
    <div class="body"><span class="meta"><?= e($b[0]) ?> &middot; <?= e($b[1]) ?></span><h4 class="mt-2"><?= e($b[2]) ?></h4><span class="more">Read More</span></div></a></div><?php endforeach; ?></div></div></section>
<?php require 'includes/footer.php'; ?>
