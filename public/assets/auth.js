function renderAuth(mode = 'login') {
  state.twoFactorRecoveryCodes = null;
  const register = mode === 'register';
  app.innerHTML = `
    <main class="auth-shell">
      <section class="auth-intro">
        <div class="auth-blinds" aria-hidden="true"></div>
        <svg class="auth-globe" viewBox="0 0 300 300" aria-hidden="true" focusable="false">
          <g fill="none" stroke="currentColor" stroke-width="0.7">
            <circle cx="150" cy="150" r="142"/>
            <ellipse cx="150" cy="150" rx="97" ry="142"/>
            <ellipse cx="150" cy="150" rx="44" ry="142"/>
            <path d="M8 150H292 M150 8V292 M24 85Q150 126 276 85 M24 215Q150 174 276 215 M65 36Q150 61 235 36 M65 264Q150 239 235 264"/>
          </g>
          <g fill="none" stroke="#eedca6" stroke-width="1.25" stroke-linecap="round">
            <path d="M58 103Q139 26 215 116T252 211" stroke-dasharray="3 6"/>
            <path d="M58 103Q110 200 215 116" opacity=".55"/>
          </g>
          <g fill="#f1dda4" stroke="#f1dda4" stroke-width=".8">
            <circle cx="58" cy="103" r="2.5"/><circle cx="215" cy="116" r="3"/><circle cx="252" cy="211" r="2.5"/>
            <circle cx="215" cy="116" r="7" fill="none" opacity=".45"/>
          </g>
        </svg>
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
          <div class="auth-kicker">
            <svg viewBox="0 0 48 48" fill="none" stroke="currentColor" aria-hidden="true">
              <circle cx="24" cy="24" r="20"/>
              <circle cx="24" cy="24" r="16" stroke-dasharray="1 3.19"/>
              <path d="M24 0v8m0 32v8M0 24h8m32 0h8"/>
              <path d="M32 10 28 28 16 38 20 20Z" fill="#d6c58e"/>
              <path d="m32 10-4 18-8-8Z" fill="currentColor"/>
              <circle cx="24" cy="24" r="2" fill="#fff9ed"/>
            </svg>
            <span class="eyebrow">${register ? 'ПРИСОЕДИНИТЬСЯ' : 'С ВОЗВРАЩЕНИЕМ'}</span>
          </div>
          <h2>${register ? 'Создать аккаунт' : 'Войти в аккаунт'}</h2>
          <p class="form-lead">${register ? 'Это займёт всего минуту.' : 'Введите данные своей учётной записи.'}</p>
          <label class="field-label" for="auth-username">Логин</label>
          <div class="auth-field">
            ${navIcon('profile')}
            <input class="text-input" id="auth-username" name="username" autocomplete="username" maxlength="80" required>
          </div>
          <label class="field-label" for="auth-password">Пароль</label>
          <div class="auth-field">${navIcon('lock')}${passwordField('auth-password', 'password', register ? 'new-password' : 'current-password')}</div>
          ${register ? `<span class="password-hint" id="password-hint"><span class="hint-check">✓</span> Не менее 7 символов</span>
            <label class="field-label" for="auth-confirm">Подтвердите пароль</label>
            <div class="auth-field">${navIcon('lock')}${passwordField('auth-confirm', 'password_confirmation', 'new-password')}</div>
            <span class="password-hint" id="confirm-hint"></span>` : ''}
          <button class="button button-primary button-wide" id="auth-submit" type="submit">${register ? 'Создать аккаунт' : 'Войти'} ${navIcon('arrow')}</button>
          <p class="auth-switch">${register ? 'Уже есть аккаунт?' : 'Впервые здесь?'}
            <button type="button" class="link-button" data-auth-mode="${register ? 'login' : 'register'}">${register ? 'Войти' : 'Создать аккаунт'}</button>
          </p>
        </form>
      </section>
    </main>`;

  const intro = app.querySelector('.auth-intro');
  const motionAllowed = window.matchMedia('(prefers-reduced-motion: no-preference) and (pointer: fine)');
  intro.addEventListener('pointermove', (event) => {
    if (!motionAllowed.matches || event.pointerType === 'touch') return;
    const bounds = intro.getBoundingClientRect();
    const x = event.clientX - bounds.left - bounds.width / 2;
    const y = event.clientY - bounds.top - bounds.height / 2;
    intro.style.setProperty('--auth-light-x', `${x}px`);
    intro.style.setProperty('--auth-light-y', `${y}px`);
  });
  intro.addEventListener('pointerleave', () => {
    intro.style.setProperty('--auth-light-x', '0px');
    intro.style.setProperty('--auth-light-y', '0px');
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
      <button class="button button-primary button-wide" type="submit">Подтвердить вход ${navIcon('arrow')}</button>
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
