<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

class MiraiCore_Logs_Hook
{
    const MAX_CAPTURED_OUTPUT = 131072;

    private static $bootstrapped = false;
    private static $hooksRegistered = false;
    private static $shutdownRegistered = false;
    private static $flushed = false;
    private static $skipRequest = false;
    private static $traceId = '';
    private static $startTime = 0.0;
    private static $meta = [];
    private static $events = [];
    private static $eventDedup = [];
    private static $themeConfigBefore = null;
    private static $profileBefore = null;
    private static $profileUid = 0;
    private static $noticeBeforeHash = '';
    private static $explicitUser = null;
    private static $factoryHooksAttached = false;
    private static $statusExplicit = false;
    private static $capturedParams = null;
    private static $shouldCaptureOutput = false;
    private static $capturedOutput = '';
    private static $bufferLevel = 0;

    public static function getTraceId()
    {
        if (self::$traceId === '') {
            try {
                self::$traceId = bin2hex(random_bytes(8));
            } catch (Throwable $e) {
                self::$traceId = substr(md5(uniqid('', true) . mt_rand()), 0, 16);
            }
        }
        return self::$traceId;
    }

    public static function bootstrap($entryPoint = 'index')
    {
        if (PHP_SAPI === 'cli' || self::$bootstrapped) {
            return;
        }
        self::$bootstrapped = true;
        self::$startTime = microtime(true);
        self::$traceId = self::getTraceId();

        self::registerWidgetHooks();

        $classification = self::classifyRequest($entryPoint);
        if (!empty($classification['skip'])) {
            self::$skipRequest = true;
            return;
        }

        self::$meta = $classification;
        self::$capturedParams = self::collectRequestParams();
        self::$noticeBeforeHash = self::getNoticeCookieHash();

        if (self::$meta['source'] === 'theme_admin' && self::$meta['module'] === 'theme_config' && self::$meta['method'] === 'POST') {
            self::$themeConfigBefore = self::readThemeConfigSnapshot();
        }

        if (self::$meta['source'] === 'user_center' && self::$meta['action'] === 'update_profile') {
            $user = Typecho_Widget::widget('Widget_User');
            self::$profileUid = (int)$user->uid;
            self::$profileBefore = self::readUserProfileSnapshot(self::$profileUid);
            if (self::$profileUid > 0) {
                self::$meta['target_type'] = 'user';
                self::$meta['target_id'] = (string)self::$profileUid;
            }
        }

        // 在不修改任何主题/外部文件的前提下，通过外层只读输出缓冲捕获 API JSON 与用户中心表单提示
        if (self::needsOutputCapture($classification)) {
            self::$shouldCaptureOutput = true;
            @ob_start([__CLASS__, 'captureOutputChunk']);
            self::$bufferLevel = ob_get_level();
        }

        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function([__CLASS__, 'flush']);
        }
    }

    public static function captureOutputChunk($buffer)
    {
        if (self::$shouldCaptureOutput && strlen(self::$capturedOutput) < self::MAX_CAPTURED_OUTPUT && is_string($buffer) && $buffer !== '') {
            $remain = self::MAX_CAPTURED_OUTPUT - strlen(self::$capturedOutput);
            self::$capturedOutput .= substr($buffer, 0, $remain);
        }
        return $buffer;
    }

    private static function needsOutputCapture(array $meta)
    {
        // 文件下载不缓冲
        if (isset($_GET['mirai_backup_action']) && $_GET['mirai_backup_action'] === 'download') {
            return false;
        }
        // 所有 mirai_api（主题、用户中心、支付回调、后台主题API），二进制响应除外
        if (isset($_GET['mirai_api']) || isset($_POST['mirai_api'])) {
            $api = (string)($_GET['mirai_api'] ?? $_POST['mirai_api'] ?? '');
            return !in_array($api, ['img_proxy', 'captcha_generate', 'feed', 'feed_atom'], true);
        }
        // 主题配置备份 JSON 操作
        if (!empty($_POST['mirai_backup_action'])) {
            return true;
        }
        // 插件 AJAX Action（排除二进制）
        if (($meta['source'] ?? '') === 'theme_admin' && ($meta['module'] ?? '') !== 'logs') {
            return ($meta['method'] ?? '') === 'POST';
        }
        // 用户中心表单提交与订单删除提示
        if (($meta['source'] ?? '') === 'user_center') {
            if (($meta['method'] ?? '') === 'POST') {
                return true;
            }
            if (($meta['module'] ?? '') === 'orders' && isset($_GET['action']) && $_GET['action'] === 'delete') {
                return true;
            }
        }
        // 支付回调响应体
        if (($meta['source'] ?? '') === 'payment') {
            return true;
        }
        return false;
    }

    public static function registerPluginHooks()
    {
        self::attachFactoryHooks();
    }

    private static function registerWidgetHooks()
    {
        if (self::$hooksRegistered) {
            return;
        }
        self::$hooksRegistered = true;
        self::attachFactoryHooks();
    }

    private static function attachFactoryHooks()
    {
        if (self::$factoryHooksAttached) {
            return;
        }
        self::$factoryHooksAttached = true;

        Typecho_Plugin::factory('Widget_Contents_Post_Edit')->finishSave_90 = [__CLASS__, 'onPostFinishSave'];
        Typecho_Plugin::factory('Widget_Contents_Post_Edit')->finishPublish_90 = [__CLASS__, 'onPostFinishPublish'];
        Typecho_Plugin::factory('Widget_Contents_Post_Edit')->finishMark_90 = [__CLASS__, 'onPostFinishMark'];
        Typecho_Plugin::factory('Widget_Contents_Post_Edit')->finishDelete_90 = [__CLASS__, 'onPostFinishDelete'];

        Typecho_Plugin::factory('Widget_Contents_Page_Edit')->finishSave_90 = [__CLASS__, 'onPageFinishSave'];
        Typecho_Plugin::factory('Widget_Contents_Page_Edit')->finishPublish_90 = [__CLASS__, 'onPageFinishPublish'];
        Typecho_Plugin::factory('Widget_Contents_Page_Edit')->finishMark_90 = [__CLASS__, 'onPageFinishMark'];
        Typecho_Plugin::factory('Widget_Contents_Page_Edit')->finishDelete_90 = [__CLASS__, 'onPageFinishDelete'];

        Typecho_Plugin::factory('Widget_Contents_Attachment_Edit')->finishDelete_90 = [__CLASS__, 'onAttachmentDelete'];

        Typecho_Plugin::factory('Widget_Comments_Edit')->mark_90 = [__CLASS__, 'onCommentMark'];
        Typecho_Plugin::factory('Widget_Comments_Edit')->finishDelete_90 = [__CLASS__, 'onCommentDelete'];
        Typecho_Plugin::factory('Widget_Comments_Edit')->finishEdit_90 = [__CLASS__, 'onCommentEdit'];
        Typecho_Plugin::factory('Widget_Comments_Edit')->finishComment_90 = [__CLASS__, 'onAdminCommentCreate'];

        Typecho_Plugin::factory('Widget_Feedback')->finishComment_90 = [__CLASS__, 'onFeedbackComment'];
        Typecho_Plugin::factory('Widget_Feedback')->finishTrackback_90 = [__CLASS__, 'onFeedbackTrackback'];

        Typecho_Plugin::factory('Widget_Upload')->upload_90 = [__CLASS__, 'onUpload'];
        Typecho_Plugin::factory('Widget_Upload')->modify_90 = [__CLASS__, 'onUploadModify'];

        Typecho_Plugin::factory('Widget_User')->loginSucceed_90 = [__CLASS__, 'onLoginSucceed'];
        Typecho_Plugin::factory('Widget_User')->loginFail_90 = [__CLASS__, 'onLoginFail'];
        Typecho_Plugin::factory('Widget_User')->simpleLoginSucceed_90 = [__CLASS__, 'onSimpleLoginSucceed'];
        Typecho_Plugin::factory('Widget_User')->logout_90 = [__CLASS__, 'onLogout'];

        Typecho_Plugin::factory('Widget_Register')->finishRegister_90 = [__CLASS__, 'onFinishRegister'];

        Typecho_Plugin::factory('Widget_Backup')->export_90 = [__CLASS__, 'onBackupExport'];
        Typecho_Plugin::factory('Widget_Backup')->import_90 = [__CLASS__, 'onBackupImport'];
    }

    public static function setMeta(array $meta)
    {
        if (array_key_exists('status', $meta)) {
            self::$statusExplicit = true;
        }
        foreach ($meta as $k => $v) {
            self::$meta[$k] = $v;
        }
    }

    public static function setSkip($skip = true)
    {
        self::$skipRequest = (bool)$skip;
    }

    public static function addEvent($name, array $data = [])
    {
        $dedupKey = $name . '|' . md5(json_encode($data, JSON_PARTIAL_OUTPUT_ON_ERROR));
        if (isset(self::$eventDedup[$dedupKey])) {
            return;
        }
        self::$eventDedup[$dedupKey] = true;
        self::$events[] = [
            'event' => (string)$name,
            'time' => MiraiCore_Logs_Service::formatTime(time(), 'Y-m-d H:i:s'),
            'data' => MiraiCore_Logs_Service::sanitizeData($data),
        ];
    }

    /**
     * 立即写入一条独立日志（用于关键安全/后台变更子事件或提前 exit 的场景）
     */
    public static function logEvent($source, $module, $action, $message, array $extra = [])
    {
        $durationMs = self::$startTime > 0 ? (int)round((microtime(true) - self::$startTime) * 1000) : 0;
        $entry = array_merge([
            'trace_id' => self::getTraceId(),
            'source' => $source,
            'module' => $module,
            'action' => $action,
            'level' => 'info',
            'status' => 'success',
            'message' => $message,
            'duration_ms' => $durationMs,
            'method' => strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            'url' => (string)($_SERVER['REQUEST_URI'] ?? ''),
            'referer' => (string)($_SERVER['HTTP_REFERER'] ?? ''),
            'http_code' => http_response_code() ?: 200,
        ], $extra);

        if (!isset($entry['params']) && self::$capturedParams !== null) {
            $entry['params'] = self::$capturedParams;
        }

        return MiraiCore_Logs_Service::record($entry);
    }

    /**
     * 解析无侵入捕获到的输出（JSON API / 备份操作 / 用户中心 HTML 提示）
     */
    private static function analyzeCapturedOutput(&$level, &$status, &$message, array &$context)
    {
        $raw = self::$capturedOutput;
        if ($raw === '') {
            return;
        }

        $trimmed = trim($raw);
        $miraiApi = self::getCurrentMiraiApi();

        // 1. JSON 响应解析（mirai_api / backup / MiraiCore Action AJAX）
        $decoded = null;
        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            $tmp = json_decode($trimmed, true);
            if (is_array($tmp)) {
                $decoded = $tmp;
            }
        } elseif (!empty($_POST['mirai_backup_action']) && preg_match('/\{"success".*?\}/s', $trimmed, $m)) {
            $tmp = json_decode($m[0], true);
            if (is_array($tmp)) {
                $decoded = $tmp;
            }
        }

        if ($decoded !== null) {
            self::$meta['response'] = $decoded;
            $isSuccess = true;
            if (array_key_exists('success', $decoded)) {
                $isSuccess = !empty($decoded['success']);
            } elseif (isset($decoded['code'])) {
                $isSuccess = ((int)$decoded['code'] === 0 || (int)$decoded['code'] === 200);
            }
            $respMsg = '';
            if (isset($decoded['msg']) && is_string($decoded['msg'])) {
                $respMsg = $decoded['msg'];
            } elseif (isset($decoded['message']) && is_string($decoded['message'])) {
                $respMsg = $decoded['message'];
            }

            $status = $isSuccess ? 'success' : 'failed';
            if (!$isSuccess && $level === 'info') {
                $level = 'warning';
            }

            if ($miraiApi !== '') {
                $message = self::buildApiMessage($miraiApi, $isSuccess, $respMsg);
                if (!$isSuccess && in_array($miraiApi, ['auth_login', 'auth_2fa_verify', 'auth_register', 'auth_reset_step2', 'user_2fa_disable'], true)) {
                    $level = 'info';
                }
            } elseif ($respMsg !== '') {
                $message = $respMsg;
            }

            // 提取目标 ID
            if (empty(self::$meta['target_id'])) {
                foreach (['order_no', 'cid', 'uid', 'id', 'mid', 'lid'] as $tk) {
                    $val = $_POST[$tk] ?? $_GET[$tk] ?? ($decoded[$tk] ?? ($decoded['data'][$tk] ?? null));
                    if ($val !== null && $val !== '' && !is_array($val)) {
                        self::$meta['target_type'] = $tk === 'order_no' ? 'order' : $tk;
                        self::$meta['target_id'] = (string)$val;
                        break;
                    }
                }
            }
            return;
        }

        // 2. 用户中心 HTML 提示解析（无需改动主题 user/*.php）
        if ((self::$meta['source'] ?? '') === 'user_center') {
            if (preg_match('/<div[^>]+class="[^"]*\b(?:uc-alert|alert)\s+(?:uc-alert-|alert-)(success|error|warning)\b[^"]*"[^>]*>(.*?)<\/div>/is', $raw, $m)) {
                $alertType = strtolower($m[1]);
                $alertText = trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($alertText !== '') {
                    $context['user_center_alert'] = ['type' => $alertType, 'message' => $alertText];
                    $message = ($message !== '' ? $message . ' | ' : '') . $alertText;
                    if ($alertType === 'error') {
                        $status = 'failed';
                        if ($level === 'info') {
                            $level = 'warning';
                        }
                    } elseif ($alertType === 'success') {
                        $status = 'success';
                    }
                }
            }
            // 用户中心发文补充标题
            if ((self::$meta['action'] ?? '') === 'write_post') {
                $postTitle = trim((string)($_POST['title'] ?? ''));
                $postCid = trim((string)($_POST['cid'] ?? ''));
                if ($postCid !== '' && is_numeric($postCid)) {
                    self::$meta['target_type'] = 'post';
                    self::$meta['target_id'] = $postCid;
                }
                if ($postTitle !== '' && strpos($message, $postTitle) === false) {
                    $message = '用户中心投稿/编辑：《' . $postTitle . '》' . ($status === 'failed' ? '（失败）' : '');
                }
            }
            // 用户中心订单删除补充订单号
            if ((self::$meta['module'] ?? '') === 'orders' && isset($_GET['action']) && $_GET['action'] === 'delete' && !empty($_GET['order_no'])) {
                self::$meta['target_type'] = 'order';
                self::$meta['target_id'] = (string)$_GET['order_no'];
            }
            return;
        }

        // 3. 支付回调纯文本响应（如 success / fail）
        if ((self::$meta['source'] ?? '') === 'payment') {
            $shortResp = MiraiCore_Logs_Service::cut($trimmed, 500);
            self::$meta['response'] = $shortResp;
            if (stripos($shortResp, 'fail') !== false || stripos($shortResp, 'error') !== false) {
                $status = 'failed';
                if ($level === 'info') {
                    $level = 'warning';
                }
            }
        }
    }

    public static function flush()
    {
        if (self::$flushed || self::$skipRequest) {
            return;
        }
        self::$flushed = true;

        $durationMs = self::$startTime > 0 ? (int)round((microtime(true) - self::$startTime) * 1000) : 0;
        $httpCode = (int)(http_response_code() ?: 200);

        $level = self::$meta['level'] ?? 'info';
        $status = self::$meta['status'] ?? 'success';
        $message = (string)(self::$meta['message'] ?? '');
        $context = [];

        if (isset(self::$meta['context']) && is_array(self::$meta['context'])) {
            $context = self::$meta['context'];
        }

        // 检查是否为主题备份下载（无缓冲场景）
        if (isset($_GET['mirai_backup_action']) && $_GET['mirai_backup_action'] === 'download') {
            $sentHeaders = implode("\n", headers_list());
            if (stripos($sentHeaders, 'Content-Disposition:') !== false && $httpCode === 200) {
                $status = 'success';
                $message = '下载主题配置备份：' . (string)($_GET['backup_file'] ?? '');
            } else {
                $status = 'failed';
                $level = 'warning';
                $message = '下载主题配置备份失败：' . (string)($_GET['backup_file'] ?? '');
            }
        }

        // 先刷出外层捕获缓冲区，确保在 PHP shutdown 阶段也能拿到完整 API JSON / HTML 提示
        if (self::$shouldCaptureOutput && self::$bufferLevel > 0) {
            while (ob_get_level() >= self::$bufferLevel) {
                @ob_end_flush();
            }
        }

        if (self::$capturedOutput !== '') {
            self::analyzeCapturedOutput($level, $status, $message, $context);
        }

        // 附加业务钩子事件
        if (!empty(self::$events)) {
            $context['events'] = self::$events;
        }

        // 用户资料保存前后差异对比
        if (self::$profileBefore !== null) {
            $after = self::readUserProfileSnapshot(self::$profileUid);
            $rawDiff = is_array($after) ? self::diffArray(self::$profileBefore, $after) : [];
            $fieldLabels = [
                'screenName' => '昵称',
                'mail' => '邮箱',
                'url' => '个人网站',
                'motto' => '个人简介',
                'avatar' => '头像',
                'cover' => '主页背景图',
            ];
            $profileDiff = [];
            $changeParts = [];
            foreach ($rawDiff as $field => $values) {
                if (!isset($fieldLabels[$field])) {
                    continue;
                }
                $label = $fieldLabels[$field];
                $beforeValue = (string)($values['before'] ?? '');
                $afterValue = (string)($values['after'] ?? '');
                $profileDiff[$label] = ['before' => $beforeValue, 'after' => $afterValue];
                if (in_array($field, ['avatar', 'cover'], true)) {
                    $changeParts[] = $label . '已更换';
                } else {
                    $beforeText = $beforeValue === '' ? '空' : MiraiCore_Logs_Service::cut($beforeValue, 24);
                    $afterText = $afterValue === '' ? '空' : MiraiCore_Logs_Service::cut($afterValue, 24);
                    $changeParts[] = $label . '：' . $beforeText . ' → ' . $afterText;
                }
            }
            if (!empty($profileDiff)) {
                $context['profile_diff'] = $profileDiff;
                $message = '更新个人资料：' . implode('；', array_slice($changeParts, 0, 3));
                if (count($changeParts) > 3) {
                    $message .= ' 等' . count($changeParts) . '项';
                }
                if ($status === 'failed') {
                    $message .= '（操作失败）';
                }
            } elseif ($status === 'failed') {
                $message = '更新个人资料失败，未保存字段变更';
                if (!empty($context['user_center_alert']['message'])) {
                    $message .= '：' . $context['user_center_alert']['message'];
                }
            } else {
                $message = '更新个人资料（无字段变更）';
            }
        }

        // 主题配置保存前后差异对比
        if (self::$themeConfigBefore !== null) {
            $after = self::readThemeConfigSnapshot();
            $diff = self::diffArray(self::$themeConfigBefore, $after);
            if (!empty($diff)) {
                $context['config_diff'] = $diff;
                $changedKeys = array_slice(array_keys($diff), 0, 12);
                $suffix = count($diff) > 12 ? ' 等' . count($diff) . '项' : '（' . count($diff) . '项）';
                $message = '保存主题设置，变更：' . implode('、', $changedKeys) . $suffix;
            } else {
                $message = '保存主题设置（无字段变更）';
            }
        }

        // 捕获 PHP 致命错误
        $lastError = error_get_last();
        if (is_array($lastError) && in_array((int)($lastError['type'] ?? 0), [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            $level = 'error';
            $status = 'failed';
            $context['php_error'] = [
                'type' => $lastError['type'],
                'message' => MiraiCore_Logs_Service::cut((string)($lastError['message'] ?? ''), 1000),
                'file' => (string)($lastError['file'] ?? ''),
                'line' => (int)($lastError['line'] ?? 0),
            ];
            $message = 'PHP 致命错误: ' . MiraiCore_Logs_Service::cut((string)($lastError['message'] ?? ''), 200);
        }

        // 仅当本请求期间 __typecho_notice 被新写入/改变时才附加（防止 GET 浏览页误带上一次跳转残留的 Notice）
        $noticeAfterHash = self::getNoticeCookieHash();
        if ($noticeAfterHash !== '' && $noticeAfterHash !== self::$noticeBeforeHash) {
            $noticeInfo = self::readTypechoNotice();
            if ($noticeInfo !== null) {
                $context['notice'] = $noticeInfo;
                if (!empty($noticeInfo['message']) && !isset(self::$meta['response'])) {
                    $noticeText = is_array($noticeInfo['message']) ? implode('；', $noticeInfo['message']) : (string)$noticeInfo['message'];
                    if ($noticeText !== '') {
                        if ($message !== '' && strpos($message, $noticeText) === false) {
                            $message .= ' | ' . $noticeText;
                        } elseif ($message === '') {
                            $message = $noticeText;
                        }
                    }
                }
                if (($noticeInfo['type'] ?? '') === 'error') {
                    $status = 'failed';
                    if ($level === 'info') {
                        $level = 'warning';
                    }
                }
            }
        }

        // 检测 Location 跳转状态码（防止 PHP 在 header('Location:') 后未同步 http_response_code）
        if ($httpCode === 200) {
            foreach (headers_list() as $h) {
                if (stripos($h, 'Location:') === 0) {
                    $httpCode = 302;
                    break;
                }
            }
        }

        // 根据 HTTP 状态码修正状态和级别
        if ($httpCode >= 500) {
            $status = 'failed';
            $level = 'error';
        } elseif ($httpCode === 403 || $httpCode === 401) {
            $status = 'failed';
            if ($level === 'info') {
                $level = 'info';
            }
        } elseif ($httpCode >= 400) {
            $status = 'failed';
            if ($level === 'info') {
                $level = 'warning';
            }
        }

        if ($message === '') {
            $message = (self::$meta['module'] ?? 'system') . ' / ' . (self::$meta['action'] ?? 'request');
        }

        $entry = [
            'trace_id' => self::getTraceId(),
            'source' => self::$meta['source'] ?? 'theme',
            'module' => self::$meta['module'] ?? 'system',
            'action' => self::$meta['action'] ?? 'request',
            'level' => $level,
            'status' => $status,
            'target_type' => self::$meta['target_type'] ?? '',
            'target_id' => self::$meta['target_id'] ?? '',
            'method' => self::$meta['method'] ?? strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            'url' => self::$meta['url'] ?? (string)($_SERVER['REQUEST_URI'] ?? ''),
            'referer' => (string)($_SERVER['HTTP_REFERER'] ?? ''),
            'http_code' => $httpCode,
            'duration_ms' => $durationMs,
            'message' => $message,
            'params' => self::$capturedParams,
            'response' => self::$meta['response'] ?? null,
            'context' => !empty($context) ? $context : null,
        ];

        if (is_array(self::$explicitUser)) {
            $entry = array_merge($entry, self::$explicitUser);
        }

        MiraiCore_Logs_Service::record($entry);
    }

    private static function getCurrentMiraiApi()
    {
        if (isset($_POST['mirai_api']) && $_POST['mirai_api'] !== '') {
            return preg_replace('/[^a-zA-Z0-9_]/', '', (string)$_POST['mirai_api']);
        }
        if (isset($_GET['mirai_api']) && $_GET['mirai_api'] !== '') {
            return preg_replace('/[^a-zA-Z0-9_]/', '', (string)$_GET['mirai_api']);
        }
        return '';
    }

    private static function classifyRequest($entryPoint)
    {
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $requestUri = (string)($_SERVER['REQUEST_URI'] ?? '');
        $path = (string)(parse_url($requestUri, PHP_URL_PATH) ?: '/');
        $script = (string)($_SERVER['SCRIPT_NAME'] ?? '');
        $adminDir = '/' . trim((string)__TYPECHO_ADMIN_DIR__, '/');
        $baseName = strtolower(basename($script));

        $result = [
            'skip' => false,
            'source' => 'theme',
            'module' => 'page',
            'action' => strtolower($method),
            'level' => 'info',
            'status' => 'success',
            'method' => $method,
            'url' => $requestUri,
            'target_type' => '',
            'target_id' => '',
            'message' => '',
        ];

        if (preg_match('/\.(css|js|map|png|jpe?g|gif|webp|svg|ico|woff2?|ttf|eot|mp3|mp4|webm)$/i', $path)) {
            $result['skip'] = true;
            return $result;
        }

        // 1. Mirai API 请求
        $miraiApi = self::getCurrentMiraiApi();
        if ($miraiApi !== '') {
            return array_merge($result, self::classifyMiraiApi($miraiApi));
        }

        // 2. /action/* 请求
        if (preg_match('#/(?:index\.php/)?action/([^/?]+)#i', $path, $m)) {
            $actName = strtolower($m[1]);
            $do = trim((string)($_REQUEST['do'] ?? $_REQUEST['action'] ?? ''));

            if ($actName === 'mirai-logs') {
                $result['skip'] = true;
                return $result;
            }
            if ($actName === 'mirai-stats' && $do === 'record') {
                $result['skip'] = true;
                return $result;
            }

            $pluginThemeActions = [
                'mirai-orders' => ['theme_admin', 'orders', '订单管理操作'],
                'mirai-withdrawals' => ['theme_admin', 'withdrawals', '提现管理操作'],
                'mirai-links' => ['theme_admin', 'links', '友情链接批量操作'],
                'miraicrawler-process' => ['theme_admin', 'crawler', '爬虫记录清理操作'],
                'miraicorerepairdb' => ['theme_admin', 'database', '数据库结构修复'],
                'miraicoresitemap' => ['theme_admin', 'sitemap', '网站地图操作'],
                'mirai-update' => ['theme_admin', 'plugin_update', 'MiraiCore插件更新'],
                'mirai-invite-codes' => ['theme_admin', 'invite_code', '邀请码管理操作'],
                'mirai-openlist' => ['theme_admin', 'openlist', 'OpenList资源操作'],
                'mirai-ban' => ['theme_admin', 'user_ban', '用户封禁/解封操作'],
                'mirai-stats' => ['theme_admin', 'stats', '阅读统计操作'],
                'mirai-2fa' => ['theme_admin', 'two_factor', '双因素认证操作'],
                'mirai-wechat' => ['plugin', 'wechat', '公众号验证码操作'],
                'links-submit' => ['plugin', 'links', '友链提交申请'],
            ];

            if (isset($pluginThemeActions[$actName])) {
                [$src, $mod, $label] = $pluginThemeActions[$actName];
                if ($actName === 'mirai-2fa' && $do === 'challenge') {
                    $src = 'user_center';
                    $label = '双因素认证登录验证';
                }
                if ($actName === 'mirai-ban' || $actName === 'mirai-2fa') {
                    $result['level'] = 'info';
                }
                $result['source'] = $src;
                $result['module'] = $mod;
                $result['action'] = $do !== '' ? $do : $actName;
                $actionLabels = MiraiCore_Logs_Service::getActionLabels();
                $result['message'] = $label . ($do !== '' ? '：' . ($actionLabels[$do] ?? '执行操作') : '');
                return $result;
            }

            $coreActionMap = [
                'login' => ['admin', 'auth', 'login', 'info', '账号登录'],
                'logout' => ['admin', 'auth', 'logout', 'info', '退出登录'],
                'register' => ['admin', 'auth', 'register', 'info', '账号注册'],
                'upgrade' => ['admin', 'system', 'upgrade', 'warning', '系统升级'],
                'upload' => ['admin', 'media', 'upload', 'info', '上传附件'],
                'comments-edit' => ['admin', 'comments', $do ?: 'edit', 'info', '评论管理操作'],
                'contents-post-edit' => ['admin', 'posts', $do ?: 'save', 'info', '文章管理操作'],
                'contents-page-edit' => ['admin', 'pages', $do ?: 'save', 'info', '页面管理操作'],
                'contents-attachment-edit' => ['admin', 'media', $do ?: 'edit', 'info', '附件管理操作'],
                'metas-category-edit' => ['admin', 'categories', $do ?: 'edit', 'info', '分类管理操作'],
                'metas-tag-edit' => ['admin', 'tags', $do ?: 'edit', 'info', '标签管理操作'],
                'options-general' => ['admin', 'options', 'general', 'info', '保存基本设置'],
                'options-reading' => ['admin', 'options', 'reading', 'info', '保存阅读设置'],
                'options-discussion' => ['admin', 'options', 'discussion', 'info', '保存评论设置'],
                'options-permalink' => ['admin', 'options', 'permalink', 'info', '保存永久链接设置'],
                'plugins-edit' => ['admin', 'plugins', $do ?: 'edit', 'info', '插件管理/配置操作'],
                'themes-edit' => ['admin', 'themes', $do ?: 'edit', 'info', '主题管理/设置操作'],
                'users-edit' => ['admin', 'users', $do ?: 'edit', 'info', '用户管理操作'],
                'users-profile' => ['admin', 'profile', $do ?: 'update', 'info', '更新个人资料'],
                'backup' => ['admin', 'backup', $do ?: 'backup', 'info', '数据备份/恢复'],
                'ajax' => ['admin', 'ajax', $do ?: 'ajax', 'info', '后台AJAX操作'],
                'xmlrpc' => ['plugin', 'xmlrpc', 'request', 'info', 'XML-RPC请求'],
                'service' => ['plugin', 'service', 'request', 'info', '异步服务请求'],
            ];

            if (isset($coreActionMap[$actName])) {
                [$src, $mod, $act, $lvl, $msg] = $coreActionMap[$actName];

                // 精准识别插件启用/禁用/配置
                if ($actName === 'plugins-edit') {
                    if (isset($_REQUEST['activate'])) {
                        $act = 'activate';
                        $msg = '启用插件：' . (string)$_REQUEST['activate'];
                        $result['target_type'] = 'plugin';
                        $result['target_id'] = (string)$_REQUEST['activate'];
                    } elseif (isset($_REQUEST['deactivate'])) {
                        $act = 'deactivate';
                        $msg = '禁用插件：' . (string)$_REQUEST['deactivate'];
                        $result['target_type'] = 'plugin';
                        $result['target_id'] = (string)$_REQUEST['deactivate'];
                    } elseif (isset($_REQUEST['config'])) {
                        $act = 'save_config';
                        $msg = '保存插件配置：' . (string)$_REQUEST['config'];
                        $result['target_type'] = 'plugin';
                        $result['target_id'] = (string)$_REQUEST['config'];
                    }
                }

                // 精准识别主题切换/配置保存/文件编辑
                if ($actName === 'themes-edit') {
                    if (isset($_REQUEST['change'])) {
                        $act = 'change_theme';
                        $msg = '切换主题为：' . (string)$_REQUEST['change'];
                        $result['target_type'] = 'theme';
                        $result['target_id'] = (string)$_REQUEST['change'];
                    } elseif (isset($_REQUEST['config']) || isset($_POST['theme'])) {
                        $cfgTheme = (string)($_REQUEST['config'] ?? $_POST['theme'] ?? '');
                        if ($cfgTheme === '' || stripos($cfgTheme, 'Mirai') !== false) {
                            $src = 'theme_admin';
                            $mod = 'theme_config';
                            $act = 'save_config';
                            $msg = '保存Mirai主题设置';
                            $result['target_type'] = 'theme';
                            $result['target_id'] = $cfgTheme ?: 'Mirai';
                        } else {
                            $act = 'save_config';
                            $msg = '保存主题设置：' . $cfgTheme;
                            $result['target_type'] = 'theme';
                            $result['target_id'] = $cfgTheme;
                        }
                    } elseif ($do === 'edit') {
                        $src = 'theme_admin';
                        $mod = 'theme_editor';
                        $lvl = 'info';
                        $fileName = (string)($_REQUEST['file'] ?? '');
                        $msg = '编辑主题文件' . ($fileName !== '' ? '：' . $fileName : '');
                        $result['target_type'] = 'file';
                        $result['target_id'] = $fileName;
                    }
                }

                if ($do !== '' && strpos($msg, '：') === false) {
                    $actionLabels = MiraiCore_Logs_Service::getActionLabels();
                    $msg .= '：' . ($actionLabels[$do] ?? '执行操作');
                }

                $result['source'] = $src;
                $result['module'] = $mod;
                $result['action'] = $act;
                $result['level'] = $lvl;
                $result['message'] = $msg;

                if ($result['target_id'] === '') {
                    if (isset($_REQUEST['cid']) && is_numeric($_REQUEST['cid'])) {
                        $result['target_type'] = 'post';
                        $result['target_id'] = (string)$_REQUEST['cid'];
                    } elseif (isset($_REQUEST['uid']) && is_numeric($_REQUEST['uid'])) {
                        $result['target_type'] = 'user';
                        $result['target_id'] = (string)$_REQUEST['uid'];
                    } elseif (isset($_REQUEST['mid']) && is_numeric($_REQUEST['mid'])) {
                        $result['target_type'] = 'meta';
                        $result['target_id'] = (string)$_REQUEST['mid'];
                    } elseif (isset($_REQUEST['coid']) && is_numeric($_REQUEST['coid'])) {
                        $result['target_type'] = 'comment';
                        $result['target_id'] = (string)$_REQUEST['coid'];
                    } elseif (isset($_REQUEST['plugin'])) {
                        $result['target_type'] = 'plugin';
                        $result['target_id'] = (string)$_REQUEST['plugin'];
                    } elseif (isset($_REQUEST['config'])) {
                        $result['target_type'] = 'theme';
                        $result['target_id'] = (string)$_REQUEST['config'];
                    }
                }
                return $result;
            }

            $result['source'] = 'plugin';
            $result['module'] = $actName;
            $result['action'] = $do ?: 'action';
            $actionLabels = MiraiCore_Logs_Service::getActionLabels();
            $result['message'] = '执行插件操作' . ($do !== '' ? '：' . ($actionLabels[$do] ?? '其他操作') : '');
            return $result;
        }

        // 3. 后台页面 (/admin/*)
        if ($entryPoint === 'admin' || ($script !== '' && stripos($script, $adminDir . '/') !== false)) {
            $panel = isset($_GET['panel']) ? trim((string)$_GET['panel']) : '';

            if ($baseName === 'extending.php' && $panel === MiraiCore_Logs_Service::PANEL_FILE && $method === 'GET') {
                $result['skip'] = true;
                return $result;
            }

            if ($baseName === 'options-theme.php' && (!empty($_POST['mirai_backup_action']) || (isset($_GET['mirai_backup_action']) && $_GET['mirai_backup_action'] === 'download'))) {
                $bkAct = (string)($_POST['mirai_backup_action'] ?? $_GET['mirai_backup_action'] ?? '');
                $result['source'] = 'theme_admin';
                $result['module'] = 'theme_backup';
                $result['action'] = $bkAct;
                $result['level'] = 'info';
                $result['target_type'] = 'backup';
                $result['target_id'] = (string)($_POST['backup_file'] ?? $_GET['backup_file'] ?? '');
                $backupLabels = ['export' => '导出', 'import' => '导入', 'download' => '下载', 'restore' => '恢复', 'delete' => '删除'];
                $result['message'] = ($backupLabels[$bkAct] ?? '执行') . '主题配置备份';
                return $result;
            }

            if ($baseName === 'options-theme.php') {
                if (in_array($method, ['GET', 'HEAD'], true)) {
                    $result['skip'] = true;
                    return $result;
                }
                $result['source'] = 'theme_admin';
                $result['module'] = 'theme_config';
                $result['action'] = 'submit';
                $result['message'] = '提交主题设置';
                return $result;
            }

            if ($baseName === 'extending.php' && $panel !== '') {
                $isMiraiPanel = stripos($panel, 'MiraiCore/') === 0;
                $panelLabels = [
                    'MiraiCore/Orders/manage-orders.php' => ['orders', '订单管理'],
                    'MiraiCore/Withdrawals/manage-withdrawals.php' => ['withdrawals', '提现管理'],
                    'MiraiCore/Points/manage-points.php' => ['points', '积分管理'],
                    'MiraiCore/Referral/manage-referral.php' => ['referral', '返佣管理'],
                    'MiraiCore/InviteCode/manage-invite-codes.php' => ['invite_code', '邀请码管理'],
                    'MiraiCore/Level/manage-level.php' => ['level', '等级管理'],
                    'MiraiCore/Links/manage-links.php' => ['links', '友情链接'],
                    'MiraiCore/Links/manage-categories.php' => ['link_categories', '链接分类'],
                    'MiraiCore/OpenList/manage-openlist.php' => ['openlist', 'OpenList资源'],
                    'MiraiCore/Sitemap/manage-sitemap.php' => ['sitemap', '网站地图'],
                    'MiraiCore/Crawler/manage-crawler.php' => ['crawler', '爬虫记录'],
                    'MiraiCore/Stats/manage-stats.php' => ['stats', '阅读统计'],
                    'MiraiCore/Logs/manage-logs.php' => ['logs', '操作日志'],
                ];
                $subAction = trim((string)($_POST['do'] ?? $_POST['action'] ?? $_GET['action'] ?? $_GET['do'] ?? ''));
                $result['source'] = $isMiraiPanel ? 'theme_admin' : 'admin';
                if (isset($panelLabels[$panel])) {
                    $result['module'] = $panelLabels[$panel][0];
                    $label = $panelLabels[$panel][1];
                } else {
                    $result['module'] = strtolower(pathinfo($panel, PATHINFO_FILENAME));
                    $label = $panel;
                }
                if ($subAction !== '') {
                    $result['action'] = $subAction;
                    $actionLabels = MiraiCore_Logs_Service::getActionLabels();
                    $result['message'] = $label . '：' . ($actionLabels[$subAction] ?? '执行操作');
                } elseif ($method === 'POST') {
                    $result['action'] = 'submit';
                    $result['message'] = "{$label}: 提交表单";
                } else {
                    $result['skip'] = true;
                }
                return $result;
            }

            $adminPageMap = [
                'index.php' => ['dashboard', '后台控制台'],
                'manage-posts.php' => ['posts', '文章列表'],
                'write-post.php' => ['posts', '文章编辑页'],
                'manage-pages.php' => ['pages', '独立页面列表'],
                'write-page.php' => ['pages', '独立页面编辑'],
                'manage-comments.php' => ['comments', '评论列表'],
                'manage-categories.php' => ['categories', '分类列表'],
                'category.php' => ['categories', '分类编辑页'],
                'manage-tags.php' => ['tags', '标签管理页'],
                'manage-medias.php' => ['media', '附件列表'],
                'media.php' => ['media', '附件编辑页'],
                'manage-users.php' => ['users', '用户列表'],
                'user.php' => ['users', '用户编辑页'],
                'profile.php' => ['profile', '个人设置页'],
                'options-general.php' => ['options', '基本设置页'],
                'options-reading.php' => ['options', '阅读设置页'],
                'options-discussion.php' => ['options', '评论设置页'],
                'options-permalink.php' => ['options', '永久链接设置页'],
                'options-plugin.php' => ['plugins', '插件设置页'],
                'plugins.php' => ['plugins', '插件管理页'],
                'themes.php' => ['themes', '主题管理页'],
                'theme-editor.php' => ['theme_editor', '主题文件编辑页'],
                'backup.php' => ['backup', '数据备份页'],
                'upgrade.php' => ['system', '系统升级页'],
                'login.php' => ['auth', '后台登录页'],
                'register.php' => ['auth', '后台注册页'],
                'welcome.php' => ['dashboard', '欢迎页'],
                'preview.php' => ['posts', '内容预览页'],
            ];

            if (in_array($method, ['GET', 'HEAD'], true)) {
                $result['skip'] = true;
                return $result;
            }
            $result['source'] = 'admin';
            if (isset($adminPageMap[$baseName])) {
                $result['module'] = $adminPageMap[$baseName][0];
                $result['message'] = '提交' . $adminPageMap[$baseName][1];
            } else {
                $result['module'] = pathinfo($baseName, PATHINFO_FILENAME) ?: 'admin';
                $result['message'] = '提交后台页面: ' . $baseName;
            }
            $result['action'] = 'submit';
            return $result;
        }

        // 4. 用户中心 (/user, /user/*)
        if (preg_match('#^(?:/index\.php)?/user(?:/([^/?]*))?#i', $path, $m)) {
            $tab = !empty($m[1]) ? strtolower($m[1]) : 'overview';
            $postAction = trim((string)($_POST['action'] ?? $_GET['action'] ?? ''));
            $tabLabels = [
                'overview' => '用户中心概览',
                'posts' => '我的文章',
                'write' => '创作/投稿',
                'orders' => '我的订单',
                'wallet' => '我的钱包',
                'income' => '收益中心',
                'comments' => '我的评论',
                'likes' => '我的点赞',
                'favorites' => '我的收藏',
                'profile' => '基本资料',
                'password' => '修改密码',
                'security' => '双因素认证',
                'vip' => '会员中心',
                'level' => '我的等级',
                'referral' => '推广返佣',
            ];
            $tabLabel = $tabLabels[$tab] ?? $tab;
            $result['source'] = 'user_center';
            $result['module'] = $tab;
            if ($postAction !== '') {
                $result['action'] = $postAction;
                $actionLabels = MiraiCore_Logs_Service::getActionLabels();
                $result['message'] = $tabLabel . '：' . ($actionLabels[$postAction] ?? '提交表单');
                if ($postAction === 'update_password') {
                    $result['level'] = 'info';
                }
            } elseif ($method === 'POST') {
                $result['action'] = 'submit';
                $result['message'] = $tabLabel . '：提交表单';
            } else {
                $result['skip'] = true;
            }
            return $result;
        }

        // 5. 第三方授权 回调 (/oauth/*)
        if (preg_match('#^(?:/index\.php)?/oauth(?:/([^/?]*))?#i', $path, $m)) {
            $provider = !empty($m[1]) ? strtolower($m[1]) : 'callback';
            $result['source'] = 'user_center';
            $result['module'] = 'oauth';
            $result['action'] = $provider;
            $result['level'] = 'info';
            $providerLabels = ['wechat' => '微信', 'qq' => '腾讯账号', 'alipay' => '支付宝', 'weibo' => '微博', 'github' => '代码托管平台', 'callback' => '第三方账号'];
            $result['message'] = '第三方账号授权/回调：' . ($providerLabels[$provider] ?? '第三方账号');
            return $result;
        }

        // 6. 主题前台评论提交
        if ($method === 'POST' && preg_match('#/comment/?$#i', $path)) {
            $result['source'] = 'theme';
            $result['module'] = 'comments';
            $result['action'] = 'submit_comment';
            $result['message'] = '前台提交评论';
            return $result;
        }

        if ($method === 'GET') {
            $result['skip'] = true;
        }

        return $result;
    }

    private static function classifyMiraiApi($api)
    {
        $source = 'theme';
        $module = 'api';
        $level = 'info';

        $userCenterPrefixes = ['auth_', 'user_2fa_', 'oauth_', 'points_', 'income_', 'balance_withdraw_', 'referral_', 'level_'];
        $paymentApis = [
            'pay_notify', 'pay_return', 'epay_notify', 'epay_return',
            'xunhupay_notify', 'wechatpay_notify', 'wechatpay_return', 'wechatpay_oauth_callback',
        ];
        $themeAdminApis = [
            'core_repair_db', 'get_users_vip', 'getBalances', 'adjustBalance',
            'send_test_mail', 'level_admin_adjust', 'sys_check_update',
            'sys_verify', 'sys_activate', 'sys_apply_update', 'sys_update_status',
        ];

        if (in_array($api, $themeAdminApis, true)) {
            $source = 'theme_admin';
            $module = 'theme_api';
            if (in_array($api, ['adjustBalance', 'level_admin_adjust', 'core_repair_db', 'sys_apply_update', 'sys_activate'], true)) {
                $level = 'info';
            }
        } elseif (in_array($api, $paymentApis, true)) {
            $source = 'payment';
            $module = 'pay_callback';
        } elseif (strpos($api, 'pay_') === 0 || $api === 'theme_upload_image') {
            $source = 'user_center';
            $module = strpos($api, 'pay_') === 0 ? 'orders' : 'upload';
        } else {
            foreach ($userCenterPrefixes as $prefix) {
                if (strpos($api, $prefix) === 0) {
                    $source = 'user_center';
                    $module = rtrim($prefix, '_');
                    if (in_array($prefix, ['auth_', 'user_2fa_', 'oauth_'], true)) {
                        $level = 'info';
                    }
                    break;
                }
            }
        }

        if (in_array($api, ['img_proxy', 'captcha_generate', 'get_views', 'addlike', 'unlike', 'collect_article', 'ajaxAddViews', 'get_tab_posts', 'archive_list', 'comment_list'], true)) {
            $source = 'theme';
            $module = 'interact';
        }

        return [
            'skip' => false,
            'source' => $source,
            'module' => $module,
            'action' => $api,
            'level' => $level,
            'message' => self::buildApiMessage($api, true, ''),
        ];
    }

    private static function buildApiMessage($api, $isSuccess, $msg)
    {
        $labels = [
            'auth_login' => '用户登录',
            'auth_register' => '用户注册',
            'auth_reset_step2' => '重置密码',
            'auth_validate_code' => '校验验证码',
            'auth_send_code' => '发送验证码',
            'auth_2fa_verify' => '双因素认证登录验证',
            'auth_2fa_cancel' => '取消双因素认证登录',
            'user_2fa_status' => '查询双因素认证状态',
            'user_2fa_setup_start' => '开始绑定双因素认证',
            'user_2fa_setup_confirm' => '确认绑定双因素认证',
            'user_2fa_recovery_regen' => '重新生成双因素认证恢复码',
            'user_2fa_disable' => '关闭双因素认证',
            'oauth_login_url' => '获取第三方授权登录链接',
            'oauth_bind' => '绑定第三方账号',
            'oauth_unbind' => '解绑第三方账号',
            'oauth_cancel' => '取消第三方授权操作',
            'pay_create_order' => '创建支付订单',
            'pay_query_order' => '查询订单状态',
            'pay_mark_pending' => '标记订单待处理',
            'pay_delete_order' => '删除订单',
            'pay_notify' => '支付宝异步回调',
            'pay_return' => '支付宝同步回调',
            'epay_notify' => '易支付异步回调',
            'epay_return' => '易支付同步回调',
            'xunhupay_notify' => '虎皮椒支付回调',
            'wechatpay_notify' => '微信支付异步回调',
            'wechatpay_return' => '微信支付同步回调',
            'wechatpay_oauth_callback' => '微信支付第三方授权回调',
            'income_stats' => '查询收益统计',
            'income_orders' => '查询收益订单',
            'income_transfer' => '收益转入余额',
            'balance_withdraw_create' => '申请余额提现',
            'balance_withdraw_cancel' => '取消余额提现',
            'points_balance' => '查询积分余额',
            'points_logs' => '查询积分明细',
            'points_purchase' => '购买积分',
            'points_pay' => '积分支付内容',
            'points_exchange_vip' => '积分兑换会员',
            'points_exchange_vip_products' => '查询积分兑换会员商品',
            'referral_link' => '获取推广链接',
            'referral_stats' => '查询推广统计',
            'referral_users' => '查询推广用户列表',
            'referral_rebate_logs' => '查询返佣明细',
            'referral_withdraw' => '申请返佣提现',
            'level_info' => '查询等级信息',
            'level_logs' => '查询经验明细',
            'level_rank' => '查询等级排行',
            'level_admin_adjust' => '管理员调整用户等级',
            'core_repair_db' => '一键修复数据库结构',
            'get_users_vip' => '后台查询用户VIP',
            'getBalances' => '后台查询用户余额',
            'adjustBalance' => '后台调整用户余额',
            'send_test_mail' => '发送测试邮件',
            'sys_check_update' => '检查主题更新',
            'sys_verify' => '验证主题授权',
            'sys_activate' => '激活主题授权',
            'sys_apply_update' => '执行主题更新',
            'sys_update_status' => '查询主题更新状态',
            'addlike' => '文章点赞',
            'unlike' => '取消文章点赞',
            'collect_article' => '收藏/取消收藏文章',
            'ajaxAddViews' => '增加文章阅读量',
            'get_views' => '获取文章阅读量',
            'get_tab_posts' => '切换文章标签页',
            'archive_list' => '加载归档文章列表',
            'comment_list' => '加载评论列表',
            'captcha_generate' => '生成图形验证码',
            'img_proxy' => '图片代理请求',
            'theme_upload_image' => '用户中心上传图片',
        ];
        $title = $labels[$api] ?? '主题接口操作';
        $state = $isSuccess ? '成功' : '失败';
        return $msg !== '' ? "{$title}：{$msg}" : "{$title}（{$state}）";
    }

    private static function collectRequestParams()
    {
        $params = [];
        if (!empty($_GET)) {
            $params['query'] = MiraiCore_Logs_Service::sanitizeData($_GET);
        }
        if (!empty($_POST)) {
            $params['post'] = MiraiCore_Logs_Service::sanitizeData($_POST);
        }
        $files = MiraiCore_Logs_Service::summarizeFiles($_FILES);
        if ($files !== null) {
            $params['files'] = $files;
        }

        $contentType = isset($_SERVER['CONTENT_TYPE']) ? strtolower((string)$_SERVER['CONTENT_TYPE']) : '';
        if (strpos($contentType, 'application/json') !== false && empty($_POST)) {
            $raw = @file_get_contents('php://input');
            if (is_string($raw) && $raw !== '' && strlen($raw) <= 65536) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $params['json'] = MiraiCore_Logs_Service::sanitizeData($decoded);
                }
            }
        }

        return !empty($params) ? $params : null;
    }

    private static function readThemeConfigSnapshot()
    {
        try {
            $db = Typecho_Db::get();
            $row = $db->fetchRow($db->select('value')->from('table.options')->where('name = ?', 'theme:Mirai')->limit(1));
            if (!$row || !isset($row['value'])) {
                return [];
            }
            $val = $row['value'];
            $arr = @unserialize($val);
            if (!is_array($arr)) {
                $arr = json_decode($val, true);
            }
            return is_array($arr) ? $arr : [];
        } catch (Throwable $e) {
            return [];
        }
    }

    private static function readUserProfileSnapshot($uid)
    {
        $uid = (int)$uid;
        if ($uid <= 0) {
            return null;
        }
        try {
            $db = Typecho_Db::get();
            $row = $db->fetchRow(
                $db->select('screenName', 'mail', 'url', 'motto', 'avatar', 'cover')
                    ->from('table.users')->where('uid = ?', $uid)->limit(1)
            );
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function diffArray(array $before, array $after)
    {
        $diff = [];
        $keys = array_unique(array_merge(array_keys($before), array_keys($after)));
        foreach ($keys as $key) {
            $oldVal = array_key_exists($key, $before) ? $before[$key] : null;
            $newVal = array_key_exists($key, $after) ? $after[$key] : null;
            $same = $oldVal === $newVal;
            if (!$same && (is_scalar($oldVal) || $oldVal === null) && (is_scalar($newVal) || $newVal === null)) {
                $same = (string)$oldVal === (string)$newVal;
            }
            if (!$same) {
                if (MiraiCore_Logs_Service::isSensitiveKey($key)) {
                    $diff[$key] = ['before' => '******', 'after' => '******(已变更)'];
                } else {
                    $diff[$key] = [
                        'before' => MiraiCore_Logs_Service::sanitizeData($oldVal),
                        'after' => MiraiCore_Logs_Service::sanitizeData($newVal),
                    ];
                }
            }
        }
        return $diff;
    }

    private static function getNoticeCookieHash()
    {
        try {
            $raw = (string)Typecho_Cookie::get('__typecho_notice', '');
            $type = (string)Typecho_Cookie::get('__typecho_notice_type', '');
            if ($raw === '' && $type === '') {
                return '';
            }
            return md5($type . '|' . $raw);
        } catch (Throwable $e) {
            return '';
        }
    }

    private static function readTypechoNotice()
    {
        try {
            $cookieNotice = Typecho_Cookie::get('__typecho_notice');
            $cookieType = Typecho_Cookie::get('__typecho_notice_type');
            if ($cookieNotice) {
                $decoded = json_decode((string)$cookieNotice, true);
                return [
                    'type' => (string)($cookieType ?: 'notice'),
                    'message' => $decoded !== null ? $decoded : (string)$cookieNotice,
                ];
            }
        } catch (Throwable $e) {
        }
        return null;
    }

    public static function onPostFinishSave($contents, $widget)
    {
        $cid = (int)($widget->cid ?? 0);
        $title = (string)($contents['title'] ?? ($widget->title ?? ''));
        $status = (string)($contents['status'] ?? '');
        self::setMeta([
            'target_type' => 'post',
            'target_id' => $cid > 0 ? (string)$cid : '',
            'message' => '保存文章草稿/内容' . ($title !== '' ? "：《{$title}》" : '') . ($cid > 0 ? " (内容编号 {$cid})" : ''),
        ]);
        self::addEvent('post_save', ['cid' => $cid, 'title' => $title, 'status' => $status]);
    }

    public static function onPostFinishPublish($contents, $widget)
    {
        $cid = (int)($widget->cid ?? 0);
        $title = (string)($contents['title'] ?? ($widget->title ?? ''));
        $status = (string)($contents['status'] ?? '');
        self::setMeta([
            'action' => 'publish',
            'target_type' => 'post',
            'target_id' => $cid > 0 ? (string)$cid : '',
            'message' => '发布/更新文章' . ($title !== '' ? "：《{$title}》" : '') . ($cid > 0 ? " (内容编号 {$cid})" : ''),
        ]);
        self::addEvent('post_publish', ['cid' => $cid, 'title' => $title, 'status' => $status]);
    }

    public static function onPostFinishMark($status, $post, $widget)
    {
        $cid = is_array($post) ? (int)($post['cid'] ?? 0) : 0;
        $title = is_array($post) ? (string)($post['title'] ?? '') : '';
        $statusLabels = MiraiCore_Logs_Service::getContentStatusLabels();
        $statusLabel = $statusLabels[(string)$status] ?? '已更新';
        self::addEvent('post_mark', ['cid' => $cid, 'title' => $title, 'status' => (string)$status]);
        self::setMeta([
            'action' => 'mark_' . (string)$status,
            'target_type' => 'post',
            'target_id' => $cid > 0 ? (string)$cid : '',
            'message' => "标记文章状态为{$statusLabel}" . ($title !== '' ? "：《{$title}》" : ''),
        ]);
    }

    public static function onPostFinishDelete($post, $widget)
    {
        $cid = is_array($post) ? (int)($post['cid'] ?? 0) : 0;
        $title = is_array($post) ? (string)($post['title'] ?? '') : '';
        self::addEvent('post_delete', ['cid' => $cid, 'title' => $title]);
        self::setMeta([
            'action' => 'delete',
            'level' => 'warning',
            'target_type' => 'post',
            'target_id' => $cid > 0 ? (string)$cid : '',
            'message' => '删除文章' . ($title !== '' ? "：《{$title}》" : '') . ($cid > 0 ? " (内容编号 {$cid})" : ''),
        ]);
    }

    public static function onPageFinishSave($contents, $widget)
    {
        $cid = (int)($widget->cid ?? 0);
        $title = (string)($contents['title'] ?? ($widget->title ?? ''));
        self::setMeta([
            'target_type' => 'page',
            'target_id' => $cid > 0 ? (string)$cid : '',
            'message' => '保存独立页面' . ($title !== '' ? "：《{$title}》" : '') . ($cid > 0 ? " (内容编号 {$cid})" : ''),
        ]);
        self::addEvent('page_save', ['cid' => $cid, 'title' => $title, 'status' => (string)($contents['status'] ?? '')]);
    }

    public static function onPageFinishPublish($contents, $widget)
    {
        $cid = (int)($widget->cid ?? 0);
        $title = (string)($contents['title'] ?? ($widget->title ?? ''));
        self::setMeta([
            'action' => 'publish',
            'target_type' => 'page',
            'target_id' => $cid > 0 ? (string)$cid : '',
            'message' => '发布/更新独立页面' . ($title !== '' ? "：《{$title}》" : '') . ($cid > 0 ? " (内容编号 {$cid})" : ''),
        ]);
        self::addEvent('page_publish', ['cid' => $cid, 'title' => $title, 'status' => (string)($contents['status'] ?? '')]);
    }

    public static function onPageFinishMark($status, $page, $widget)
    {
        $cid = is_array($page) ? (int)($page['cid'] ?? 0) : 0;
        $statusLabels = MiraiCore_Logs_Service::getContentStatusLabels();
        $statusLabel = $statusLabels[(string)$status] ?? '已更新';
        self::addEvent('page_mark', ['cid' => $cid, 'status' => (string)$status]);
        self::setMeta([
            'action' => 'mark_' . (string)$status,
            'target_type' => 'page',
            'target_id' => $cid > 0 ? (string)$cid : '',
            'message' => "标记页面状态为{$statusLabel}（内容编号 {$cid}）",
        ]);
    }

    public static function onPageFinishDelete($page, $widget)
    {
        $cid = is_array($page) ? (int)($page['cid'] ?? 0) : 0;
        $title = is_array($page) ? (string)($page['title'] ?? '') : '';
        self::addEvent('page_delete', ['cid' => $cid, 'title' => $title]);
        self::setMeta([
            'action' => 'delete',
            'level' => 'warning',
            'target_type' => 'page',
            'target_id' => $cid > 0 ? (string)$cid : '',
            'message' => '删除独立页面' . ($title !== '' ? "：《{$title}》" : ''),
        ]);
    }

    public static function onAttachmentDelete($post, $widget)
    {
        $cid = is_array($post) ? (int)($post['cid'] ?? 0) : 0;
        $title = is_array($post) ? (string)($post['title'] ?? '') : '';
        self::addEvent('attachment_delete', ['cid' => $cid, 'title' => $title]);
        self::setMeta([
            'action' => 'delete',
            'level' => 'warning',
            'target_type' => 'attachment',
            'target_id' => $cid > 0 ? (string)$cid : '',
            'message' => '删除附件：' . ($title ?: "内容编号 {$cid}"),
        ]);
    }

    public static function onCommentMark($comment, $widget, $status)
    {
        $coid = is_array($comment) ? (int)($comment['coid'] ?? 0) : 0;
        $statusLabels = MiraiCore_Logs_Service::getContentStatusLabels();
        $statusLabel = $statusLabels[(string)$status] ?? '已更新';
        self::addEvent('comment_mark', ['coid' => $coid, 'status' => (string)$status]);
        self::setMeta([
            'target_type' => 'comment',
            'target_id' => $coid > 0 ? (string)$coid : '',
            'message' => "标记评论状态为{$statusLabel}（评论编号 {$coid}）",
        ]);
    }

    public static function onCommentDelete($comment, $widget)
    {
        $coid = is_array($comment) ? (int)($comment['coid'] ?? 0) : 0;
        $author = is_array($comment) ? (string)($comment['author'] ?? '') : '';
        self::addEvent('comment_delete', ['coid' => $coid, 'author' => $author]);
        self::setMeta([
            'action' => 'delete',
            'level' => 'warning',
            'target_type' => 'comment',
            'target_id' => $coid > 0 ? (string)$coid : '',
            'message' => "删除评论 (评论编号 {$coid}" . ($author !== '' ? ", 作者:{$author}" : '') . ')',
        ]);
    }

    public static function onCommentEdit($widget)
    {
        $coid = (int)($widget->coid ?? 0);
        self::addEvent('comment_edit', ['coid' => $coid]);
        self::setMeta([
            'target_type' => 'comment',
            'target_id' => $coid > 0 ? (string)$coid : '',
            'message' => "编辑评论 (评论编号 {$coid})",
        ]);
    }

    public static function onAdminCommentCreate($widget)
    {
        $coid = (int)($widget->coid ?? 0);
        $cid = (int)($widget->cid ?? 0);
        self::addEvent('comment_reply', ['coid' => $coid, 'cid' => $cid]);
        self::setMeta([
            'target_type' => 'comment',
            'target_id' => $coid > 0 ? (string)$coid : '',
            'message' => "后台回复/创建评论 (评论编号 {$coid}, 内容编号 {$cid})",
        ]);
    }

    public static function onFeedbackComment($widget)
    {
        $coid = (int)($widget->coid ?? 0);
        $cid = (int)($widget->cid ?? 0);
        $author = (string)($widget->author ?? '');
        self::setMeta([
            'source' => 'theme',
            'module' => 'comments',
            'action' => 'comment_submit',
            'target_type' => 'comment',
            'target_id' => $coid > 0 ? (string)$coid : '',
            'message' => "发表评论 (评论编号 {$coid}, 文章内容编号 {$cid}, 作者:{$author})",
        ]);
        self::addEvent('feedback_comment', [
            'coid' => $coid,
            'cid' => $cid,
            'author' => $author,
            'status' => (string)($widget->status ?? ''),
        ]);
    }

    public static function onFeedbackTrackback($widget)
    {
        self::addEvent('feedback_trackback', ['cid' => (int)($widget->cid ?? 0)]);
    }

    public static function onUpload($widget)
    {
        $cid = (int)($widget->cid ?? 0);
        $title = (string)($widget->title ?? '');
        self::addEvent('attachment_upload', ['cid' => $cid, 'title' => $title]);
        self::setMeta([
            'target_type' => 'attachment',
            'target_id' => $cid > 0 ? (string)$cid : '',
            'message' => '上传附件：' . ($title ?: "内容编号 {$cid}"),
        ]);
    }

    public static function onUploadModify($widget)
    {
        $cid = (int)($widget->cid ?? 0);
        $title = (string)($widget->title ?? '');
        self::addEvent('attachment_modify', ['cid' => $cid, 'title' => $title]);
        self::setMeta([
            'target_type' => 'attachment',
            'target_id' => $cid > 0 ? (string)$cid : '',
            'message' => '修改附件：' . ($title ?: "内容编号 {$cid}"),
        ]);
    }

    public static function onLoginSucceed($user, $name, $password, $temporarily, $expire)
    {
        self::$explicitUser = [
            'uid' => (int)($user->uid ?? 0),
            'username' => (string)($user->name ?? $name),
            'screen_name' => (string)($user->screenName ?? ''),
            'user_group' => (string)($user->group ?? ''),
        ];
        self::addEvent('login_succeed', ['username' => (string)$name, 'uid' => (int)($user->uid ?? 0)]);
        self::setMeta([
            'level' => 'info',
            'status' => 'success',
            'target_type' => 'user',
            'target_id' => (string)(int)($user->uid ?? 0),
            'message' => '用户登录成功：' . (string)$name,
        ]);
    }

    public static function onLoginFail($user, $name, $password, $temporarily, $expire)
    {
        self::addEvent('login_fail', ['username' => (string)$name]);
        self::setMeta([
            'level' => 'info',
            'status' => 'failed',
            'message' => '用户登录失败：' . (string)$name,
        ]);
    }

    public static function onSimpleLoginSucceed($user, $row)
    {
        $uid = is_array($row) ? (int)($row['uid'] ?? 0) : (int)($user->uid ?? 0);
        $name = is_array($row) ? (string)($row['name'] ?? '') : (string)($user->name ?? '');
        self::$explicitUser = [
            'uid' => $uid,
            'username' => $name,
            'screen_name' => is_array($row) ? (string)($row['screenName'] ?? '') : '',
            'user_group' => is_array($row) ? (string)($row['group'] ?? '') : '',
        ];
        self::addEvent('simple_login_succeed', ['uid' => $uid, 'username' => $name]);
    }

    public static function onLogout()
    {
        $user = Typecho_Widget::widget('Widget_User');
        $uid = (int)($user->uid ?? 0);
        $name = (string)($user->name ?? '');
        if ($uid > 0) {
            self::$explicitUser = [
                'uid' => $uid,
                'username' => $name,
                'screen_name' => (string)($user->screenName ?? ''),
                'user_group' => (string)($user->group ?? ''),
            ];
        }
        self::addEvent('logout', ['uid' => $uid, 'username' => $name]);
        self::setMeta([
            'level' => 'info',
            'status' => 'success',
            'action' => 'logout',
            'target_type' => $uid > 0 ? 'user' : '',
            'target_id' => $uid > 0 ? (string)$uid : '',
            'message' => '用户退出登录' . ($name !== '' ? '：' . $name : ''),
        ]);

        Typecho_Cookie::delete('__typecho_uid');
        Typecho_Cookie::delete('__typecho_authCode');
    }

    public static function onFinishRegister($widget)
    {
        $uid = (int)($widget->uid ?? 0);
        $name = (string)($widget->name ?? '');
        self::addEvent('register_succeed', ['uid' => $uid, 'username' => $name]);
        self::setMeta([
            'level' => 'info',
            'action' => 'register',
            'target_type' => 'user',
            'target_id' => $uid > 0 ? (string)$uid : '',
            'message' => '新用户注册成功：' . ($name ?: "用户编号 {$uid}"),
        ]);
    }

    public static function onBackupExport($fp)
    {
        self::addEvent('typecho_backup_export', []);
        self::setMeta([
            'level' => 'info',
            'action' => 'export',
            'message' => '导出站点数据备份',
        ]);
    }

    public static function onBackupImport($type, $header, $body)
    {
        self::addEvent('typecho_backup_import', ['type' => (string)$type]);
        self::setMeta([
            'level' => 'info',
            'action' => 'import',
            'message' => '导入站点数据备份',
        ]);
    }
}
