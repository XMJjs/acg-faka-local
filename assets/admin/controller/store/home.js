(() => {
    const root = document.querySelector('[data-marketplace]');
    if (!root) return;
    const find = selector => root.querySelector(selector);
    const filter = find('[data-market-filter]');
    const results = find('[data-market-results]');
    const load = find('[data-market-load]');
    const pagination = find('[data-market-pages]');
    const previous = find('[data-market-previous]');
    const next = find('[data-market-next]');
    const labels = [i18n('通用插件'), i18n('支付插件'), i18n('网站模板')];
    const limit = 24;
    let page = 1;
    let busy = false;

    function status(selector, message, error = false) {
        const node = find(selector);
        node.hidden = false;
        node.textContent = message;
        node.dataset.error = String(error);
    }

    async function request(action, data) {
        const response = await fetch(`/admin/api/app/${action}`, {
            method: 'POST', credentials: 'same-origin', body: data,
            headers: {'X-Requested-With': 'XMLHttpRequest'}
        });
        if (!response.ok) throw new Error(i18n('请求失败，请重试'));
        const body = await response.json();
        if (Number(body.code) !== 200) throw new Error(body.msg || i18n('请求失败，请重试'));
        return body.data;
    }

    function node(tag, text, className) {
        const element = document.createElement(tag);
        element.textContent = text;
        if (className) element.className = className;
        return element;
    }

    function renderPlugin(row) {
        const article = node('article', '', 'marketplace-entry');
        const installed = Number(row.install) === 1;
        article.append(node('h3', row.plugin_name || row.plugin_key), node('p', [
            labels[Number(row.type)], row.author, row.version, installed ? `${i18n('已安装')} ${row.local_version || ''}` : ''
        ].filter(Boolean).join(' · '), 'marketplace-meta'));
        if (row.description) article.append(node('p', row.description));
        const actions = node('div', '', 'marketplace-actions');
        if (/^https?:\/\//i.test(row.web_site || '')) {
            const link = node('a', i18n('项目主页'), 'btn btn-sm btn-light-primary');
            link.href = row.web_site;
            link.rel = 'noopener noreferrer';
            link.target = '_blank';
            actions.append(link);
        }
        if (!installed || row.can_upgrade === true) {
            const label = installed ? i18n('更新') : i18n('安装');
            const button = node('button', label, 'btn btn-sm btn-primary');
            button.type = 'button';
            button.addEventListener('click', async () => {
                if (!window.confirm(`${label} ${row.plugin_key}？`)) return;
                button.disabled = true;
                try {
                    await request(installed ? 'upgrade' : 'install', new URLSearchParams({
                        plugin_key: row.plugin_key, type: row.type, plugin_id: row.id || 0
                    }));
                    await catalogue(page);
                } catch (error) {
                    status('[data-market-status]', error.message, true);
                } finally {
                    button.disabled = false;
                }
            });
            actions.append(button);
        }
        if (actions.childElementCount) article.append(actions);
        return article;
    }

    async function catalogue(targetPage) {
        if (busy) return;
        busy = load.disabled = previous.disabled = next.disabled = true;
        results.setAttribute('aria-busy', 'true');
        status('[data-market-status]', i18n('正在加载 GitHub 目录…'));
        try {
            const query = new URLSearchParams(new FormData(filter));
            query.set('page', targetPage);
            query.set('limit', limit);
            const {list, total} = await request('plugins', query);
            page = targetPage;
            const pages = Math.max(1, Math.ceil(total / limit));
            results.replaceChildren(...list.map(renderPlugin));
            filter.hidden = false;
            pagination.hidden = pages < 2;
            find('[data-market-page]').textContent = `${page} / ${pages}`;
            status('[data-market-status]', total ? `${total} ${i18n('项扩展')}` : i18n('没有符合筛选条件的扩展'));
            previous.disabled = page <= 1;
            next.disabled = page >= pages;
        } catch (error) {
            status('[data-market-status]', error.message, true);
            results.replaceChildren();
            pagination.hidden = true;
        } finally {
            results.setAttribute('aria-busy', 'false');
            busy = load.disabled = false;
        }
    }

    if (load) {
        load.addEventListener('click', async () => {
            await catalogue(1);
            if (filter.hidden) return;
            const author = filter.elements.author_id;
            try {
                const authors = await request('authors');
                const selected = author.value;
                author.replaceChildren(author.options[0], ...authors.map(item => new Option(item.name, item.id)));
                author.value = Array.from(author.options).some(option => option.value === selected) ? selected : '0';
                find('[data-market-author]').hidden = authors.length === 0;
            } catch (error) {
                // The catalogue remains usable without an author filter.
            }
        });
        previous.addEventListener('click', () => catalogue(page - 1));
        next.addEventListener('click', () => catalogue(page + 1));
        filter.addEventListener('submit', event => {
            event.preventDefault();
            catalogue(1);
        });
    }

    const install = find('[data-market-import]');
    install?.addEventListener('submit', async event => {
        event.preventDefault();
        if (!window.confirm(i18n('确认安装此 ZIP 扩展？请确认安装包来源可信。'))) return;
        const button = install.querySelector('[type="submit"]');
        button.disabled = true;
        status('[data-market-import-status]', i18n('正在导入 ZIP…'));
        try {
            await request('localInstall', new FormData(install));
            install.reset();
            status('[data-market-import-status]', i18n('本地安装完成'));
            if (filter && !filter.hidden) await catalogue(page);
        } catch (error) {
            status('[data-market-import-status]', error.message, true);
        } finally {
            button.disabled = false;
        }
    });
})();
