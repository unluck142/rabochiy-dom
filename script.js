/* ==========================================================================
   Рабочий Дом — обработка формы обратного звонка
   Форма отправляет заявку через FormSubmit (https://formsubmit.co) на почту
   rodnoydom1@yandex.ru. Без JavaScript форма работает как обычная HTML-форма
   и после отправки переходит на страницу thanks.html.
   ========================================================================== */
(function () {
  'use strict';

  var form = document.getElementById('callback-form');
  if (!form) return;

  var ENDPOINT = 'https://formsubmit.co/ajax/rodnoydom1@yandex.ru';

  var nameInput = document.getElementById('cf-name');
  var phoneInput = document.getElementById('cf-phone');
  var consentInput = document.getElementById('cf-consent');
  var honeyInput = form.querySelector('input[name="_honey"]');
  var submitBtn = document.getElementById('cf-submit');
  var statusEl = document.getElementById('cf-status');
  var successEl = document.getElementById('callback-success');
  var successTitle = document.getElementById('success-title');

  var nameError = document.getElementById('cf-name-error');
  var phoneError = document.getElementById('cf-phone-error');
  var consentError = document.getElementById('cf-consent-error');

  var submitting = false;

  // Включаем собственную проверку полей (без всплывающих подсказок браузера).
  // Если JavaScript отключён, работают стандартные атрибуты required.
  form.noValidate = true;

  function setError(input, errorEl, message) {
    if (message) {
      input.setAttribute('aria-invalid', 'true');
      errorEl.textContent = message;
      errorEl.hidden = false;
    } else {
      input.removeAttribute('aria-invalid');
      errorEl.hidden = true;
    }
  }

  function validateName() {
    var value = nameInput.value.trim();
    if (value.length < 2) {
      setError(nameInput, nameError, 'Напишите, как к вам обращаться.');
      return false;
    }
    setError(nameInput, nameError, '');
    return true;
  }

  function validatePhone() {
    var digits = phoneInput.value.replace(/\D/g, '');
    if (digits.length < 10) {
      setError(phoneInput, phoneError, 'Укажите номер телефона — не меньше 10 цифр.');
      return false;
    }
    if (digits.length > 15) {
      setError(phoneInput, phoneError, 'Слишком длинный номер — проверьте, пожалуйста.');
      return false;
    }
    setError(phoneInput, phoneError, '');
    return true;
  }

  function validateConsent() {
    if (!consentInput.checked) {
      setError(consentInput, consentError, 'Нужно согласие на обработку персональных данных.');
      return false;
    }
    setError(consentInput, consentError, '');
    return true;
  }

  nameInput.addEventListener('input', function () {
    if (nameInput.getAttribute('aria-invalid') === 'true') validateName();
  });
  phoneInput.addEventListener('input', function () {
    if (phoneInput.getAttribute('aria-invalid') === 'true') validatePhone();
  });
  consentInput.addEventListener('change', function () {
    if (consentInput.getAttribute('aria-invalid') === 'true') validateConsent();
  });

  function showStatus(message, isError) {
    statusEl.innerHTML = message;
    statusEl.className = 'callback__status' + (isError ? ' is-error' : '');
    statusEl.hidden = false;
  }

  function showSuccess(name) {
    var cleanName = name.replace(/\s+/g, ' ').trim().slice(0, 60);
    if (successTitle) {
      successTitle.textContent = cleanName
        ? 'Спасибо, ' + cleanName + '! Заявка отправлена.'
        : 'Спасибо! Заявка отправлена.';
    }
    form.hidden = true;
    successEl.hidden = false;
    successEl.focus({ preventScroll: true });
    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (successEl.scrollIntoView) {
      successEl.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth', block: 'center' });
    }
  }

  function showError() {
    var mailBody = 'Имя: ' + nameInput.value.trim() + '\nТелефон: ' + phoneInput.value.trim() + '\n';
    var mailto = 'mailto:rodnoydom1@yandex.ru?subject=' + encodeURIComponent('Заявка с сайта «Рабочий Дом»') + '&body=' + encodeURIComponent(mailBody);
    showStatus(
      'Не получилось отправить заявку автоматически. <a href="tel:+79645750330">Позвоните нам: +7 964 575-03-30</a> или <a href="' + mailto + '">отправьте заявку письмом</a>.',
      true
    );
  }

  form.addEventListener('submit', function (event) {
    event.preventDefault();
    if (submitting) return;

    var okName = validateName();
    var okPhone = validatePhone();
    var okConsent = validateConsent();

    if (!okName || !okPhone || !okConsent) {
      var firstInvalid = form.querySelector('[aria-invalid="true"]');
      if (firstInvalid) firstInvalid.focus();
      return;
    }

    // Скрытое поле-ловушка для спам-ботов: если оно заполнено, ничего не отправляем.
    if (honeyInput && honeyInput.value) {
      showSuccess(nameInput.value.trim());
      return;
    }

    submitting = true;
    submitBtn.disabled = true;
    submitBtn.textContent = 'Отправляем…';
    statusEl.hidden = true;

    var payload = {
      name: nameInput.value.trim(),
      phone: phoneInput.value.trim(),
      consent: 'Да',
      _subject: 'Заявка с сайта «Рабочий Дом»',
      _template: 'table',
      _captcha: 'false',
      _url: 'https://unluck142.github.io/rabochiy-dom/'
    };

    var controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
    var timeoutId = controller ? window.setTimeout(function () { controller.abort(); }, 25000) : null;

    fetch(ENDPOINT, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json'
      },
      body: JSON.stringify(payload),
      signal: controller ? controller.signal : undefined
    })
      .then(function (response) {
        return response.json().catch(function () { return {}; });
      })
      .then(function (data) {
        if (data && String(data.success) === 'true') {
          showSuccess(nameInput.value.trim());
          return;
        }
        throw new Error((data && data.message) || 'FormSubmit error');
      })
      .catch(function () {
        showError();
      })
      .then(function () {
        if (timeoutId) window.clearTimeout(timeoutId);
        submitting = false;
        submitBtn.disabled = false;
        submitBtn.textContent = 'Перезвоните мне';
      });
  });
})();
