<?php declare(strict_types=1);
namespace Kulturhus\Native\Integration;

use Kulturhus\Native\Demo\Runtime;
use RuntimeException;

final class PublicFormSession
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $root = getenv('KH_NATIVE_MANAGER_SESSION_ROOT');
        if (!$root || !is_dir($root) || is_link($root)) {
            throw new RuntimeException('Privater Formularspeicher fehlt.');
        }
        $directory = $root . '/public-forms';
        if (is_link($directory) || (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory))) {
            throw new RuntimeException('Privater Formularspeicher ist nicht verfügbar.');
        }

        session_module_name('files');
        session_name(Runtime::active() ? 'DVM_DEMO_FORM_' . substr(Runtime::instance(), 0, 12) : 'KH_PUBLIC_FORM');
        session_save_path($directory);
        if (!session_start([
            'gc_maxlifetime' => 86400,
            'cookie_lifetime' => 0,
            'use_strict_mode' => 1,
            'use_only_cookies' => 1,
            'cookie_httponly' => 1,
            'cookie_secure' => getenv('VEREIN_MODE') === 'production',
            'cookie_samesite' => 'Strict',
            'cookie_path' => Runtime::active() ? '/demo' : '/',
        ])) {
            throw new RuntimeException('Formularsitzung nicht verfügbar.');
        }
    }
}
