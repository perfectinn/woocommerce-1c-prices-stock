(() => {
    const panel = document.querySelector('[data-wc1csync-release]');
    if (!panel) return;
    const body = new URLSearchParams({
        action: 'wc1csync_release',
        _ajax_nonce: panel.getAttribute('data-wc1csync-release'),
        detail: panel.dataset.detail
    });
    fetch(window.ajaxurl, { method: 'POST', credentials: 'same-origin', body })
        .then(response => response.json())
        .then(result => {
            if (!result.success || typeof result.data !== 'string') throw new Error();
            panel.innerHTML = result.data;
        })
        .catch(() => {
            if (!panel.innerHTML && panel.dataset.detail === '1')
                panel.textContent = 'Не удалось проверить обновления. Обновите страницу.';
        });
})();
