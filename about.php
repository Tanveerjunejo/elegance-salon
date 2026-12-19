<?php $pageTitle='About Us'; require 'includes/header.php'; require 'includes/data.php'; require 'includes/banner.php';
$salonName = get_setting($pdo, 'salon_name', SITE_NAME);
$salonAddr = get_setting($pdo, 'salon_address', 'Shop 12, DHA, Karachi');
$salonPhone = get_setting($pdo, 'salon_phone', '+92 3058418880');
$salonEmail = get_setting($pdo, 'salon_email', 'elegancesalon.official@gmail.com');
?>
<section class="sec">
  <div class="container">
    <div class="row align-items-center g-5">
      <div class="col-lg-6">
        <div class="about-imgs">
          <div class="main"><?= img('about-story.png','Client consultation at Elegance Salon') ?></div>
          <div class="sub"><?= img('about2.jpg','Spa detail') ?></div>
        </div>
      </div>
      <div class="col-lg-6">
        <span class="eyebrow">Our Story &amp; History</span>
        <h2 class="h2 mb-3">Over ten years of thoughtful care</h2>
        <p><?= e($salonName) ?> began as a boutique hair studio and grew into a full-service beauty, skincare, nail, and wellness sanctuary. Every appointment starts with a calm, unhurried consultation so your treatment fits your hair, skin, and schedule.</p>
        <ul class="ticks p-0 my-4">
          <li>Trained, certified hair, skin, bridal &amp; spa specialists</li>
          <li>Strict hygiene with sanitised stations and single-use tools</li>
          <li>Dermatologist-tested professional skincare &amp; hair brands</li>
        </ul>
        <a class="btn btn-rose" href="book.php">Book Appointment</a>
      </div>
    </div>

    <div class="row g-4 mt-5">
      <div class="col-md-4">
        <div class="info-card">
          <span class="eyebrow">Our Mission</span>
          <h4>Calm, Personalized Beauty</h4>
          <p class="mb-0">To deliver consistent, hygienic, and personalized salon and spa care where every guest feels listened to and unhurried.</p>
        </div>
      </div>
      <div class="col-md-4">
        <div class="info-card">
          <span class="eyebrow">Our Vision</span>
          <h4>Trusted Wellness Standard</h4>
          <p class="mb-0">To set a modern benchmark for salon hospitality through continuous specialist training, transparent pricing, and effortless digital booking.</p>
        </div>
      </div>
      <div class="col-md-4">
        <div class="info-card">
          <span class="eyebrow">Visit Us</span>
          <h4><?= e($salonName) ?></h4>
          <p class="small mb-1"><strong>Address:</strong> <?= e($salonAddr) ?></p>
          <p class="small mb-1"><strong>Phone:</strong> <?= e($salonPhone) ?></p>
          <p class="small mb-1"><strong>Email:</strong> <?= e($salonEmail) ?></p>
          <p class="small mb-0"><strong>Hours:</strong> Mon–Sat, 10am – 10pm</p>
        </div>
      </div>
    </div>
  </div>
</section>
<?php require 'includes/footer.php'; ?>
