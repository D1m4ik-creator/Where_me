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
    cancelTwoFactorSetup();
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
    cancelTwoFactorSetup();
  });
}

async function cancelTwoFactorSetup() {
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
