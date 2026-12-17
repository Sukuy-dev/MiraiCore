<?php
if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

class MiraiCore_TwoFactor_Totp
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const RECOVERY_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function generateSecret(int $bytes = 20): string
    {
        $bytes = max(16, $bytes);
        $raw = random_bytes($bytes);
        return self::base32Encode($raw);
    }

    public static function base32Encode(string $data): string
    {
        if ($data === '') {
            return '';
        }

        $alphabet = self::BASE32_ALPHABET;
        $buffer = 0;
        $bitsLeft = 0;
        $output = '';

        $len = strlen($data);
        for ($i = 0; $i < $len; $i++) {
            $buffer = ($buffer << 8) | ord($data[$i]);
            $bitsLeft += 8;
            while ($bitsLeft >= 5) {
                $bitsLeft -= 5;
                $output .= $alphabet[($buffer >> $bitsLeft) & 0x1F];
            }
        }

        if ($bitsLeft > 0) {
            $output .= $alphabet[($buffer << (5 - $bitsLeft)) & 0x1F];
        }

        return $output;
    }

    public static function base32Decode(string $secret): string
    {
        $clean = strtoupper(preg_replace('/[\s=\-]+/', '', $secret));
        if ($clean === '') {
            return '';
        }

        $map = array_flip(str_split(self::BASE32_ALPHABET));
        $buffer = 0;
        $bitsLeft = 0;
        $output = '';

        $len = strlen($clean);
        for ($i = 0; $i < $len; $i++) {
            $ch = $clean[$i];
            if (!isset($map[$ch])) {
                return '';
            }
            $buffer = ($buffer << 5) | $map[$ch];
            $bitsLeft += 5;
            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $output .= chr(($buffer >> $bitsLeft) & 0xFF);
            }
        }

        return $output;
    }

    public static function getCode(string $secret, ?int $timeSlice = null, int $period = 30, int $digits = 6): string
    {
        $secretBytes = self::base32Decode($secret);
        if ($secretBytes === '') {
            return '';
        }

        if ($timeSlice === null) {
            $timeSlice = intdiv(time(), $period);
        }

        $hi = ($timeSlice >> 32) & 0xFFFFFFFF;
        $lo = $timeSlice & 0xFFFFFFFF;
        $counter = pack('N2', $hi, $lo);

        $hmac = hash_hmac('sha1', $counter, $secretBytes, true);
        $offset = ord($hmac[strlen($hmac) - 1]) & 0x0F;
        $value = ((ord($hmac[$offset]) & 0x7F) << 24)
            | ((ord($hmac[$offset + 1]) & 0xFF) << 16)
            | ((ord($hmac[$offset + 2]) & 0xFF) << 8)
            | (ord($hmac[$offset + 3]) & 0xFF);

        $mod = (int)pow(10, $digits);
        return str_pad((string)($value % $mod), $digits, '0', STR_PAD_LEFT);
    }

    public static function verifyCode(
        string $secret,
        string $code,
        int $discrepancy = 1,
        ?int $lastUsedStep = null,
        ?int &$matchedStep = null,
        ?int $timestamp = null,
        int $period = 30,
        int $digits = 6
    ): bool {
        $normalized = preg_replace('/\s+/', '', trim($code));
        if (!preg_match('/^\d{' . $digits . '}$/', $normalized)) {
            return false;
        }

        $secretBytes = self::base32Decode($secret);
        if ($secretBytes === '') {
            return false;
        }

        $now = $timestamp ?? time();
        $currentStep = intdiv($now, $period);

        for ($offset = -$discrepancy; $offset <= $discrepancy; $offset++) {
            $step = $currentStep + $offset;
            if ($step < 0) {
                continue;
            }
            if ($lastUsedStep !== null && $step <= $lastUsedStep) {
                continue;
            }
            $expected = self::getCode($secret, $step, $period, $digits);
            if ($expected !== '' && hash_equals($expected, $normalized)) {
                $matchedStep = $step;
                return true;
            }
        }

        return false;
    }

    public static function buildOtpAuthUri(string $issuer, string $account, string $secret): string
    {
        $cleanIssuer = trim(str_replace([':', "\r", "\n"], ' ', $issuer));
        if ($cleanIssuer === '') {
            $cleanIssuer = 'Typecho';
        }
        $cleanAccount = trim(str_replace([':', "\r", "\n"], ' ', $account));
        if ($cleanAccount === '') {
            $cleanAccount = 'user';
        }

        $label = rawurlencode($cleanIssuer) . ':' . rawurlencode($cleanAccount);
        $query = http_build_query([
            'secret' => strtoupper(preg_replace('/[\s=\-]+/', '', $secret)),
            'issuer' => $cleanIssuer,
            'algorithm' => 'SHA1',
            'digits' => 6,
            'period' => 30,
        ], '', '&', PHP_QUERY_RFC3986);

        return 'otpauth://totp/' . $label . '?' . $query;
    }

    public static function generateRecoveryCodes(int $count = 8): array
    {
        $alphabet = self::RECOVERY_ALPHABET;
        $maxIdx = strlen($alphabet) - 1;
        $plain = [];
        $hashes = [];

        for ($i = 0; $i < $count; $i++) {
            $part1 = '';
            $part2 = '';
            for ($j = 0; $j < 4; $j++) {
                $part1 .= $alphabet[random_int(0, $maxIdx)];
                $part2 .= $alphabet[random_int(0, $maxIdx)];
            }
            $code = $part1 . '-' . $part2;
            $plain[] = $code;
            $hashes[] = password_hash(self::normalizeRecoveryCode($code), PASSWORD_DEFAULT);
        }

        return ['plain' => $plain, 'hashes' => $hashes];
    }

    public static function normalizeRecoveryCode(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim($code)));
    }
}