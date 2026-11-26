const app = document.querySelector('#app');
const toast = document.querySelector('#toast');
const state = { user: null, page: 'home', map: null, users: [], twoFactorRecoveryCodes: null };

app.addEventListener('click', (event) => {
  const button = event.target.closest('button[data-toggle-password]');
  if (!button || !app.contains(button)) return;
  const input = document.getElementById(button.dataset.togglePassword);
  if (!(input instanceof HTMLInputElement)) return;

  const visible = input.type === 'password';
  input.type = visible ? 'text' : 'password';
  const label = visible ? 'Скрыть пароль' : 'Показать пароль';
  button.setAttribute('aria-label', label);
  button.setAttribute('aria-pressed', String(visible));
  button.title = label;
  button.innerHTML = passwordToggleIcon(visible);
});

function currentCsrfToken() {
  return document.querySelector('meta[name="csrf-token"]').content;
}

function escapeHtml(value = '') {
  return String(value).replace(/[&<>"']/g, (char) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
  })[char]);
}

function passwordToggleIcon(visible) {
  return visible
    ? '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3l18 18M10.6 10.6a2 2 0 002.8 2.8"/><path d="M9.9 5.2A10.7 10.7 0 0112 5c5.2 0 8.5 4.4 9.5 6-.4.7-1.4 2-2.8 3.3M6.2 6.2C4.2 7.5 3 9.4 2.5 11c1 1.6 4.3 6 9.5 6 1.1 0 2.1-.2 3-.6"/></svg>'
    : '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2.5 12S5.8 6 12 6s9.5 6 9.5 6-3.3 6-9.5 6-9.5-6-9.5-6z"/><circle cx="12" cy="12" r="2.5"/></svg>';
}

function passwordField(id, name, autocomplete, required = true, minLength = null) {
  const requiredAttribute = required ? ' required' : '';
  const minLengthAttribute = minLength === null ? '' : ` minlength="${minLength}"`;
  return `<span class="password-field"><input class="text-input" id="${id}" name="${name}" type="password" autocomplete="${autocomplete}"${requiredAttribute}${minLengthAttribute}><button class="password-toggle" type="button" data-toggle-password="${id}" aria-label="Показать пароль" aria-pressed="false" title="Показать пароль">${passwordToggleIcon(false)}</button></span>`;
}

function initials(user) {
  return `${user.first_name?.[0] || ''}${user.last_name?.[0] || ''}`.toUpperCase() || 'Г';
}

function avatar(user, extraClass = '') {
  return user.photo_url
    ? `<img class="avatar ${extraClass}" src="${escapeHtml(user.photo_url)}" alt="">`
    : `<span class="avatar avatar-fallback ${extraClass}">${escapeHtml(initials(user))}</span>`;
}

function notify(message, type = 'success') {
  toast.textContent = message;
  toast.className = `toast toast-${type} toast-visible`;
  window.clearTimeout(notify.timeout);
  notify.timeout = window.setTimeout(() => { toast.className = 'toast'; }, 3600);
}

async function api(url, options = {}) {
  const headers = new Headers(options.headers || {});
  headers.set('X-CSRF-Token', currentCsrfToken());
  if (!(options.body instanceof FormData) && options.body !== undefined) {
    headers.set('Content-Type', 'application/json');
  }
  const response = await fetch(url, { ...options, headers, credentials: 'same-origin' });
  const data = await response.json().catch(() => ({}));
  if (data.csrf_token) {
    document.querySelector('meta[name="csrf-token"]').content = data.csrf_token;
  }
  if (!response.ok) {
    if (response.status === 401 && state.user) {
      state.user = null;
      render();
    }
    throw new Error(data.error || 'Не удалось выполнить запрос.');
  }
  return data;
}

function renderAuth(mode = 'login') {
  const register = mode === 'register';
  app.innerHTML = `
    <main class="auth-shell">
      <section class="auth-intro">
        <div class="auth-blinds" aria-hidden="true"></div>
        <div class="brand-lockup"><span class="brand-mark">г</span><span>Где мы</span></div>
        <div class="auth-pitch">
          <span class="eyebrow">ЛЮДИ · МЕСТА · СВЯЗЬ</span>
          <h1>Одна команда.<br><span>Весь мир.</span></h1>
          <p>Узнайте, где находятся ваши коллеги, и почувствуйте, насколько мы рядом.</p>
        </div>
        <div class="auth-footnote">Карта доступна только участникам сообщества.</div>
      </section>
      <section class="auth-panel">
        <form class="auth-form" id="auth-form" data-mode="${register ? 'register' : 'login'}">
          <span class="eyebrow">${register ? 'ПРИСОЕДИНИТЬСЯ' : 'С ВОЗВРАЩЕНИЕМ'}</span>
          <h2>${register ? 'Создать аккаунт' : 'Войти в аккаунт'}</h2>
          <p class="form-lead">${register ? 'Это займёт всего минуту.' : 'Введите данные своей учётной записи.'}</p>
          <label class="field-label" for="auth-username">Логин</label>
          <input class="text-input" id="auth-username" name="username" autocomplete="username" maxlength="80" required>
          <label class="field-label" for="auth-password">Пароль</label>
          ${passwordField('auth-password', 'password', register ? 'new-password' : 'current-password')}
          ${register ? `<span class="password-hint" id="password-hint"><span class="hint-check">✓</span> Не менее 7 символов</span>
            <label class="field-label" for="auth-confirm">Подтвердите пароль</label>
            ${passwordField('auth-confirm', 'password_confirmation', 'new-password')}
            <span class="password-hint" id="confirm-hint"></span>` : ''}
          <button class="button button-primary button-wide" id="auth-submit" type="submit">${register ? 'Создать аккаунт' : 'Войти'} <span aria-hidden="true">→</span></button>
          <p class="auth-switch">${register ? 'Уже есть аккаунт?' : 'Впервые здесь?'}
            <button type="button" class="link-button" data-auth-mode="${register ? 'login' : 'register'}">${register ? 'Войти' : 'Создать аккаунт'}</button>
          </p>
        </form>
      </section>
    </main>`;

  const intro = app.querySelector('.auth-intro');
  intro.addEventListener('pointermove', (event) => {
    const bounds = intro.getBoundingClientRect();
    const x = Math.max(0, Math.min(100, ((event.clientX - bounds.left) / bounds.width) * 100));
    const y = Math.max(0, Math.min(100, ((event.clientY - bounds.top) / bounds.height) * 100));
    intro.style.setProperty('--auth-spot-x', `${x}%`);
    intro.style.setProperty('--auth-spot-y', `${y}%`);
  });
  intro.addEventListener('pointerleave', () => {
    intro.style.setProperty('--auth-spot-x', '50%');
    intro.style.setProperty('--auth-spot-y', '50%');
  });

  app.querySelector('[data-auth-mode]')?.addEventListener('click', (event) => renderAuth(event.currentTarget.dataset.authMode));
  const form = app.querySelector('#auth-form');
  const password = form.elements.password;
  const confirmation = form.elements.password_confirmation;
  const refreshHints = () => {
    if (!register) return;
    const lengthOk = [...password.value].length >= 7;
    const matchOk = confirmation.value.length > 0 && confirmation.value === password.value;
    app.querySelector('#password-hint').classList.toggle('hint-ok', lengthOk);
    app.querySelector('#confirm-hint').textContent = confirmation.value
      ? (matchOk ? 'Пароли совпадают' : 'Пароли не совпадают')
      : '';
    app.querySelector('#confirm-hint').classList.toggle('hint-ok', matchOk);
    app.querySelector('#confirm-hint').classList.toggle('hint-error', confirmation.value.length > 0 && !matchOk);
    app.querySelector('#auth-submit').disabled = !lengthOk || !matchOk || !form.elements.username.value.trim();
  };
  if (register) {
    [password, confirmation, form.elements.username].forEach((input) => input.addEventListener('input', refreshHints));
    refreshHints();
  }
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = form.querySelector('button[type="submit"]');
    button.disabled = true;
    try {
      const body = Object.fromEntries(new FormData(form).entries());
      const result = await api(`/api/auth/${register ? 'register' : 'login'}`, {
        method: 'POST', body: JSON.stringify(body),
      });
      if (register) {
        state.user = null;
        state.page = 'home';
        renderAuth('login');
        notify(result.message);
        return;
      }
      if (result.two_factor_required) {
        renderTwoFactorChallenge();
        return;
      }
      state.user = { ...result.user, two_factor_enabled: result.two_factor_enabled };
      state.page = 'home';
      render();
      if (result.message) notify(result.message);
    } catch (error) {
      notify(error.message, 'error');
    } finally {
      if (document.body.contains(button) && (!register || [...password.value].length >= 7 && password.value === confirmation.value)) {
        button.disabled = false;
      }
    }
  });
}

function renderTwoFactorChallenge() {
  const panel = app.querySelector('.auth-panel');
  panel.innerHTML = `
    <form class="auth-form" id="two-factor-login-form">
      <span class="eyebrow">ДОПОЛНИТЕЛЬНАЯ ЗАЩИТА</span>
      <h2>Подтвердите вход</h2>
      <p class="form-lead">Введите код из приложения Authenticator или один из резервных кодов.</p>
      <label class="field-label" for="two-factor-login-code">Код подтверждения</label>
      <input class="text-input" id="two-factor-login-code" name="code" autocomplete="one-time-code" autocapitalize="characters" maxlength="19" required>
      <button class="button button-primary button-wide" type="submit">Подтвердить вход <span aria-hidden="true">→</span></button>
      <p class="auth-switch"><button type="button" class="link-button" data-two-factor-cancel>Вернуться ко входу</button></p>
    </form>`;

  const form = panel.querySelector('#two-factor-login-form');
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = form.querySelector('button[type="submit"]');
    button.disabled = true;
    try {
      const result = await api('/api/auth/2fa/verify', {
        method: 'POST',
        body: JSON.stringify({ code: form.elements.code.value }),
      });
      state.user = { ...result.user, two_factor_enabled: true };
      state.page = 'home';
      render();
    } catch (error) {
      notify(error.message, 'error');
    } finally {
      if (document.body.contains(button)) button.disabled = false;
    }
  });
  panel.querySelector('[data-two-factor-cancel]').addEventListener('click', async (event) => {
    const button = event.currentTarget;
    button.disabled = true;
    try {
      await api('/api/auth/2fa/cancel', { method: 'POST', body: '{}' });
      renderAuth('login');
    } catch (error) {
      notify(error.message, 'error');
      button.disabled = false;
    }
  });
  form.elements.code.focus();
}

function navItem(page, icon, label) {
  return `<button class="nav-item ${state.page === page ? 'nav-active' : ''}" data-page="${page}">
    <span class="nav-icon">${icon}</span><span>${label}</span>${state.page === page ? '<span class="nav-indicator"></span>' : ''}
  </button>`;
}

function renderShell() {
  app.innerHTML = `
    <div class="app-shell">
      <aside class="sidebar">
        <a class="brand-lockup" href="#" data-page="home"><span class="brand-mark">г</span><span>Где мы</span></a>
        <div class="sidebar-label">РАБОЧЕЕ ПРОСТРАНСТВО</div>
        <nav class="main-nav" aria-label="Основная навигация">
          ${navItem('home', '⌂', 'Главная')}
          ${navItem('map', '◎', 'Карта')}
          ${navItem('profile', '◉', 'Мой профиль')}
          ${state.user.role === 'admin' ? navItem('admin', '▤', 'Пользователи') : ''}
        </nav>
        <div class="sidebar-bottom">
          <div class="privacy-note"><span class="privacy-icon">⌑</span><div><strong>Ваши данные под защитой</strong><small>На карте виден только примерный район.</small></div></div>
          <div class="sidebar-user">${avatar(state.user)}<span class="user-label"><strong>${escapeHtml(state.user.first_name || state.user.username)}</strong><small>${state.user.role === 'admin' ? 'Администратор' : 'Участник команды'}</small></span><button class="icon-button logout-button" title="Выйти" aria-label="Выйти">↗</button></div>
        </div>
      </aside>
      <main class="main-content">
        <header class="topbar"><div class="breadcrumb">Команда <span>/</span> <strong>${({ home: 'Главная', map: 'Карта команды', profile: 'Мой профиль', admin: 'Пользователи' })[state.page]}</strong></div><div class="topbar-meta"><span class="online-dot"></span> Пространство команды <span class="topbar-divider"></span>${avatar(state.user, 'avatar-small')}</div></header>
        <section class="page-content" id="page-content"></section>
      </main>
    </div>`;
  app.querySelectorAll('[data-page]').forEach((button) => button.addEventListener('click', (event) => {
    event.preventDefault();
    state.page = event.currentTarget.dataset.page;
    render();
  }));
  app.querySelector('.logout-button').addEventListener('click', async () => {
    try {
      const result = await api('/api/auth/logout', { method: 'POST', body: '{}' });
      document.querySelector('meta[name="csrf-token"]').content = result.csrf_token;
      state.user = null;
      state.page = 'home';
      render();
    } catch (error) {
      notify(error.message, 'error');
    }
  });
}

function renderHome() {
  const complete = state.user.first_name && state.user.last_name;
  app.querySelector('#page-content').innerHTML = `
    <section class="welcome-banner">
      <div class="welcome-copy"><span class="eyebrow">СООБЩЕСТВО НА ОДНОЙ КАРТЕ</span>
        <h1>Видим друг друга.<br><span>Чувствуем команду.</span></h1>
        <p>Откройте карту, чтобы увидеть коллег рядом и далеко. Нас объединяет больше, чем расстояние.</p>
        <button class="button button-light" data-page="map">Открыть карту <span aria-hidden="true">→</span></button>
      </div>
      <div class="welcome-art" aria-hidden="true"><div class="orbit orbit-one"></div><div class="orbit orbit-two"></div><div class="orbit orbit-three"></div><span class="art-point point-one"></span><span class="art-point point-two"></span><span class="art-point point-three"></span><span class="art-point point-four"></span><span class="art-center">г</span></div>
      <div class="banner-index">01 <span>/</span> 03</div>
    </section>
    <section class="home-meta">
      <div class="section-heading"><div><span class="eyebrow">ВАШЕ ПРОСТРАНСТВО</span><h2>Начните знакомство</h2></div><span class="live-pill"><i></i> Сообщество активно</span></div>
      <div class="home-cards">
        <article class="feature-card"><div class="feature-icon icon-map">◎</div><div class="card-number">01</div><h3>Карта команды</h3><p>Исследуйте, как далеко и близко мы друг от друга.</p><button class="text-link" data-page="map">Перейти на карту <span>→</span></button></article>
        <article class="feature-card"><div class="feature-icon icon-profile">◉</div><div class="card-number">02</div><h3>Ваш профиль</h3><p>${complete ? 'Ваш профиль готов. Вы всегда можете его обновить.' : 'Добавьте имя и город, чтобы присоединиться к карте.'}</p><button class="text-link" data-page="profile">${complete ? 'Открыть профиль' : 'Заполнить профиль'} <span>→</span></button></article>
        <article class="feature-card feature-card-dark"><div class="feature-icon icon-privacy">⌑</div><div class="card-number">03</div><h3>Приватность</h3><p>На карте показываем только примерное местоположение. Точный адрес никому не виден.</p><span class="card-caption">ВАШЕ МЕСТО — ВАШ ВЫБОР</span></article>
      </div>
      <footer class="page-footer"><span>Где мы <span class="footer-dot">·</span> Сообщество команды</span><span>Близко, даже если далеко</span></footer>
    </section>`;
  app.querySelectorAll('#page-content [data-page]').forEach((button) => button.addEventListener('click', () => {
    state.page = button.dataset.page;
    render();
  }));
}

async function renderMap() {
  const content = app.querySelector('#page-content');
  content.innerHTML = `<div class="page-heading"><div><span class="eyebrow">ГЕОГРАФИЯ КОМАНДЫ</span><h1>Карта команды</h1><p>Каждая точка — коллега. Приблизительное положение помогает сохранить приватность.</p></div><span class="map-privacy"><span>⌑</span> Точные адреса скрыты</span></div><div class="map-toolbar"><span class="map-count" id="map-count">Загружаем участников…</span><span class="map-legend"><i></i> Участник команды</span></div><div class="map-frame"><div id="team-map" aria-label="Карта участников команды"></div></div>`;
  try {
    const result = await api('/api/map/users');
    if (state.page !== 'map') return;
    state.users = result.users;
    content.querySelector('#map-count').textContent = `${result.users.length} ${result.users.length === 1 ? 'участник' : 'участников'} на карте`;
    if (!window.maplibregl) throw new Error('Библиотека карты не загрузилась. Обновите страницу.');
    if (!result.users.length) {
      content.querySelector('#team-map').innerHTML = '<div class="map-empty"><span>◎</span><strong>Пока ни одной точки</strong><p>Добавьте страну и город в профиле, чтобы появиться на карте.</p><button class="button button-primary" data-map-profile>Открыть профиль →</button></div>';
      content.querySelector('[data-map-profile]').addEventListener('click', () => { state.page = 'profile'; render(); });
      return;
    }
    const features = result.users.map((user) => {
      const latitude = Number(user.latitude);
      const longitude = Number(user.longitude);
      if (!Number.isFinite(latitude) || latitude < -90 || latitude > 90
        || !Number.isFinite(longitude) || longitude < -180 || longitude > 180) {
        return null;
      }
      return {
        type: 'Feature',
        properties: {
          first_name: user.first_name || '',
          last_name: user.last_name || '',
          photo_url: user.photo_url || '',
        },
        geometry: { type: 'Point', coordinates: [longitude, latitude] },
      };
    }).filter(Boolean);
    if (!features.length) throw new Error('Не удалось показать участников: координаты некорректны.');

    content.querySelector('#map-count').textContent = `${features.length} ${features.length === 1 ? 'участник' : 'участников'} на карте`;
    const map = new maplibregl.Map({
      container: 'team-map',
      style: 'https://tiles.openfreemap.org/styles/positron',
      center: [12, 25],
      zoom: 2,
      attributionControl: false,
    });
    state.map = map;
    map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'bottom-right');
    map.addControl(new maplibregl.AttributionControl({ compact: true }), 'bottom-left');

    let mapErrorNotified = false;
    map.on('error', (event) => {
      if (event.error && !mapErrorNotified && state.map === map) {
        mapErrorNotified = true;
        notify('Не удалось загрузить карту. Проверьте подключение к OpenFreeMap.', 'error');
      }
    });

    map.on('load', () => {
      if (state.map !== map || state.page !== 'map') return;

      map.addSource('team-users', {
        type: 'geojson',
        data: { type: 'FeatureCollection', features },
        cluster: true,
        clusterRadius: 54,
        clusterMaxZoom: 14,
      });
      map.addLayer({
        id: 'team-clusters',
        type: 'circle',
        source: 'team-users',
        filter: ['has', 'point_count'],
        paint: {
          'circle-color': '#17685e',
          'circle-radius': ['step', ['get', 'point_count'], 17, 10, 20, 50, 24, 100, 28],
          'circle-stroke-color': '#fffaf0',
          'circle-stroke-width': 3,
        },
      });
      map.addLayer({
        id: 'team-cluster-count',
        type: 'symbol',
        source: 'team-users',
        filter: ['has', 'point_count'],
        layout: {
          'text-field': ['get', 'point_count_abbreviated'],
          'text-font': ['Noto Sans Regular'],
          'text-size': 12,
        },
        paint: { 'text-color': '#fffaf0' },
      });
      map.addLayer({
        id: 'team-points-halo',
        type: 'circle',
        source: 'team-users',
        filter: ['!', ['has', 'point_count']],
        paint: {
          'circle-color': '#17685e',
          'circle-opacity': 0.18,
          'circle-radius': 14,
        },
      });
      map.addLayer({
        id: 'team-points',
        type: 'circle',
        source: 'team-users',
        filter: ['!', ['has', 'point_count']],
        paint: {
          'circle-color': '#17685e',
          'circle-radius': 8,
          'circle-stroke-color': '#fffaf0',
          'circle-stroke-width': 3,
        },
      });

      [
        ['background', 'background-color', '#f3eedf'],
        ['park', 'fill-color', '#dce8cf'],
        ['water', 'fill-color', '#d2e3dd'],
        ['landuse_residential', 'fill-color', '#eee9dc'],
        ['landcover_wood', 'fill-color', '#cbdcc3'],
      ].forEach(([layer, property, color]) => {
        if (map.getLayer(layer)) map.setPaintProperty(layer, property, color);
      });

      ['team-clusters', 'team-points'].forEach((layer) => {
        map.on('mouseenter', layer, () => { map.getCanvas().style.cursor = 'pointer'; });
        map.on('mouseleave', layer, () => { map.getCanvas().style.cursor = ''; });
      });
      map.on('click', 'team-clusters', (event) => {
        const feature = map.queryRenderedFeatures(event.point, { layers: ['team-clusters'] })[0];
        if (!feature) return;
        const source = map.getSource('team-users');
        source.getClusterExpansionZoom(Number(feature.properties.cluster_id))
          .then((zoom) => {
            if (state.map === map && state.page === 'map') {
              map.easeTo({ center: feature.geometry.coordinates, zoom });
            }
          })
          .catch(() => {
            if (state.map === map && state.page === 'map') {
              notify('Не удалось увеличить кластер участников.', 'error');
            }
          });
      });
      map.on('click', 'team-points', (event) => {
        const feature = event.features?.[0];
        if (!feature) return;
        const user = feature.properties;
        const popupContent = document.createElement('div');
        popupContent.className = 'map-popup';
        const fallback = document.createElement('span');
        fallback.className = 'map-popup-avatar map-popup-fallback';
        fallback.textContent = initials(user);
        const identity = document.createElement('div');
        const name = document.createElement('strong');
        name.textContent = `${user.first_name} ${user.last_name}`.trim();
        const role = document.createElement('small');
        role.textContent = 'Участник команды';
        identity.append(name, role);
        if (user.photo_url) {
          const image = document.createElement('img');
          image.className = 'map-popup-avatar';
          image.src = user.photo_url;
          image.alt = '';
          image.addEventListener('error', () => image.replaceWith(fallback), { once: true });
          popupContent.append(image, identity);
        } else {
          popupContent.append(fallback, identity);
        }
        new maplibregl.Popup({ closeButton: false, offset: 14, className: 'team-map-popup' })
          .setLngLat(feature.geometry.coordinates)
          .setDOMContent(popupContent)
          .addTo(map);
      });

      if (features.length === 1) {
        map.jumpTo({ center: features[0].geometry.coordinates, zoom: 6 });
      } else {
        const bounds = new maplibregl.LngLatBounds();
        features.forEach((feature) => bounds.extend(feature.geometry.coordinates));
        map.fitBounds(bounds, { padding: 48, maxZoom: 5, duration: 0 });
      }
    });
  } catch (error) {
    if (state.page === 'map') notify(error.message, 'error');
  }
}

function renderProfile() {
  const user = state.user;
  app.querySelector('#page-content').innerHTML = `
    <div class="page-heading"><div><span class="eyebrow">ЛИЧНАЯ ИНФОРМАЦИЯ</span><h1>Мой профиль</h1><p>Расскажите о себе, чтобы коллегам было проще вас найти.</p></div></div>
    <div class="profile-layout">
      <section class="panel profile-panel"><div class="panel-heading"><div><h2>Основная информация</h2><p>Эти данные появятся в вашей карточке на карте.</p></div><span class="panel-step">01</span></div>
        <form id="profile-form" class="form-grid">
          <div class="photo-row">${avatar(user, 'avatar-large')}<div><strong>Фотография профиля</strong><small>JPEG, PNG или WebP · до 3 МБ</small><label class="button button-outline button-compact" for="photo-input">Загрузить фото</label><input id="photo-input" type="file" accept="image/jpeg,image/png,image/webp" hidden></div></div>
          <div class="field-pair"><label><span class="field-label">Имя <em>*</em></span><input class="text-input" name="first_name" maxlength="100" required value="${escapeHtml(user.first_name || '')}"></label>
          <label><span class="field-label">Фамилия <em>*</em></span><input class="text-input" name="last_name" maxlength="100" required value="${escapeHtml(user.last_name || '')}"></label></div>
          <div class="field-pair"><label><span class="field-label">Страна</span><input class="text-input" name="country" maxlength="120" placeholder="Например, Россия" value="${escapeHtml(user.country || '')}"></label>
          <label><span class="field-label">Город</span><input class="text-input" name="city" maxlength="120" placeholder="Например, Казань" value="${escapeHtml(user.city || '')}"></label></div>
          <label><span class="field-label">Улица <span class="optional-label">необязательно</span></span><input class="text-input" name="street" maxlength="160" placeholder="Только если хотите уточнить район" value="${escapeHtml(user.street || '')}"></label>
          <div class="privacy-inline"><span>⌑</span><p>На карте появится только приблизительное положение. Улица и адрес не видны другим участникам.</p></div>
          <div class="form-actions"><span class="required-note"><em>*</em> Обязательные поля</span><button class="button button-primary" type="submit">Сохранить изменения <span>→</span></button></div>
        </form>
      </section>
      <aside class="profile-aside">
        <section class="panel account-panel"><div class="panel-heading"><div><h2>Учётная запись</h2><p>Данные для входа в сервис.</p></div></div><div class="account-row"><span>Логин</span><strong>${escapeHtml(user.username)}</strong></div><div class="account-row"><span>Статус</span><strong class="status-text"><i></i> ${user.role === 'admin' ? 'Администратор' : 'Участник'}</strong></div></section>
        <section class="panel password-panel"><div class="panel-heading"><div><h2>Смена пароля</h2><p>Используйте не менее 7 символов.</p></div><span class="panel-step">02</span></div>
          <form id="password-form" class="stack-form"><label><span class="field-label">Старый пароль</span>${passwordField('current-password', 'current_password', 'current-password')}</label><label><span class="field-label">Новый пароль</span>${passwordField('new-password', 'new_password', 'new-password', true, 7)}</label><button class="button button-outline" type="submit">Обновить пароль</button></form>
        </section>
        <section class="panel two-factor-panel">
          <div class="panel-heading"><div><h2>Двухфакторная защита</h2><p>Вход с дополнительным кодом Authenticator.</p></div><span class="panel-step">03</span></div>
          <div id="two-factor-controls"></div>
          ${state.twoFactorRecoveryCodes ? `<div class="two-factor-recovery-codes" role="status">
            <p><strong>Сохраните резервные коды.</strong> Каждый код можно использовать один раз. После закрытия они больше не отобразятся.</p>
            <ol>${state.twoFactorRecoveryCodes.map((code) => `<li><code>${escapeHtml(code)}</code></li>`).join('')}</ol>
            <button type="button" class="button button-outline button-compact" data-hide-recovery-codes>Скрыть коды</button>
          </div>` : ''}
        </section>
      </aside>
    </div>`;

  renderTwoFactorControls();
  app.querySelector('[data-hide-recovery-codes]')?.addEventListener('click', () => {
    state.twoFactorRecoveryCodes = null;
    app.querySelector('.two-factor-recovery-codes').remove();
  });

  const profileForm = app.querySelector('#profile-form');
  profileForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const button = profileForm.querySelector('button[type="submit"]');
    button.disabled = true;
    try {
      const result = await api('/api/profile', { method: 'PUT', body: JSON.stringify(Object.fromEntries(new FormData(profileForm).entries())) });
      state.user = { ...result.user, two_factor_enabled: state.user.two_factor_enabled };
      render();
      notify(result.message);
    } catch (error) {
      notify(error.message, 'error');
    } finally {
      button.disabled = false;
    }
  });
  app.querySelector('#photo-input').addEventListener('change', async (event) => {
    if (!event.target.files?.[0]) return;
    const form = new FormData();
    form.append('photo', event.target.files[0]);
    try {
      const result = await api('/api/profile/photo', { method: 'POST', body: form });
      state.user = { ...result.user, two_factor_enabled: state.user.two_factor_enabled };
      render();
      notify(result.message);
    } catch (error) {
      notify(error.message, 'error');
      event.target.value = '';
    }
  });
  app.querySelector('#password-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    const form = event.currentTarget;
    try {
      const result = await api('/api/profile/password', { method: 'PUT', body: JSON.stringify(Object.fromEntries(new FormData(form).entries())) });
      form.reset();
      notify(result.message);
    } catch (error) {
      notify(error.message, 'error');
    }
  });
}

function renderTwoFactorControls() {
  const controls = app.querySelector('#two-factor-controls');
  if (state.user.two_factor_enabled) {
    controls.innerHTML = `
      <p class="two-factor-status"><span class="two-factor-indicator"></span>Защита включена</p>
      <p class="two-factor-copy">При входе потребуется код из приложения. Резервный код можно использовать вместо него.</p>
      <div class="two-factor-actions">
        <button type="button" class="button button-outline" data-two-factor-recovery>Новый набор резервных кодов</button>
        <button type="button" class="button button-quiet" data-two-factor-disable>Отключить 2FA</button>
      </div>
      <div class="two-factor-form-slot"></div>`;
    controls.querySelector('[data-two-factor-recovery]').addEventListener('click', () => {
      renderTwoFactorReauthentication(controls, 'recovery-codes');
    });
    controls.querySelector('[data-two-factor-disable]').addEventListener('click', () => {
      renderTwoFactorReauthentication(controls, 'disable');
    });
    return;
  }

  controls.innerHTML = `
    <p class="two-factor-copy">Подключите Authenticator, чтобы защитить вход дополнительным кодом.</p>
    <button type="button" class="button button-primary button-wide" data-two-factor-start>Подключить 2FA</button>
    <div class="two-factor-form-slot"></div>`;
  controls.querySelector('[data-two-factor-start]').addEventListener('click', () => {
    renderTwoFactorSetupStart(controls);
  });
}

function renderTwoFactorSetupStart(controls) {
  const slot = controls.querySelector('.two-factor-form-slot');
  slot.innerHTML = `
    <form class="two-factor-form" id="two-factor-start-form">
      <label><span class="field-label">Подтвердите пароль</span>${passwordField('two-factor-start-password', 'password', 'current-password')}</label>
      <div class="two-factor-actions">
        <button class="button button-outline" type="submit">Продолжить настройку</button>
        <button class="button button-quiet" type="button" data-two-factor-cancel-setup>Отмена</button>
      </div>
    </form>`;
  slot.querySelector('#two-factor-start-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    const form = event.currentTarget;
    const button = form.querySelector('button[type="submit"]');
    button.disabled = true;
    try {
      const result = await api('/api/profile/2fa/setup', {
        method: 'POST',
        body: JSON.stringify({ password: form.elements.password.value }),
      });
      renderTwoFactorSetupConfirmation(controls, result);
    } catch (error) {
      notify(error.message, 'error');
      button.disabled = false;
    }
  });
  slot.querySelector('[data-two-factor-cancel-setup]').addEventListener('click', () => {
    cancelTwoFactorSetup(controls);
  });
}

function renderTwoFactorSetupConfirmation(controls, setup) {
  const slot = controls.querySelector('.two-factor-form-slot');
  let qrMarkup = '<p class="two-factor-qr-error">QR-код недоступен. Добавьте ключ вручную в приложение.</p>';
  try {
    if (typeof qrcode !== 'function') throw new Error('QR generator is unavailable.');
    const qr = qrcode(0, 'M');
    qr.addData(setup.otpauth_uri, 'Byte');
    qr.make();
    qrMarkup = qr.createSvgTag(4, 4);
  } catch (error) {
    console.error('Could not generate the local authenticator QR code.', error);
  }

  slot.innerHTML = `
    <div class="two-factor-setup">
      <p>Отсканируйте код в Google Authenticator, Microsoft Authenticator, 2FAS или другом приложении с поддержкой TOTP.</p>
      <div class="two-factor-qr">${qrMarkup}</div>
      <p class="two-factor-secret">Если сканирование недоступно, введите ключ вручную: <code>${escapeHtml(setup.secret)}</code></p>
      <form class="two-factor-form" id="two-factor-enable-form">
        <label><span class="field-label">Код из приложения</span><input class="text-input" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></label>
        <label><span class="field-label">Подтвердите пароль</span>${passwordField('two-factor-enable-password', 'password', 'current-password')}</label>
        <div class="two-factor-actions">
          <button class="button button-primary" type="submit">Включить 2FA</button>
          <button class="button button-quiet" type="button" data-two-factor-cancel-setup>Отмена</button>
        </div>
      </form>
      <p class="two-factor-copy">Ключ истечёт через 10 минут, если настройка не будет подтверждена.</p>
    </div>`;
  slot.querySelector('#two-factor-enable-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    const form = event.currentTarget;
    const button = form.querySelector('button[type="submit"]');
    button.disabled = true;
    try {
      const result = await api('/api/profile/2fa/enable', {
        method: 'POST',
        body: JSON.stringify(Object.fromEntries(new FormData(form).entries())),
      });
      state.user.two_factor_enabled = true;
      state.twoFactorRecoveryCodes = result.recovery_codes;
      render();
      notify(result.message);
    } catch (error) {
      notify(error.message, 'error');
      button.disabled = false;
    }
  });
  slot.querySelector('[data-two-factor-cancel-setup]').addEventListener('click', () => {
    cancelTwoFactorSetup(controls);
  });
}

async function cancelTwoFactorSetup(controls) {
  try {
    await api('/api/profile/2fa/cancel-setup', { method: 'POST', body: '{}' });
    renderTwoFactorControls();
  } catch (error) {
    notify(error.message, 'error');
  }
}

function renderTwoFactorReauthentication(controls, action) {
  const slot = controls.querySelector('.two-factor-form-slot');
  const recovery = action === 'recovery-codes';
  slot.innerHTML = `
    <form class="two-factor-form" id="two-factor-reauth-form">
      <label><span class="field-label">Подтвердите пароль</span>${passwordField('two-factor-reauth-password', 'password', 'current-password')}</label>
      ${recovery ? '<label><span class="field-label">Код Authenticator или резервный код</span><input class="text-input" name="code" autocomplete="one-time-code" autocapitalize="characters" maxlength="19" required></label>' : '<p class="two-factor-copy">После отключения для входа будет достаточно логина и пароля.</p>'}
      <div class="two-factor-actions">
        <button class="button ${recovery ? 'button-primary' : 'button-quiet'}" type="submit">${recovery ? 'Создать новые коды' : 'Подтвердить отключение'}</button>
        <button class="button button-outline" type="button" data-two-factor-cancel>Отмена</button>
      </div>
    </form>`;
  slot.querySelector('#two-factor-reauth-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    const form = event.currentTarget;
    const button = form.querySelector('button[type="submit"]');
    button.disabled = true;
    try {
      const result = await api(`/api/profile/2fa/${action}`, {
        method: 'POST',
        body: JSON.stringify(Object.fromEntries(new FormData(form).entries())),
      });
      if (recovery) {
        state.twoFactorRecoveryCodes = result.recovery_codes;
      } else {
        state.user.two_factor_enabled = false;
        state.twoFactorRecoveryCodes = null;
      }
      render();
      notify(result.message);
    } catch (error) {
      notify(error.message, 'error');
      button.disabled = false;
    }
  });
  slot.querySelector('[data-two-factor-cancel]').addEventListener('click', () => {
    renderTwoFactorControls();
  });
}

function renderAdmin() {
  const content = app.querySelector('#page-content');
  content.innerHTML = `<div class="page-heading"><div><span class="eyebrow">УПРАВЛЕНИЕ ДОСТУПОМ</span><h1>Пользователи</h1><p>Управляйте участниками и ролями сообщества.</p></div><button class="button button-primary" data-add-user>＋ Добавить пользователя</button></div><section class="panel admin-panel"><div class="admin-toolbar"><div><h2>Все участники</h2><p id="admin-count">Загрузка списка…</p></div><span class="admin-label">АДМИНИСТРИРОВАНИЕ</span></div><div class="table-wrap"><table class="user-table"><thead><tr><th>ПОЛЬЗОВАТЕЛЬ</th><th>ЛОГИН</th><th>РОЛЬ</th><th>МЕСТОПОЛОЖЕНИЕ</th><th></th></tr></thead><tbody id="admin-users"></tbody></table></div></section><div id="modal-root"></div>`;
  content.querySelector('[data-add-user]').addEventListener('click', () => showUserModal());
  api('/api/admin/users').then(({ users }) => {
    if (state.page !== 'admin') return;
    content.querySelector('#admin-count').textContent = `${users.length} ${users.length === 1 ? 'аккаунт' : 'аккаунтов'}`;
    content.querySelector('#admin-users').innerHTML = users.map((user) => `
      <tr>
        <td><div class="table-person">${avatar(user, 'avatar-table')}<span><strong>${escapeHtml(`${user.first_name} ${user.last_name}`.trim() || 'Профиль не заполнен')}</strong><small>№ ${user.id}</small></span></div></td>
        <td class="username-cell">${escapeHtml(user.username)}</td>
        <td><span class="role-badge ${user.role === 'admin' ? 'role-admin' : ''}"><i></i>${user.role === 'admin' ? 'Администратор' : 'Пользователь'}</span></td>
        <td class="location-cell">${escapeHtml([user.city, user.country].filter(Boolean).join(', ') || '—')}</td>
        <td><div class="table-actions"><button class="icon-button" title="Изменить" data-edit="${user.id}">✎</button><button class="icon-button icon-danger" title="Удалить" data-delete="${user.id}">⌫</button></div></td>
      </tr>`).join('');
    content.querySelectorAll('[data-edit]').forEach((button) => button.addEventListener('click', () => showUserModal(users.find((u) => u.id === Number(button.dataset.edit)))));
    content.querySelectorAll('[data-delete]').forEach((button) => button.addEventListener('click', () => deleteUser(users.find((u) => u.id === Number(button.dataset.delete)))));
  }).catch((error) => notify(error.message, 'error'));
}

function showUserModal(user = null) {
  const root = app.querySelector('#modal-root');
  const editing = Boolean(user);
  root.innerHTML = `<div class="modal-backdrop"><section class="user-modal" role="dialog" aria-modal="true" aria-labelledby="modal-title"><button class="icon-button modal-close" aria-label="Закрыть">×</button><span class="eyebrow">${editing ? 'АККАУНТ' : 'НОВЫЙ УЧАСТНИК'}</span><h2 id="modal-title">${editing ? 'Редактировать пользователя' : 'Добавить пользователя'}</h2>
    <form id="admin-user-form" class="stack-form">
      <label><span class="field-label">Логин</span><input class="text-input" name="username" maxlength="80" required value="${escapeHtml(user?.username || '')}"></label>
      <label><span class="field-label">Имя</span><input class="text-input" name="first_name" maxlength="100" required value="${escapeHtml(user?.first_name || '')}"></label>
      <label><span class="field-label">Фамилия</span><input class="text-input" name="last_name" maxlength="100" required value="${escapeHtml(user?.last_name || '')}"></label>
      <label><span class="field-label">Новый пароль ${editing ? '<span class="optional-label">оставьте пустым, чтобы не менять</span>' : ''}</span>${passwordField('admin-password', 'password', 'new-password', !editing, 7)}</label>
      ${editing ? `<label><span class="field-label">Роль</span><select class="text-input" name="role"><option value="user" ${user.role === 'user' ? 'selected' : ''}>Пользователь</option><option value="admin" ${user.role === 'admin' ? 'selected' : ''}>Администратор</option></select></label>` : ''}
      <div class="field-pair"><label><span class="field-label">Страна</span><input class="text-input" name="country" maxlength="120" value="${escapeHtml(user?.country || '')}"></label><label><span class="field-label">Город</span><input class="text-input" name="city" maxlength="120" value="${escapeHtml(user?.city || '')}"></label></div>
      <label><span class="field-label">Улица <span class="optional-label">необязательно</span></span><input class="text-input" name="street" maxlength="160" value="${escapeHtml(user?.street || '')}"></label>
      <div class="modal-actions"><button type="button" class="button button-quiet modal-cancel">Отмена</button><button class="button button-primary" type="submit">${editing ? 'Сохранить' : 'Создать пользователя'}</button></div>
    </form></section></div>`;
  root.querySelector('.modal-close').addEventListener('click', () => { root.innerHTML = ''; });
  root.querySelector('.modal-cancel').addEventListener('click', () => { root.innerHTML = ''; });
  root.querySelector('.modal-backdrop').addEventListener('click', (event) => { if (event.target === event.currentTarget) root.innerHTML = ''; });
  root.querySelector('#admin-user-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    const form = event.currentTarget;
    const data = Object.fromEntries(new FormData(form).entries());
    const role = data.role;
    delete data.role;
    if (!data.password) delete data.password;
    try {
      await api(editing ? `/api/admin/users/${user.id}` : '/api/admin/users', {
        method: editing ? 'PATCH' : 'POST',
        body: JSON.stringify(data),
      });
      if (editing && role !== user.role) {
        const roleResult = await api(`/api/admin/users/${user.id}/role`, { method: 'PATCH', body: JSON.stringify({ role }) });
        if (Number(user.id) === Number(state.user.id) && roleResult.role === 'user') {
          state.user.role = 'user';
          state.page = 'home';
        }
      }
      root.innerHTML = '';
      if (state.page === 'admin') renderAdmin();
      else render();
      notify(editing ? 'Данные пользователя обновлены.' : 'Пользователь создан.');
    } catch (error) {
      notify(error.message, 'error');
    }
  });
}

async function deleteUser(user) {
  if (!window.confirm(`Удалить пользователя «${user.username}»? Это действие нельзя отменить.`)) return;
  try {
    const result = await api(`/api/admin/users/${user.id}`, { method: 'DELETE' });
    if (Number(user.id) === Number(state.user.id)) {
      document.querySelector('meta[name="csrf-token"]').content = result.csrf_token;
      state.user = null;
      render();
    } else {
      renderAdmin();
    }
    notify(result.message);
  } catch (error) {
    notify(error.message, 'error');
  }
}

function render() {
  if (state.map) {
    state.map.remove();
    state.map = null;
  }
  if (!state.user) {
    renderAuth('login');
    return;
  }
  if (state.page === 'admin' && state.user.role !== 'admin') state.page = 'home';
  renderShell();
  if (state.page === 'home') renderHome();
  if (state.page === 'map') renderMap();
  if (state.page === 'profile') renderProfile();
  if (state.page === 'admin') renderAdmin();
}

api('/api/me').then(({ user, two_factor_enabled }) => {
  state.user = { ...user, two_factor_enabled };
  render();
}).catch((error) => {
  if (!error.message.includes('войдите')) notify(error.message, 'error');
  renderAuth('login');
});
