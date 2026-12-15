/* ==========================================================================
   Рабочий Дом — обработка формы обратного звонка
   1) Заявка уходит на submit.php: он проверяет блок-лист, сохраняет сведения
      об отправителе (IP, география, устройство) и отправляет письмо на почту
      (и, если настроено, в ВКонтакте).
   2) Если PHP-обработчик недоступен (например, сайт открыт с GitHub Pages)
      или не смог отправить письмо — заявка уходит через FormSubmit на ту же почту.
   3) Если и это не удалось — показываем телефон и готовое письмо.
   Без JavaScript форма работает как обычная HTML-форма (submit.php + thanks.html).
   ========================================================================== */
(function () {
  'use strict';

  var form = document.getElementById('callback-form');
  if (!form) return;

  var PAGE_START = Date.now();
  var FORM_ENDPOINT = 'submit.php';
  var FALLBACK_ENDPOINT = 'https://formsubmit.co/ajax/kachkaryov2011@yandex.ru';
  var FALLBACK_EMAIL = 'kachkaryov2011@yandex.ru';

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

  /**
   * ID посетителя: случайный номер в localStorage и cookie этого браузера.
   * Нужен только для защиты от спама (по нему можно заблокировать отправителя).
   */
  function getVid() {
    var v = '';
    try {
      v = window.localStorage.getItem('rd_vid') || '';
    } catch (e) {}
    if (!/^[a-f0-9]{16}$/.test(v)) {
      var m = document.cookie.match(/(?:^|;\s*)rd_vid=([a-f0-9]{16})/);
      v = m ? m[1] : '';
    }
    if (!/^[a-f0-9]{16}$/.test(v)) {
      var arr = new Uint8Array(8);
      if (window.crypto && window.crypto.getRandomValues) {
        window.crypto.getRandomValues(arr);
      } else {
        for (var i = 0; i < 8; i++) arr[i] = Math.floor(Math.random() * 256);
      }
      v = '';
      for (var j = 0; j < 8; j++) v += ('0' + arr[j].toString(16)).slice(-2);
    }
    try {
      window.localStorage.setItem('rd_vid', v);
    } catch (e) {}
    try {
      document.cookie = 'rd_vid=' + v + '; max-age=31536000; path=/; SameSite=Lax';
    } catch (e) {}
    return v;
  }

  /**
   * Сведения о браузере для проверки заявок (экран, часовой пояс, язык, время заполнения).
   */
  function getClientInfo() {
    try {
      return {
        screen: (window.screen && screen.width ? screen.width : 0) + 'x' + (window.screen && screen.height ? screen.height : 0),
        viewport: window.innerWidth + 'x' + window.innerHeight,
        tz: (window.Intl && Intl.DateTimeFormat) ? (Intl.DateTimeFormat().resolvedOptions().timeZone || '') : '',
        lang: navigator.language || '',
        platform: navigator.platform || '',
        touch: (navigator.maxTouchPoints || 0) > 0,
        elapsed: Math.round((Date.now() - PAGE_START) / 100) / 10,
        webdriver: navigator.webdriver === true
      };
    } catch (e) {
      return {};
    }
  }

  function currentPageUrl() {
    return window.location.origin + window.location.pathname;
  }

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
    var mailto = 'mailto:' + FALLBACK_EMAIL + '?subject=' + encodeURIComponent('Заявка с сайта «Рабочий Дом»') + '&body=' + encodeURIComponent(mailBody);
    showStatus(
      'Не получилось отправить заявку автоматически. <a href="tel:+79645750330">Позвоните нам: +7 964 575-03-30</a> или <a href="' + mailto + '">отправьте заявку письмом</a>.',
      true
    );
  }

  function sendTo(url, payload, timeoutMs) {
    return new Promise(function (resolve, reject) {
      var controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
      var timer = window.setTimeout(function () {
        if (controller) controller.abort();
        reject(new Error('timeout'));
      }, timeoutMs);

      fetch(url, {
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
          window.clearTimeout(timer);
          resolve(String(data && data.success) === 'true');
        })
        .catch(function (err) {
          window.clearTimeout(timer);
          reject(err);
        });
    });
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

    var name = nameInput.value.trim();
    var phone = phoneInput.value.trim();
    var pageUrl = currentPageUrl();

    // Заявка на submit.php: с ID посетителя и сведениями о браузере (для проверки и блокировки).
    var serverPayload = {
      name: name,
      phone: phone,
      consent: 'Да',
      vid: getVid(),
      client: getClientInfo(),
      _honey: honeyInput ? honeyInput.value : '',
      _url: pageUrl
    };

    // Запасной путь (FormSubmit): только необходимые поля.
    var mailPayload = {
      name: name,
      phone: phone,
      consent: 'Да',
      _subject: 'Заявка с сайта «Рабочий Дом»',
      _template: 'table',
      _captcha: 'false',
      _url: 'https://xn----btbhbvqepdsvn0mqa.xn--p1ai/'
    };

    // Порядок: submit.php (почта с хостинга / ВК) → FormSubmit (почта) → телефон и письмо
    sendTo(FORM_ENDPOINT, serverPayload, 15000)
      .catch(function () { return false; })
      .then(function (sent) {
        if (sent) return true;
        return sendTo(FALLBACK_ENDPOINT, mailPayload, 25000).catch(function () { return false; });
      })
      .then(function (sent) {
        if (sent) {
          showSuccess(name);
        } else {
          showError();
        }
      })
      .catch(function () {
        showError();
      })
      .then(function () {
        submitting = false;
        submitBtn.disabled = false;
        submitBtn.textContent = 'Перезвоните мне';
      });
  });
})();
