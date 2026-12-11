<?php
/**
 * TextraHost GST - settings access.
 *
 * Admin-editable options live in tbladdonmodules (managed by WHMCS);
 * internal state (managed tax rule ids, custom field id, signature file...)
 * lives in mod_textrahost_gst_meta.
 */

namespace TextraHost\Gst;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Settings
{
    const MODULE = 'textrahost_gst';
    const VERSION = '2.0.0';

    const TABLE_META = 'mod_textrahost_gst_meta';
    const TABLE_CODES = 'mod_textrahost_gst_codes';
    const TABLE_INVOICES = 'mod_textrahost_gst_invoices';

    private static $config = null;
    private static $meta = null;

    private static $defaults = [
        'gstin' => '',
        'legal_name' => '',
        'state' => '',
        'gst_rate' => '18',
        'tax_mode' => 'split',
        'manage_tax_rules' => 'on',
        'gstin_source' => 'auto',
        'validate_gstin' => 'on',
        'gstin_state_match' => '',
        'append_sac' => 'on',
        'sac_label' => 'SAC',
        'update_invoice_date' => '',
        'delete_on_deactivate' => '',
    ];

    public static function get($key, $default = null)
    {
        if (self::$config === null) {
            self::$config = [];
            try {
                $rows = Capsule::table('tbladdonmodules')->where('module', self::MODULE)->get(['setting', 'value']);
                foreach ($rows as $row) {
                    self::$config[$row->setting] = $row->value;
                }
            } catch (\Exception $e) {
                // Table unavailable (should never happen inside WHMCS) - fall back to defaults.
            }
        }
        if (array_key_exists($key, self::$config) && self::$config[$key] !== null) {
            return self::$config[$key];
        }
        if ($default !== null) {
            return $default;
        }
        return isset(self::$defaults[$key]) ? self::$defaults[$key] : '';
    }

    /** WHMCS stores yes/no fields as "on" or "". */
    public static function enabled($key)
    {
        $value = self::get($key);
        return $value === 'on' || $value === '1' || $value === 'yes' || $value === true;
    }

    public static function homeState()
    {
        $state = (string) self::get('state');
        $code = States::codeFor($state);
        if ($code === '') {
            // Fall back to the state embedded in the configured GSTIN.
            $code = States::codeFor(Gstin::stateCode(self::get('gstin')));
        }
        return $code;
    }

    public static function rate()
    {
        $rate = (float) self::get('gst_rate');
        return $rate < 0 ? 0.0 : $rate;
    }

    public static function sacLabel()
    {
        $label = trim((string) self::get('sac_label'));
        return $label === '' ? 'SAC' : $label;
    }

    public static function isActive()
    {
        return self::get('version', '-') !== '-';
    }

    public static function flush()
    {
        self::$config = null;
        self::$meta = null;
    }

    /* ---------------------------------------------------------------- meta */

    public static function meta($key, $default = '')
    {
        if (self::$meta === null) {
            self::$meta = [];
            try {
                if (Capsule::schema()->hasTable(self::TABLE_META)) {
                    foreach (Capsule::table(self::TABLE_META)->get(['name', 'value']) as $row) {
                        self::$meta[$row->name] = $row->value;
                    }
                }
            } catch (\Exception $e) {
                // ignore
            }
        }
        return array_key_exists($key, self::$meta) ? self::$meta[$key] : $default;
    }

    public static function setMeta($key, $value)
    {
        $value = is_array($value) ? json_encode($value) : (string) $value;
        $exists = Capsule::table(self::TABLE_META)->where('name', $key)->exists();
        if ($exists) {
            Capsule::table(self::TABLE_META)->where('name', $key)->update(['value' => $value]);
        } else {
            Capsule::table(self::TABLE_META)->insert(['name' => $key, 'value' => $value]);
        }
        if (self::$meta !== null) {
            self::$meta[$key] = $value;
        }
    }

    public static function metaArray($key)
    {
        $decoded = json_decode((string) self::meta($key, '[]'), true);
        return is_array($decoded) ? $decoded : [];
    }

    /* -------------------------------------------------------------- helpers */

    public static function whmcs($key)
    {
        if (!class_exists('\WHMCS\Config\Setting')) {
            return null;
        }
        try {
            return \WHMCS\Config\Setting::getValue($key);
        } catch (\Exception $e) {
            return null;
        } catch (\Error $e) {
            return null;
        }
    }

    public static function systemUrl()
    {
        return rtrim((string) self::whmcs('SystemURL'), '/') . '/';
    }

    public static function moduleDir()
    {
        return dirname(__DIR__);
    }

    public static function moduleUrl()
    {
        return self::systemUrl() . 'modules/addons/' . self::MODULE . '/';
    }
}
