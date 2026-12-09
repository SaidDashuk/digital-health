'use strict';

const appBase = new URL('../', document.currentScript.src);
const root = document.documentElement;
const storage = {
    read(key) {
        try { return localStorage.getItem(key); } catch { return null; }
    },
    write(key, value) {
        try { localStorage.setItem(key, value); } catch { /* Тема действует до закрытия окна. */ }
    },
};

const savedTheme = storage.read('digital-health-theme');
if (['light', 'dark', 'system'].includes(savedTheme)) {
    root.dataset.theme = savedTheme;
}
document.querySelector('[data-theme-toggle]')?.addEventListener('click', () => {
    const dark = root.dataset.theme === 'dark' ||
        (root.dataset.theme === 'system' && matchMedia('(prefers-color-scheme: dark)').matches);
    root.dataset.theme = dark ? 'light' : 'dark';
    storage.write('digital-health-theme', root.dataset.theme);
});

document.querySelectorAll('form[data-confirm]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        if (!window.confirm('Подтвердите удаление записи.')) event.preventDefault();
    });
});

let installEvent;
window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault();
    installEvent = event;
});
document.querySelector('[data-install-open]')?.addEventListener('click', async () => {
    if (installEvent) {
        const request = installEvent;
        installEvent = undefined;
        await request.prompt();
    } else {
        document.querySelector('#install-help')?.showModal();
    }
});

const worker = 'serviceWorker' in navigator
    ? navigator.serviceWorker.register(new URL('sw.js', appBase)).catch(() => null)
    : Promise.resolve(null);

const pushButton = document.querySelector('[data-push]');
const pushStatus = document.querySelector('[data-push-status]');
pushButton?.addEventListener('click', async () => {
    if (!('Notification' in window) || !('PushManager' in window)) {
        pushStatus.textContent = 'Этот браузер не поддерживает push. На iPhone запустите приложение с экрана «Домой».';
        return;
    }
    pushButton.disabled = true;
    try {
        const permission = await Notification.requestPermission();
        if (permission !== 'granted') {
            pushStatus.textContent = 'Разрешите уведомления в настройках браузера.';
            return;
        }
        if (!await worker) throw new Error('Не удалось запустить обработчик уведомлений.');
        const registration = await navigator.serviceWorker.ready;
        const value = pushButton.dataset.push;
        const padded = (value + '='.repeat((4 - value.length % 4) % 4)).replace(/-/g, '+').replace(/_/g, '/');
        const key = Uint8Array.from(atob(padded), (character) => character.charCodeAt(0));
        const subscription = await registration.pushManager.getSubscription() ||
            await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
        const response = await fetch(new URL('index.php?api=v1/push', appBase), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-DH-CSRF': pushButton.dataset.csrf },
            body: JSON.stringify({ push_platform: 'web', ...subscription.toJSON() }),
        });
        const result = await response.json();
        if (!result.success) throw new Error(result.message || 'Подписку сохранить не удалось.');
        pushStatus.textContent = 'Уведомления подключены.';
    } catch (error) {
        pushStatus.textContent = error.message || 'Уведомления подключить не удалось.';
    } finally {
        pushButton.disabled = false;
    }
});
