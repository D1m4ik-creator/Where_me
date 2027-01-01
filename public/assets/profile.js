function renderProfile() {
  const user = state.user;
  app.querySelector('#page-content').innerHTML = `
    <div class="page-heading"><div><span class="eyebrow">ЛИЧНАЯ ИНФОРМАЦИЯ</span><h1>Мой профиль</h1><p>Расскажите о себе, чтобы коллегам было проще вас найти.</p></div></div>
    <div class="profile-layout">
      <section class="panel profile-panel"><div class="panel-heading"><div><h2>Основная информация</h2><p>Для участия на карте укажите город и страну.</p></div><span class="panel-icon">${navIcon('profile')}</span></div>
        <form id="profile-form" class="form-grid">
          <div class="photo-row">${avatar(user, 'avatar-large')}<div><strong>Фотография профиля</strong><small>JPEG, PNG или WebP · до 3 МБ</small><label class="button button-outline button-compact" for="photo-input">Загрузить фото</label><input id="photo-input" type="file" accept="image/jpeg,image/png,image/webp" class="visually-hidden"></div></div>
          <div class="field-pair"><label><span class="field-label">Имя <em>*</em></span><input class="text-input" name="first_name" maxlength="100" required value="${escapeHtml(user.first_name || '')}"></label>
          <label><span class="field-label">Фамилия <em>*</em></span><input class="text-input" name="last_name" maxlength="100" required value="${escapeHtml(user.last_name || '')}"></label></div>
          <div class="field-pair"><label><span class="field-label">Страна</span><input class="text-input" name="country" maxlength="120" placeholder="Например, Россия" value="${escapeHtml(user.country || '')}"></label>
          <label><span class="field-label">Город</span><input class="text-input" name="city" maxlength="120" placeholder="Например, Казань" value="${escapeHtml(user.city || '')}"></label></div>
          <label><span class="field-label">Улица <span class="optional-label">необязательно</span></span><input class="text-input" name="street" maxlength="160" placeholder="Только если хотите уточнить район" value="${escapeHtml(user.street || '')}"></label>
          <div class="privacy-inline">${navIcon('shield')}<p>Команда увидит имя, фото, город, страну и примерную точку на карте. Улица останется скрытой. Чтобы убрать точку, очистите город и сохраните профиль.</p></div>
          <div class="form-actions"><span class="required-note"><em>*</em> Обязательные поля</span><button class="button button-primary" type="submit">Сохранить изменения <span>→</span></button></div>
        </form>
      </section>
      <aside class="profile-aside">
        <section class="panel account-panel"><div class="panel-heading"><div><h2>Учётная запись</h2><p>Данные для входа в сервис.</p></div></div><div class="account-row"><span>Логин</span><strong>${escapeHtml(user.username)}</strong></div><div class="account-row"><span>Статус</span><strong class="status-text"><i></i> ${user.role === 'admin' ? 'Администратор' : 'Участник'}</strong></div></section>
        <section class="panel password-panel"><div class="panel-heading"><div><h2>Смена пароля</h2><p>Используйте не менее 7 символов.</p></div><span class="panel-icon">${navIcon('lock')}</span></div>
          <form id="password-form" class="stack-form"><label><span class="field-label">Старый пароль</span>${passwordField('current-password', 'current_password', 'current-password')}</label><label><span class="field-label">Новый пароль</span>${passwordField('new-password', 'new_password', 'new-password', true, 7)}</label><button class="button button-outline" type="submit">Обновить пароль</button></form>
        </section>
        <section class="panel two-factor-panel">
          <div class="panel-heading"><div><h2>Двухфакторная защита</h2><p>Вход с дополнительным кодом Authenticator.</p></div><span class="panel-icon">${navIcon('shield')}</span></div>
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
