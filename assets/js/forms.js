(function () {
  'use strict';

  var FIELD = 'input:not([type=hidden]):not([type=submit]):not([type=button]):not([type=file]):not([type=checkbox]):not([type=radio]),textarea,select';

  function messageFor(el) {
    var v = el.validity;
    if (v.customError && el.validationMessage) return el.validationMessage;
    if (v.valueMissing) return 'This field is required.';
    if (v.typeMismatch) return el.title || 'Please enter a valid value.';
    if (v.patternMismatch) return el.title || 'Please match the requested format.';
    if (v.tooShort) return 'Please enter at least ' + el.minLength + ' characters (now ' + el.value.length + ').';
    if (v.tooLong) return 'Please use at most ' + el.maxLength + ' characters.';
    if (v.rangeUnderflow) return 'Value must be at least ' + el.min + '.';
    if (v.rangeOverflow) return 'Value must be at most ' + el.max + '.';
    if (v.stepMismatch || v.badInput) return 'Please enter a valid number.';
    return el.validationMessage || 'Please check this field.';
  }

  function applyDataPattern(el) {
    var src = el.getAttribute('data-pattern');
    if (!src) return;
    var val = el.value.trim();
    if (val === '') { el.setCustomValidity(''); return; }
    var ok = true;
    try { ok = new RegExp('^(?:' + src + ')$', 'u').test(val); } catch (e) { ok = true; }
    el.setCustomValidity(ok ? '' : (el.getAttribute('data-msg') || 'Invalid value.'));
  }

  function feedbackBox(el) {
    var host = el.closest('.password-wrap') || el.closest('.input-group') || el;
    var box = host.nextElementSibling;
    if (!box || !box.classList.contains('js-fb')) {
      box = document.createElement('div');
      box.className = 'invalid-feedback js-fb';
      box.setAttribute('role', 'alert');
      host.parentNode.insertBefore(box, host.nextSibling);
    }
    return box;
  }

  function show(el) {
    var box = feedbackBox(el);
    if (el.checkValidity()) {
      el.classList.remove('is-invalid');
      if (el.value.trim() !== '') el.classList.add('is-valid'); else el.classList.remove('is-valid');
      box.textContent = '';
      box.style.display = 'none';
      return true;
    }
    el.classList.remove('is-valid');
    el.classList.add('is-invalid');
    box.textContent = messageFor(el);
    box.style.display = 'block';
    return false;
  }

  function check(el) { applyDataPattern(el); return show(el); }

  function bindField(el) {
    if (el.dataset.fvBound) return;
    el.dataset.fvBound = '1';
    el.addEventListener('blur', function () { el.dataset.touched = '1'; check(el); });
    el.addEventListener('input', function () {
      applyDataPattern(el);
      if (el.dataset.touched === '1' || el.classList.contains('is-invalid')) show(el);
    });
    el.addEventListener('change', function () { check(el); });

    el.addEventListener('invalid', function (e) { e.preventDefault(); show(el); });

    if (el.tagName === 'TEXTAREA' && el.maxLength > 0 && !el.dataset.counter) {
      el.dataset.counter = '1';
      var c = document.createElement('div');
      c.className = 'form-text text-end small js-count';
      var upd = function () { c.textContent = el.value.length + ' / ' + el.maxLength; };
      el.parentNode.insertBefore(c, el.nextSibling);
      el.addEventListener('input', upd);
      upd();
    }
  }

  function initForm(form) {
    if (form.dataset.fvInit || form.hasAttribute('data-no-validate')) return;
    form.dataset.fvInit = '1';
    form.querySelectorAll(FIELD).forEach(function (el) { bindField(el); applyDataPattern(el); });

    form.addEventListener('click', function (e) {
      var b = e.target.closest('button, input[type=submit]');
      if (b && (b.type === 'submit' || !b.getAttribute('type'))) {
        form.querySelectorAll('[data-pattern]').forEach(applyDataPattern);
      }
    }, true);

    form.addEventListener('submit', function (e) {
      form.querySelectorAll('[data-pattern]').forEach(applyDataPattern);
      var firstBad = null;
      form.querySelectorAll(FIELD).forEach(function (el) {
        if (el.disabled) return;
        if (!show(el) && !firstBad) firstBad = el;
      });
      if (firstBad) {
        e.preventDefault();
        e.stopImmediatePropagation();
        firstBad.focus({ preventScroll: true });
        firstBad.scrollIntoView({ block: 'center', behavior: 'smooth' });
      }
    }, true);
  }

  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (e.defaultPrevented || form.method.toLowerCase() !== 'post' || form.hasAttribute('data-allow-resubmit')) return;
    var btns = form.querySelectorAll('button:not([type=button]), input[type=submit]');
    setTimeout(function () {
      btns.forEach(function (b) {
        b.dataset.wasDisabled = b.disabled ? '1' : '';
        b.disabled = true;
        b.classList.add('is-busy');
      });
    }, 0);
  });

  window.addEventListener('pageshow', function () {
    document.querySelectorAll('.is-busy').forEach(function (b) {
      b.disabled = false;
      b.classList.remove('is-busy');
    });
  });

  function boot() { document.querySelectorAll('form').forEach(initForm); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
