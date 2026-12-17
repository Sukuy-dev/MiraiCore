(function () {
    'use strict';

    function initPluginUpdate() {
        var button = document.getElementById('mirai-plugin-check-update-btn');
        var result = document.getElementById('mirai-plugin-update-result');
        var config = window.MIRAI_UPDATE_CONFIG || {};

        if (!button || !result || !config.checkUrl || !config.doUrl || button.dataset.bound) return;
        button.dataset.bound = '1';

        function showMessage(message, state) {
            result.hidden = false;
            result.dataset.state = state || 'success';
            result.textContent = message || '';
        }

        function setChecking(checking) {
            button.disabled = checking;
            button.innerHTML = checking
                ? '<i class="ri-loader-4-line" aria-hidden="true"></i><span>检查中...</span>'
                : '<i class="ri-refresh-line" aria-hidden="true"></i><span>检查插件更新</span>';
        }

        function showUpdateError(message) {
            var status = result.querySelector('.mirai-plugin-update-status');
            if (!status) {
                status = document.createElement('div');
                status.className = 'mirai-plugin-update-status';
                result.appendChild(status);
            }
            status.textContent = message;
        }

        function runUpdate(updateButton, info) {
            if (updateButton.disabled) return;
            updateButton.disabled = true;
            updateButton.textContent = '更新中...';

            var body = new FormData();
            body.append('download_url', info.download_url || '');
            body.append('new_version', info.latest || '');
            body.append('_token', config.token || '');

            fetch(config.doUrl, {
                method: 'POST',
                body: body,
                credentials: 'same-origin'
            })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (data.code === 0) {
                        showMessage(data.message || '插件更新成功，正在刷新页面...', 'success');
                        setTimeout(function () { window.location.reload(); }, 1500);
                        return;
                    }
                    updateButton.disabled = false;
                    updateButton.textContent = '重试更新';
                    showUpdateError(data.message || '插件更新失败');
                })
                .catch(function () {
                    updateButton.disabled = false;
                    updateButton.textContent = '重试更新';
                    showUpdateError('更新请求失败，请稍后重试');
                });
        }

        function showUpdate(info) {
            result.hidden = false;
            result.dataset.state = 'update';
            result.textContent = '';

            var heading = document.createElement('div');
            heading.className = 'mirai-plugin-update-heading';
            var title = document.createElement('strong');
            title.textContent = '发现新版本 v' + (info.latest || '未知');
            var current = document.createElement('span');
            current.textContent = '当前 v' + (info.current || '未知');
            heading.appendChild(title);
            heading.appendChild(current);

            var description = document.createElement('div');
            description.className = 'mirai-plugin-update-description';
            description.textContent = info.body ? String(info.body).substring(0, 500) : '暂无更新说明';

            var actions = document.createElement('div');
            actions.className = 'mirai-plugin-update-actions';
            var updateButton = document.createElement('button');
            updateButton.type = 'button';
            updateButton.className = 'mirai-license-btn primary';
            updateButton.textContent = '立即更新';
            updateButton.addEventListener('click', function () {
                runUpdate(updateButton, info);
            });
            actions.appendChild(updateButton);

            if (info.html_url && /^https?:\/\//i.test(info.html_url)) {
                var details = document.createElement('a');
                details.className = 'mirai-license-btn ghost';
                details.href = info.html_url;
                details.target = '_blank';
                details.rel = 'noopener';
                details.textContent = '查看详情';
                actions.appendChild(details);
            }

            result.appendChild(heading);
            result.appendChild(description);
            result.appendChild(actions);
        }

        button.addEventListener('click', function (event) {
            event.preventDefault();
            if (button.disabled) return;
            setChecking(true);
            result.hidden = true;
            result.textContent = '';

            fetch(config.checkUrl, { credentials: 'same-origin' })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    setChecking(false);
                    if (data.code !== 0 || !data.data) {
                        showMessage(data.message || '检查插件更新失败', 'error');
                        return;
                    }
                    if (data.data.has_update) {
                        showUpdate(data.data);
                    } else {
                        showMessage(data.message || 'MiraiCore 插件已是最新版本', 'success');
                    }
                })
                .catch(function () {
                    setChecking(false);
                    showMessage('无法连接更新服务器，请稍后重试', 'error');
                });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initPluginUpdate, { once: true });
    } else {
        initPluginUpdate();
    }
})();
