<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

class MiraiCore_Logs_Service
{
    const TABLE_NAME = 'mirai_logs';
    const PANEL_FILE = 'MiraiCore/Logs/manage-logs.php';
    const PANEL_TITLE = '操作日志';
    const PANEL_SUBTITLE = '查看并管理主题、后台及用户中心全部日志';
    const ACTION_NAME = 'mirai-logs';
    const MAX_JSON_LENGTH = 30000;
    const MAX_STRING_LENGTH = 4000;

    private static $ensured = false;
    private static $registered = false;
    private static $isWriting = false;

    public static function getTimezoneOffset()
    {
        try {
            $options = Typecho_Widget::widget('Widget_Options');
            if ($options && isset($options->timezone)) {
                return (int)$options->timezone;
            }
        } catch (Throwable $e) {
        }
        try {
            $db = Typecho_Db::get();
            $row = $db->fetchRow($db->select('value')->from('table.options')->where('name = ?', 'timezone')->limit(1));
            if ($row && isset($row['value'])) {
                return (int)$row['value'];
            }
        } catch (Throwable $e) {
        }
        return 0;
    }

    public static function formatTime($timestamp, $format = 'Y-m-d H:i:s')
    {
        $ts = (int)$timestamp;
        if ($ts <= 0) {
            return '-';
        }
        return gmdate($format, $ts + self::getTimezoneOffset());
    }

    public static function siteDateToTimestamp($dateStr, $endOfDay = false)
    {
        $dateStr = trim((string)$dateStr);
        if ($dateStr === '') {
            return false;
        }
        $offset = self::getTimezoneOffset();
        if (strlen($dateStr) === 10 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
            $timePart = $endOfDay ? '23:59:59' : '00:00:00';
            $utcTs = strtotime($dateStr . ' ' . $timePart . ' UTC');
            return $utcTs === false ? false : ($utcTs - $offset);
        }
        $utcTs = strtotime($dateStr . ' UTC');
        return $utcTs === false ? false : ($utcTs - $offset);
    }

    public static function getTableName()
    {
        return Typecho_Db::get()->getPrefix() . self::TABLE_NAME;
    }

    public static function ensureSchema()
    {
        if (self::$ensured) {
            return;
        }

        try {
            $db = Typecho_Db::get();
            $adapter = $db->getAdapter();
            $driver = $adapter->getDriver();
            $table = $db->getPrefix() . self::TABLE_NAME;

            if ($driver === 'mysql') {
                $db->query(
                    "CREATE TABLE IF NOT EXISTS `{$table}` ("
                    . "`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,"
                    . "`trace_id` varchar(32) NOT NULL DEFAULT '' COMMENT '请求追踪ID',"
                    . "`source` varchar(32) NOT NULL DEFAULT '' COMMENT '来源: admin/theme_admin/user_center/theme/payment/plugin',"
                    . "`module` varchar(64) NOT NULL DEFAULT '' COMMENT '模块标识',"
                    . "`action` varchar(64) NOT NULL DEFAULT '' COMMENT '操作标识',"
                    . "`level` varchar(16) NOT NULL DEFAULT 'info' COMMENT '级别: info/warning/error',"
                    . "`status` varchar(16) NOT NULL DEFAULT 'success' COMMENT '结果状态: success/failed/warning',"
                    . "`uid` int(10) unsigned NOT NULL DEFAULT 0 COMMENT '操作用户ID',"
                    . "`username` varchar(64) NOT NULL DEFAULT '' COMMENT '用户名',"
                    . "`screen_name` varchar(64) NOT NULL DEFAULT '' COMMENT '昵称',"
                    . "`user_group` varchar(32) NOT NULL DEFAULT '' COMMENT '用户组',"
                    . "`target_type` varchar(32) NOT NULL DEFAULT '' COMMENT '目标类型',"
                    . "`target_id` varchar(64) NOT NULL DEFAULT '' COMMENT '目标ID',"
                    . "`method` varchar(16) NOT NULL DEFAULT 'GET' COMMENT 'HTTP方法',"
                    . "`url` varchar(1000) NOT NULL DEFAULT '' COMMENT '请求URL/路径',"
                    . "`referer` varchar(1000) NOT NULL DEFAULT '' COMMENT '来源页面',"
                    . "`ip` varchar(64) NOT NULL DEFAULT '' COMMENT '客户端IP',"
                    . "`ip_raw` varchar(64) NOT NULL DEFAULT '' COMMENT '原始REMOTE_ADDR',"
                    . "`user_agent` varchar(500) NOT NULL DEFAULT '' COMMENT 'User-Agent',"
                    . "`http_code` smallint(5) unsigned NOT NULL DEFAULT 200 COMMENT 'HTTP状态码',"
                    . "`duration_ms` int(10) unsigned NOT NULL DEFAULT 0 COMMENT '耗时(毫秒)',"
                    . "`message` varchar(500) NOT NULL DEFAULT '' COMMENT '日志摘要说明',"
                    . "`params` longtext DEFAULT NULL COMMENT '请求参数JSON(已脱敏)',"
                    . "`response` mediumtext DEFAULT NULL COMMENT '响应/结果JSON(已脱敏)',"
                    . "`context` longtext DEFAULT NULL COMMENT '详细上下文/变更对比JSON',"
                    . "`created` int(10) unsigned NOT NULL DEFAULT 0 COMMENT '记录时间戳',"
                    . "PRIMARY KEY (`id`),"
                    . "KEY `idx_created` (`created`),"
                    . "KEY `idx_source_created` (`source`, `created`),"
                    . "KEY `idx_module_action` (`module`, `action`),"
                    . "KEY `idx_level_created` (`level`, `created`),"
                    . "KEY `idx_status` (`status`),"
                    . "KEY `idx_uid_created` (`uid`, `created`),"
                    . "KEY `idx_ip` (`ip`),"
                    . "KEY `idx_trace_id` (`trace_id`),"
                    . "KEY `idx_target` (`target_type`, `target_id`)"
                    . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Mirai全局统一日志表';"
                );
            } elseif ($driver === 'sqlite') {
                $db->query(
                    "CREATE TABLE IF NOT EXISTS \"{$table}\" ("
                    . "\"id\" INTEGER PRIMARY KEY AUTOINCREMENT,"
                    . "\"trace_id\" TEXT NOT NULL DEFAULT '',"
                    . "\"source\" TEXT NOT NULL DEFAULT '',"
                    . "\"module\" TEXT NOT NULL DEFAULT '',"
                    . "\"action\" TEXT NOT NULL DEFAULT '',"
                    . "\"level\" TEXT NOT NULL DEFAULT 'info',"
                    . "\"status\" TEXT NOT NULL DEFAULT 'success',"
                    . "\"uid\" INTEGER NOT NULL DEFAULT 0,"
                    . "\"username\" TEXT NOT NULL DEFAULT '',"
                    . "\"screen_name\" TEXT NOT NULL DEFAULT '',"
                    . "\"user_group\" TEXT NOT NULL DEFAULT '',"
                    . "\"target_type\" TEXT NOT NULL DEFAULT '',"
                    . "\"target_id\" TEXT NOT NULL DEFAULT '',"
                    . "\"method\" TEXT NOT NULL DEFAULT 'GET',"
                    . "\"url\" TEXT NOT NULL DEFAULT '',"
                    . "\"referer\" TEXT NOT NULL DEFAULT '',"
                    . "\"ip\" TEXT NOT NULL DEFAULT '',"
                    . "\"ip_raw\" TEXT NOT NULL DEFAULT '',"
                    . "\"user_agent\" TEXT NOT NULL DEFAULT '',"
                    . "\"http_code\" INTEGER NOT NULL DEFAULT 200,"
                    . "\"duration_ms\" INTEGER NOT NULL DEFAULT 0,"
                    . "\"message\" TEXT NOT NULL DEFAULT '',"
                    . "\"params\" TEXT DEFAULT NULL,"
                    . "\"response\" TEXT DEFAULT NULL,"
                    . "\"context\" TEXT DEFAULT NULL,"
                    . "\"created\" INTEGER NOT NULL DEFAULT 0"
                    . ")"
                );
                $db->query("CREATE INDEX IF NOT EXISTS \"idx_{$table}_created\" ON \"{$table}\" (\"created\")");
                $db->query("CREATE INDEX IF NOT EXISTS \"idx_{$table}_source\" ON \"{$table}\" (\"source\", \"created\")");
                $db->query("CREATE INDEX IF NOT EXISTS \"idx_{$table}_module\" ON \"{$table}\" (\"module\", \"action\")");
                $db->query("CREATE INDEX IF NOT EXISTS \"idx_{$table}_level\" ON \"{$table}\" (\"level\", \"created\")");
                $db->query("CREATE INDEX IF NOT EXISTS \"idx_{$table}_uid\" ON \"{$table}\" (\"uid\", \"created\")");
                $db->query("CREATE INDEX IF NOT EXISTS \"idx_{$table}_ip\" ON \"{$table}\" (\"ip\")");
            } elseif ($driver === 'pgsql') {
                $db->query(
                    "CREATE TABLE IF NOT EXISTS \"{$table}\" ("
                    . "\"id\" BIGSERIAL PRIMARY KEY,"
                    . "\"trace_id\" VARCHAR(32) NOT NULL DEFAULT '',"
                    . "\"source\" VARCHAR(32) NOT NULL DEFAULT '',"
                    . "\"module\" VARCHAR(64) NOT NULL DEFAULT '',"
                    . "\"action\" VARCHAR(64) NOT NULL DEFAULT '',"
                    . "\"level\" VARCHAR(16) NOT NULL DEFAULT 'info',"
                    . "\"status\" VARCHAR(16) NOT NULL DEFAULT 'success',"
                    . "\"uid\" INTEGER NOT NULL DEFAULT 0,"
                    . "\"username\" VARCHAR(64) NOT NULL DEFAULT '',"
                    . "\"screen_name\" VARCHAR(64) NOT NULL DEFAULT '',"
                    . "\"user_group\" VARCHAR(32) NOT NULL DEFAULT '',"
                    . "\"target_type\" VARCHAR(32) NOT NULL DEFAULT '',"
                    . "\"target_id\" VARCHAR(64) NOT NULL DEFAULT '',"
                    . "\"method\" VARCHAR(16) NOT NULL DEFAULT 'GET',"
                    . "\"url\" VARCHAR(1000) NOT NULL DEFAULT '',"
                    . "\"referer\" VARCHAR(1000) NOT NULL DEFAULT '',"
                    . "\"ip\" VARCHAR(64) NOT NULL DEFAULT '',"
                    . "\"ip_raw\" VARCHAR(64) NOT NULL DEFAULT '',"
                    . "\"user_agent\" VARCHAR(500) NOT NULL DEFAULT '',"
                    . "\"http_code\" SMALLINT NOT NULL DEFAULT 200,"
                    . "\"duration_ms\" INTEGER NOT NULL DEFAULT 0,"
                    . "\"message\" VARCHAR(500) NOT NULL DEFAULT '',"
                    . "\"params\" TEXT DEFAULT NULL,"
                    . "\"response\" TEXT DEFAULT NULL,"
                    . "\"context\" TEXT DEFAULT NULL,"
                    . "\"created\" INTEGER NOT NULL DEFAULT 0"
                    . ")"
                );
                $db->query("CREATE INDEX IF NOT EXISTS \"idx_{$table}_created\" ON \"{$table}\" (\"created\")");
                $db->query("CREATE INDEX IF NOT EXISTS \"idx_{$table}_source\" ON \"{$table}\" (\"source\", \"created\")");
                $db->query("CREATE INDEX IF NOT EXISTS \"idx_{$table}_module\" ON \"{$table}\" (\"module\", \"action\")");
                $db->query("CREATE INDEX IF NOT EXISTS \"idx_{$table}_level\" ON \"{$table}\" (\"level\", \"created\")");
                $db->query("CREATE INDEX IF NOT EXISTS \"idx_{$table}_uid\" ON \"{$table}\" (\"uid\", \"created\")");
                $db->query("CREATE INDEX IF NOT EXISTS \"idx_{$table}_ip\" ON \"{$table}\" (\"ip\")");
            }

            self::$ensured = true;
        } catch (Throwable $e) {
            error_log('MiraiCore Logs ensureSchema error: ' . $e->getMessage());
        }
    }

    /**
     * 确保后台菜单和 Action 已注册（无需手动禁用/重新启用插件也能立即生效）
     */
    public static function ensureRegistered()
    {
        if (self::$registered || PHP_SAPI === 'cli') {
            return;
        }
        self::$registered = true;

        try {
            $options = Typecho_Widget::widget('Widget_Options');
            $panelTable = $options->panelTable;
            $hasPanel = false;
            $miraiMenuIndex = false;

            $parentMenus = isset($panelTable['parent']) && is_array($panelTable['parent']) ? $panelTable['parent'] : [];
            $childMenus = isset($panelTable['child']) && is_array($panelTable['child']) ? $panelTable['child'] : [];

            $pos = array_search('Mirai', $parentMenus, true);
            if ($pos !== false) {
                $miraiMenuIndex = $pos + 10;
            }

            $encodedPanel = urlencode(self::PANEL_FILE);
            $expectedItemUrl = 'extending.php?panel=' . $encodedPanel;

            foreach ($childMenus as $groupIndex => $items) {
                if (!is_array($items)) {
                    continue;
                }
                foreach ($items as $item) {
                    if (is_array($item) && isset($item[2])) {
                        $itemUrl = (string)$item[2];
                        if ($itemUrl === $expectedItemUrl || strpos(urldecode($itemUrl), self::PANEL_FILE) !== false) {
                            $hasPanel = true;
                            break 2;
                        }
                    }
                }
            }

            if (!$hasPanel && isset($panelTable['file']) && is_array($panelTable['file'])) {
                foreach ($panelTable['file'] as $fileItem) {
                    $fileStr = (string)$fileItem;
                    if ($fileStr === $encodedPanel || urldecode($fileStr) === self::PANEL_FILE) {
                        $hasPanel = true;
                        break;
                    }
                }
            }

            if (!$hasPanel) {
                if ($miraiMenuIndex === false) {
                    $miraiMenuIndex = Helper::addMenu('Mirai');
                }
                Helper::addPanel($miraiMenuIndex, self::PANEL_FILE, self::PANEL_TITLE, self::PANEL_SUBTITLE, 'administrator');
            }

            $actionTable = isset($options->actionTable) && is_array($options->actionTable) ? $options->actionTable : [];
            if (!isset($actionTable[self::ACTION_NAME]) || $actionTable[self::ACTION_NAME] !== 'MiraiCore_Logs_Action') {
                Helper::addAction(self::ACTION_NAME, 'MiraiCore_Logs_Action');
            }
        } catch (Throwable $e) {
            error_log('MiraiCore Logs ensureRegistered error: ' . $e->getMessage());
        }
    }

    public static function resolveClientIp()
    {
        $remoteAddr = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        if (!filter_var($remoteAddr, FILTER_VALIDATE_IP)) {
            return '';
        }
        if (!self::isTrustedProxy($remoteAddr)) {
            return self::cut($remoteAddr, 64);
        }

        $headers = ['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR'];
        foreach ($headers as $key) {
            if (empty($_SERVER[$key])) {
                continue;
            }
            $parts = explode(',', (string)$_SERVER[$key]);
            $ip = trim($parts[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return self::cut($ip, 64);
            }
        }

        return self::cut($remoteAddr, 64);
    }

    private static function isTrustedProxy($ip)
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    public static function resolveIpRaw()
    {
        $raw = isset($_SERVER['REMOTE_ADDR']) ? trim((string)$_SERVER['REMOTE_ADDR']) : '';
        return self::cut($raw, 64);
    }

    public static function resolveUser()
    {
        $info = [
            'uid' => 0,
            'username' => '',
            'screen_name' => '',
            'user_group' => 'guest',
        ];

        try {
            $user = Typecho_Widget::widget('Widget_User');
            if ($user && $user->hasLogin()) {
                $info['uid'] = (int)$user->uid;
                $info['username'] = self::cut((string)$user->name, 64);
                $info['screen_name'] = self::cut((string)$user->screenName, 64);
                $info['user_group'] = self::cut((string)$user->group, 32);
            }
        } catch (Throwable $e) {
        }

        return $info;
    }

    public static function getSourceLabels()
    {
        return [
            'admin' => '系统后台',
            'theme_admin' => '主题后台',
            'user_center' => '用户中心',
            'theme' => '主题前台',
            'payment' => '支付回调',
            'plugin' => '插件接口',
        ];
    }

    public static function getLevelLabels()
    {
        return [
            'info' => '信息',
            'warning' => '警告',
            'error' => '错误',
        ];
    }

    public static function getStatusLabels()
    {
        return [
            'success' => '成功',
            'failed' => '失败',
            'warning' => '警告',
        ];
    }

    public static function getModuleLabels()
    {
        return [
            'auth' => '账号认证', 'system' => '系统', 'media' => '附件', 'comments' => '评论',
            'posts' => '文章', 'pages' => '独立页面', 'categories' => '分类', 'tags' => '标签',
            'options' => '系统设置', 'plugins' => '插件', 'themes' => '主题', 'users' => '用户',
            'profile' => '个人资料', 'backup' => '数据备份', 'ajax' => '后台请求',
            'xmlrpc' => '远程发布', 'service' => '异步服务', 'theme_config' => '主题设置',
            'theme_backup' => '配置备份', 'theme_editor' => '主题文件', 'orders' => '订单',
            'withdrawals' => '提现', 'links' => '友情链接', 'crawler' => '爬虫记录',
            'database' => '数据库', 'sitemap' => '网站地图', 'plugin_update' => '插件更新',
            'invite_code' => '邀请码', 'openlist' => '资源管理', 'user_ban' => '用户封禁',
            'stats' => '阅读统计', 'two_factor' => '双因素认证', 'wechat' => '微信服务',
            'logs' => '操作日志', 'overview' => '用户中心概览', 'interact' => '用户交互',
            'payment' => '支付', 'balance' => '余额', 'points' => '积分', 'vip' => '会员',
            'oauth' => '第三方账号', 'security' => '账号安全', 'notifications' => '通知',
        ];
    }

    public static function getActionLabels()
    {
        return [
            'view' => '浏览', 'submit' => '提交', 'save' => '保存', 'edit' => '编辑',
            'update' => '更新', 'delete' => '删除', 'publish' => '发布', 'mark' => '标记状态',
            'upload' => '上传', 'modify' => '修改', 'login' => '登录', 'logout' => '退出登录',
            'register' => '注册', 'upgrade' => '系统升级', 'general' => '保存基本设置',
            'reading' => '保存阅读设置', 'discussion' => '保存评论设置',
            'permalink' => '保存永久链接设置', 'activate' => '启用', 'deactivate' => '禁用',
            'save_config' => '保存配置', 'change_theme' => '切换主题',
            'update_profile' => '更新个人资料', 'update_password' => '修改密码',
            'write_post' => '投稿或编辑文章', 'delete_logs' => '删除日志',
            'clear_logs' => '清理日志', 'delete_filtered' => '删除筛选日志',
            'clear_before' => '清理历史日志', 'detail' => '查看详情', 'restore' => '恢复',
            'download' => '下载', 'export' => '导出', 'import' => '导入', 'backup' => '备份',
            'request' => '请求', 'action' => '执行操作', 'close' => '关闭',
            'approve' => '审核通过', 'reject' => '拒绝', 'ban' => '封禁', 'unban' => '解封',
            'reset_2fa' => '重置双因素认证', 'check' => '检查', 'process' => '处理',
            'create' => '创建', 'cancel' => '取消', 'query' => '查询', 'send' => '发送',
            'auth_login' => '用户登录', 'auth_register' => '用户注册',
            'auth_2fa_verify' => '双因素登录验证', 'add_payment_order' => '创建支付订单',
            'withdraw_apply' => '申请余额提现', 'mark_publish' => '标记为已发布',
        ];
    }

    public static function getMethodLabels()
    {
        return [
            'GET' => '读取', 'POST' => '提交', 'PUT' => '更新', 'PATCH' => '部分更新',
            'DELETE' => '删除', 'HEAD' => '读取响应头', 'OPTIONS' => '查询支持方式',
        ];
    }

    public static function getTargetTypeLabels()
    {
        return [
            'post' => '内容', 'cid' => '内容', 'user' => '用户', 'uid' => '用户',
            'meta' => '分类或标签', 'mid' => '分类或标签', 'comment' => '评论', 'coid' => '评论',
            'plugin' => '插件', 'theme' => '主题', 'file' => '文件', 'order' => '订单',
            'log' => '日志', 'lid' => '链接',
        ];
    }

    public static function getUserGroupLabels()
    {
        return [
            'administrator' => '管理员', 'editor' => '编辑', 'contributor' => '贡献者',
            'subscriber' => '关注者', 'visitor' => '访客',
        ];
    }

    public static function getContentStatusLabels()
    {
        return [
            'publish' => '已发布', 'draft' => '草稿', 'private' => '私密',
            'waiting' => '待审核', 'pending' => '待审核', 'approved' => '已通过',
            'spam' => '垃圾评论', 'hidden' => '已隐藏', 'delete' => '已删除',
        ];
    }

    /**
     * 递归脱敏并截断敏感字段
     */
    public static function sanitizeData($data, $depth = 0)
    {
        if ($depth > 8) {
            return '[MAX_DEPTH]';
        }

        if (is_string($data)) {
            if (strlen($data) > self::MAX_STRING_LENGTH) {
                if (function_exists('mb_substr')) {
                    return mb_substr($data, 0, self::MAX_STRING_LENGTH, 'UTF-8') . '...[TRUNCATED len=' . strlen($data) . ']';
                }
                return substr($data, 0, self::MAX_STRING_LENGTH) . '...[TRUNCATED len=' . strlen($data) . ']';
            }
            return $data;
        }

        if (is_int($data) || is_float($data) || is_bool($data) || $data === null) {
            return $data;
        }

        if (is_object($data)) {
            $data = (array)$data;
        }

        if (!is_array($data)) {
            return self::cut((string)$data, 500);
        }

        $result = [];
        $count = 0;
        foreach ($data as $key => $value) {
            $count++;
            if ($count > 200) {
                $result['_truncated_keys'] = '超过200个字段，已截断';
                break;
            }
            $keyStr = (string)$key;
            if (self::isSensitiveKey($keyStr)) {
                $result[$keyStr] = self::maskValue($value);
            } else {
                $result[$keyStr] = self::sanitizeData($value, $depth + 1);
            }
        }

        return $result;
    }

    public static function isSensitiveKey($key)
    {
        $lower = strtolower((string)$key);
        if (in_array($lower, ['invite_code', 'invitecode', 'status_code', 'code_type', 'error_code', 'http_code', 'coupon_code', 'order_no'], true)) {
            return false;
        }

        $exactSensitive = [
            'password', 'passwd', 'pwd', 'new_password', 'old_password', 'current_password',
            'secret', 'token', '_token', '_ajax', 'csrf', 'nonce', 'cookie', 'authorization',
            'authcode', 'auth_code', 'recovery_codes', 'totp_secret', 'session', 'session_key',
            'api_key', 'apikey', 'app_secret', 'appsecret', 'access_token', 'refresh_token',
            'private_key', 'mch_key', 'apiclient_key', 'smtp_pass', 'smtppass', 'smtp_password',
            'sign', 'signature', 'sig', 'code', 'corekey', 'license', 'license_key', 'verify_code', 'email_code',
            'sms_code', 'captcha', 'captcha_code', 'twofa_code', 'otp', 'p12', 'cert_pem', 'key_pem',
        ];
        if (in_array($lower, $exactSensitive, true)) {
            return true;
        }

        $patterns = [
            'password', 'passwd', 'secret', 'private_key', 'appsecret', 'apikey', 'api_key',
            'smtp_pass', 'access_token', 'refresh_token', 'recovery_code', 'auth_code',
            'mch_key', 'apiclient_key', 'corekey', 'client_secret', 'cert_key', 'session_key',
        ];
        foreach ($patterns as $pattern) {
            if (strpos($lower, $pattern) !== false) {
                return true;
            }
        }

        return false;
    }

    private static function sanitizeUrl($url)
    {
        $url = (string)$url;
        if ($url === '' || strpos($url, '?') === false) {
            return $url;
        }
        return preg_replace_callback('/([?&])([^=&]+)=([^&]*)/', static function ($match) {
            $key = urldecode($match[2]);
            $baseKey = preg_replace('/\[.*$/', '', $key);
            if (self::isSensitiveKey($key) || self::isSensitiveKey($baseKey)) {
                return $match[1] . $match[2] . '=[MASKED]';
            }
            return $match[0];
        }, $url);
    }

    private static function maskValue($value)
    {
        if (is_array($value)) {
            return '[MASKED_ARRAY count=' . count($value) . ']';
        }
        $str = (string)$value;
        if ($str === '') {
            return '';
        }
        return '******(len:' . strlen($str) . ')';
    }

    public static function summarizeFiles($files)
    {
        if (empty($files) || !is_array($files)) {
            return null;
        }

        $summary = [];
        foreach ($files as $field => $info) {
            if (!is_array($info)) {
                continue;
            }
            if (isset($info['name']) && is_array($info['name'])) {
                $items = [];
                foreach ($info['name'] as $idx => $name) {
                    $err = $info['error'][$idx] ?? UPLOAD_ERR_NO_FILE;
                    if ($err === UPLOAD_ERR_NO_FILE && $name === '') {
                        continue;
                    }
                    $items[] = [
                        'name' => self::cut((string)$name, 200),
                        'type' => self::cut((string)($info['type'][$idx] ?? ''), 100),
                        'size' => (int)($info['size'][$idx] ?? 0),
                        'error' => (int)$err,
                    ];
                }
                if (!empty($items)) {
                    $summary[$field] = $items;
                }
            } else {
                $err = $info['error'] ?? UPLOAD_ERR_NO_FILE;
                if ($err === UPLOAD_ERR_NO_FILE && empty($info['name'])) {
                    continue;
                }
                $summary[$field] = [
                    'name' => self::cut((string)($info['name'] ?? ''), 200),
                    'type' => self::cut((string)($info['type'] ?? ''), 100),
                    'size' => (int)($info['size'] ?? 0),
                    'error' => (int)$err,
                ];
            }
        }

        return !empty($summary) ? $summary : null;
    }

    public static function encodeJson($data, $maxLen = self::MAX_JSON_LENGTH)
    {
        if ($data === null || $data === '' || (is_array($data) && empty($data))) {
            return null;
        }

        if (is_string($data)) {
            return self::cut($data, $maxLen);
        }

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($json === false) {
            return null;
        }
        if (strlen($json) > $maxLen) {
            $truncated = function_exists('mb_substr')
                ? mb_substr($json, 0, $maxLen, 'UTF-8')
                : substr($json, 0, $maxLen);
            return $truncated . '...[TRUNCATED]';
        }
        return $json;
    }

    public static function record(array $entry)
    {
        if (self::$isWriting) {
            return false;
        }

        self::$isWriting = true;
        try {
            self::ensureSchema();
            $db = Typecho_Db::get();
            $table = $db->getPrefix() . self::TABLE_NAME;

            $user = self::resolveUser();
            $uid = isset($entry['uid']) ? max(0, (int)$entry['uid']) : $user['uid'];
            $username = isset($entry['username']) && $entry['username'] !== '' ? (string)$entry['username'] : $user['username'];
            $screenName = isset($entry['screen_name']) && $entry['screen_name'] !== '' ? (string)$entry['screen_name'] : $user['screen_name'];
            $userGroup = isset($entry['user_group']) && $entry['user_group'] !== '' ? (string)$entry['user_group'] : $user['user_group'];

            $source = self::cut((string)($entry['source'] ?? 'theme'), 32);
            $module = self::cut((string)($entry['module'] ?? 'system'), 64);
            $action = self::cut((string)($entry['action'] ?? 'request'), 64);
            $level = (string)($entry['level'] ?? 'info');
            if (!in_array($level, ['info', 'warning', 'error'], true)) {
                $level = 'info';
            }
            $status = (string)($entry['status'] ?? 'success');
            if (!in_array($status, ['success', 'failed', 'warning'], true)) {
                $status = 'success';
            }

            $params = array_key_exists('params', $entry) ? $entry['params'] : null;
            if (is_array($params) || is_object($params)) {
                $params = self::encodeJson(self::sanitizeData($params));
            } elseif (is_string($params)) {
                $params = self::cut($params, self::MAX_JSON_LENGTH);
            } else {
                $params = null;
            }

            $response = array_key_exists('response', $entry) ? $entry['response'] : null;
            if (is_array($response) || is_object($response)) {
                $response = self::encodeJson(self::sanitizeData($response), 16000);
            } elseif (is_string($response)) {
                $response = self::cut($response, 16000);
            } else {
                $response = null;
            }

            $context = array_key_exists('context', $entry) ? $entry['context'] : null;
            if (is_array($context) || is_object($context)) {
                $context = self::encodeJson(self::sanitizeData($context));
            } elseif (is_string($context)) {
                $context = self::cut($context, self::MAX_JSON_LENGTH);
            } else {
                $context = null;
            }

            $row = [
                'trace_id' => self::cut((string)($entry['trace_id'] ?? ''), 32),
                'source' => $source,
                'module' => $module,
                'action' => $action,
                'level' => $level,
                'status' => $status,
                'uid' => $uid,
                'username' => self::cut($username, 64),
                'screen_name' => self::cut($screenName, 64),
                'user_group' => self::cut($userGroup, 32),
                'target_type' => self::cut((string)($entry['target_type'] ?? ''), 32),
                'target_id' => self::cut((string)($entry['target_id'] ?? ''), 64),
                'method' => self::cut(strtoupper((string)($entry['method'] ?? ($_SERVER['REQUEST_METHOD'] ?? 'CLI'))), 16),
                'url' => self::cut(self::sanitizeUrl((string)($entry['url'] ?? ($_SERVER['REQUEST_URI'] ?? ''))), 1000),
                'referer' => self::cut(self::sanitizeUrl((string)($entry['referer'] ?? ($_SERVER['HTTP_REFERER'] ?? ''))), 1000),
                'ip' => self::cut((string)($entry['ip'] ?? self::resolveClientIp()), 64),
                'ip_raw' => self::cut((string)($entry['ip_raw'] ?? self::resolveIpRaw()), 64),
                'user_agent' => self::cut((string)($entry['user_agent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? '')), 500),
                'http_code' => max(0, min(999, (int)($entry['http_code'] ?? 200))),
                'duration_ms' => max(0, (int)($entry['duration_ms'] ?? 0)),
                'message' => self::cut((string)($entry['message'] ?? ''), 500),
                'params' => $params,
                'response' => $response,
                'context' => $context,
                'created' => isset($entry['created']) ? (int)$entry['created'] : time(),
            ];

            $db->query($db->insert($table)->rows($row));
            return true;
        } catch (Throwable $e) {
            error_log('MiraiCore Logs write error: ' . $e->getMessage());
            return false;
        } finally {
            self::$isWriting = false;
        }
    }

    public static function getStats()
    {
        $defaults = [
            'today' => 0,
            'total' => 0,
            'errors' => 0,
            'admin' => 0,
            'theme_admin' => 0,
            'user_center' => 0,
            'writes' => 0,
        ];

        try {
            self::ensureSchema();
            $db = Typecho_Db::get();
            $table = $db->getPrefix() . self::TABLE_NAME;
            $todayDate = self::formatTime(time(), 'Y-m-d');
            $todayStart = self::siteDateToTimestamp($todayDate, false);
            if ($todayStart === false) {
                $todayStart = strtotime(date('Y-m-d 00:00:00'));
            }

            $row = $db->fetchRow($db->query(
                "SELECT "
                . "COUNT(*) AS total, "
                . "SUM(CASE WHEN `created` >= {$todayStart} THEN 1 ELSE 0 END) AS today, "
                . "SUM(CASE WHEN `level` IN ('error', 'warning') OR `status` = 'failed' THEN 1 ELSE 0 END) AS errors, "
                . "SUM(CASE WHEN `source` = 'admin' THEN 1 ELSE 0 END) AS admin_cnt, "
                . "SUM(CASE WHEN `source` = 'theme_admin' THEN 1 ELSE 0 END) AS theme_admin_cnt, "
                . "SUM(CASE WHEN `source` = 'user_center' THEN 1 ELSE 0 END) AS user_center_cnt, "
                . "SUM(CASE WHEN `method` IN ('POST', 'PUT', 'PATCH', 'DELETE') THEN 1 ELSE 0 END) AS writes "
                . "FROM `{$table}`"
            ));

            if (is_array($row)) {
                $defaults['today'] = (int)($row['today'] ?? 0);
                $defaults['total'] = (int)($row['total'] ?? 0);
                $defaults['errors'] = (int)($row['errors'] ?? 0);
                $defaults['admin'] = (int)($row['admin_cnt'] ?? 0);
                $defaults['theme_admin'] = (int)($row['theme_admin_cnt'] ?? 0);
                $defaults['user_center'] = (int)($row['user_center_cnt'] ?? 0);
                $defaults['writes'] = (int)($row['writes'] ?? 0);
            }
        } catch (Throwable $e) {
        }

        return $defaults;
    }

    public static function getAnalytics($days = 7)
    {
        $days = max(3, min(30, (int)$days));
        $offset = self::getTimezoneOffset();
        $todayStr = self::formatTime(time(), 'Y-m-d');
        $todayStart = self::siteDateToTimestamp($todayStr, false);
        if ($todayStart === false) {
            $todayStart = time() - 86400;
        }
        $rangeStart = $todayStart - (($days - 1) * 86400);

        $dateKeys = [];
        $trendLabels = [];
        $trendMap = [
            'admin' => [],
            'theme_admin' => [],
            'user_center' => [],
            'errors' => [],
            'total' => [],
        ];
        for ($i = $days - 1; $i >= 0; $i--) {
            $dayTs = $todayStart - ($i * 86400);
            $key = self::formatTime($dayTs, 'Y-m-d');
            $dateKeys[] = $key;
            $trendLabels[] = self::formatTime($dayTs, 'm-d');
            foreach ($trendMap as $series => $arr) {
                $trendMap[$series][$key] = 0;
            }
        }

        $sourceCounts = [
            'admin' => 0,
            'theme_admin' => 0,
            'user_center' => 0,
            'payment' => 0,
            'theme' => 0,
            'plugin' => 0,
        ];
        $topModules = [];

        try {
            self::ensureSchema();
            $db = Typecho_Db::get();
            $table = $db->getPrefix() . self::TABLE_NAME;

            $dayBucket = 'FLOOR((`created` + ' . (int)$offset . ') / 86400)';
            $dailyRows = $db->fetchAll($db->query(
                "SELECT {$dayBucket} AS day_bucket, `source`, COUNT(*) AS cnt, "
                . "SUM(CASE WHEN `level` IN ('error', 'warning') OR `status` = 'failed' THEN 1 ELSE 0 END) AS error_cnt "
                . "FROM `{$table}` WHERE `created` >= " . (int)$rangeStart . " GROUP BY day_bucket, `source`"
            ));
            foreach ($dailyRows as $r) {
                $dayKey = gmdate('Y-m-d', ((int)$r['day_bucket']) * 86400);
                if (!isset($trendMap['total'][$dayKey])) {
                    continue;
                }
                $count = (int)($r['cnt'] ?? 0);
                $trendMap['total'][$dayKey] += $count;
                $src = (string)($r['source'] ?? '');
                if (isset($trendMap[$src][$dayKey])) {
                    $trendMap[$src][$dayKey] += $count;
                }
                $trendMap['errors'][$dayKey] += (int)($r['error_cnt'] ?? 0);
            }

            $srcRows = $db->fetchAll($db->query(
                "SELECT `source`, COUNT(*) AS cnt FROM `{$table}` GROUP BY `source`"
            ));
            foreach ($srcRows as $sr) {
                $src = (string)($sr['source'] ?? '');
                if ($src !== '') {
                    $sourceCounts[$src] = (int)($sr['cnt'] ?? 0);
                }
            }

            $modRows = $db->fetchAll($db->query(
                "SELECT `module`, COUNT(*) AS cnt FROM `{$table}` WHERE `module` <> '' GROUP BY `module` ORDER BY cnt DESC LIMIT 8"
            ));
            foreach ($modRows as $mr) {
                $topModules[] = [
                    'module' => (string)$mr['module'],
                    'count' => (int)($mr['cnt'] ?? 0),
                ];
            }
        } catch (Throwable $e) {
        }

        return [
            'trend' => [
                'labels' => $trendLabels,
                'admin' => array_values($trendMap['admin']),
                'theme_admin' => array_values($trendMap['theme_admin']),
                'user_center' => array_values($trendMap['user_center']),
                'errors' => array_values($trendMap['errors']),
                'total' => array_values($trendMap['total']),
            ],
            'sources' => $sourceCounts,
            'top_modules' => $topModules,
        ];
    }

    public static function getFilterOptions()
    {
        $result = ['modules' => [], 'actions' => []];
        try {
            self::ensureSchema();
            $db = Typecho_Db::get();
            $table = $db->getPrefix() . self::TABLE_NAME;
            $mods = $db->fetchAll($db->select('DISTINCT `module` AS val')->from($table)->where('`module` <> ?', '')->order('val', Typecho_Db::SORT_ASC)->limit(200));
            foreach ($mods as $m) {
                if (!empty($m['val'])) {
                    $result['modules'][] = (string)$m['val'];
                }
            }
            $acts = $db->fetchAll($db->select('DISTINCT `action` AS val')->from($table)->where('`action` <> ?', '')->order('val', Typecho_Db::SORT_ASC)->limit(200));
            foreach ($acts as $a) {
                if (!empty($a['val'])) {
                    $result['actions'][] = (string)$a['val'];
                }
            }
        } catch (Throwable $e) {
        }
        return $result;
    }

    private static function normalizeRowForDisplay(array $row)
    {
        if (($row['level'] ?? '') === 'security') {
            $row['level'] = 'info';
        }
        if (($row['status'] ?? '') === 'redirect') {
            $row['status'] = 'success';
        }
        if (($row['action'] ?? '') === 'update_profile' && strpos((string)($row['message'] ?? ''), 'update_profile') !== false) {
            $row['message'] = '更新个人资料（历史日志未记录具体变更）';
        }
        return $row;
    }

    public static function getList(array $filters = [])
    {
        $page = max(1, (int)($filters['page'] ?? 1));
        $perPage = max(10, min(200, (int)($filters['per_page'] ?? 30)));

        try {
            self::ensureSchema();
            $db = Typecho_Db::get();
            $table = $db->getPrefix() . self::TABLE_NAME;

            $countQuery = $db->select('COUNT(*) AS cnt')->from($table);
            $dataQuery = $db->select(
                'id', 'trace_id', 'source', 'module', 'action', 'level', 'status',
                'uid', 'username', 'screen_name', 'user_group', 'target_type', 'target_id',
                'method', 'url', 'ip', 'http_code', 'duration_ms', 'message', 'created'
            )->from($table);

            self::applyFilters($countQuery, $filters);
            self::applyFilters($dataQuery, $filters);

            $countRow = $db->fetchRow($countQuery);
            $total = (int)($countRow['cnt'] ?? 0);
            $totalPages = max(1, (int)ceil($total / $perPage));
            $page = min($page, $totalPages);
            $offset = ($page - 1) * $perPage;

            $dataQuery->order('id', Typecho_Db::SORT_DESC)->offset($offset)->limit($perPage);
            $rows = $db->fetchAll($dataQuery);
            $rows = is_array($rows) ? $rows : [];
            foreach ($rows as &$row) {
                $row = self::normalizeRowForDisplay($row);
            }
            unset($row);

            return [
                'data' => $rows,
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'total_pages' => $totalPages,
            ];
        } catch (Throwable $e) {
            return [
                'data' => [],
                'total' => 0,
                'page' => 1,
                'per_page' => $perPage,
                'total_pages' => 1,
            ];
        }
    }

    public static function getById($id)
    {
        $id = (int)$id;
        if ($id <= 0) {
            return null;
        }
        try {
            self::ensureSchema();
            $db = Typecho_Db::get();
            $table = $db->getPrefix() . self::TABLE_NAME;
            $row = $db->fetchRow($db->select()->from($table)->where('id = ?', $id)->limit(1));
            return is_array($row) ? self::normalizeRowForDisplay($row) : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function deleteByIds(array $ids)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
            return $id > 0;
        })));
        if (empty($ids)) {
            return 0;
        }

        self::ensureSchema();
        $db = Typecho_Db::get();
        $table = $db->getPrefix() . self::TABLE_NAME;
        return (int)$db->query($db->delete($table)->where('id IN ?', $ids));
    }

    public static function deleteByFilter(array $filters = [])
    {
        self::ensureSchema();
        $db = Typecho_Db::get();
        $table = $db->getPrefix() . self::TABLE_NAME;

        $deleteQuery = $db->delete($table);
        if (!self::applyFilters($deleteQuery, $filters)) {
            throw new InvalidArgumentException('缺少有效筛选条件，请重新设置后再删除');
        }
        return (int)$db->query($deleteQuery);
    }

    public static function clearOldRecords($days = 30)
    {
        self::ensureSchema();
        $db = Typecho_Db::get();
        $table = $db->getPrefix() . self::TABLE_NAME;
        $days = (int)$days;

        if ($days === 0) {
            $row = $db->fetchRow($db->select('COUNT(*) AS cnt')->from($table));
            $count = (int)($row['cnt'] ?? 0);
            if ($count > 0) {
                $db->query($db->delete($table));
            }
            return $count;
        }

        $cutoff = time() - (max(1, $days) * 86400);
        return (int)$db->query($db->delete($table)->where('created < ?', $cutoff));
    }

    private static function applyFilters($query, array $filters)
    {
        $hasCondition = false;

        $source = isset($filters['source']) ? trim((string)$filters['source']) : '';
        if ($source !== '') {
            $query->where('`source` = ?', $source);
            $hasCondition = true;
        }

        $level = isset($filters['level']) ? trim((string)$filters['level']) : '';
        if (in_array($level, ['info', 'warning', 'error'], true)) {
            $query->where('`level` = ?', $level);
            $hasCondition = true;
        }

        $status = isset($filters['status']) ? trim((string)$filters['status']) : '';
        if (in_array($status, ['success', 'redirect'], true)) {
            $query->where("`status` IN ('success', 'redirect')");
            $hasCondition = true;
        } elseif (in_array($status, ['failed', 'warning'], true)) {
            $query->where('`status` = ?', $status);
            $hasCondition = true;
        }

        if (!empty($filters['errors_only'])) {
            $query->where('(`level` IN (\'warning\', \'error\') OR `status` = \'failed\')');
            $hasCondition = true;
        }

        $method = isset($filters['method']) ? strtoupper(trim((string)$filters['method'])) : '';
        if ($method !== '') {
            $query->where('`method` = ?', $method);
            $hasCondition = true;
        }

        $module = isset($filters['module']) ? trim((string)$filters['module']) : '';
        if ($module !== '') {
            $query->where('`module` = ?', $module);
            $hasCondition = true;
        }

        $action = isset($filters['action']) ? trim((string)$filters['action']) : '';
        if ($action !== '') {
            $query->where('`action` = ?', $action);
            $hasCondition = true;
        }

        if (isset($filters['uid']) && $filters['uid'] !== '' && is_numeric($filters['uid'])) {
            $query->where('`uid` = ?', max(0, (int)$filters['uid']));
            $hasCondition = true;
        }

        $ip = isset($filters['ip']) ? trim((string)$filters['ip']) : '';
        if ($ip !== '') {
            $query->where('`ip` LIKE ?', '%' . $ip . '%');
            $hasCondition = true;
        }

        $targetType = isset($filters['target_type']) ? trim((string)$filters['target_type']) : '';
        if ($targetType !== '') {
            $query->where('`target_type` = ?', $targetType);
            $hasCondition = true;
        }

        $targetId = isset($filters['target_id']) ? trim((string)$filters['target_id']) : '';
        if ($targetId !== '') {
            $query->where('`target_id` = ?', $targetId);
            $hasCondition = true;
        }

        if (!empty($filters['only_write'])) {
            $query->where('(`method` IN (\'POST\', \'PUT\', \'PATCH\', \'DELETE\') OR `level` IN (\'warning\', \'error\') OR `status` = \'failed\' OR `action` IN (\'delete\', \'close\', \'approve\', \'reject\', \'logout\', \'login\', \'download\', \'restore\', \'backup\', \'ban\', \'unban\', \'reset_2fa\'))');
            $hasCondition = true;
        }

        $dateFrom = isset($filters['date_from']) ? trim((string)$filters['date_from']) : '';
        if ($dateFrom !== '') {
            $tsFrom = self::siteDateToTimestamp($dateFrom, false);
            if ($tsFrom !== false) {
                $query->where('`created` >= ?', $tsFrom);
                $hasCondition = true;
            }
        }

        $dateTo = isset($filters['date_to']) ? trim((string)$filters['date_to']) : '';
        if ($dateTo !== '') {
            $tsTo = self::siteDateToTimestamp($dateTo, true);
            if ($tsTo !== false) {
                $query->where('`created` <= ?', $tsTo);
                $hasCondition = true;
            }
        }

        $keyword = isset($filters['keyword']) ? trim((string)$filters['keyword']) : '';
        if ($keyword !== '') {
            $like = '%' . $keyword . '%';
            $query->where(
                '(`message` LIKE ? OR `url` LIKE ? OR `module` LIKE ? OR `action` LIKE ? OR `username` LIKE ? OR `screen_name` LIKE ? OR `target_id` LIKE ? OR `ip` LIKE ? OR `trace_id` LIKE ? OR `params` LIKE ? OR `response` LIKE ? OR `context` LIKE ?)',
                $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like
            );
            $hasCondition = true;
        }

        return $hasCondition;
    }

    public static function cut($str, $maxLen)
    {
        $str = (string)$str;
        if ($maxLen <= 0 || $str === '') {
            return '';
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($str, 'UTF-8') > $maxLen) {
                return mb_substr($str, 0, $maxLen, 'UTF-8');
            }
            return $str;
        }
        return strlen($str) > $maxLen ? substr($str, 0, $maxLen) : $str;
    }
}
