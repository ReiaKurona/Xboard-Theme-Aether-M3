<?php

namespace Plugin\ThemeApiAdapter\Controllers;

use OpenSSLAsymmetricKey;
use RuntimeException;

final class TransportKey
{
    public const BYTES = 256;

    public static function load(): OpenSSLAsymmetricKey
    {
        $path = storage_path('app/theme-api-adapter/transport.pem');
        try {
            if (!is_file($path)) {
                self::create($path);
            }
            $pem = file_get_contents($path);
            $key = $pem === false ? false : openssl_pkey_get_private($pem);
            if ($key === false) {
                throw new RuntimeException('Invalid theme API transport key.');
            }

            return $key;
        } catch (\Throwable $exception) {
            report($exception);
            abort(503, '通信密钥暂不可用');
        }
    }

    private static function create(string $path): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create theme API transport key directory.');
        }
        $lock = fopen($path . '.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Could not create theme API transport key lock.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Could not lock theme API transport key.');
            }
            clearstatcache(true, $path);
            if (is_file($path)) {
                return;
            }
            $key = openssl_pkey_new([
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
                'private_key_bits' => self::BYTES * 8,
            ]);
            if ($key === false || !openssl_pkey_export($key, $pem)) {
                throw new RuntimeException('Could not generate theme API transport key.');
            }
            $temporary = tempnam($directory, 'transport-');
            if ($temporary === false) {
                throw new RuntimeException('Could not reserve file for theme API transport key.');
            }
            try {
                if (!chmod($temporary, 0600) || file_put_contents($temporary, $pem) !== strlen($pem)
                    || !rename($temporary, $path)) {
                    throw new RuntimeException('Could not save theme API transport key.');
                }
            } finally {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }
        } finally {
            fclose($lock);
        }
    }
}
