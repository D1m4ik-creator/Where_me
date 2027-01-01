const navigationIcons = {
  lock: '<rect x="5" y="10" width="14" height="11" rx="3"/><path d="M8 10V7a4 4 0 0 1 8 0v3m-4 5v2"/>',
  shield: '<path d="M12 3 4 6v6c0 5 4 8 8 10 4-2 8-5 8-10V6z"/><path d="m8 12 3 3 5-6"/>',
  arrow: '<path d="M4 12h16m-6-6 6 6-6 6"/>',
  pin: '<path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="2.8"/>',
  home: '<path d="M3 10.5 12 3l9 7.5v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>',
  map: '<path d="m3 5 6-2 6 2 6-2v16l-6 2-6-2-6 2zM9 3v16m6-14v16"/>',
  profile: '<circle cx="12" cy="8" r="3.5"/><path d="M4 20v-1a8 8 0 0 1 16 0v1"/>',
  admin: '<circle cx="9" cy="8" r="3"/><path d="M2 20v-1a7 7 0 0 1 14 0v1M17 5a3 3 0 0 1 0 6m2 3a5 5 0 0 1 3 5v1"/>',
  logout: '<path d="M10 4H4v16h6m-1-8h12m-5-5 5 5-5 5"/>',
};
function navIcon(name) {
  return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${navigationIcons[name]}</svg>`;
}
function navItem(page, label) {
  const active = state.page === page;
  return `<button class="nav-item ${active ? 'nav-active' : ''}" data-page="${page}" ${active ? 'aria-current="page"' : ''}>
    <span class="nav-icon">${navIcon(page)}</span><span>${label}</span>
  </button>`;
}

function renderShell() {
  app.innerHTML = `
    <div class="app-shell">
      <aside class="sidebar">
        <a class="brand-lockup" href="#" data-page="home"><span class="brand-mark">г</span><span>Где мы</span></a>
        <div class="sidebar-label">РАБОЧЕЕ ПРОСТРАНСТВО</div>
        <nav class="main-nav" aria-label="Основная навигация">
          ${navItem('home', 'Главная')}
          ${navItem('map', 'Карта')}
          ${navItem('profile', 'Мой профиль')}
          ${state.user.role === 'admin' ? navItem('admin', 'Пользователи') : ''}
        </nav>
        <div class="sidebar-bottom">
          <div class="privacy-note"><span class="privacy-icon">${navIcon("shield")}</span><div><strong>Ваши данные под защитой</strong><small>На карте виден только примерный район.</small></div></div>
          <div class="sidebar-user">${avatar(state.user)}<span class="user-label"><strong>${escapeHtml(state.user.first_name || state.user.username)}</strong><small>${state.user.role === 'admin' ? 'Администратор' : 'Участник команды'}</small></span><button class="icon-button logout-button" title="Выйти" aria-label="Выйти">${navIcon('logout')}</button></div>
        </div>
      </aside>
      <main class="main-content">
        <header class="topbar"><div class="breadcrumb">Команда <span>/</span> <strong>${({ home: 'Главная', map: 'Карта команды', profile: 'Мой профиль', admin: 'Пользователи' })[state.page]}</strong></div><div class="topbar-meta"><button type="button" class="profile-link" data-page="profile" aria-label="Открыть мой профиль">
          ${avatar(state.user, 'avatar-small')}<span>${escapeHtml(state.user.first_name || state.user.username)}</span>
        </button><button class="icon-button mobile-logout logout-button" type="button" title="Выйти" aria-label="Выйти">${navIcon('logout')}</button></div></header>
        <section class="page-content" id="page-content"></section>
      </main>
    </div>`;
  app.querySelectorAll('[data-page]').forEach((button) => button.addEventListener('click', (event) => {
    event.preventDefault();
    state.page = event.currentTarget.dataset.page;
    render();
  }));
  app.querySelectorAll('.logout-button').forEach(button => button.addEventListener('click', async () => {
    try {
      await api('/api/auth/logout', { method: 'POST', body: '{}' });
      state.user = null;
      state.page = 'home';
      render();
    } catch (error) {
      notify(error.message, 'error');
    }
  }));
}

function renderHome() {
  const location = [state.user.city, state.user.country].filter(Boolean).join(', ');
  app.querySelector('#page-content').innerHTML = `
    <section class="welcome-banner">
      <div class="welcome-copy">
        <p class="hero-greeting">Рады видеть вас, ${escapeHtml(state.user.first_name || state.user.username)}.</p>
        <h1>Мир ближе,<br><span>чем кажется.</span></h1>
        <p>Посмотрите, в каких городах живут коллеги и кто из команды рядом с вами.</p>
        <button class="button button-primary hero-action" data-page="map">Открыть карту ${navIcon('arrow')}</button>
      </div>
      <div class="welcome-atlas" aria-hidden="true">
        <img src="/assets/atlas-terrain.svg" alt="" decoding="async" fetchpriority="high">
      </div>
    </section>
    <section class="home-meta">
      <div class="section-heading"><h2>Ваше пространство</h2></div>
      <div class="home-cards">
        <article class="feature-card">
          <div class="feature-icon icon-map">${navIcon('map')}</div>
          <div><h3>Карта команды</h3><p>Найдите коллег по городам и странам.</p></div>
          <button class="text-link" data-page="map" aria-label="Перейти на карту">${navIcon('arrow')}</button>
        </article>
        <article class="feature-card">
          <div class="feature-icon icon-profile">${navIcon('pin')}</div>
          <div><h3>Мой профиль</h3><p>${location ? escapeHtml(location) : 'Добавьте город и страну, чтобы появиться на карте.'}</p></div>
          <button class="text-link" data-page="profile" aria-label="Открыть профиль">${navIcon('arrow')}</button>
        </article>
        <article class="feature-card feature-card-dark">
          <div class="feature-icon icon-privacy">${navIcon('shield')}</div>
          <div><h3>Приватность</h3><p>Коллегам виден только примерный район. Точный адрес скрыт.</p></div>
        </article>
      </div>
    </section>`;
  app.querySelectorAll('#page-content [data-page]').forEach((button) => button.addEventListener('click', () => {
    state.page = button.dataset.page;
    render();
  }));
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
