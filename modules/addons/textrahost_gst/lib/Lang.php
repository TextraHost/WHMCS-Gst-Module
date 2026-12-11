<?php
/**
 * TextraHost GST - tiny translation loader for client-facing messages.
 *
 * Strings live in lang/<language>.php as $_ADDONLANG (the WHMCS addon format),
 * falling back to english.php.
 */

namespace TextraHost\Gst;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Lang
{
    private static $strings = null;

    public static function get($key, array $replace = [])
    {
        if (self::$strings === null) {
            self::$strings = self::load('english');
            $language = self::currentLanguage();
            if ($language !== '' && $language !== 'english') {
                self::$strings = array_merge(self::$strings, self::load($language));
            }
        }
        $text = isset(self::$strings[$key]) ? self::$strings[$key] : $key;
        foreach ($replace as $k => $v) {
            $text = str_replace(':' . $k, (string) $v, $text);
        }
        return $text;
    }

    private static function load($language)
    {
        $language = preg_replace('/[^a-z_-]/', '', strtolower((string) $language));
        $file = Settings::moduleDir() . DIRECTORY_SEPARATOR . 'lang' . DIRECTORY_SEPARATOR . $language . '.php';
        if ($language === '' || !is_file($file)) {
            return [];
        }
        $_ADDONLANG = [];
        include $file;
        return is_array($_ADDONLANG) ? $_ADDONLANG : [];
    }

    private static function currentLanguage()
    {
        if (!empty($_SESSION['Language'])) {
            return (string) $_SESSION['Language'];
        }
        $default = Settings::whmcs('Language');
        return $default ? (string) $default : 'english';
    }
}
