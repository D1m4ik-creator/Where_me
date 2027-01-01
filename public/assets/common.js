const app = document.querySelector('#app');
const toast = document.querySelector('#toast');
const state = { user: null, page: 'home', map: null, twoFactorRecoveryCodes: null };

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

function normalizeSearch(value) {
  return String(value || '').trim().toLowerCase().replaceAll('ё', 'е').replace(/\s+/g, ' ');
}

function searchWords(value) {
  return normalizeSearch(value).split(/[\s,]+/).filter(Boolean);
}

function matchesSearch(text, words) {
  const normalized = normalizeSearch(text);
  return words.every(word => normalized.includes(word));
}

function memberName(user, fallback = 'Участник команды') {
  return [user.first_name, user.last_name].filter(Boolean).join(' ') || fallback;
}

function memberPlace(user) {
  return [user.city, user.country].filter(Boolean).join(', ');
}
