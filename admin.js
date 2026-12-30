(() => {
    'use strict';
    const root = document.querySelector('.wc1csync');
    if (!root) return;
    const find = id => document.getElementById(id);
    const feedback = find('wc1c-feedback');
    const password = find('wc1c-pass');
    const bar = root.querySelector('.wc1c-bar');
    let dirty = false;
    root.addEventListener('input', () => { dirty = true; });
    root.classList.add('wc1c-interactive');
    if (password) {
        const generate = find('wc1c-create');
        const reveal = find('wc1c-show');
        reveal.addEventListener('click', () => {
            const show = password.type === 'password';
            password.type = show ? 'text' : 'password';
            reveal.setAttribute('aria-pressed', String(show));
            reveal.title = show ? 'Скрыть пароль' : 'Показать пароль';
            reveal.setAttribute('aria-label', reveal.title);
        });
        const update = () => {
            root.querySelector('[data-copy="wc1c-pass"]').disabled = !password.value;
            feedback.textContent = '';
        };
        password.addEventListener('input', update);
        generate.addEventListener('click', () => {
            const bytes = crypto.getRandomValues(new Uint8Array(16));
            password.value = Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
            dirty = true;
            update();
            feedback.textContent = 'Пароль создан. Скопируйте его в настройки обмена 1С.';
        });
        root.querySelectorAll('[data-copy]').forEach(button => {
            button.addEventListener('click', async () => {
                const input = find(button.dataset.copy);
                if (!input.value) return;
                try {
                    await navigator.clipboard.writeText(input.value);
                    feedback.textContent = input === password ? 'Пароль скопирован.' : 'Скопировано в буфер обмена.';
                } catch {
                    if (input === password && input.type === 'password') reveal.click();
                    input.focus();
                    input.select();
                    feedback.textContent = 'Поле выделено. Нажмите Ctrl+C или ⌘C, чтобы скопировать.';
                }
            });
        });
    }
    const stock = find('wc1c-stock');
    if (stock) {
        const showWarehouse = () => { find('wc1c-warehouse-row').hidden = !stock.checked; };
        stock.addEventListener('change', showWarehouse);
        showWarehouse();
    }
    const setVisibility = (target, visible) => {
        target.hidden = !visible;
        target.querySelectorAll('input,select').forEach(el => {el.disabled = !visible;});
    };
    const scope = find('wc1c-scope');
    const match = find('wc1c-match');
    if (scope && match) {
        const refresh = () => {
            setVisibility(find('wc1c-multi'),scope.value !== 'single');
            setVisibility(find('wc1c-single'),scope.value === 'single');
            setVisibility(find('wc1c-drafts'),match.value === 'guid');
        };
        [scope, match].forEach(el => el.addEventListener('change',refresh));
        refresh();
    }
    const showSection = () => {
        const target = find(location.hash.substring(1));
        if (target && root.contains(target) && target.tagName === 'DETAILS') {
            target.open = true;
            target.scrollIntoView();
        }
    };
    window.addEventListener('hashchange',showSection);
    showSection();
    if (!bar || bar.dataset.poll !== '1') return;
    const previous = JSON.parse(bar.dataset.status);
    const poll = async () => {
        if (document.hidden) return;
        try {
            const response = await fetch(window.ajaxurl, {
                method: 'POST',
                body: new URLSearchParams({action:'wc1csync_poll',nonce:wc1cSyncUI.nonce})
            });
            if (!response.ok) return;
            const {success,data} = await response.json();
            if (!success) return;
            if (find('wc1c-count')) find('wc1c-count').textContent = data.rows;
            if (data.auth !== previous.auth && find('wc1c-auth')) find('wc1c-auth').textContent = data.auth ? '1С прошла авторизацию' : 'Ожидаем подключение';
            if (previous.jobs !== data.jobs || previous.last !== data.last) {
                if (dirty) {
                    bar.querySelector('a').textContent = 'Новые данные · обновить страницу';
                } else {
                    window.location.reload();
                }
            }
        } catch { /* The refresh link remains available when the browser is offline. */ }
    };
    const timer = setInterval(poll, previous.jobs ? 5000 : 12000);
    setTimeout(() => clearInterval(timer), 15 * 60 * 1000);
})();
