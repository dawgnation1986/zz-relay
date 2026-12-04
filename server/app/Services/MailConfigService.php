<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * 把后台保存的 SMTP 配置应用到 Laravel 邮件运行时。
 * 未配置 SMTP 主机时保持 .env / config/mail.php 的原有配置。
 */
class MailConfigService
{
    public const DEFAULT_PORT = 587;

    public static function apply(): bool
    {
        $host = trim((string) Setting::get('mail_host', ''));

        if ($host === '') {
            return false;
        }

        $encryption = strtolower(trim((string) Setting::get('mail_encryption', 'tls')));
        $port = (int) Setting::get('mail_port', self::defaultPort($encryption));
        if ($port < 1 || $port > 65535) {
            $port = self::defaultPort($encryption);
        }

        $scheme = match ($encryption) {
            'ssl', 'smtps' => 'smtps',
            'tls', 'starttls', 'smtp' => 'smtp',
            default => null,
        };

        $username = trim((string) Setting::get('mail_username', ''));
        $password = self::secret('mail_password');
        $fromAddress = trim((string) Setting::get('mail_from_address', ''));
        $fromName = trim((string) Setting::get('mail_from_name', ''));

        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.transport' => 'smtp',
            'mail.mailers.smtp.scheme' => $scheme,
            'mail.mailers.smtp.url' => null,
            'mail.mailers.smtp.host' => $host,
            'mail.mailers.smtp.port' => $port,
            'mail.mailers.smtp.username' => $username !== '' ? $username : null,
            'mail.mailers.smtp.password' => $password !== '' ? $password : null,
            'mail.mailers.smtp.timeout' => 15,
            'mail.from.address' => $fromAddress !== '' ? $fromAddress : ($username !== '' ? $username : config('mail.from.address')),
            'mail.from.name' => $fromName !== '' ? $fromName : config('app.name', 'ZZ Relay'),
        ]);

        return true;
    }

    public static function isConfigured(): bool
    {
        return trim((string) Setting::get('mail_host', '')) !== '';
    }

    public static function secret(string $key): string
    {
        $value = (string) Setting::get($key, '');

        if ($value === '') {
            return '';
        }

        if (str_starts_with($value, 'enc:')) {
            try {
                return Crypt::decryptString(substr($value, 4));
            } catch (\Throwable $e) {
                Log::warning($key.' decrypt failed');

                return '';
            }
        }

        return $value;
    }

    public static function defaultPort(string $encryption): int
    {
        return match (strtolower(trim($encryption))) {
            'ssl', 'smtps' => 465,
            'none', 'plain' => 25,
            default => self::DEFAULT_PORT,
        };
    }
}
