<?php
/**
 * TextraHost GST - Indian state / union territory registry.
 *
 * Maps GST state codes to names, alternative spellings and ISO codes so that
 * client addresses typed in any common form resolve to the same state.
 */

namespace TextraHost\Gst;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class States
{
    /**
     * code => [canonical name, is union territory without legislature (UTGST), aliases...]
     */
    private static $states = [
        '01' => ['Jammu and Kashmir', false, ['Jammu & Kashmir', 'J&K', 'JK']],
        '02' => ['Himachal Pradesh', false, ['HP']],
        '03' => ['Punjab', false, ['PB']],
        '04' => ['Chandigarh', true, ['CH']],
        '05' => ['Uttarakhand', false, ['Uttaranchal', 'UT', 'UK']],
        '06' => ['Haryana', false, ['HR']],
        '07' => ['Delhi', false, ['New Delhi', 'NCT of Delhi', 'National Capital Territory of Delhi', 'DL']],
        '08' => ['Rajasthan', false, ['RJ']],
        '09' => ['Uttar Pradesh', false, ['UP']],
        '10' => ['Bihar', false, ['BR']],
        '11' => ['Sikkim', false, ['SK']],
        '12' => ['Arunachal Pradesh', false, ['AR']],
        '13' => ['Nagaland', false, ['NL']],
        '14' => ['Manipur', false, ['MN']],
        '15' => ['Mizoram', false, ['MZ']],
        '16' => ['Tripura', false, ['TR']],
        '17' => ['Meghalaya', false, ['ML']],
        '18' => ['Assam', false, ['AS']],
        '19' => ['West Bengal', false, ['WB']],
        '20' => ['Jharkhand', false, ['JH']],
        '21' => ['Odisha', false, ['Orissa', 'OR', 'OD']],
        '22' => ['Chhattisgarh', false, ['Chattisgarh', 'Chhatisgarh', 'CT', 'CG']],
        '23' => ['Madhya Pradesh', false, ['MP']],
        '24' => ['Gujarat', false, ['GJ']],
        '26' => ['Dadra and Nagar Haveli and Daman and Diu', true, [
            'Dadra and Nagar Haveli', 'Dadra & Nagar Haveli', 'Daman and Diu', 'Daman & Diu', 'DN', 'DD', 'DH',
        ]],
        '27' => ['Maharashtra', false, ['MH']],
        '29' => ['Karnataka', false, ['KA']],
        '30' => ['Goa', false, ['GA']],
        '31' => ['Lakshadweep', true, ['Lakshadweep Islands', 'LD']],
        '32' => ['Kerala', false, ['KL']],
        '33' => ['Tamil Nadu', false, ['Tamilnadu', 'TN']],
        '34' => ['Puducherry', false, ['Pondicherry', 'PY']],
        '35' => ['Andaman and Nicobar Islands', true, ['Andaman & Nicobar Islands', 'Andaman and Nicobar', 'AN']],
        '36' => ['Telangana', false, ['Telengana', 'TG', 'TS']],
        '37' => ['Andhra Pradesh', false, ['AP']],
        '38' => ['Ladakh', true, ['LA']],
        '97' => ['Other Territory', true, []],
    ];

    /** @var array|null normalised alias => code */
    private static $lookup = null;

    /**
     * Options for an addon config dropdown: code => "27 - Maharashtra".
     */
    public static function options()
    {
        $out = [];
        foreach (self::$states as $code => $row) {
            $out[$code] = $code . ' - ' . $row[0];
        }
        return $out;
    }

    public static function all()
    {
        $out = [];
        foreach (self::$states as $code => $row) {
            $out[$code] = $row[0];
        }
        return $out;
    }

    public static function name($code)
    {
        $code = self::padCode($code);
        return isset(self::$states[$code]) ? self::$states[$code][0] : '';
    }

    public static function isValidCode($code)
    {
        return isset(self::$states[self::padCode($code)]);
    }

    /**
     * Union territories without their own legislature levy UTGST instead of SGST.
     */
    public static function usesUtgst($code)
    {
        $code = self::padCode($code);
        return isset(self::$states[$code]) && self::$states[$code][1];
    }

    /**
     * Full-name spellings of this state that a WHMCS client record may hold
     * (e.g. "Odisha" and the older "Orissa"). One tax rule is created per
     * spelling, because WHMCS matches rule states by exact string.
     *
     * Abbreviations such as "JH", "MH" or "J&K" are left out: WHMCS's India
     * state dropdown stores full names. codeFor() still understands them for
     * place-of-supply detection.
     */
    public static function spellings($code)
    {
        $code = self::padCode($code);
        if (!isset(self::$states[$code])) {
            return [];
        }
        $list = array_merge([self::$states[$code][0]], self::$states[$code][2]);
        $list = array_filter($list, function ($v) {
            // Drop uppercase abbreviations ("JH", "MH", "J&K"), keep names such as "Goa".
            return !preg_match('/^[A-Z&]{2,3}$/', $v);
        });
        return array_values(array_unique($list));
    }

    /**
     * Resolve any free-text state (name, alias, ISO "IN-MH", GST code) to a
     * two-digit GST state code, or '' when unknown.
     */
    public static function codeFor($state)
    {
        $state = trim((string) $state);
        if ($state === '') {
            return '';
        }
        if (preg_match('/^\d{1,2}$/', $state)) {
            $code = self::padCode($state);
            return isset(self::$states[$code]) ? $code : '';
        }
        if (stripos($state, 'IN-') === 0) {
            $state = substr($state, 3);
        }
        $key = self::normalise($state);
        $lookup = self::lookup();
        return isset($lookup[$key]) ? $lookup[$key] : '';
    }

    private static function lookup()
    {
        if (self::$lookup === null) {
            self::$lookup = [];
            foreach (self::$states as $code => $row) {
                self::$lookup[self::normalise($row[0])] = $code;
                foreach ($row[2] as $alias) {
                    self::$lookup[self::normalise($alias)] = $code;
                }
            }
        }
        return self::$lookup;
    }

    private static function normalise($value)
    {
        $value = strtolower(str_replace('&', 'and', $value));
        return preg_replace('/[^a-z0-9]/', '', $value);
    }

    private static function padCode($code)
    {
        $code = trim((string) $code);
        return ctype_digit($code) ? str_pad($code, 2, '0', STR_PAD_LEFT) : $code;
    }
}
