(() => {
    'use strict';
    $(document).off('click.localRelease keydown.localRelease', '.menu-update').on('click.localRelease keydown.localRelease', '.menu-update', function (event) {
        if (event.type === 'keydown' && event.key !== 'Enter' && event.key !== ' ') return;
        event.preventDefault();
        event.stopPropagation();
        const $button = $(this);
        if ($button.data('checking')) return;
        $button.data('checking', true);
        $.ajax({url: '/admin/api/app/latest', method: 'GET', dataType: 'json', timeout: 13000})
            .done(res => {
                if (Number(res.code) !== 200 || !res.data) {
                    message.error(i18n('版本检查失败'));
                    return;
                }
                const release = res.data;
                if (!release.configured) {
                    message.info(i18n('未配置 GitHub 发布仓库'));
                } else if (release.latest) {
                    message.info(i18n('当前没有更新'));
                } else if (typeof release.url === 'string' && release.url.startsWith('https://github.com/')) {
                    const link = $('<a>', {href: release.url, target: '_blank', rel: 'noopener noreferrer', class: 'local-release-link menu-link'})
                        .text(i18n('查看发布说明') + ' v' + release.version);
                    $button.siblings('.local-release-link').remove();
                    $button.after(link);
                }
            })
            .fail(() => message.error(i18n('版本检查失败')))
            .always(() => $button.removeData('checking'));
    });
})();
