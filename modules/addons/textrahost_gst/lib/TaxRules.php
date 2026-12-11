<?php
/**
 * TextraHost GST - keeps WHMCS tax rules (tbltax) in line with the module settings.
 *
 * Split mode (recommended, invoices show separate lines):
 *   Level 1  IGST        rate     India, any state
 *   Level 1  CGST        rate/2   India, home state
 *   Level 2  SGST/UTGST  rate/2   India, home state
 *
 * WHMCS picks the most specific rule per level, so a home-state client gets
 * CGST + SGST and everyone else in India gets IGST only (no level 2 rule
 * matches them). Clients outside India match nothing and pay no GST (export).
 *
 * Combined mode: a single level 1 "CGST+SGST" rule for the home state plus
 * IGST, leaving level 2 free for other uses.
 */

namespace TextraHost\Gst;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class TaxRules
{
    public static function desired()
    {
        $home = Settings::homeState();
        $rate = Settings::rate();
        if ($home === '' || $rate <= 0) {
            return [];
        }
        $stateLabel = States::usesUtgst($home) ? 'UTGST' : 'SGST';
        $half = round($rate / 2, 3);
        $combined = Settings::get('tax_mode') === 'combined';

        $rules = [self::rule(1, 'IGST', '', $rate)];
        foreach (States::spellings($home) as $spelling) {
            if ($combined) {
                $rules[] = self::rule(1, 'CGST+' . $stateLabel, $spelling, $rate);
            } else {
                $rules[] = self::rule(1, 'CGST', $spelling, $half);
                $rules[] = self::rule(2, $stateLabel, $spelling, $half);
            }
        }
        return $rules;
    }

    private static function rule($level, $name, $state, $rate)
    {
        return ['level' => $level, 'name' => $name, 'state' => $state, 'country' => 'IN', 'taxrate' => $rate];
    }

    public static function signature()
    {
        return md5(json_encode(self::desired()));
    }

    /**
     * Re-create the managed rules when the settings changed since the last sync.
     */
    public static function syncIfNeeded()
    {
        if (!Settings::enabled('manage_tax_rules')) {
            return false;
        }
        if (Settings::meta('tax_rules_signature') === self::signature() && self::managedStillExist()) {
            return false;
        }
        self::sync();
        return true;
    }

    public static function sync()
    {
        $rules = self::desired();
        Capsule::connection()->transaction(function () use ($rules) {
            self::deleteManaged();
            $ids = [];
            foreach ($rules as $rule) {
                $ids[] = Capsule::table('tbltax')->insertGetId($rule);
            }
            Settings::setMeta('tax_rule_ids', $ids);
            Settings::setMeta('tax_rules_signature', self::signature());
        });
        return count($rules);
    }

    public static function remove()
    {
        self::deleteManaged();
        Settings::setMeta('tax_rule_ids', []);
        Settings::setMeta('tax_rules_signature', '');
    }

    private static function deleteManaged()
    {
        $ids = array_map('intval', Settings::metaArray('tax_rule_ids'));
        if ($ids) {
            Capsule::table('tbltax')->whereIn('id', $ids)->delete();
        }
    }

    private static function managedStillExist()
    {
        $ids = array_map('intval', Settings::metaArray('tax_rule_ids'));
        if (!$ids) {
            return self::desired() === [];
        }
        return Capsule::table('tbltax')->whereIn('id', $ids)->count() === count($ids);
    }

    public static function managedIds()
    {
        return array_map('intval', Settings::metaArray('tax_rule_ids'));
    }

    /**
     * Every tax rule that can apply to Indian clients, flagged as managed or not.
     */
    public static function rulesForIndia()
    {
        $managed = self::managedIds();
        $rows = Capsule::table('tbltax')
            ->whereIn('country', ['IN', ''])
            ->orderBy('level')->orderBy('country', 'desc')->orderBy('state', 'desc')
            ->get();
        $out = [];
        foreach ($rows as $row) {
            $row->managed = in_array((int) $row->id, $managed, true);
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Rules not created by this module that would change GST for Indian clients.
     */
    public static function conflicts()
    {
        return array_values(array_filter(self::rulesForIndia(), function ($row) {
            return !$row->managed;
        }));
    }
}
