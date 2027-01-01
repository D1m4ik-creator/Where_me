function renderAdmin() {
  const content = app.querySelector('#page-content');
  content.innerHTML = `<div class="page-heading"><div><span class="eyebrow">УПРАВЛЕНИЕ ДОСТУПОМ</span><h1>Пользователи</h1><p>Управляйте участниками и ролями сообщества.</p></div><button class="button button-primary" data-add-user>＋ Добавить пользователя</button></div><section class="panel admin-panel"><div class="admin-toolbar"><div><h2>Все участники</h2><p id="admin-count">Загрузка списка…</p></div><span class="admin-label">АДМИНИСТРИРОВАНИЕ</span></div><div class="table-wrap"><table class="user-table"><thead><tr><th scope="col">ПОЛЬЗОВАТЕЛЬ</th><th scope="col">ЛОГИН</th><th scope="col">РОЛЬ</th><th scope="col">МЕСТОПОЛОЖЕНИЕ</th><th scope="col"></th></tr></thead><tbody id="admin-users"></tbody></table></div></section><div id="modal-root"></div>`;
  content.querySelector('[data-add-user]').addEventListener('click', () => showUserModal());
  api('/api/admin/users').then(({ users }) => {
    if (state.page !== 'admin' || !content.isConnected) return;
    content.querySelector('#admin-count').textContent = `${users.length} ${users.length === 1 ? 'аккаунт' : 'аккаунтов'}`;
    content.querySelector('#admin-users').innerHTML = users.map((user) => `
      <tr>
        <td><div class="table-person">${avatar(user, 'avatar-table')}<span><strong>${escapeHtml(`${user.first_name} ${user.last_name}`.trim() || 'Профиль не заполнен')}</strong><small>№ ${user.id}</small></span></div></td>
        <td class="username-cell">${escapeHtml(user.username)}</td>
        <td class="role-cell"><span class="role-badge ${user.role === 'admin' ? 'role-admin' : ''}"><i></i>${user.role === 'admin' ? 'Администратор' : 'Пользователь'}</span></td>
        <td class="location-cell">${escapeHtml([user.city, user.country].filter(Boolean).join(', ') || '—')}</td>
        <td class="action-cell"><div class="table-actions"><button class="icon-button" title="Изменить" aria-label="Изменить пользователя" data-edit="${user.id}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 20 4-.8L20 7l-4-4L4 15zM13 6l4 4"/></svg></button><button class="icon-button icon-danger" title="Удалить" aria-label="Удалить пользователя" data-delete="${user.id}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M9 6V3h6v3m3 0-1 15H7L6 6M10 10v7m4-7v7"/></svg></button></div></td>
      </tr>`).join('');
    content.querySelectorAll('[data-edit]').forEach((button) => button.addEventListener('click', () => showUserModal(users.find((u) => u.id === Number(button.dataset.edit)))));
    content.querySelectorAll('[data-delete]').forEach((button) => button.addEventListener('click', () => deleteUser(users.find((u) => u.id === Number(button.dataset.delete)))));
  }).catch((error) => {
    if (content.isConnected) notify(error.message, 'error');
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
    if (event.key === 'Escape') closeModal();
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
