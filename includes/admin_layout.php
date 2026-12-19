<?php
require_once __DIR__ . '/auth.php';
function a_head($title, array $roles = ['admin','receptionist','stylist']) {
  require_role($roles); global $pdo; $role = $_SESSION['user']['role']; $uid = (int)($_SESSION['user']['id'] ?? 0); $B = BASE_URL;
  $unreadNotifs = 0;
  try {
    $nq = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE is_read = 0 AND (user_id = ? OR (user_id IS NULL AND role_target = ?))');
    $nq->execute([$uid, $role]);
    $unreadNotifs = (int)$nq->fetchColumn();
  } catch (Throwable $e) {}
  $notifLabel = 'Notifications' . ($unreadNotifs > 0 ? ' <span class="badge bg-danger ms-1">'.$unreadNotifs.'</span>' : '');
  $menu = [
   ['index.php','Dashboard',['admin','receptionist']],['stylist.php','My Work',['stylist']],
   ['appointments.php','Appointments',['admin','receptionist']],['calendar.php','Calendar',['admin','receptionist','stylist']],
   ['crud.php?m=customers','Customers',['admin','receptionist']],['payments.php','Payments & Invoices',['admin','receptionist']],['sales.php','Product Sales',['admin','receptionist']],
   ['crud.php?m=services','Services',['admin']],['crud.php?m=categories','Categories',['admin']],
   ['staff.php','Staff',['admin']],['crud.php?m=schedules','Staff Schedules',['admin','receptionist']],['leaves.php','Staff Leaves & Breaks',['admin','receptionist','stylist']],['tasks.php','Staff Tasks',['admin','receptionist','stylist']],
   ['crud.php?m=inventory','Inventory',['admin']],['crud.php?m=inv_categories','Inventory Categories',['admin']],
   ['crud.php?m=suppliers','Suppliers',['admin']],['purchase.php','Purchase Orders & Usage',['admin']],
   ['crud.php?m=packages','Pricing Packages',['admin']],['crud.php?m=blog','Blog Posts',['admin']],['reports.php','Reports',['admin']],['feedback.php','Feedback',['admin']],['notifications.php',$notifLabel,['admin','receptionist','stylist']],['settings.php','Settings & Tax',['admin']],['backups.php','Logs & Backups',['admin']],['crud.php?m=users','Users',['admin']],['profile.php','My Profile',['admin','receptionist','stylist']]];
  $cur = basename($_SERVER['SCRIPT_NAME']).(isset($_GET['m'])?'?m='.$_GET['m']:'');
  echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.e($title).' | Panel</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@600&family=Poppins:wght@400;500&display=swap" rel="stylesheet">
  <link href="'.$B.'/assets/css/admin.css?v='.(@filemtime(__DIR__.'/../assets/css/admin.css') ?: 1).'" rel="stylesheet"></head><body>
  <aside class="side" id="side"><a class="brand" href="'.$B.'/index.php">Elegance<small>'.ucfirst($role).' Panel</small></a><nav>';
  foreach ($menu as $m) if (in_array($role,$m[2])) echo '<a class="'.($cur===$m[0]?'on':'').'" href="'.$B.'/admin/'.$m[0].'">'.$m[1].'</a>';
  echo '</nav></aside><main class="main"><div class="topb"><button class="btn btn-sm d-lg-none" onclick="document.getElementById(\'side\').classList.toggle(\'open\')">&#9776;</button>
  <h1>'.e($title).'</h1><div class="small"><a href="'.$B.'/admin/profile.php">'.e($_SESSION['user']['name']).'</a> &middot; <a href="'.$B.'/logout.php">Log out</a></div></div><div class="content">';
  if (!empty($_SESSION['flash'])) {
    $ft = in_array($_SESSION['flash_type'] ?? 'success', ['success','danger','warning','info'], true) ? $_SESSION['flash_type'] : 'success';
    echo '<div class="alert alert-'.$ft.'">'.e($_SESSION['flash']).'</div>';
    unset($_SESSION['flash'], $_SESSION['flash_type']);
  }
}
function a_foot(){ 
  echo '</div></main><script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script><script src="'.BASE_URL.'/assets/js/forms.js?v='.(@filemtime(__DIR__.'/../assets/js/forms.js') ?: 1).'"></script><script>
document.addEventListener("click",function(e){var s=document.getElementById("side");if(s&&s.classList.contains("open")&&!e.target.closest("#side")&&!e.target.closest(".topb button")){s.classList.remove("open");}});
document.querySelectorAll("input[name=\'phone\']").forEach(function(inp){
  inp.setAttribute("maxlength","11");
  inp.setAttribute("inputmode","numeric");
  function clean(){ var c=inp.value.replace(/\D/g,"").slice(0,11); if(inp.value!==c) inp.value=c; }
  inp.addEventListener("keydown",function(e){
    if(e.ctrlKey||e.metaKey||e.altKey) return;
    if(["Backspace","Delete","Tab","Escape","Enter","ArrowLeft","ArrowRight","ArrowUp","ArrowDown","Home","End"].indexOf(e.key)!==-1) return;
    if(!/^[0-9]$/.test(e.key)){ e.preventDefault(); return; }
    var sel=Math.abs((inp.selectionEnd||0)-(inp.selectionStart||0));
    if(inp.value.length>=11&&sel===0) e.preventDefault();
  });
  inp.addEventListener("input",clean);
  inp.addEventListener("paste",function(){ setTimeout(clean,0); });
  clean();
});
function togglePwd(btn){
  var wrap=btn.closest(".password-wrap"); if(!wrap)return;
  var input=wrap.querySelector("input"); if(!input)return;
  var eyeOpen=btn.querySelector(".eye-open"),eyeClosed=btn.querySelector(".eye-closed");
  if(input.type==="password"){
    input.type="text"; btn.setAttribute("aria-label","Hide password"); btn.setAttribute("aria-pressed","true");
    if(eyeOpen)eyeOpen.classList.add("d-none"); if(eyeClosed)eyeClosed.classList.remove("d-none");
  }else{
    input.type="password"; btn.setAttribute("aria-label","Show password"); btn.setAttribute("aria-pressed","false");
    if(eyeOpen)eyeOpen.classList.remove("d-none"); if(eyeClosed)eyeClosed.classList.add("d-none");
  }
}
</script>';
  echo '</body></html>'; 
}
function status_badge($s){ $c=['pending'=>'warning text-dark','approved'=>'primary','completed'=>'success','cancelled'=>'secondary','rejected'=>'danger','no_show'=>'dark'][$s]??'light'; return '<span class="badge bg-'.$c.'">'.e(str_replace('_',' ',$s)).'</span>'; }
