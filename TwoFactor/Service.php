<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/Totp.php';

class MiraiCore_TwoFactor_Service
{
    private const SESSION_SETUP_KEY = 'mirai_2fa_setup';
    private const SESSION_PENDING_KEY = 'mirai_2fa_pending';
    private const TRUST_COOKIE_NAME = '__mirai_2fa_trust';
    private const MASTER_KEY_OPTION = 'mirai_2fa_master_key';
    private const SETUP_TTL = 600;
    private const PENDING_TTL = 300;
    private const MAX_PENDING_ATTEMPTS = 5;

    public static function ensureSession(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            @session_start();
        }
    }

    public static function ensureSchema(): void
    {
        static $ensured = false;
        if ($ensured) {
            return;
        }

        $db = Typecho_Db::get();
        $adapter = $db->getAdapter();
        $driver = $adapter->getDriver();
        $table = $db->getPrefix() . 'mirai_2fa';

        try {
            if ($driver === 'mysql') {
                $exists = $db->fetchRow($db->query("SHOW TABLES LIKE '{$table}'"));
                if (!$exists) {
                    $db->query(
                        "CREATE TABLE `{$table}` ("
                        . "`uid` int(10) unsigned NOT NULL,"
                        . "`enabled` tinyint(1) NOT NULL DEFAULT 0,"
                        . "`secret` varchar(512) NOT NULL DEFAULT '',"
                        . "`recovery_codes` text DEFAULT NULL,"
                        . "`last_used_step` bigint(20) NOT NULL DEFAULT 0,"
                        . "`enabled_at` int(10) unsigned NOT NULL DEFAULT 0,"
                        . "`updated_at` int(10) unsigned NOT NULL DEFAULT 0,"
                        . "PRIMARY KEY (`uid`),"
                        . "KEY `idx_enabled` (`enabled`)"
                        . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Mirai双因素认证表';"
                    );
                }
            } elseif ($driver === 'sqlite') {
                $exists = $db->fetchRow($db->query("SELECT name FROM sqlite_master WHERE type='table' AND name=" . $adapter->quoteValue($table)));
                if (!$exists) {
                    $db->query(
                        "CREATE TABLE \"{$table}\" ("
                        . "\"uid\" INTEGER PRIMARY KEY NOT NULL,"
                        . "\"enabled\" INTEGER NOT NULL DEFAULT 0,"
                        . "\"secret\" TEXT NOT NULL DEFAULT '',"
                        . "\"recovery_codes\" TEXT DEFAULT NULL,"
                        . "\"last_used_step\" INTEGER NOT NULL DEFAULT 0,"
                        . "\"enabled_at\" INTEGER NOT NULL DEFAULT 0,"
                        . "\"updated_at\" INTEGER NOT NULL DEFAULT 0"
                        . ")"
                    );
                }
            } elseif ($driver === 'pgsql') {
                $exists = $db->fetchRow($db->select('tablename')->from('pg_tables')->where('schemaname = current_schema()')->where('tablename = ?', $table));
                if (!$exists) {
                    $db->query(
                        "CREATE TABLE \"{$table}\" ("
                        . "\"uid\" INTEGER PRIMARY KEY,"
                        . "\"enabled\" SMALLINT NOT NULL DEFAULT 0,"
                        . "\"secret\" VARCHAR(512) NOT NULL DEFAULT '',"
                        . "\"recovery_codes\" TEXT DEFAULT NULL,"
                        . "\"last_used_step\" BIGINT NOT NULL DEFAULT 0,"
                        . "\"enabled_at\" INTEGER NOT NULL DEFAULT 0,"
                        . "\"updated_at\" INTEGER NOT NULL DEFAULT 0"
                        . ")"
                    );
                }
            }
            $ensured = true;
        } catch (Throwable $e) {
            error_log('MiraiCore 2FA schema error: ' . $e->getMessage());
        }
    }

    public static function isGlobalEnabled(): bool
    {
        try {
            $options = Typecho_Widget::widget('Widget_Options');
            return !isset($options->twoFactorEnabled) || (string)$options->twoFactorEnabled === '1';
        } catch (Throwable $e) {
            return true;
        }
    }

    public static function getIssuer(): string
    {
        try {
            $options = Typecho_Widget::widget('Widget_Options');
            $custom = isset($options->twoFactorIssuer) ? trim((string)$options->twoFactorIssuer) : '';
            if ($custom !== '') {
                return $custom;
            }
            $siteTitle = isset($options->siteTitle) ? trim((string)$options->siteTitle) : '';
            if ($siteTitle !== '') {
                return $siteTitle;
            }
            $title = isset($options->title) ? trim((string)$options->title) : '';
            return $title !== '' ? $title : 'Mirai';
        } catch (Throwable $e) {
            return 'Mirai';
        }
    }

    public static function getTrustDeviceDays(): int
    {
        try {
            $options = Typecho_Widget::widget('Widget_Options');
            $days = isset($options->twoFactorRememberDays) ? (int)$options->twoFactorRememberDays : 0;
            return max(0, min(90, $days));
        } catch (Throwable $e) {
            return 0;
        }
    }

    public static function getRecord(int $uid): ?array
    {
        if ($uid <= 0) {
            return null;
        }
        self::ensureSchema();
        try {
            $db = Typecho_Db::get();
            $row = $db->fetchRow(
                $db->select()->from('table.mirai_2fa')->where('uid = ?', $uid)->limit(1)
            );
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            // 2FA 状态读取失败时必须阻止继续登录，不能按“未开启”放行。
            throw new RuntimeException('双因素认证数据读取失败，请稍后重试', 0, $e);
        }
    }

    public static function isUserEnabled(int $uid): bool
    {
        if (!self::isGlobalEnabled() || $uid <= 0) {
            return false;
        }
        $row = self::getRecord($uid);
        return $row !== null && (int)($row['enabled'] ?? 0) === 1;
    }

    public static function getEnabledMap(array $uids): array
    {
        $uids = array_values(array_unique(array_filter(array_map('intval', $uids), static function ($id) {
            return $id > 0;
        })));
        if (empty($uids)) {
            return [];
        }
        self::ensureSchema();
        try {
            $db = Typecho_Db::get();
            $rows = $db->fetchAll(
                $db->select('uid')->from('table.mirai_2fa')
                    ->where('uid IN ?', $uids)
                    ->where('enabled = ?', 1)
            );
            $map = [];
            foreach ($rows as $row) {
                $map[(int)$row['uid']] = true;
            }
            return $map;
        } catch (Throwable $e) {
            return [];
        }
    }

    public static function getUserStatus(int $uid): array
    {
        $row = self::getRecord($uid);
        $enabled = $row !== null && (int)($row['enabled'] ?? 0) === 1;
        $codes = [];
        if ($enabled && !empty($row['recovery_codes'])) {
            $decoded = json_decode((string)$row['recovery_codes'], true);
            if (is_array($decoded)) {
                $codes = $decoded;
            }
        }
        return [
            'enabled' => $enabled,
            'enabled_at' => $enabled ? (int)($row['enabled_at'] ?? 0) : 0,
            'recovery_remaining' => count($codes),
        ];
    }

    public static function beginSetup(int $uid, string $accountLabel = ''): array
    {
        if ($uid <= 0) {
            throw new RuntimeException('用户未登录');
        }
        self::ensureSession();
        self::ensureSchema();

        if (self::isUserEnabled($uid)) {
            throw new RuntimeException('双因素认证已开启，如需更换认证器请先关闭当前绑定');
        }

        if ($accountLabel === '') {
            $db = Typecho_Db::get();
            $u = $db->fetchRow($db->select('name', 'mail')->from('table.users')->where('uid = ?', $uid)->limit(1));
            $accountLabel = !empty($u['mail']) ? (string)$u['mail'] : (!empty($u['name']) ? (string)$u['name'] : ('uid-' . $uid));
        }

        $secret = MiraiCore_TwoFactor_Totp::generateSecret(20);
        $issuer = self::getIssuer();
        $otpauthUri = MiraiCore_TwoFactor_Totp::buildOtpAuthUri($issuer, $accountLabel, $secret);

        $_SESSION[self::SESSION_SETUP_KEY] = [
            'uid' => $uid,
            'secret' => $secret,
            'created' => time(),
        ];

        return [
            'secret' => $secret,
            'secret_formatted' => trim(chunk_split($secret, 4, ' ')),
            'otpauth_uri' => $otpauthUri,
            'issuer' => $issuer,
            'account' => $accountLabel,
        ];
    }

    public static function confirmSetup(int $uid, string $code): array
    {
        if ($uid <= 0) {
            return ['success' => false, 'msg' => '用户未登录'];
        }
        self::ensureSession();
        self::ensureSchema();

        if (self::isUserEnabled($uid)) {
            return ['success' => false, 'msg' => '双因素认证已开启，请刷新页面'];
        }

        $setup = $_SESSION[self::SESSION_SETUP_KEY] ?? null;
        if (!is_array($setup) || (int)($setup['uid'] ?? 0) !== $uid || empty($setup['secret'])) {
            return ['success' => false, 'msg' => '绑定会话已失效，请重新生成二维码'];
        }
        if (time() - (int)($setup['created'] ?? 0) > self::SETUP_TTL) {
            unset($_SESSION[self::SESSION_SETUP_KEY]);
            return ['success' => false, 'msg' => '绑定会话已超时，请重新生成二维码'];
        }

        $secret = (string)$setup['secret'];
        $matchedStep = null;
        if (!MiraiCore_TwoFactor_Totp::verifyCode($secret, $code, 1, null, $matchedStep)) {
            return ['success' => false, 'msg' => '动态验证码错误，请确认手机时间已同步后重试'];
        }

        $recovery = MiraiCore_TwoFactor_Totp::generateRecoveryCodes(8);
        $encryptedSecret = self::encryptSecret($secret);
        $now = time();

        $db = Typecho_Db::get();
        $existing = self::getRecord($uid);
        $payload = [
            'enabled' => 1,
            'secret' => $encryptedSecret,
            'recovery_codes' => json_encode($recovery['hashes']),
            'last_used_step' => (int)$matchedStep,
            'enabled_at' => $now,
            'updated_at' => $now,
        ];

        if ($existing) {

            $affected = $db->query(
                $db->update('table.mirai_2fa')
                    ->rows($payload)
                    ->where('uid = ?', $uid)
                    ->where('enabled = ?', 0)
            );
            if ((int)$affected !== 1) {
                return ['success' => false, 'msg' => '绑定状态已变化，请刷新页面后重试'];
            }
        } else {
            try {
                $payload['uid'] = $uid;
                $db->query($db->insert('table.mirai_2fa')->rows($payload));
            } catch (Throwable $e) {
                if (self::isUserEnabled($uid)) {
                    return ['success' => false, 'msg' => '双因素认证已开启，请刷新页面'];
                }
                throw $e;
            }
        }

        unset($_SESSION[self::SESSION_SETUP_KEY]);
        self::clearTrustedDeviceCookie();

        if (class_exists('MiraiCore_Logs_Hook')) {
            MiraiCore_Logs_Hook::addEvent('2fa_enabled', ['uid' => $uid]);
        }

        return [
            'success' => true,
            'msg' => '双因素认证已开启',
            'recovery_codes' => $recovery['plain'],
        ];
    }

    public static function verifyForUser(int $uid, string $input): array
    {
        if ($uid <= 0) {
            return ['success' => false, 'msg' => '用户无效'];
        }
        $row = self::getRecord($uid);
        if (!$row || (int)($row['enabled'] ?? 0) !== 1) {
            return ['success' => false, 'msg' => '该账号未启用双因素认证'];
        }

        $trimmed = trim($input);
        if ($trimmed === '') {
            return ['success' => false, 'msg' => '请输入动态验证码或备用恢复码'];
        }

        $db = Typecho_Db::get();
        if (preg_match('/^\d{6}$/', preg_replace('/\s+/', '', $trimmed))) {
            $secret = self::decryptSecret((string)$row['secret']);
            if ($secret === '') {
                return [
                    'success' => false,
                    'system_error' => true,
                    'msg' => '双因素密钥解析失败，请联系管理员重置，或使用备用恢复码',
                ];
            }

            $lastStep = (int)($row['last_used_step'] ?? 0);
            $matchedStep = null;
            if (MiraiCore_TwoFactor_Totp::verifyCode($secret, $trimmed, 1, $lastStep > 0 ? $lastStep : null, $matchedStep)) {
                // 条件更新保证同一时间片只能有一个请求验证成功。
                $affected = $db->query(
                    $db->update('table.mirai_2fa')
                        ->rows(['last_used_step' => (int)$matchedStep, 'updated_at' => time()])
                        ->where('uid = ?', $uid)
                        ->where('enabled = ?', 1)
                        ->where('last_used_step < ?', (int)$matchedStep)
                );
                if ((int)$affected !== 1) {
                    return ['success' => false, 'msg' => '该动态验证码已使用，请输入最新验证码'];
                }
                return ['success' => true, 'msg' => '验证成功', 'used_recovery' => false];
            }
            return ['success' => false, 'msg' => '动态验证码无效或已过期，请重新输入'];
        }

        // 恢复码验证不依赖 TOTP 密钥，密钥损坏时仍能用于自救。
        $normalized = MiraiCore_TwoFactor_Totp::normalizeRecoveryCode($trimmed);
        if (strlen($normalized) === 8) {
            $oldHashesJson = (string)($row['recovery_codes'] ?? '[]');
            $hashes = json_decode($oldHashesJson, true);
            if (is_array($hashes) && !empty($hashes)) {
                foreach ($hashes as $idx => $hash) {
                    if (is_string($hash) && password_verify($normalized, $hash)) {
                        unset($hashes[$idx]);
                        $remaining = array_values($hashes);
                        // 比较并交换，防止恢复码被并发请求重复使用。
                        $affected = $db->query(
                            $db->update('table.mirai_2fa')
                                ->rows(['recovery_codes' => json_encode($remaining), 'updated_at' => time()])
                                ->where('uid = ?', $uid)
                                ->where('enabled = ?', 1)
                                ->where('recovery_codes = ?', $oldHashesJson)
                        );
                        if ((int)$affected !== 1) {
                            return ['success' => false, 'msg' => '恢复码状态已变化，请输入新的恢复码'];
                        }
                        return [
                            'success' => true,
                            'msg' => '备用恢复码验证成功',
                            'used_recovery' => true,
                            'remaining_recovery' => count($remaining),
                        ];
                    }
                }
            }
            return ['success' => false, 'msg' => '备用恢复码无效或已被使用'];
        }

        return ['success' => false, 'msg' => '请输入 6 位数字验证码或 8 位备用恢复码'];
    }

    public static function regenerateRecoveryCodes(int $uid): array
    {
        $row = self::getRecord($uid);
        if (!$row || (int)($row['enabled'] ?? 0) !== 1) {
            return ['success' => false, 'msg' => '请先开启双因素认证'];
        }

        $recovery = MiraiCore_TwoFactor_Totp::generateRecoveryCodes(8);
        $db = Typecho_Db::get();
        $db->query(
            $db->update('table.mirai_2fa')
                ->rows(['recovery_codes' => json_encode($recovery['hashes']), 'updated_at' => time()])
                ->where('uid = ?', $uid)
        );

        return [
            'success' => true,
            'msg' => '备用恢复码已重新生成',
            'recovery_codes' => $recovery['plain'],
        ];
    }

    public static function disableForUser(int $uid): array
    {
        if ($uid <= 0) {
            return ['success' => false, 'msg' => '用户无效'];
        }

        self::ensureSchema();
        $db = Typecho_Db::get();
        $db->query(
            $db->update('table.mirai_2fa')
                ->rows([
                    'enabled' => 0,
                    'secret' => '',
                    'recovery_codes' => null,
                    'last_used_step' => 0,
                    'updated_at' => time(),
                ])
                ->where('uid = ?', $uid)
        );
        self::clearTrustedDeviceCookie();

        if (class_exists('MiraiCore_Logs_Hook')) {
            MiraiCore_Logs_Hook::addEvent('2fa_disabled', ['uid' => $uid]);
        }

        return ['success' => true, 'msg' => '已关闭双因素认证'];
    }

    public static function adminResetUsers(array $uids, int $operatorUid): int
    {
        self::ensureSchema();
        $uids = array_values(array_unique(array_filter(array_map('intval', $uids), static function ($id) {
            return $id > 0;
        })));
        if (empty($uids)) {
            return 0;
        }

        $db = Typecho_Db::get();
        $founder = $db->fetchObject($db->select(['MIN(uid)' => 'num'])->from('table.users'));
        $founderUid = $founder ? (int)$founder->num : 0;

        $targets = [];
        foreach ($uids as $uid) {
            if ($uid === $founderUid && $operatorUid !== $founderUid) {
                continue;
            }
            if (self::isUserEnabled($uid)) {
                $targets[] = $uid;
            }
        }
        if (empty($targets)) {
            return 0;
        }

        $affected = (int)$db->query(
            $db->update('table.mirai_2fa')
                ->rows([
                    'enabled' => 0,
                    'secret' => '',
                    'recovery_codes' => null,
                    'last_used_step' => 0,
                    'updated_at' => time(),
                ])
                ->where('uid IN ?', $targets)
        );
        if (class_exists('MiraiCore_Logs_Hook')) {
            MiraiCore_Logs_Hook::addEvent('2fa_admin_reset', [
                'operator_uid' => $operatorUid,
                'target_uids' => $targets,
                'affected' => $affected,
            ]);
            MiraiCore_Logs_Hook::setMeta([
                'source' => 'theme_admin',
                'module' => 'two_factor',
                'action' => 'admin_reset',
                'level' => 'info',
                'target_type' => 'user',
                'target_id' => implode(',', array_slice($targets, 0, 10)),
                'message' => "管理员重置 {$affected} 个用户的双因素认证",
            ]);
        }
        return $affected;
    }

    public static function verifyUserPassword(int $uid, string $password): bool
    {
        if ($uid <= 0 || $password === '') {
            return false;
        }
        $db = Typecho_Db::get();
        $user = $db->fetchRow($db->select('password')->from('table.users')->where('uid = ?', $uid)->limit(1));
        if (!$user || empty($user['password'])) {
            return false;
        }
        $stored = (string)$user['password'];
        if (substr($stored, 0, 3) === '$P$') {
            $hasher = new \Utils\PasswordHash(8, true);
            return $hasher->checkPassword($password, $stored);
        }
        return \Typecho\Common::hashValidate($password, $stored);
    }

    public static function createPendingChallenge(int $uid, array $meta = []): array
    {
        self::ensureSession();
        $nonce = bin2hex(random_bytes(16));
        $challenge = [
            'uid' => $uid,
            'source' => (string)($meta['source'] ?? 'frontend'),
            'remember' => !empty($meta['remember']) ? 1 : 0,
            'referer' => (string)($meta['referer'] ?? ''),
            'oauth_bind' => !empty($meta['oauth_bind']) ? 1 : 0,
            'rurl' => (string)($meta['rurl'] ?? ''),
            'nonce' => $nonce,
            'expires' => time() + self::PENDING_TTL,
            'attempts' => 0,
        ];
        $_SESSION[self::SESSION_PENDING_KEY] = $challenge;
        return $challenge;
    }

    public static function getPendingChallenge(?string $expectedSource = null): ?array
    {
        self::ensureSession();
        $pending = $_SESSION[self::SESSION_PENDING_KEY] ?? null;
        if (!is_array($pending) || empty($pending['uid']) || empty($pending['nonce'])) {
            return null;
        }
        if (time() > (int)($pending['expires'] ?? 0)) {
            self::clearPendingChallenge();
            return null;
        }
        if ($expectedSource !== null && ($pending['source'] ?? '') !== $expectedSource) {
            return null;
        }
        return $pending;
    }

    public static function recordPendingFailure(): int
    {
        self::ensureSession();
        if (!isset($_SESSION[self::SESSION_PENDING_KEY]) || !is_array($_SESSION[self::SESSION_PENDING_KEY])) {
            return 0;
        }
        $attempts = (int)($_SESSION[self::SESSION_PENDING_KEY]['attempts'] ?? 0) + 1;
        $_SESSION[self::SESSION_PENDING_KEY]['attempts'] = $attempts;
        if ($attempts >= self::MAX_PENDING_ATTEMPTS) {
            self::clearPendingChallenge();
        }
        return self::MAX_PENDING_ATTEMPTS - $attempts;
    }

    public static function clearPendingChallenge(): void
    {
        self::ensureSession();
        unset($_SESSION[self::SESSION_PENDING_KEY]);
    }

    public static function issueTrustedDeviceCookie(int $uid): void
    {
        $days = self::getTrustDeviceDays();
        if ($days <= 0 || $uid <= 0 || headers_sent()) {
            return;
        }
        $row = self::getRecord($uid);
        if (!$row || empty($row['secret'])) {
            return;
        }

        $exp = time() + ($days * 86400);
        $secretBind = hash('sha256', (string)$row['secret']);
        $payload = $uid . '.' . $exp . '.' . substr($secretBind, 0, 16);
        $sig = hash_hmac('sha256', $payload, self::getMasterKey());
        $value = base64_encode($payload . '.' . $sig);

        $secure = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
        setcookie(self::TRUST_COOKIE_NAME, $value, [
            'expires' => $exp,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    public static function isTrustedDevice(int $uid): bool
    {
        $days = self::getTrustDeviceDays();
        if ($days <= 0 || $uid <= 0) {
            return false;
        }
        $raw = $_COOKIE[self::TRUST_COOKIE_NAME] ?? '';
        if (!is_string($raw) || $raw === '') {
            return false;
        }
        $decoded = base64_decode($raw, true);
        if (!is_string($decoded)) {
            return false;
        }
        $parts = explode('.', $decoded);
        if (count($parts) !== 4) {
            return false;
        }
        [$cookieUid, $exp, $secretTag, $sig] = $parts;
        if ((int)$cookieUid !== $uid || (int)$exp < time()) {
            return false;
        }
        $payload = $cookieUid . '.' . $exp . '.' . $secretTag;
        $expectedSig = hash_hmac('sha256', $payload, self::getMasterKey());
        if (!hash_equals($expectedSig, $sig)) {
            return false;
        }
        $row = self::getRecord($uid);
        if (!$row || (int)($row['enabled'] ?? 0) !== 1 || empty($row['secret'])) {
            return false;
        }
        $expectedTag = substr(hash('sha256', (string)$row['secret']), 0, 16);
        return hash_equals($expectedTag, $secretTag);
    }

    public static function clearTrustedDeviceCookie(): void
    {
        if (headers_sent()) {
            return;
        }
        $secure = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
        setcookie(self::TRUST_COOKIE_NAME, '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private static function getMasterKey(): string
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        $stored = self::readStoredMasterKey();
        if (strlen($stored) < 32) {
            $newHex = bin2hex(random_bytes(32));
            $db = Typecho_Db::get();

            try {
                // Helper::setOption 在记录不存在时只 UPDATE、不 INSERT，不能直接用于初始化。
                $affected = $db->query(
                    $db->update('table.options')
                        ->rows(['value' => $newHex])
                        ->where('name = ?', self::MASTER_KEY_OPTION)
                        ->where('user = ?', 0)
                );
                if ((int)$affected === 0) {
                    $db->query(
                        $db->insert('table.options')->rows([
                            'name' => self::MASTER_KEY_OPTION,
                            'value' => $newHex,
                            'user' => 0,
                        ])
                    );
                }
            } catch (Throwable $e) {
                // 并发初始化时另一请求可能已写入，下面统一重新读取并校验。
            }

            $stored = self::readStoredMasterKey();
        }

        if (strlen($stored) < 32) {
            throw new RuntimeException('双因素认证主密钥初始化失败，请检查数据库写权限');
        }

        $cached = hash('sha256', $stored, true);
        return $cached;
    }

    private static function readStoredMasterKey(): string
    {
        $db = Typecho_Db::get();
        $row = $db->fetchRow(
            $db->select('value')->from('table.options')
                ->where('name = ?', self::MASTER_KEY_OPTION)
                ->where('user = ?', 0)
                ->limit(1)
        );
        return $row && !empty($row['value']) ? trim((string)$row['value']) : '';
    }

    private static function encryptSecret(string $plain): string
    {
        if (!function_exists('openssl_encrypt')) {
            return 'plain:' . base64_encode($plain);
        }
        $key = self::getMasterKey();
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if ($cipher === false) {
            return 'plain:' . base64_encode($plain);
        }
        $mac = hash_hmac('sha256', $iv . $cipher, $key, true);
        return 'v1:' . base64_encode($iv . $mac . $cipher);
    }

    private static function decryptSecret(string $stored): string
    {
        if (strpos($stored, 'plain:') === 0) {
            $raw = base64_decode(substr($stored, 6), true);
            return is_string($raw) ? $raw : '';
        }
        if (strpos($stored, 'v1:') === 0 && function_exists('openssl_decrypt')) {
            $blob = base64_decode(substr($stored, 3), true);
            if (!is_string($blob) || strlen($blob) <= 48) {
                return '';
            }
            $iv = substr($blob, 0, 16);
            $mac = substr($blob, 16, 32);
            $cipher = substr($blob, 48);
            $key = self::getMasterKey();
            $expectedMac = hash_hmac('sha256', $iv . $cipher, $key, true);
            if (!hash_equals($expectedMac, $mac)) {
                return '';
            }
            $plain = openssl_decrypt($cipher, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
            return is_string($plain) ? $plain : '';
        }
        return preg_match('/^[A-Z2-7]{16,}$/', strtoupper($stored)) ? strtoupper($stored) : '';
    }
}
