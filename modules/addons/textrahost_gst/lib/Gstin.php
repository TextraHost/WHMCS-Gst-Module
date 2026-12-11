<?php
/**
 * TextraHost GST - GSTIN format and checksum validation.
 */

namespace TextraHost\Gst;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Gstin
{
    const CHARSET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    public static function normalise($gstin)
    {
        return strtoupper(preg_replace('/\s+/', '', (string) $gstin));
    }

    /**
     * 15 characters: 2-digit state code, 10-character PAN, entity number,
     * 'Z' (default) and a mod-36 check character.
     */
    public static function isValid($gstin)
    {
        $gstin = self::normalise($gstin);
        if (!preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z][A-Z][0-9A-Z]$/', $gstin)) {
            return false;
        }
        if (!States::isValidCode(substr($gstin, 0, 2))) {
            return false;
        }
        return self::checksum(substr($gstin, 0, 14)) === $gstin[14];
    }

    public static function stateCode($gstin)
    {
        $gstin = self::normalise($gstin);
        return strlen($gstin) >= 2 && ctype_digit(substr($gstin, 0, 2)) ? substr($gstin, 0, 2) : '';
    }

    public static function pan($gstin)
    {
        $gstin = self::normalise($gstin);
        return strlen($gstin) === 15 ? substr($gstin, 2, 10) : '';
    }

    public static function checksum($first14)
    {
        $sum = 0;
        $len = strlen($first14);
        for ($i = 0; $i < $len; $i++) {
            $value = strpos(self::CHARSET, $first14[$i]);
            if ($value === false) {
                return '';
            }
            $product = $value * (($i % 2) + 1);
            $sum += intdiv($product, 36) + ($product % 36);
        }
        return self::CHARSET[(36 - ($sum % 36)) % 36];
    }
}
