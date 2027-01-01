const navigationIcons = {
  add: '<path d="M12 5v14M5 12h14"/>',
  list: '<path d="M8 5h13M8 12h13M8 19h13M3 5h.2M3 12h.2M3 19h.2"/>',
  search: '<circle cx="10.5" cy="10.5" r="7"/><path d="m16 16 5 5"/>',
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

function render(mapIds = null) {
  if (state.map) {
    state.map.remove();
    state.map = null;
  }
  if (state.page !== 'admin' || !state.user) state.adminFilters = null;
  if (!state.user) {
    state.directory = null;
    renderAuth('login');
    return;
  }
  if (state.page === 'admin' && state.user.role !== 'admin') state.page = 'home';
  renderShell();
  window.scrollTo(0, 0);
  if (state.page === 'home') renderHome();
  if (state.page === 'map') renderMap(mapIds);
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
