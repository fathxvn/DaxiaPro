<?php

namespace App\Services;

use Dotenv\Dotenv;
use Illuminate\Support\Env;

final class ActivationSettings
{
    /** Save the encrypted settings together, leaving the current file intact on failure. */
    public function save(array $changes): bool
    {
        $path = realpath(app()->environmentFilePath());
        if (!$path || !is_file($path) || !is_writable($path)) {
            return false;
        }

        $lock = null;
        $temporary = null;
        try {
            $lock = fopen(storage_path('framework/activation.lock'), 'c');
            if (!$lock || !flock($lock, LOCK_EX)) {
                return false;
            }

            $original = file_get_contents($path);
            // Stage outside the application tree, including on cPanel where its root may be public.
            $staging = sys_get_temp_dir();
            if (stat($staging)['dev'] !== stat($path)['dev']) {
                $staging = dirname($path, 2);
            }
            $temporary = tempnam($staging, 'dxp-activation-');
            if (!$temporary || stat($temporary)['dev'] !== stat($path)['dev']
                || file_put_contents($temporary, $original) !== strlen($original)) {
                return false;
            }
            Env::writeVariables($changes, $temporary, overwrite: true);
            $candidate = Dotenv::parse(file_get_contents($temporary));
            $expected = array_replace(Dotenv::parse($original), $changes);
            ksort($candidate);
            ksort($expected);
            if ($candidate !== $expected
                || file_get_contents($path) !== $original) {
                return false;
            }

            if (fileowner($temporary) !== fileowner($path) || filegroup($temporary) !== filegroup($path)
                || !chmod($temporary, fileperms($path) & 0777)) {
                return false;
            }

            return rename($temporary, $path);
        } catch (\Exception) {
            // Parser and filesystem exceptions can contain environment values.
            return false;
        } finally {
            if ($temporary && is_file($temporary)) {
                unlink($temporary);
            }
            if (is_resource($lock)) {
                fclose($lock);
            }
        }
    }
}
