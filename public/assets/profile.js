function renderProfile() {
  const user = state.user;
  const fullName = [user.first_name, user.last_name].filter(Boolean).join(' ');
  const role = user.role === 'admin' ? 'Администратор' : 'Участник';
  app.querySelector('#page-content').innerHTML = `
    <article class="panel workspace-sheet">
      <header class="workspace-head profile-identity">
        ${avatar(user, 'avatar-large')}
        <div class="profile-name">
          <h1>${escapeHtml(fullName || user.username)}</h1>
          <p>${fullName ? `<span>@${escapeHtml(user.username)}</span>` : ''}${role}</p>
        </div>
        <div class="profile-photo">
          <label class="button" for="photo-input">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round" aria-hidden="true">
              <path d="M4 7h3l2-3h6l2 3h3a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2Z"/>
              <circle cx="12" cy="13" r="4"/>
            </svg>
            ${user.photo_url ? 'Изменить фото' : 'Загрузить фото'}
          </label>
          <input id="photo-input" type="file" accept="image/jpeg,image/png,image/webp" class="visually-hidden" aria-describedby="photo-format">
          <small id="photo-format">JPEG, PNG или WebP · до 3 МБ</small>
        </div>
      </header>
      <div class="profile-columns">
        <form id="profile-form" class="profile-details">
          <h2>${navIcon('profile')}Личные данные</h2>
          <div class="field-pair"><label><span class="field-label">Имя <em>*</em></span><input class="text-input" name="first_name" maxlength="100" required value="${escapeHtml(user.first_name || '')}"></label>
          <label><span class="field-label">Фамилия <em>*</em></span><input class="text-input" name="last_name" maxlength="100" required value="${escapeHtml(user.last_name || '')}"></label></div>
          <h2>${navIcon('pin')}Местоположение</h2>
          <p class="profile-hint">Укажите страну и город, чтобы появиться на карте команды.</p>
          <div class="field-pair"><label><span class="field-label">Страна</span><input class="text-input" name="country" maxlength="120" placeholder="Например, Россия" value="${escapeHtml(user.country || '')}"></label>
          <label><span class="field-label">Город</span><input class="text-input" name="city" maxlength="120" placeholder="Например, Казань" value="${escapeHtml(user.city || '')}"></label></div>
          <label><span class="field-label">Улица <span class="optional-label">необязательно</span></span><input class="text-input" name="street" maxlength="160" placeholder="Только если хотите уточнить район" value="${escapeHtml(user.street || '')}"></label>
          <p class="profile-visibility">${navIcon('shield')}<span>Коллеги увидят ваше имя, фото, город, страну и примерное местоположение. Улица останется скрытой. Чтобы убрать точку, очистите поле «Город» и сохраните изменения.</span></p>
          <div class="form-actions">
            <span class="required-note"><em>*</em> Обязательные поля</span>
            <button class="button button-primary" type="submit">Сохранить изменения</button>
          </div>
        </form>
        <div class="profile-security">
          <section>
            <h2>${navIcon('lock')}Смена пароля</h2>
            <form id="password-form" class="stack-form">
              <label><span class="field-label">Текущий пароль</span>${passwordField('current-password', 'current_password', 'current-password')}</label>
              <label><span class="field-label">Новый пароль <span class="optional-label">от 7 символов</span></span>${passwordField('new-password', 'new_password', 'new-password', true, 7)}</label>
              <button class="button button-outline" type="submit">Обновить пароль</button>
            </form>
          </section>
          <section class="profile-protection">
            <h2>${navIcon('shield')}Двухфакторная защита</h2>
            <div id="two-factor-controls"></div>
            ${state.twoFactorRecoveryCodes ? `<div class="two-factor-recovery-codes" role="status">
              <p><strong>Сохраните резервные коды.</strong> Каждый код можно использовать один раз. После закрытия они больше не отобразятся.</p>
              <ol>${state.twoFactorRecoveryCodes.map((code) => `<li><code>${escapeHtml(code)}</code></li>`).join('')}</ol>
              <button type="button" class="button button-outline button-compact" data-hide-recovery-codes>Скрыть коды</button>
            </div>` : ''}
          </section>
        </div>
      </div>
    </article>`;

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
