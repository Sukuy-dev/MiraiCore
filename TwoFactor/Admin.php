<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/Service.php';
require_once __DIR__ . '/Action.php';

class MiraiCore_TwoFactor_Admin
{

    public static function handleIndexBegin(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        $requestUri = (string)($_SERVER['REQUEST_URI'] ?? '');
        $path = parse_url($requestUri, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return;
        }
        $normalizedPath = '/' . trim($path, '/');

        if (preg_match('#/(index\.php/)?action/mirai-2fa/?$#', $normalizedPath) === 1) {
            Typecho_Widget::widget('MiraiCore_TwoFactor_Action')->action();
            exit;
        }

        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            return;
        }

        if (preg_match('#/(index\.php/)?action/login/?$#', $normalizedPath) !== 1) {
            return;
        }

        if (!MiraiCore_TwoFactor_Service::isGlobalEnabled()) {
            return;
        }

        self::interceptNativeLoginAction();
    }

    private static function interceptNativeLoginAction(): void
    {
        $options = Typecho_Widget::widget('Widget_Options');
        $security = Typecho_Widget::widget('Widget_Security');
        $user = Typecho_Widget::widget('Widget_User');
        $request = $options->request;
        $response = $options->response;

        $security->protect();

        if ($user->hasLogin()) {
            $response->redirect($options->index);
            exit;
        }

        $expire = 30 * 24 * 3600;
        $remember = $request->is('remember=1');
        if ($remember) {
            \Typecho\Cookie::set('__typecho_remember_remember', 1, $expire);
        } elseif (\Typecho\Cookie::get('__typecho_remember_remember')) {
            \Typecho\Cookie::delete('__typecho_remember_remember');
        }

        $name = (string)$request->get('name', '');
        $password = (string)$request->get('password', '');
        $referer = (string)$request->get('referer', '');

        $validator = new \Typecho\Validate();
        $validator->addRule('name', 'required', _t('请输入用户名'));
        $validator->addRule('password', 'required', _t('请输入密码'));
        if ($error = $validator->run($request->from('name', 'password'))) {
            \Typecho\Cookie::set('__typecho_remember_name', $name);
            \Widget\Notice::alloc()->set($error);
            $response->goBack();
            exit;
        }

        $valid = $user->login($name, $password, true);

        if (!$valid) {
            sleep(3);
            \Typecho\Plugin::factory('Widget_Login')->call(
                'loginFailure',
                $user,
                $name,
                $password,
                $remember
            );
            \Typecho\Cookie::set('__typecho_remember_name', $name);
            \Widget\Notice::alloc()->set(_t('用户名或密码无效'), 'error');
            $response->goBack('?referer=' . urlencode($referer));
            exit;
        }

        $uid = (int)$user->uid;
        if (
            MiraiCore_TwoFactor_Service::isUserEnabled($uid)
            && !MiraiCore_TwoFactor_Service::isTrustedDevice($uid)
        ) {
            MiraiCore_TwoFactor_Service::createPendingChallenge($uid, [
                'source' => 'admin',
                'remember' => $remember ? 1 : 0,
                'referer' => $referer,
            ]);
            $response->redirect($options->adminUrl('login.php?mirai_2fa=1', true));
            exit;
        }

        self::finalizeAdminLogin($uid, $remember, $referer, $name, $password);
    }

    private static function finalizeAdminLogin(int $uid, bool $remember, string $referer, string $name = '', string $password = ''): void
    {
        $options = Typecho_Widget::widget('Widget_Options');
        $user = Typecho_Widget::widget('Widget_User');
        $response = $options->response;
        $expire = $remember ? (30 * 24 * 3600) : 0;

        $user->simpleLogin($uid, false, $expire);

        \Typecho\Plugin::factory('Widget_Login')->call(
            'loginSuccess',
            $user,
            $name !== '' ? $name : (string)$user->name,
            $password,
            $remember
        );

        if ($referer !== '') {
            if (
                0 === strpos($referer, $options->adminUrl)
                || 0 === strpos($referer, $options->siteUrl)
            ) {
                $response->redirect($referer);
                exit;
            }
        } elseif (!$user->pass('contributor', true)) {
            $response->redirect($options->profileUrl);
            exit;
        }

        $response->redirect($options->adminUrl);
        exit;
    }

    public static function handleAdminBegin(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        if (!MiraiCore_TwoFactor_Service::isGlobalEnabled()) {
            return;
        }

        $script = (string)($_SERVER['SCRIPT_NAME'] ?? '');
        $adminPath = '/' . trim((string)__TYPECHO_ADMIN_DIR__, '/');
        $options = Typecho_Widget::widget('Widget_Options');
        $request = $options->request;
        $response = $options->response;

        if (stripos($script, $adminPath . '/login.php') !== false) {
            if ($request->get('mirai_2fa_cancel') === '1') {
                MiraiCore_TwoFactor_Service::clearPendingChallenge();
                $response->redirect($options->adminUrl('login.php', true));
                exit;
            }

            if ($request->get('mirai_2fa') === '1') {
                self::handleAdminChallengePage();
                exit;
            }
            return;
        }
    }

    private static function handleAdminChallengePage(): void
    {
        MiraiCore_TwoFactor_Service::ensureSession();
        $options = Typecho_Widget::widget('Widget_Options');
        $request = $options->request;
        $response = $options->response;

        $pending = MiraiCore_TwoFactor_Service::getPendingChallenge('admin');
        if (!$pending) {
            \Widget\Notice::alloc()->set(_t('双因素认证会话已过期，请重新登录'), 'error');
            $response->redirect($options->adminUrl('login.php', true));
            exit;
        }

        $errorMsg = '';
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
            $nonce = (string)$request->get('nonce', '');
            $code = (string)$request->get('code', '');
            $trustDevice = $request->get('trust_device') === '1';

            if (!hash_equals((string)$pending['nonce'], $nonce)) {
                $errorMsg = '安全校验失败，请重试';
            } else {
                $uid = (int)$pending['uid'];
                $verify = MiraiCore_TwoFactor_Service::verifyForUser($uid, $code);
                if (!empty($verify['success'])) {
                    MiraiCore_TwoFactor_Service::clearPendingChallenge();
                    if ($trustDevice) {
                        MiraiCore_TwoFactor_Service::issueTrustedDeviceCookie($uid);
                    }
                    self::finalizeAdminLogin(
                        $uid,
                        !empty($pending['remember']),
                        (string)($pending['referer'] ?? '')
                    );
                    exit;
                }

                if (!empty($verify['system_error'])) {
                    $errorMsg = $verify['msg'] ?? '双因素认证服务异常，请联系管理员';
                } else {
                    $remaining = MiraiCore_TwoFactor_Service::recordPendingFailure();
                    if ($remaining <= 0) {
                        \Widget\Notice::alloc()->set(_t('双因素验证码错误次数过多，请重新登录'), 'error');
                        $response->redirect($options->adminUrl('login.php', true));
                        exit;
                    }
                    $errorMsg = ($verify['msg'] ?? '验证码无效') . '（还可尝试 ' . $remaining . ' 次）';
                }
            }
        }

        self::renderAdminChallengeHtml($pending, $errorMsg);
    }

    private static function renderAdminChallengeHtml(array $pending, string $errorMsg): void
    {
        $options = Typecho_Widget::widget('Widget_Options');
        $trustDays = MiraiCore_TwoFactor_Service::getTrustDeviceDays();
        $actionUrl = htmlspecialchars($options->adminUrl('login.php?mirai_2fa=1', true), ENT_QUOTES, 'UTF-8');
        $cancelUrl = htmlspecialchars($options->adminUrl('login.php?mirai_2fa_cancel=1', true), ENT_QUOTES, 'UTF-8');
        $nonce = htmlspecialchars((string)$pending['nonce'], ENT_QUOTES, 'UTF-8');

        $normalizeCss = htmlspecialchars($options->adminStaticUrl('css', 'normalize.css', true), ENT_QUOTES, 'UTF-8');
        $gridCss = htmlspecialchars($options->adminStaticUrl('css', 'grid.css', true), ENT_QUOTES, 'UTF-8');
        $styleCss = htmlspecialchars($options->adminStaticUrl('css', 'style.css', true), ENT_QUOTES, 'UTF-8');

        header('Content-Type: text/html; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, no-cache, must-revalidate');

        echo '<!DOCTYPE HTML><html><head><meta charset="' . htmlspecialchars((string)$options->charset, ENT_QUOTES, 'UTF-8') . '">'
            . '<meta name="renderer" content="webkit"><meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">'
            . '<title>双因素认证 - ' . htmlspecialchars((string)$options->title, ENT_QUOTES, 'UTF-8') . ' - Powered by Typecho</title>'
            . '<meta name="robots" content="noindex, nofollow">'
            . '<link rel="stylesheet" href="' . $normalizeCss . '">'
            . '<link rel="stylesheet" href="' . $gridCss . '">'
            . '<link rel="stylesheet" href="' . $styleCss . '">'
            . '<style>'
            . '.mirai-2fa-tip{font-size:13px;color:#666;line-height:1.6;margin:0 0 14px;text-align:left}'
            . '.mirai-2fa-error{background:#fbe3e4;color:#8a1f11;border:1px solid #fbc2c4;padding:8px 12px;margin-bottom:12px;font-size:13px;border-radius:2px;text-align:left}'
            . '.mirai-2fa-input{text-align:center;letter-spacing:4px;font-size:18px;font-weight:600}'
            . '.mirai-2fa-trust{text-align:left;font-size:13px;color:#555}'
            . '</style></head><body class="body-100">'
            . '<div class="typecho-login-wrap"><div class="typecho-login">'
            . '<h1><a href="https://typecho.org" class="i-logo">Typecho</a></h1>'
            . '<p class="mirai-2fa-tip">请打开 <strong>Google Authenticator</strong> 或 <strong>Microsoft Authenticator</strong>，输入 6 位动态验证码（或 8 位备用恢复码）。</p>';

        if ($errorMsg !== '') {
            echo '<div class="mirai-2fa-error">' . htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') . '</div>';
        }

        echo '<form action="' . $actionUrl . '" method="post" role="form">'
            . '<input type="hidden" name="nonce" value="' . $nonce . '">'
            . '<p><label for="mirai-2fa-code" class="sr-only">动态验证码</label>'
            . '<input type="text" id="mirai-2fa-code" name="code" class="text-l w-100 mirai-2fa-input" placeholder="6位验证码 / 恢复码" autocomplete="one-time-code" autofocus required maxlength="16" /></p>';

        if ($trustDays > 0) {
            echo '<p class="mirai-2fa-trust"><label for="mirai-2fa-trust"><input type="checkbox" name="trust_device" value="1" id="mirai-2fa-trust"> 记住此设备 ' . $trustDays . ' 天</label></p>';
        }

        echo '<p class="submit"><button type="submit" class="btn btn-l w-100 primary">验证并登录</button></p>'
            . '</form>'
            . '<p class="more-link"><a href="' . $cancelUrl . '">&laquo; 返回重新登录</a></p>'
            . '</div></div>'
            . '<script>var el=document.getElementById("mirai-2fa-code");if(el){el.focus();}</script>'
            . '</body></html>';
    }

    public static function renderFooter(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $paths = [
            (string)($_SERVER['SCRIPT_NAME'] ?? ''),
            (string)($_SERVER['PHP_SELF'] ?? ''),
            (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? ''),
        ];
        $basenames = array_map('basename', $paths);

        if (in_array('manage-users.php', $basenames, true)) {
            self::renderManageUsersEnhancements();
        }
    }

    private static function renderManageUsersEnhancements(): void
    {
        $user = Typecho_Widget::widget('Widget_User');
        if (!$user->pass('administrator', true)) {
            return;
        }

        $db = Typecho_Db::get();
        $enabledRows = [];
        try {
            MiraiCore_TwoFactor_Service::ensureSchema();
            $rows = $db->fetchAll($db->select('uid')->from('table.mirai_2fa')->where('enabled = ?', 1));
            foreach ($rows as $r) {
                $enabledRows[(int)$r['uid']] = true;
            }
        } catch (Throwable $e) {
        }

        $security = Typecho_Widget::widget('Widget_Security');
        $config = [
            'resetUrl' => $security->getIndex('/action/mirai-2fa?do=admin_reset'),
            'enabledMap' => $enabledRows,
        ];
        $json = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        echo '<script>(function(cfg){'
            . 'function init(){'
            . 'document.querySelectorAll(".typecho-list-operate .dropdown-menu").forEach(function(menu){'
            . 'if(menu.querySelector(".mirai-2fa-reset-batch"))return;'
            . 'var li=document.createElement("li");li.className="mirai-2fa-reset-batch";'
            . 'var a=document.createElement("a");a.setAttribute("lang","你确认要重置选中用户的双因素认证吗？");a.href=cfg.resetUrl;a.textContent="重置 2FA";'
            . 'a.addEventListener("click",function(event){'
            . 'event.preventDefault();'
            . 'if(!window.confirm(a.getAttribute("lang"))){return;}'
            . 'var form=document.querySelector("form[name=manage_users]");'
            . 'if(!form){return;}'
            . 'var selected=form.querySelectorAll("input[name=\'uid[]\']:checked");'
            . 'if(selected.length===0){window.alert("请先选择需要重置 2FA 的用户");return;}'
            . 'form.action=cfg.resetUrl;'
            . 'form.submit();'
            . '});'
            . 'li.appendChild(a);menu.appendChild(li);'
            . '});'
            . 'var map=cfg.enabledMap||{};'
            . 'Object.keys(map).forEach(function(uid){'
            . 'var row=document.getElementById("user-"+uid);if(!row)return;'
            . 'var td=row.querySelector("td:nth-child(3)");if(!td||td.querySelector(".mirai-2fa-badge"))return;'
            . 'var badge=document.createElement("span");badge.className="mirai-2fa-badge";badge.textContent="2FA";'
            . 'badge.style.cssText="display:inline-block;margin-left:6px;padding:1px 6px;font-size:11px;border-radius:3px;background:#dbeafe;color:#1d4ed8;font-weight:600;vertical-align:middle";'
            . 'td.appendChild(badge);'
            . '});'
            . '}'
            . 'if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",init);}else{init();}'
            . '})(' . $json . ');</script>';
    }
}
