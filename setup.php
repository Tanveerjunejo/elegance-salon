<?php
require 'includes/db.php';
if ((int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn() > 0) {
    http_response_code(403);
    die('Setup is disabled because the database is already initialized.');
}
$pw = password_hash('Pass@1234', PASSWORD_DEFAULT);
$u = $pdo->prepare('INSERT INTO users (full_name,email,phone,password_hash,role) VALUES (?,?,?,?,?)');
foreach ([['Salon Admin','tanveerhussainjunejo93+admin@gmail.com','03001234501','admin'],['Reema Receptionist','tanveerhussainjunejo93+reception@gmail.com','03001234502','receptionist'],['Demo Customer','tanveerhussainjunejo93+customer@gmail.com','03001234503','customer']] as $r)
  $u->execute([$r[0],$r[1],$r[2],$pw,$r[3]]);
$staff = [
 ['Ayesha Khan','tanveerhussainjunejo93+ayesha@gmail.com','03001234511','Senior Hair Stylist',15,[1,2,3,4]],
 ['Sana Malik','tanveerhussainjunejo93+sana@gmail.com','03001234512','Skin Care Specialist',12,[5,6,7,8,11,12]],
 ['Hira Raza','tanveerhussainjunejo93+hira@gmail.com','03001234513','Bridal Makeup Artist',20,[10,3,7,8,15,16]],
 ['Mehwish Ali','tanveerhussainjunejo93+mehwish@gmail.com','03001234514','Spa Therapist',12,[9,13,14]]];
$st = $pdo->prepare('INSERT INTO staff (user_id,title,commission_pct) VALUES (?,?,?)');
$ss = $pdo->prepare('INSERT INTO staff_services VALUES (?,?)');
$sc = $pdo->prepare('INSERT INTO staff_schedules (staff_id,weekday,shift,start_time,end_time) VALUES (?,?,?,?,?)');
$bios=['12 years in cutting, colour and bridal styling.','Certified skin therapist for facials and acne care.','Known for long-lasting, natural-looking bridal makeup.','Specialist in deep-tissue and aromatherapy massage.'];
$photos=['ayesha-khan.png','sana-malik.png','hira-raza.png','mehwish-ali.jpg'];
foreach ($staff as $k=>$s) {
  $u->execute([$s[0],$s[1],$s[2],$pw,'stylist']); $uid = $pdo->lastInsertId();
  $st->execute([$uid,$s[3],$s[4]]); $sid = $pdo->lastInsertId(); $pdo->prepare('UPDATE staff SET bio=? WHERE id=?')->execute([$bios[$k],$sid]);
  $pdo->prepare('UPDATE staff SET photo=? WHERE id=?')->execute([$photos[$k],$sid]);
  foreach ($s[5] as $svc) $ss->execute([$sid,$svc]);
  for ($d=1;$d<=6;$d++) $sc->execute([$sid,$d,'Regular','10:00','19:00']);
}
echo 'Done. All demo accounts use password Pass@1234 - tanveerhussainjunejo93+admin@gmail.com, tanveerhussainjunejo93+reception@gmail.com, tanveerhussainjunejo93+ayesha@gmail.com, tanveerhussainjunejo93+customer@gmail.com. DELETE setup.php now.';
