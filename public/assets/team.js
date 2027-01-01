function teamText(value) {
  return String(value || '').trim().toLowerCase().replaceAll('ё', 'е').replace(/\s+/g, ' ');
}

function memberName(user) {
  return [user.first_name, user.last_name].filter(Boolean).join(' ') || 'Участник команды';
}

function memberPlace(user) {
  return [user.city, user.country].filter(Boolean).join(', ');
}

function quantity(n, one, few, many) {
  const end = n % 10;
  if (n % 100 >= 11 && n % 100 <= 14) return `${n} ${many}`;
  return `${n} ${end === 1 ? one : end >= 2 && end <= 4 ? few : many}`;
}

function teamSummary(users) {
  const cities = new Set(users.filter(u => u.city).map(u => teamText(memberPlace(u))));
  const countries = new Set(users.map(u => teamText(u.country)).filter(Boolean));
  return [
    quantity(users.length, 'участник', 'участника', 'участников'),
    quantity(cities.size, 'город', 'города', 'городов'),
    quantity(countries.size, 'страна', 'страны', 'стран'),
  ].join('   ·   ');
}

function openTeamMap(ids) {
  state.page = 'map';
  render(ids ? new Set(ids) : null);
}

async function renderHome() {
  const content = app.querySelector('#page-content');
  content.innerHTML = '<div class="team-message" role="status">Загружаем команду…</div>';
  try {
    const { users } = await api('/api/map/users');
    if (!content.isConnected) return;
    if (!users.length) {
      content.innerHTML = `<section class="panel workspace-sheet">
        <header class="workspace-head">
          <div><h1>География команды</h1><p>На карте пока никого нет</p></div>
          <button class="button" data-profile>${navIcon('pin')}Добавить город</button>
        </header>
        <p class="team-message">Укажите город и страну в профиле, чтобы коллеги могли вас найти.</p>
      </section>`;
    } else {
      renderDirectory(content, users);
    }
    content.querySelector('[data-profile]').onclick = () => { state.page = 'profile'; render(); };
  } catch (error) {
    if (!content.isConnected) return;
    content.innerHTML = `<div class="panel team-message" role="alert">
      <h2>Не удалось загрузить команду</h2><p>${escapeHtml(error.message)}</p>
      <button class="button button-outline">Повторить</button></div>`;
    content.querySelector('button').onclick = () => render();
  }
}

function renderDirectory(content, users) {
  const me = users.find(user => user.id === state.user.id);
  const filters = state.directory ??= { query: '', origin: '', sort: 'name' };
  content.innerHTML = `
    <article class="panel workspace-sheet">
      <header class="workspace-head">
        <div><h1>География команды</h1><p>${teamSummary(users)}</p></div>
        <button class="button" data-results-map>${navIcon('map')}<span>Открыть карту</span></button>
      </header>
      <div class="team-layout">
        <section class="directory">
          <div class="directory-tools">
            <label class="team-search">${navIcon('search')}
              <input type="search" class="text-input" placeholder="Имя, город или страна" aria-label="Поиск по имени, городу или стране" value="${escapeHtml(filters.query)}">
            </label>
            <select class="text-input" aria-label="Сортировка участников">
              <option value="name">По имени</option><option value="city">По городу</option>
            </select>
          </div>
          <div class="directory-status" role="status"></div>
          <div class="directory-list"></div>
        </section>
        <aside class="team-aside">
          <section class="my-place">
            <h2>${me ? escapeHtml(memberPlace(me)) : 'Где вы сейчас?'}</h2>
            <p>${me ? 'Ваше место на карте команды' : 'Добавьте город в профиль, чтобы коллеги могли найти вас на карте.'}</p>
            <button class="button button-outline" data-profile>${navIcon('pin')} ${me ? 'Изменить город' : 'Добавить город'}</button>
          </section>
          <details class="nearby" ${window.innerWidth > 700 ? 'open' : ''}>
            <summary>Кто ближе ${navIcon('arrow')}</summary>
            <label for="origin">Откуда считать расстояние</label>
            <select class="text-input" id="origin"></select>
            <div class="nearby-list" aria-live="polite"></div>
            <p class="distance-note"></p>
          </details>
        </aside>
      </div>
    </article>`;
  const search = content.querySelector('input[type="search"]');
  const sort = content.querySelector('.directory-tools select');
  const list = content.querySelector('.directory-list');
  const mapButton = content.querySelector('[data-results-map]');
  sort.value = filters.sort;

  function updateList() {
    filters.query = search.value;
    filters.sort = sort.value;
    const words = teamText(filters.query).split(/[\s,]+/).filter(Boolean);
    const matches = users.filter(user => {
      const text = teamText(memberName(user) + ' ' + memberPlace(user));
      return words.every(word => text.includes(word));
    });
    const sortKey = filters.sort === 'city' ? memberPlace : memberName;
    matches.sort((a, b) => sortKey(a).localeCompare(sortKey(b), 'ru'));
    content.querySelector('.directory-status').textContent = words.length
      ? `Найдено: ${matches.length} из ${users.length}` : 'Участники на карте';
    mapButton.disabled = !matches.length;
    mapButton.querySelector('span').textContent = words.length ? `На карте (${matches.length})` : 'Открыть карту';
    mapButton.onclick = () => openTeamMap(words.length ? matches.map(u => u.id) : null);
    list.innerHTML = matches.map(user => `
      <button class="member-row" data-member="${user.id}" aria-label="Показать на карте: ${escapeHtml(memberName(user) + ', ' + memberPlace(user))}">
        ${avatar(user)}
        <strong>${escapeHtml(memberName(user))}${user.id === me?.id ? ' <small>Вы</small>' : ''}</strong>
        <span class="member-place">${navIcon('pin')}${escapeHtml(memberPlace(user))}</span>
        <span class="member-action">На карте ${navIcon('arrow')}</span>
      </button>`).join('');
    if (!matches.length) {
      list.innerHTML = `<div class="team-message"><h2>Никого не нашли</h2>
        <button class="link-button">Очистить поиск</button></div>`;
      list.querySelector('button').onclick = () => { search.value = ''; updateList(); search.focus(); };
    }
  }

  search.oninput = updateList;
  sort.onchange = updateList;
  content.addEventListener('click', event => {
    const row = event.target.closest('[data-member]');
    if (row) openTeamMap([Number(row.dataset.member)]);
  });
  updateList();
  renderNearby(content, users, me, filters);
}

// Haversine distance between the same rounded points that appear on the map.
function distanceKm(from, to) {
  const rad = Math.PI / 180;
  const deltaLat = (to.latitude - from.latitude) * rad;
  const deltaLon = (to.longitude - from.longitude) * rad;
  const a = Math.sin(deltaLat / 2) ** 2 + Math.cos(from.latitude * rad)
    * Math.cos(to.latitude * rad) * Math.sin(deltaLon / 2) ** 2;
  const earthRadiusKm = 6371;
  return Math.round(2 * earthRadiusKm * Math.asin(Math.sqrt(Math.min(1, a))));
}

function renderNearby(content, users, me, filters) {
  const select = content.querySelector('#origin');
  const list = content.querySelector('.nearby-list');
  const cities = new Map();
  for (const user of users) {
    const key = teamText(memberPlace(user));
    if (!cities.has(key)) cities.set(key, []);
    cities.get(key).push(user);
  }
  select.add(new Option('Выберите город', ''));
  for (const key of [...cities.keys()].sort((a, b) => a.localeCompare(b, 'ru'))) {
    const group = cities.get(key);
    select.add(new Option(memberPlace(group[0]) + (group.includes(me) ? ' (вы)' : ''), key));
  }
  select.value = cities.has(filters.origin) ? filters.origin : teamText(me && memberPlace(me));
  function updateNearby() {
    filters.origin = select.value;
    const group = cities.get(select.value);
    if (!group) {
      list.innerHTML = '<p>Выберите один из городов команды, чтобы найти ближайших коллег.</p>';
      return;
    }
    const origins = group.includes(me) ? [me] : group;
    content.querySelector('.distance-note').textContent = group.includes(me)
      ? 'Примерное расстояние по прямой от вашей точки на карте.'
      : 'По прямой от ближайшей точки команды в выбранном городе.';
    const nearest = users.filter(user => user !== me)
      .map(user => ({ user, km: Math.min(...origins.map(point => distanceKm(point, user))) }))
      .sort((a, b) => a.km - b.km).slice(0, 4);
    list.innerHTML = nearest.map(({ user, km }) => `
      <button class="neighbor" data-member="${user.id}">
        <span><strong>${escapeHtml(memberName(user))}</strong><small>${escapeHtml(user.city)}</small></span>
        <span>${km === 0 ? 'Рядом' : `≈ ${km.toLocaleString('ru')} км`}</span>
      </button>`).join('') || '<p>На карте пока только вы.</p>';
  }
  select.onchange = updateNearby;
  updateNearby();
}
