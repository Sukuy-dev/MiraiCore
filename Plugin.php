<?php
if (!defined('__TYPECHO_ROOT_DIR__')) exit;

require_once __DIR__ . '/Sitemap/Service.php';
require_once __DIR__ . '/Sitemap/Action.php';
require_once __DIR__ . '/Orders/Action.php';
require_once __DIR__ . '/Withdrawals/Action.php';
require_once __DIR__ . '/Links/Action.php';
require_once __DIR__ . '/Links/SubmitAction.php';
require_once __DIR__ . '/RepairDb/Action.php';
require_once __DIR__ . '/Wechat/Action.php';
require_once __DIR__ . '/About.php';
require_once __DIR__ . '/Balance/Action.php';
require_once __DIR__ . '/Crawler/Service.php';
require_once __DIR__ . '/Crawler/Hook.php';
require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/Fields/Handler.php';
require_once __DIR__ . '/Update/Updater.php';
require_once __DIR__ . '/Update/Action.php';
require_once __DIR__ . '/Database/Service.php';
require_once __DIR__ . '/InviteCode/Service.php';
require_once __DIR__ . '/InviteCode/Action.php';
require_once __DIR__ . '/OpenList/Service.php';
require_once __DIR__ . '/OpenList/Action.php';
require_once __DIR__ . '/TagSlugStatus.php';
require_once __DIR__ . '/Helper/UserSearch.php';
require_once __DIR__ . '/Ban/Service.php';
require_once __DIR__ . '/Ban/Action.php';
require_once __DIR__ . '/Stats/Service.php';
require_once __DIR__ . '/Stats/Action.php';
require_once __DIR__ . '/TwoFactor/Service.php';
require_once __DIR__ . '/TwoFactor/Action.php';
require_once __DIR__ . '/TwoFactor/Admin.php';
require_once __DIR__ . '/Logs/Service.php';
require_once __DIR__ . '/Logs/Hook.php';
require_once __DIR__ . '/Logs/Action.php';

/**
 * Mirai 未来主题配套核心组件
 *
 * @package MiraiCore
 * @author 苏酷伊Sukuy
 * @version 1.2.5
 * @link https://www.sukuy.com
 */
class MiraiCore_Plugin implements Typecho_Plugin_Interface
{
    const VERSION = '1.2.5';
    public static function activate()
    {
        MiraiCore_Ban_Service::ensureSchema();
        MiraiCore_Stats_Service::ensureSchema();
        MiraiCore_TwoFactor_Service::ensureSchema();
        MiraiCore_Logs_Service::ensureSchema();
        MiraiCore_Logs_Hook::registerPluginHooks();

        Typecho_Plugin::factory('Widget_Upload')->uploadHandle = array('MiraiCore_Plugin', 'uploadHandle');
        Typecho_Plugin::factory('Widget_Upload')->modifyHandle = array('MiraiCore_Plugin', 'modifyHandle');
        Typecho_Plugin::factory('Widget_Upload')->deleteHandle = array('MiraiCore_Plugin', 'deleteHandle');

        Typecho_Plugin::factory('Widget_Contents_Post_Edit')->fields = array('MiraiCore_Fields_Handler', 'intercept');
        Typecho_Plugin::factory('Widget_Contents_Page_Edit')->fields = array('MiraiCore_Fields_Handler', 'intercept');

        Typecho_Plugin::factory('Widget_Contents_Post_Edit')->finishSave = array('MiraiCore_Fields_Handler', 'handleSave');
        Typecho_Plugin::factory('Widget_Contents_Page_Edit')->finishSave = array('MiraiCore_Fields_Handler', 'handleSave');
        Typecho_Plugin::factory('Widget_Contents_Post_Edit')->finishPublish = array('MiraiCore_Fields_Handler', 'handleSave');
        Typecho_Plugin::factory('Widget_Contents_Page_Edit')->finishPublish = array('MiraiCore_Fields_Handler', 'handleSave');

        Typecho_Plugin::factory('index.php')->begin = array('MiraiCore_Plugin', 'interceptIndexBegin');
        Typecho_Plugin::factory('Widget_Archive')->footer = array('MiraiCore_Plugin', 'onArchiveFooter');
        Typecho_Plugin::factory('Widget_Logout')->action = array('MiraiCore_Plugin', 'handleLogout');
        Typecho_Plugin::factory('Widget_User')->loginSucceed = array('MiraiCore_Ban_Service', 'onLoginSucceed');
        Typecho_Plugin::factory('Widget_User')->simpleLoginSucceed = array('MiraiCore_Ban_Service', 'onSimpleLoginSucceed');

        Typecho_Plugin::factory('admin/header.php')->header = array('MiraiCore_Plugin', 'renderHeader');
        Typecho_Plugin::factory('admin/footer.php')->begin = array('MiraiCore_Ban_Service', 'renderManageUsersActions');
        Typecho_Plugin::factory('admin/footer.php')->end = array('MiraiCore_Plugin', 'renderFooter');
        Typecho_Plugin::factory('admin/common.php')->begin = array('MiraiCore_Plugin', 'handleAdminBegin');

        $miraiMenuIndex = Helper::addMenu('Mirai');
        Helper::addPanel($miraiMenuIndex, 'MiraiCore/Orders/manage-orders.php', '订单管理', '管理订单', 'administrator');
        Helper::addPanel($miraiMenuIndex, 'MiraiCore/Withdrawals/manage-withdrawals.php', '提现管理', '管理提现申请', 'administrator');
        Helper::addPanel($miraiMenuIndex, 'MiraiCore/Points/manage-points.php', '积分管理', '管理积分记录与调整', 'administrator');
        Helper::addPanel($miraiMenuIndex, 'MiraiCore/Referral/manage-referral.php', '返佣管理', '管理推广返佣', 'administrator');
        Helper::addPanel($miraiMenuIndex, 'MiraiCore/InviteCode/manage-invite-codes.php', '邀请码管理', '管理注册邀请码', 'administrator');
        Helper::addPanel($miraiMenuIndex, 'MiraiCore/Level/manage-level.php', '等级管理', '管理用户等级', 'administrator');
        Helper::addPanel($miraiMenuIndex, 'MiraiCore/Links/manage-links.php', '友情链接', '管理友情链接', 'administrator');
        Helper::addPanel($miraiMenuIndex, 'MiraiCore/Links/manage-categories.php', '链接分类', '管理链接分类', 'administrator', true);
        Helper::addPanel($miraiMenuIndex, 'MiraiCore/OpenList/manage-openlist.php', 'OpenList资源', '管理OpenList资源配置', 'administrator');
        Helper::addPanel($miraiMenuIndex, 'MiraiCore/Sitemap/manage-sitemap.php', '网站地图', '管理网站地图', 'administrator');
        Helper::addPanel($miraiMenuIndex, 'MiraiCore/Crawler/manage-crawler.php', '爬虫记录', '查看爬虫访问记录', 'administrator');
        Helper::addPanel($miraiMenuIndex, 'MiraiCore/Stats/manage-stats.php', '阅读统计', '查看文章阅读数据统计', 'administrator');
        Helper::addPanel($miraiMenuIndex, 'MiraiCore/Logs/manage-logs.php', '操作日志', '查看并管理主题、后台及用户中心全部日志', 'administrator');
        Helper::addAction('links-submit', 'MiraiCore_Links_Action');
        Helper::addAction('miraicrawler-process', 'MiraiCore_Crawler_Action');
        Helper::addAction('miraicorerepairdb', 'MiraiCore_RepairDb_Action');
        Helper::addAction('miraicoresitemap', 'MiraiCore_Sitemap_Action');
        Helper::addAction('mirai-orders', 'MiraiCore_Orders_Action');
        Helper::addAction('mirai-withdrawals', 'MiraiCore_Withdrawals_Action');
        Helper::addAction('mirai-links', 'MiraiCore_Links_Batch_Action');
        Helper::addAction('mirai-wechat', 'MiraiCore_Wechat_Action');
        Helper::addAction('mirai-update', 'MiraiCore_Update_Action');
        Helper::addAction('mirai-invite-codes', 'MiraiCore_InviteCode_Action');
        Helper::addAction('mirai-openlist', 'MiraiCore_OpenList_Action');
        Helper::addAction('mirai-ban', 'MiraiCore_Ban_Action');
        Helper::addAction('mirai-stats', 'MiraiCore_Stats_Action');
        Helper::addAction('mirai-2fa', 'MiraiCore_TwoFactor_Action');
        Helper::addAction('mirai-logs', 'MiraiCore_Logs_Action');

        self::loadThemeFile('migration.php', 'common/mysql');
        if (function_exists('Mirai_checkDatabase')) {
            Mirai_checkDatabase();
        }

        return _t('Mirai 核心组件已激活');
    }

    public static function deactivate()
    {
        $panelTable = Helper::options()->panelTable;
        $parentMenus = empty($panelTable['parent']) ? [] : $panelTable['parent'];
        $menuIndex = array_search('Mirai', $parentMenus);
        
        if ($menuIndex !== false) {
            if (isset($panelTable['child'][$menuIndex + 10])) {
                unset($panelTable['child'][$menuIndex + 10]);
            }
            unset($panelTable['parent'][$menuIndex]);
            Helper::setOption('panelTable', $panelTable);
        }
        
        Helper::removeAction('links-submit');
        Helper::removeAction('miraicrawler-process');
        Helper::removeAction('miraicorerepairdb');
        Helper::removeAction('miraicoresitemap');
        Helper::removeAction('mirai-orders');
        Helper::removeAction('mirai-withdrawals');
        Helper::removeAction('mirai-links');
        Helper::removeAction('mirai-wechat');
        Helper::removeAction('mirai-update');
        Helper::removeAction('mirai-invite-codes');
        Helper::removeAction('mirai-openlist');
        Helper::removeAction('mirai-ban');
        Helper::removeAction('mirai-stats');
        Helper::removeAction('mirai-2fa');
        Helper::removeAction('mirai-logs');
    }
    
    public static function config(Typecho_Widget_Helper_Form $form){}

    public static function personalConfig(Typecho_Widget_Helper_Form $form){}

    public static function handleLogout()
    {
        $user = Typecho_Widget::widget('Widget_User');
        if ($user->hasLogin()) {
            MiraiCore_Logs_Hook::logEvent(
                'user_center',
                'auth',
                'logout',
                '用户退出登录：' . (string)$user->name,
                [
                    'level' => 'info',
                    'status' => 'success',
                    'uid' => (int)$user->uid,
                    'username' => (string)$user->name,
                    'screen_name' => (string)$user->screenName,
                    'user_group' => (string)$user->group,
                    'target_type' => 'user',
                    'target_id' => (string)(int)$user->uid,
                ]
            );
        }
        $user->logout();
        if (session_status() === PHP_SESSION_ACTIVE) {
            $miraiKeys = array_filter(array_keys($_SESSION), function($k) {
                return strpos($k, 'mirai_') === 0;
            });
            foreach ($miraiKeys as $key) {
                unset($_SESSION[$key]);
            }
        }
        @session_destroy();
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
            session_regenerate_id(true);
        }
        header('Location: /');
        exit;
    }

    public static function interceptIndexBegin()
    {
        MiraiCore_Logs_Hook::bootstrap('index');
        MiraiCore_Ban_Service::guard();
        require_once __DIR__ . '/VIP/Action.php';
        MiraiCore_Auth::blockNativeRegister();
        MiraiCore_TwoFactor_Admin::handleIndexBegin();
        MiraiCore_VIP_Action::interceptIndexBegin();
        MiraiCore_Balance_Action::interceptIndexBegin();

        MiraiCore_Auth::interceptAuth();

        if (defined('__TYPECHO_DEBUG__') && __TYPECHO_DEBUG__) {
            set_exception_handler(function (\Throwable $exception) {
                \Typecho\Response::getInstance()->clean();
                ob_end_clean();

                ob_start(function ($content) {
                    \Typecho\Response::getInstance()->sendHeaders();
                    return $content;
                });

                if (404 == $exception->getCode()) {
                    \Widget\ExceptionHandle::alloc();
                } else {
                    echo '<pre><code>';
                    echo '<h1>' . htmlspecialchars($exception->getMessage()) . '</h1>';
                    echo htmlspecialchars($exception->__toString());
                    echo '</code></pre>';
                }

                exit;
            });
        }
    }

    public static function onArchiveFooter($archive)
    {
        MiraiCore_Auth::onArchiveFooter($archive);
        MiraiCore_OpenList_Action::renderAssets($archive);
        MiraiCore_Stats_Service::renderBeacon($archive);
    }

    public static function handleAdminBegin()
    {
        MiraiCore_Logs_Hook::bootstrap('admin');
        MiraiCore_Ban_Service::guard();
        MiraiCore_UserSearch::register();
        MiraiCore_Auth::blockNativeRegister();
        MiraiCore_Auth::interceptAdminAccess();
        MiraiCore_TwoFactor_Admin::handleAdminBegin();
        $user = Typecho_Widget::widget('Widget_User');
        if ($user->hasLogin() && $user->pass('administrator', true)) {
            MiraiCore_Logs_Service::ensureRegistered();
        }
        if (self::isActionRequest()) {
            return;
        }
        MiraiCore_Database_Service::checkOnAdminLogin();
        self::renderAdminScript();
        self::renderWechatAssets();
    }

    public static function renderFooter()
    {
        MiraiCore_TagSlugStatus::render();
        require_once __DIR__ . '/VIP/Action.php';
        MiraiCore_VIP_Action::renderFooter();
        MiraiCore_Balance_Action::renderFooter();
        MiraiCore_OpenList_Action::renderAssets();
        MiraiCore_TwoFactor_Admin::renderFooter();
    }

    public static function renderHeader($header)
    {
        $cssUrl = defined('__TYPECHO_PLUGIN_URL__') ? __TYPECHO_PLUGIN_URL__ . '/MiraiCore/assets/css/mirai.css' : '/usr/plugins/MiraiCore/assets/css/mirai.css';
        return $header . '<link rel="stylesheet" type="text/css" href="' . $cssUrl . '" />';
    }

    public static function renderAdminScript()
    {
        if (self::isActionRequest()) {
            return;
        }

        $adminPath = '/' . trim((string)__TYPECHO_ADMIN_DIR__, '/');
        if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_NAME']) && strpos((string)$_SERVER['SCRIPT_NAME'], $adminPath . '/') !== false) {
            $options = Typecho_Widget::widget('Widget_Options');
            $security = Typecho_Widget::widget('Widget_Security');
            $actionBase = rtrim((string)$options->index, '/');
            if ($actionBase === '' || strpos($actionBase, 'index.php') === false) {
                $actionBase = rtrim((string)$options->siteUrl, '/') . '/index.php';
            }
            $updateCheckUrl = $actionBase . '/action/mirai-update?do=check-update';
            $updateDoUrl = $actionBase . '/action/mirai-update?do=do-update';
            $updateToken = $security->getToken('mirai-update');

            $builder = '(function(){' .
                'window.MIRAI_UPDATE_CONFIG={checkUrl:\'' . $updateCheckUrl . '\',doUrl:\'' . $updateDoUrl . '\',token:\'' . $updateToken . '\'};' .
            '})();';

            $jsUrl = defined('__TYPECHO_PLUGIN_URL__') ? __TYPECHO_PLUGIN_URL__ . '/MiraiCore/assets/js/update.js' : '/usr/plugins/MiraiCore/assets/js/update.js';
            $jsVersion = @filemtime(__DIR__ . '/assets/js/update.js');
            if ($jsVersion) {
                $jsUrl .= '?v=' . rawurlencode((string)$jsVersion);
            }

            echo '<script>' . $builder . '</script>';
            echo '<script src="' . $jsUrl . '"></script>';
        }
    }

    public static function renderWechatAssets()
    {
        if (self::isActionRequest()) {
            return;
        }

        MiraiCore_Wechat_Action::renderAssets();
    }

    private static function isActionRequest()
    {
        $uri = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI'] : '';
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return false;
        }

        return preg_match('#/(index\.php/)?action/[^/]+$#', '/' . trim($path, '/')) === 1;
    }

    public static function loadThemeFile($file, $subdir = '')
    {
        try {
            if (strpos($file, '..') !== false || strpos($file, "\0") !== false) {
                return false;
            }
            if (!empty($subdir) && (strpos($subdir, '..') !== false || strpos($subdir, "\0") !== false)) {
                return false;
            }
            $options = Typecho_Widget::widget('Widget_Options');
            $themeDir = basename((string)$options->theme);
            $themeBase = __TYPECHO_ROOT_DIR__ . '/usr/themes/' . $themeDir . '/';

            if (!empty($subdir)) {
                $path = $themeBase . $subdir . '/' . $file;
            } else {
                $path = $themeBase . $file;
            }
            
            if (file_exists($path)) {
                require_once $path;
                return true;
            }
        } catch (Exception $e) {
        }
        
        return false;
    }

    public static function uploadHandle($file)
    {
        self::loadThemeFile('functions.php', 'common');
        if (self::loadThemeFile('upload.php', 'modules') && function_exists('Mirai_uploadHandle')) {
            $result = Mirai_uploadHandle($file);
            if (class_exists('MiraiCore_Logs_Hook')) {
                MiraiCore_Logs_Hook::addEvent('mirai_upload', [
                    'name' => isset($file['name']) ? (string)$file['name'] : '',
                    'size' => isset($file['size']) ? (int)$file['size'] : 0,
                    'mime' => isset($file['mime']) ? (string)$file['mime'] : '',
                    'ok' => $result !== false,
                    'path' => is_array($result) ? (string)($result['path'] ?? '') : '',
                ]);
            }
            return $result;
        }
        return false;
    }

    public static function modifyHandle($content, $file)
    {
        self::loadThemeFile('functions.php', 'common');
        if (self::loadThemeFile('upload.php', 'modules') && function_exists('Mirai_modifyHandle')) {
            $result = Mirai_modifyHandle($content, $file);
            if (class_exists('MiraiCore_Logs_Hook')) {
                MiraiCore_Logs_Hook::addEvent('mirai_upload_modify', [
                    'cid' => is_array($content) ? (int)($content['cid'] ?? 0) : 0,
                    'name' => isset($file['name']) ? (string)$file['name'] : '',
                    'ok' => $result !== false,
                ]);
            }
            return $result;
        }
        return false;
    }

    public static function deleteHandle($content)
    {
        self::loadThemeFile('functions.php', 'common');
        if (self::loadThemeFile('upload.php', 'modules') && function_exists('Mirai_deleteHandle')) {
            $result = Mirai_deleteHandle($content);
            if (class_exists('MiraiCore_Logs_Hook')) {
                MiraiCore_Logs_Hook::addEvent('mirai_upload_delete', [
                    'cid' => is_array($content) ? (int)($content['cid'] ?? 0) : 0,
                    'path' => is_array($content) ? (string)($content['attachment']->path ?? '') : '',
                    'ok' => (bool)$result,
                ]);
            }
            return $result;
        }
        return false;
    }

    public static function triggerSeoPush($contents, $widget)
    {
        self::loadThemeFile('functions.php', 'common');
        if (function_exists('Mirai_seoPushOnSave')) {
            Mirai_seoPushOnSave($contents, $widget);
        }
    }

    public static function triggerOnPublish($contents, $widget)
    {
        self::loadThemeFile('functions.php', 'common');
        if (function_exists('Mirai_onFinishPublish')) {
            Mirai_onFinishPublish($contents, $widget);
        }
    }
}