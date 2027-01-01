function renderAdmin() {
  const adminFilters = state.adminFilters ??= { search: '', role: '' };
  const content = app.querySelector('#page-content');
  content.innerHTML = `
    <section class="panel workspace-sheet admin-panel">
      <header class="workspace-head">
        <div>
          <h1>Пользователи</h1>
          <p id="admin-count" role="status">Загружаем список…</p>
        </div>
        <button class="button" data-add-user>${navIcon('add')}Добавить пользователя</button>
      </header>
      <div class="directory-tools">
        <label class="team-search">
          ${navIcon('search')}
          <input class="text-input" id="admin-search" type="search" aria-label="Поиск по имени, логину или месту"
            placeholder="Имя, логин или место" value="${escapeHtml(adminFilters.search)}" disabled>
        </label>
        <select class="text-input" id="admin-role" aria-label="Фильтр по роли" disabled>
          <option value="">Все роли</option>
          <option value="admin">Администраторы</option>
          <option value="user">Пользователи</option>
        </select>
      </div>
      <div class="table-wrap" data-admin-table>
        <table class="user-table">
          <thead><tr>
            <th scope="col">Участник</th><th scope="col">Логин</th><th scope="col">Роль</th>
            <th scope="col">Местоположение</th><th scope="col" aria-label="Действия"></th>
          </tr></thead>
          <tbody id="admin-users"></tbody>
        </table>
      </div>
      <div class="admin-empty" data-admin-empty hidden></div>
    </section>
    <div id="modal-root"></div>`;
  const search = content.querySelector('#admin-search');
  const role = content.querySelector('#admin-role');
  role.value = adminFilters.role;
  const count = content.querySelector('#admin-count');
  const table = content.querySelector('[data-admin-table]');
  const empty = content.querySelector('[data-admin-empty]');
  content.querySelector('[data-add-user]').addEventListener('click', () => showUserModal());
  api('/api/admin/users').then(({ users }) => {
    if (state.page !== 'admin' || !count.isConnected) return;
    function updateUsers() {
      const terms = adminFilters.search.trim().toLocaleLowerCase('ru').split(/\s+/).filter(Boolean);
      const filteredUsers = users.filter((user) => {
        const searchable = [user.first_name, user.last_name, user.username, user.city, user.country, user.id].filter((value) => value != null).join(' ').toLocaleLowerCase('ru');
        return (!adminFilters.role || user.role === adminFilters.role) && terms.every((term) => searchable.includes(term));
      });
      const filtered = terms.length > 0 || Boolean(adminFilters.role);
      count.textContent = filtered ? `Найдено: ${filteredUsers.length} из ${users.length}` : `Всего участников: ${users.length}`;
      table.hidden = filteredUsers.length === 0;
      empty.hidden = filteredUsers.length > 0;
      if (!filteredUsers.length) {
        empty.innerHTML = users.length ? '<h3>Никого не нашли</h3><p>Попробуйте другое имя, логин или роль.</p><button class="button button-outline" data-reset-filters>Сбросить фильтры</button>' : '<h3>Пока нет участников</h3><p>Добавьте первого пользователя с помощью кнопки выше.</p>';
        empty.querySelector('[data-reset-filters]')?.addEventListener('click', () => {
          adminFilters.search = '';
          adminFilters.role = '';
          search.value = '';
          role.value = '';
          updateUsers();
          search.focus();
        });
      }
      content.querySelector('#admin-users').innerHTML = filteredUsers.map((user) => `
        <tr>
          <td><div class="table-person">${avatar(user, 'avatar-table')}<span><strong>${escapeHtml([user.first_name, user.last_name].filter(Boolean).join(' ') || 'Профиль не заполнен')}</strong><small>№ ${user.id}</small></span></div></td>
          <td class="username-cell">${escapeHtml(user.username)}</td>
          <td class="role-cell"><span class="role-badge ${user.role === 'admin' ? 'role-admin' : ''}"><i></i>${user.role === 'admin' ? 'Администратор' : 'Пользователь'}</span></td>
          <td class="location-cell">${escapeHtml([user.city, user.country].filter(Boolean).join(', ') || '—')}</td>
          <td class="action-cell"><div class="table-actions"><button class="icon-button" title="Изменить" aria-label="Изменить пользователя" data-edit="${user.id}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 20 4-.8L20 7l-4-4L4 15zM13 6l4 4"/></svg></button><button class="icon-button icon-danger" title="Удалить" aria-label="Удалить пользователя" data-delete="${user.id}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M9 6V3h6v3m3 0-1 15H7L6 6M10 10v7m4-7v7"/></svg></button></div></td>
        </tr>`).join('');
      content.querySelectorAll('[data-edit]').forEach((button) => button.addEventListener('click', () => showUserModal(users.find((u) => u.id === Number(button.dataset.edit)))));
      content.querySelectorAll('[data-delete]').forEach((button) => button.addEventListener('click', () => deleteUser(users.find((u) => u.id === Number(button.dataset.delete)))));
    }
    search.disabled = false;
    role.disabled = false;
    search.addEventListener('input', () => {
      adminFilters.search = search.value;
      updateUsers();
    });
    role.addEventListener('change', () => {
      adminFilters.role = role.value;
      updateUsers();
    });
    updateUsers();
  }).catch((error) => {
    if (state.page !== 'admin' || !count.isConnected) return;
    count.textContent = 'Список недоступен';
    table.hidden = true;
    empty.hidden = false;
    empty.innerHTML = `<h3>Не удалось загрузить участников</h3><p>${escapeHtml(error.message)}</p><button class="button button-outline" data-retry-users>Повторить</button>`;
    empty.querySelector('[data-retry-users]').addEventListener('click', () => renderAdmin());
  });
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
  const trigger = document.activeElement;
  const dialog = root.querySelector('.user-modal');
  function closeModal() {
    root.innerHTML = '';
    if (trigger?.isConnected) trigger.focus();
  }
  root.querySelector('.modal-close').addEventListener('click', closeModal);
  root.querySelector('.modal-cancel').addEventListener('click', closeModal);
  root.querySelector('.modal-backdrop').addEventListener('click', (event) => {
    if (event.target === event.currentTarget) closeModal();
  });
  dialog.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      if (CSS.supports('selector(select:open)') && dialog.querySelector('select:open')) return;
      closeModal();
    }
    if (event.key !== 'Tab') return;
    const items = dialog.querySelectorAll('button:not(:disabled), input:not(:disabled), select:not(:disabled)');
    const first = items[0], last = items[items.length - 1];
    if (event.shiftKey && document.activeElement === first) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault();
      first.focus();
    }
  });
  dialog.querySelector('input[name="username"]').focus();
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
