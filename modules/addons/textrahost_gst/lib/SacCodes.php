<?php
/**
 * TextraHost GST - SAC / HSN code storage and lookup per invoice item.
 *
 * Code types: default (manual / misc items), domain, group, product, addon.
 * A product code overrides its group code; anything unresolved falls back to
 * the default code.
 */

namespace TextraHost\Gst;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class SacCodes
{
    const DEFAULT_CODE = '998315';

    const TYPES = ['default', 'domain', 'group', 'product', 'addon'];

    private static $cache = null;

    public static function isValidCode($code)
    {
        return (bool) preg_match('/^\d{4,8}$/', (string) $code);
    }

    /** @return array type => [relid => code] */
    public static function all()
    {
        if (self::$cache === null) {
            self::$cache = array_fill_keys(self::TYPES, []);
            foreach (Capsule::table(Settings::TABLE_CODES)->get(['type', 'relid', 'code']) as $row) {
                if (isset(self::$cache[$row->type])) {
                    self::$cache[$row->type][(int) $row->relid] = $row->code;
                }
            }
        }
        return self::$cache;
    }

    public static function get($type, $relid = 0)
    {
        $all = self::all();
        return isset($all[$type][(int) $relid]) ? $all[$type][(int) $relid] : '';
    }

    /**
     * Save a code; an empty code deletes the row (inherit / fall back).
     */
    public static function set($type, $relid, $code)
    {
        if (!in_array($type, self::TYPES, true)) {
            return false;
        }
        $code = trim((string) $code);
        $where = ['type' => $type, 'relid' => (int) $relid];
        if ($code === '') {
            Capsule::table(Settings::TABLE_CODES)->where($where)->delete();
        } elseif (self::isValidCode($code)) {
            if (Capsule::table(Settings::TABLE_CODES)->where($where)->exists()) {
                Capsule::table(Settings::TABLE_CODES)->where($where)->update(['code' => $code]);
            } else {
                Capsule::table(Settings::TABLE_CODES)->insert($where + ['code' => $code]);
            }
        } else {
            return false;
        }
        self::$cache = null;
        return true;
    }

    public static function defaultCode()
    {
        $code = self::get('default');
        return $code !== '' ? $code : self::DEFAULT_CODE;
    }

    public static function domainCode()
    {
        $code = self::get('domain');
        return $code !== '' ? $code : self::defaultCode();
    }

    public static function productCode($productId)
    {
        $code = self::get('product', $productId);
        if ($code !== '') {
            return $code;
        }
        $key = 'product:' . (int) $productId;
        if (!array_key_exists($key, self::$memo)) {
            self::$memo[$key] = (int) Capsule::table('tblproducts')->where('id', (int) $productId)->value('gid');
        }
        $groupId = self::$memo[$key];
        $code = $groupId ? self::get('group', $groupId) : '';
        return $code !== '' ? $code : self::defaultCode();
    }

    public static function addonCode($addonId)
    {
        $code = self::get('addon', $addonId);
        return $code !== '' ? $code : self::defaultCode();
    }

    /**
     * Resolve the code for one tblinvoiceitems row.
     */
    public static function forItem($item)
    {
        $type = (string) $item->type;
        $relid = (int) $item->relid;

        if (strpos($type, 'Domain') === 0) {
            return self::domainCode();
        }
        switch ($type) {
            case 'Hosting':
            case 'PromoHosting':
                $pid = self::serviceProductId($relid);
                return $pid ? self::productCode($pid) : self::defaultCode();
            case 'Addon':
            case 'PromoAddon':
                $key = 'addon:' . $relid;
                if (!array_key_exists($key, self::$memo)) {
                    self::$memo[$key] = (int) Capsule::table('tblhostingaddons')->where('id', $relid)->value('addonid');
                }
                return self::$memo[$key] ? self::addonCode(self::$memo[$key]) : self::defaultCode();
            case 'Upgrade':
                $upgrade = Capsule::table('tblupgrades')->where('id', $relid)->first(['relid', 'type']);
                if ($upgrade && $upgrade->type === 'package') {
                    $pid = self::serviceProductId((int) $upgrade->relid);
                    return $pid ? self::productCode($pid) : self::defaultCode();
                }
                return self::defaultCode();
        }
        return self::defaultCode();
    }

    /** @var array per-request lookup cache */
    private static $memo = [];

    private static function serviceProductId($serviceId)
    {
        $key = 'service:' . (int) $serviceId;
        if (!array_key_exists($key, self::$memo)) {
            self::$memo[$key] = (int) Capsule::table('tblhosting')->where('id', (int) $serviceId)->value('packageid');
        }
        return self::$memo[$key];
    }

    /**
     * Append "SAC: 998315" to each item description (idempotent).
     */
    public static function appendToInvoice($invoiceId)
    {
        $label = Settings::sacLabel();
        $marker = '/(^|\n)\s*' . preg_quote($label, '/') . '\s*:\s*\d{4,8}\s*(\n|$)/';
        $items = Capsule::table('tblinvoiceitems')->where('invoiceid', (int) $invoiceId)->get(['id', 'type', 'relid', 'description']);
        foreach ($items as $item) {
            if (preg_match($marker, (string) $item->description)) {
                continue;
            }
            $code = self::forItem($item);
            Capsule::table('tblinvoiceitems')->where('id', $item->id)->update([
                'description' => rtrim((string) $item->description) . "\n" . $label . ': ' . $code,
            ]);
        }
    }

    /**
     * item id => code for an invoice.
     */
    public static function mapForInvoice($invoiceId)
    {
        $map = [];
        foreach (Capsule::table('tblinvoiceitems')->where('invoiceid', (int) $invoiceId)->get(['id', 'type', 'relid']) as $item) {
            $map[(int) $item->id] = self::forItem($item);
        }
        return $map;
    }
}
