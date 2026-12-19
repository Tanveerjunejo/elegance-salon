const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;
AOS.init({duration:800, once:true, disable:reduce});
const hdr=document.getElementById('hdr');
addEventListener('scroll',()=>hdr.classList.toggle('stuck',scrollY>40),{passive:true});
document.getElementById('burger').onclick=()=>document.getElementById('mainNav').classList.toggle('open');
if(window.Swiper){
  new Swiper('.t-swiper',{loop:true,spaceBetween:24,autoplay:{delay:5000},pagination:{el:'.swiper-pagination',clickable:true},breakpoints:{0:{slidesPerView:1},992:{slidesPerView:2}}});
  new Swiper('.h-swiper',{loop:true,effect:'fade',fadeEffect:{crossFade:true},autoplay:{delay:6000},pagination:{el:'.h-swiper .swiper-pagination',clickable:true}});
}
if(window.gsap&&!reduce){
  gsap.from('.hero h1,.hero p,.hero .btns',{y:40,opacity:0,duration:1,stagger:.18,ease:'power3.out'});
  gsap.to('.float-a',{y:-18,duration:3,repeat:-1,yoyo:true,ease:'sine.inOut'});
  gsap.to('.float-b',{y:16,rotation:6,duration:4,repeat:-1,yoyo:true,ease:'sine.inOut'});
}

const io=new IntersectionObserver(es=>es.forEach(x=>{if(!x.isIntersecting)return;io.unobserve(x.target);
  const n=+x.target.dataset.n;let c=0;const t=setInterval(()=>{c+=Math.ceil(n/60);if(c>=n){c=n;clearInterval(t)}x.target.textContent=c.toLocaleString()},25)}),{threshold:.6});
document.querySelectorAll('[data-n]').forEach(el=>io.observe(el));

const lb=document.createElement('div');lb.className='lb';document.body.appendChild(lb);
lb.onclick=()=>lb.classList.remove('on');
document.querySelectorAll('.gal img').forEach(i=>i.onclick=()=>{lb.innerHTML='<img src="'+i.src+'">';lb.classList.add('on')});

if(!reduce && matchMedia('(hover:hover)').matches){
  document.querySelectorAll('.card-s,.plan').forEach(c=>{
    c.addEventListener('mousemove',e=>{const r=c.getBoundingClientRect(),x=(e.clientX-r.left)/r.width-.5,y=(e.clientY-r.top)/r.height-.5;c.style.transform=`perspective(800px) rotateX(${-y*6}deg) rotateY(${x*6}deg) translateY(-6px)`});
    c.addEventListener('mouseleave',()=>c.style.transform='');
  });
}

(function(){
  const el=document.getElementById('hero3d'); if(!el||!window.THREE||reduce||innerWidth<992) return;
  const W=()=>el.clientWidth,H=()=>el.clientHeight,sc=new THREE.Scene(),cam=new THREE.PerspectiveCamera(40,W()/H(),.1,100); cam.position.z=9;
  const rd=new THREE.WebGLRenderer({alpha:true,antialias:true}); rd.setPixelRatio(Math.min(devicePixelRatio,2)); rd.setSize(W(),H()); el.appendChild(rd.domElement);
  sc.add(new THREE.AmbientLight(0xffffff,.7)); const dl=new THREE.DirectionalLight(0xffffff,.9); dl.position.set(3,4,5); sc.add(dl);
  const blush=new THREE.MeshStandardMaterial({color:0xE8C8C7,roughness:.4});
  const orb=new THREE.Mesh(new THREE.SphereGeometry(.55,32,32),blush); orb.position.set(4.6,-2.4,0); sc.add(orb);
  let t=0; (function loop(){ if(document.hidden){requestAnimationFrame(loop);return} t+=.012;
    orb.position.y=-2.4+Math.sin(t*.9)*.3;
    rd.render(sc,cam); requestAnimationFrame(loop)})();
  addEventListener('resize',()=>{cam.aspect=W()/H();cam.updateProjectionMatrix();rd.setSize(W(),H())});
})();

const vm=document.createElement('div'); vm.className='vm'; vm.innerHTML='<div class="vbox"><button class="vx" aria-label="Close">&times;</button><video controls playsinline preload="none"></video><p class="vmsg"></p></div>'; document.body.appendChild(vm);
const vv=vm.querySelector('video'),vmsg=vm.querySelector('.vmsg'); const closeV=()=>{vv.pause();vv.removeAttribute('src');vv.load();vm.classList.remove('on')};
vm.querySelector('.vx').onclick=closeV; vm.onclick=e=>{if(e.target===vm)closeV()}; addEventListener('keydown',e=>{if(e.key==='Escape')closeV()});
document.querySelectorAll('[data-video]').forEach(b=>b.addEventListener('click',e=>{e.preventDefault();vmsg.textContent='';vv.src=b.dataset.video;vv.poster=b.dataset.poster||'';vm.classList.add('on');vv.onerror=()=>vmsg.textContent='Video file not found. Add it to assets/video/.';vv.play().catch(()=>{})}));

const hb=document.querySelector('.hero-bg'); if(hb&&(reduce||innerWidth<768)){hb.pause();hb.remove()}

function initPwdChecker(pwdId, pwd2Id, rulesId, matchId) {
  const pwd = document.getElementById(pwdId);
  if (!pwd) return;
  const pwd2 = document.getElementById(pwd2Id);
  const rules = document.getElementById(rulesId || 'pwdRules');
  const matchMsg = document.getElementById(matchId || 'match-msg');

  const ruleLen = rules ? rules.querySelector('#rule-len') : null;
  const ruleUpper = rules ? rules.querySelector('#rule-upper') : null;
  const ruleLower = rules ? rules.querySelector('#rule-lower') : null;
  const ruleNum = rules ? rules.querySelector('#rule-num') : null;

  function validatePwd() {
    const v = pwd.value;
    if (ruleLen) ruleLen.classList.toggle('valid', v.length >= 8);
    if (ruleUpper) ruleUpper.classList.toggle('valid', /[A-Z]/.test(v));
    if (ruleLower) ruleLower.classList.toggle('valid', /[a-z]/.test(v));
    if (ruleNum) ruleNum.classList.toggle('valid', /[0-9]/.test(v));
    checkMatch();
  }

  function checkMatch() {
    if (!pwd2 || !matchMsg) return;
    if (pwd2.value === '') {
      pwd2.setCustomValidity('');
      matchMsg.style.display = 'none';
      return;
    }
    matchMsg.style.display = 'block';
    if (pwd.value === pwd2.value) {
      pwd2.setCustomValidity('');
      matchMsg.className = 'small mb-3 text-success fw-semibold';
      matchMsg.textContent = '✓ Passwords match';
    } else {
      pwd2.setCustomValidity('Passwords do not match');
      matchMsg.className = 'small mb-3 text-danger fw-semibold';
      matchMsg.textContent = '✗ Passwords do not match';
    }
  }

  pwd.addEventListener('input', validatePwd);
  if (pwd2) pwd2.addEventListener('input', checkMatch);
}

function initPhoneInput(input) {
  if (!input || input.dataset.phoneInit) return;
  input.dataset.phoneInit = '1';
  input.setAttribute('maxlength', '11');
  input.setAttribute('inputmode', 'numeric');

  function sanitize() {
    const cleaned = input.value.replace(/\D/g, '').slice(0, 11);
    if (input.value !== cleaned) input.value = cleaned;
  }

  input.addEventListener('keydown', function(e) {
    if (e.ctrlKey || e.metaKey || e.altKey) return;
    const allowed = ['Backspace', 'Delete', 'Tab', 'Escape', 'Enter', 'ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'];
    if (allowed.includes(e.key)) return;
    if (!/^[0-9]$/.test(e.key)) {
      e.preventDefault();
      return;
    }
    const selLen = Math.abs((input.selectionEnd || 0) - (input.selectionStart || 0));
    if (input.value.length >= 11 && selLen === 0) {
      e.preventDefault();
    }
  });

  input.addEventListener('input', sanitize);
  input.addEventListener('paste', function() { setTimeout(sanitize, 0); });
  sanitize();
}

function isValidStrictEmail(v) {
  if (!v || v.length > 120) return false;
  const at = v.indexOf('@');
  if (at <= 0 || at > 64) return false;
  return /^[A-Za-z0-9]+(?:[._%+\-][A-Za-z0-9]+)*@[A-Za-z0-9](?:[A-Za-z0-9\-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9\-]*[A-Za-z0-9])?)*\.[A-Za-z]{2,}$/.test(v);
}

function emailProblem(v) {
  const dom = v.slice(v.lastIndexOf('@') + 1).toLowerCase();
  const local = v.slice(0, v.lastIndexOf('@')).toLowerCase();
  const bad = window.BLOCKED_EMAIL_DOMAINS || [];
  if (bad.some(function (d) { return dom === d || dom.endsWith('.' + d); })) {
    return 'Temporary / disposable emails are not allowed. Please use your real email.';
  }
  if (dom === 'gmail.com' || dom === 'googlemail.com') {
    if (!/^[a-z0-9]{6,30}$/.test(local.replace(/\./g, ''))) {
      return 'Real Gmail addresses have 6 to 30 letters or numbers before @gmail.com.';
    }
  }
  return '';
}

function initRegisterValidation() {
  document.querySelectorAll('input[name="phone"]').forEach(initPhoneInput);

  const form = document.getElementById('registerForm');
  if (!form) return;

  const email = document.getElementById('regEmail');
  const emailMsg = document.getElementById('email-msg');
  const phone = document.getElementById('regPhone');
  const phoneMsg = document.getElementById('phone-msg');
  const pwd = document.getElementById('regPassword');
  const pwd2 = document.getElementById('regPassword2');

  function checkEmail() {
    if (!email) return true;
    const v = email.value.trim();
    if (v === '') {
      email.setCustomValidity('');
      if (emailMsg) emailMsg.style.display = 'none';
      return false;
    }
    const fmtOk = isValidStrictEmail(v);
    const prob = fmtOk ? emailProblem(v) : '';
    const ok = fmtOk && prob === '';
    const badMsg = prob || 'Enter a valid email address (e.g. name@example.com)';
    email.setCustomValidity(ok ? '' : badMsg);
    if (emailMsg) {
      emailMsg.style.display = 'block';
      emailMsg.className = ok ? 'small mt-1 text-success fw-semibold' : 'small mt-1 text-danger fw-semibold';
      emailMsg.textContent = ok ? '✓ Valid email address' : '✗ ' + badMsg;
    }
    return ok;
  }

  function checkPhone() {
    if (!phone) return true;
    const v = phone.value.trim();
    if (v === '') {
      phone.setCustomValidity('');
      if (phoneMsg) phoneMsg.style.display = 'none';
      return false;
    }
    const ok = /^03[0-9]{9}$/.test(v);
    phone.setCustomValidity(ok ? '' : 'Phone number must be exactly 11 digits starting with 03 (e.g. 03001234567)');
    if (phoneMsg) {
      phoneMsg.style.display = 'block';
      phoneMsg.className = ok ? 'small mt-1 text-success fw-semibold' : 'small mt-1 text-danger fw-semibold';
      phoneMsg.textContent = ok
        ? '✓ Valid 11-digit mobile number'
        : `✗ Enter exactly 11 digits starting with 03 (${v.length}/11 digits)`;
    }
    return ok;
  }

  if (email) {
    email.addEventListener('input', checkEmail);
    email.addEventListener('blur', checkEmail);
  }
  if (phone) {
    phone.addEventListener('input', checkPhone);
    phone.addEventListener('blur', checkPhone);
  }

  form.addEventListener('submit', function(e) {
    const emailOk = checkEmail();
    const phoneOk = checkPhone();
    const pwdOk = !pwd || /^(?=.*[a-z])(?=.*[A-Z])(?=.*[0-9]).{8,64}$/.test(pwd.value);
    const matchOk = !pwd || !pwd2 || pwd.value === pwd2.value;
    if (pwd2) {
      pwd2.setCustomValidity(matchOk ? '' : 'Passwords do not match');
    }
    if (!emailOk || !phoneOk || !pwdOk || !matchOk || !form.checkValidity()) {
      e.preventDefault();
      form.reportValidity();
    }
  });
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', function() {
    initPwdChecker('regPassword', 'regPassword2');
    initPwdChecker('resetPassword', 'resetPassword2');
    initRegisterValidation();
  });
} else {
  initPwdChecker('regPassword', 'regPassword2');
  initPwdChecker('resetPassword', 'resetPassword2');
  initRegisterValidation();
}
