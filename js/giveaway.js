(function () {
  'use strict';
  var form = document.getElementById('giveaway-form');
  var submit = document.getElementById('giveaway-submit');
  var status = document.getElementById('giveaway-status');
  var message = document.getElementById('form-message');
  var oils = Array.from(form.querySelectorAll('input[name="oils"]'));
  var count = document.getElementById('oil-count');
  var success = document.getElementById('giveaway-success');
  var opened = Date.now();
  var active = false;
  var busy = false;
  var api = '/api/giveaway.php';
  var counter = 104468544;
  var metrics = false;

  function goal(name) {
    if (metrics && typeof window.ym === 'function') window.ym(counter, 'reachGoal', name);
  }
  function enableMetrics() {
    if (metrics) return;
    metrics = true;
    window.ym = window.ym || function () { (window.ym.a = window.ym.a || []).push(arguments); };
    window.ym.l = Date.now();
    var script = document.createElement('script');
    script.async = true;
    script.src = 'https://mc.yandex.ru/metrika/tag.js';
    document.head.appendChild(script);
    window.ym(counter, 'init', {clickmap:true, trackLinks:true, accurateTrackBounce:true, webvisor:false});
  }
  var cookie = document.getElementById('giveaway-cookie');
  var consent = null;
  try { consent = localStorage.getItem('rdm-consent'); } catch (e) {}
  if (consent === 'yes') enableMetrics();
  else if (consent !== 'no') cookie.hidden = false;
  function cookieChoice(accept) {
    try { localStorage.setItem('rdm-consent', accept ? 'yes' : 'no'); } catch (e) {}
    cookie.hidden = true;
    if (accept) enableMetrics();
  }
  document.getElementById('cookie-accept').addEventListener('click', function () { cookieChoice(true); });
  document.getElementById('cookie-decline').addEventListener('click', function () { cookieChoice(false); });
  document.querySelectorAll('[data-goal]').forEach(function (link) {
    link.addEventListener('click', function () { goal(link.dataset.goal); });
  });

  function chosen() { return oils.filter(function (oil) { return oil.checked; }); }
  function validationMessage() {
    var fields = form.elements;
    if (!fields.telegram_follow.checked) return 'Подтвердите подписку на Telegram-канал — поставьте галочку в первом шаге.';
    if (!fields.instagram_follow.checked) return 'Подтвердите подписку на Instagram — поставьте галочку в первом шаге.';
    if (chosen().length !== 2) return 'Выберите два масла в разделе PERSONAL DUET.';
    if (!fields.telegram.value.trim()) return 'Укажите ваш ник в Telegram.';
    if (!fields.email.value.trim() || !fields.email.validity.valid) return 'Укажите корректный адрес электронной почты.';
    if (!fields.rules.checked) return 'Отметьте согласие с правилами розыгрыша.';
    if (!fields.personal.checked) return 'Отметьте согласие на обработку персональных данных.';
    return '';
  }
  function update() {
    var selected = chosen().length;
    oils.forEach(function (oil) { oil.disabled = selected >= 2 && !oil.checked; });
    count.textContent = 'Выбрано ' + selected + ' из 2';
    submit.disabled = !active || busy;
  }
  function setState(data) {
    active = data.state === 'open';
    if (data.preview) status.textContent = 'Тестовая версия · заявки не участвуют в розыгрыше.';
    else if (active) status.textContent = '';
    else if (data.state === 'upcoming') status.textContent = 'Регистрация откроется 12 декабря.';
    else if (data.state === 'closed') status.textContent = 'Регистрация завершена. Итоги — 14 декабря в Telegram и Instagram*.';
    else status.textContent = 'Не удалось проверить регистрацию. Обновите страницу.';
    update();
  }
  function showError(text) { message.textContent = text; message.hidden = false; }
  function loadState() {
    fetch(api, {cache:'no-store'}).then(function (r) { return r.json(); })
      .then(setState).catch(function () { setState({state:'error'}); });
  }
  form.addEventListener('input', update);
  form.addEventListener('change', update);
  form.addEventListener('submit', function (event) {
    event.preventDefault();
    message.hidden = true;
    if (!active || busy) return;
    var invalid = validationMessage();
    if (invalid) { showError(invalid); return; }
    if (!form.reportValidity()) return;
    var fields = form.elements;
    var data = {
      name: fields.name.value.trim(),
      telegram: fields.telegram.value.trim(),
      instagram: fields.instagram.value.trim(),
      email: fields.email.value.trim(),
      phone: fields.phone.value.trim(),
      oils: chosen().map(function (oil) { return oil.value; }),
      telegram_follow: fields.telegram_follow.checked,
      instagram_follow: fields.instagram_follow.checked,
      rules: fields.rules.checked,
      personal: fields.personal.checked,
      marketing: fields.marketing.checked,
      website: fields.website.value,
      ms: Date.now() - opened
    };
    var search = new URLSearchParams(location.search);
    data.source = {};
    ['utm_source','utm_medium','utm_campaign','utm_content'].forEach(function (key) {
      data.source[key] = (search.get(key) || '').slice(0,120);
    });
    busy = true;
    submit.textContent = 'ОТПРАВЛЯЕМ…';
    update();
    fetch(api, {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(data)})
      .then(function (r) { return r.json(); })
      .then(function (response) {
        if (!response.ok) {
          if (response.state) setState(response);
          showError(response.error || 'Не удалось отправить заявку. Попробуйте ещё раз.');
          return;
        }
        if (response.state === 'registered') goal('giveaway_submit');
        if (response.state === 'duplicate') success.querySelector('h2').textContent = 'Вы уже участвуете!';
        form.reset();
        form.hidden = true;
        success.hidden = false;
        success.focus({preventScroll:true});
        success.scrollIntoView({behavior:'smooth',block:'start'});
      })
      .catch(function () { showError('Связь прервалась. Попробуйте отправить заявку ещё раз.'); })
      .finally(function () {
        busy = false;
        submit.textContent = 'ПРИНЯТЬ УЧАСТИЕ';
        update();
      });
  });
  loadState();
})();
