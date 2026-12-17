<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/Service.php';

class MiraiCore_TwoFactor_Action extends Typecho_Widget implements Widget_Interface_Do
{
    public function action()
    {
        $do = (string)$this->request->get('do', '');

        switch ($do) {
            case 'challenge':
                $this->handleOAuthChallenge();
                return;
            case 'admin_reset':
                $this->handleAdminReset();
                return;
            default:
                $this->response->throwJson(['success' => false, 'message' => '未知的双因素认证操作']);
        }
    }

    private function handleOAuthChallenge()
    {
        MiraiCore_TwoFactor_Service::ensureSession();
        $options = Typecho_Widget::widget('Widget_Options');
        $siteUrl = rtrim((string)$options->siteUrl, '/');

        if ($this->request->get('cancel') === '1') {
            MiraiCore_TwoFactor_Service::clearPendingChallenge();
            $this->response->redirect($siteUrl . '/');
            exit;
        }

        $pending = MiraiCore_TwoFactor_Service::getPendingChallenge('oauth');
        if (!$pending) {
            $this->renderOAuthChallengePage('验证会话已过期，请重新登录', true);
            exit;
        }

        $errorMsg = '';
        if ($this->request->isPost()) {
            $nonce = (string)$this->request->get('nonce', '');
            $code = (string)$this->request->get('code', '');
            $trustDevice = $this->request->get('trust_device') === '1';

            if (!hash_equals((string)$pending['nonce'], $nonce)) {
                $errorMsg = '安全校验失败，请刷新后重试';
            } else {
                $uid = (int)$pending['uid'];
                $verify = MiraiCore_TwoFactor_Service::verifyForUser($uid, $code);
                if (!empty($verify['success'])) {
                    MiraiCore_TwoFactor_Service::clearPendingChallenge();
                    if ($trustDevice) {
                        MiraiCore_TwoFactor_Service::issueTrustedDeviceCookie($uid);
                    }

                    $user = Typecho_Widget::widget('Widget_User');
                    $user->simpleLogin($uid, false, time() + 30 * 24 * 3600);

                    MiraiCore_Plugin::loadThemeFile('functions.php', 'common');
                    if (function_exists('Mirai_pointsOnLogin')) {
                        Mirai_pointsOnLogin($uid);
                    }
                    if (function_exists('Mirai_expOnLogin')) {
                        Mirai_expOnLogin($uid);
                    }
                    if (function_exists('Mirai_checkAndSendVipExpireNotify')) {
                        Mirai_checkAndSendVipExpireNotify($uid);
                    }

                    $rurl = (string)($pending['rurl'] ?? '');
                    if ($rurl === '') {
                        $rurl = $siteUrl . '/user';
                    }
                    $this->response->redirect($rurl);
                    exit;
                } else {
                    if (!empty($verify['system_error'])) {
                        $errorMsg = $verify['msg'] ?? '双因素认证服务异常，请联系管理员';
                    } else {
                        $remaining = MiraiCore_TwoFactor_Service::recordPendingFailure();
                        if ($remaining <= 0) {
                            $this->renderOAuthChallengePage('验证码错误次数过多，请返回重新登录', true);
                            exit;
                        }
                        $errorMsg = ($verify['msg'] ?? '验证码错误') . '（还可尝试 ' . $remaining . ' 次）';
                    }
                }
            }
        }

        $this->renderOAuthChallengePage($errorMsg, false, $pending);
        exit;
    }

    private function renderOAuthChallengePage(string $errorMsg = '', bool $expired = false, ?array $pending = null): void
    {
        $options = Typecho_Widget::widget('Widget_Options');
        $siteUrl = rtrim((string)$options->siteUrl, '/');
        $siteTitle = htmlspecialchars((string)($options->siteTitle ?: $options->title ?: 'Mirai'), ENT_QUOTES, 'UTF-8');
        $actionBase = rtrim((string)$options->index, '/');
        if ($actionBase === '' || strpos($actionBase, 'index.php') === false) {
            $actionBase = $siteUrl . '/index.php';
        }
        $formAction = htmlspecialchars($actionBase . '/action/mirai-2fa?do=challenge', ENT_QUOTES, 'UTF-8');
        $cancelUrl = htmlspecialchars($actionBase . '/action/mirai-2fa?do=challenge&cancel=1', ENT_QUOTES, 'UTF-8');
        $trustDays = MiraiCore_TwoFactor_Service::getTrustDeviceDays();
        $nonce = $pending ? htmlspecialchars((string)$pending['nonce'], ENT_QUOTES, 'UTF-8') : '';

        header('Content-Type: text/html; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, no-cache, must-revalidate');

        echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>双因素认证 - ' . $siteTitle . '</title>'
            . '<style>'
            . '*{box-sizing:border-box}body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px;'
            . 'font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;'
            . 'background:linear-gradient(135deg,#f4f7fb 0%,#e9eef7 100%);color:#1e293b}'
            . '.card{width:100%;max-width:420px;background:#fff;border-radius:16px;padding:32px 28px;box-shadow:0 16px 40px rgba(15,23,42,.08);border:1px solid rgba(15,23,42,.06)}'
            . '.badge{display:inline-flex;align-items:center;gap:6px;padding:4px 10px;border-radius:999px;background:#eef4ff;color:#2563eb;font-size:12px;font-weight:600;margin-bottom:14px}'
            . 'h1{margin:0 0 8px;font-size:20px;font-weight:700;color:#0f172a}'
            . '.desc{margin:0 0 20px;font-size:13.5px;line-height:1.6;color:#64748b}'
            . '.alert{padding:10px 12px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#dc2626;font-size:13px;margin-bottom:16px}'
            . '.field{margin-bottom:16px}'
            . '.input{width:100%;height:46px;padding:0 14px;border:1px solid #cbd5e1;border-radius:10px;font-size:18px;letter-spacing:4px;text-align:center;font-weight:600;outline:none;transition:border-color .2s,box-shadow .2s}'
            . '.input:focus{border-color:#3b82f6;box-shadow:0 0 0 3px rgba(59,130,246,.15)}'
            . '.trust{display:flex;align-items:center;gap:8px;font-size:13px;color:#475569;margin-bottom:18px;cursor:pointer}'
            . '.btn{width:100%;height:44px;border:none;border-radius:10px;background:#2563eb;color:#fff;font-size:15px;font-weight:600;cursor:pointer;transition:background .2s}'
            . '.btn:hover{background:#1d4ed8}'
            . '.actions{display:flex;justify-content:space-between;align-items:center;margin-top:16px;font-size:13px}'
            . '.link{color:#64748b;text-decoration:none}.link:hover{color:#2563eb}'
            . '</style></head><body><div class="card">'
            . '<div class="badge">2FA 安全验证</div>'
            . '<h1>输入双因素验证码</h1>';

        if ($expired) {
            echo '<div class="alert">' . htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') . '</div>'
                . '<a class="btn" style="display:flex;align-items:center;justify-content:center;text-decoration:none" href="' . htmlspecialchars($siteUrl . '/', ENT_QUOTES, 'UTF-8') . '">返回首页重新登录</a>';
        } else {
            echo '<p class="desc">请打开 Google Authenticator 或 Microsoft Authenticator，输入 6 位动态验证码，或输入 8 位备用恢复码。</p>';
            if ($errorMsg !== '') {
                echo '<div class="alert">' . htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') . '</div>';
            }
            echo '<form method="post" action="' . $formAction . '">'
                . '<input type="hidden" name="nonce" value="' . $nonce . '">'
                . '<div class="field"><input class="input" type="text" name="code" placeholder="6位验证码 / 恢复码" autocomplete="one-time-code" autofocus required maxlength="16"></div>';
            if ($trustDays > 0) {
                echo '<label class="trust"><input type="checkbox" name="trust_device" value="1"> 记住此设备 ' . $trustDays . ' 天</label>';
            }
            echo '<button class="btn" type="submit">验证并登录</button></form>'
                . '<div class="actions"><a class="link" href="' . $cancelUrl . '">取消并返回首页</a></div>';
        }

        echo '</div></body></html>';
    }

    private function handleAdminReset()
    {
        $user = Typecho_Widget::widget('Widget_User');
        if (!$user->pass('administrator', true)) {
            throw new Typecho_Widget_Exception(_t('禁止访问'), 403);
        }
        if (!$this->request->isPost()) {
            $this->response->redirect(
                Typecho_Widget::widget('Widget_Options')->adminUrl('manage-users.php', true)
            );
            exit;
        }
        Typecho_Widget::widget('Widget_Security')->protect();

        $uids = $this->request->filter('int')->getArray('uid');
        if (empty($uids)) {
            Typecho_Widget::widget('Widget_Notice')->set(_t('没有选中任何用户'), 'notice');
        } else {
            $count = MiraiCore_TwoFactor_Service::adminResetUsers($uids, (int)$user->uid);
            Typecho_Widget::widget('Widget_Notice')->set(
                $count > 0
                    ? _t('已重置 %d 个用户的双因素认证', $count)
                    : _t('没有用户需要重置（创始人账号仅限本人重置，或所选用户未开启 2FA）'),
                $count > 0 ? 'success' : 'notice'
            );
        }

        $this->response->redirect(
            Typecho_Widget::widget('Widget_Options')->adminUrl('manage-users.php', true)
        );
    }
}
