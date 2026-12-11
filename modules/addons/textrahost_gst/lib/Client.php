<?php
/**
 * TextraHost GST - client GSTIN lookup.
 *
 * The GSTIN can come from WHMCS's native Tax ID field (WHMCS 7.7+) or from a
 * client custom field (created on activation as "GSTIN").
 */

namespace TextraHost\Gst;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Client
{
    private static $fieldId = null;
    private static $hasTaxIdColumn = null;

    /**
     * Client custom field id holding the GSTIN, or 0.
     */
    public static function customFieldId()
    {
        if (self::$fieldId !== null) {
            return self::$fieldId;
        }
        $id = (int) Settings::meta('gstin_field_id', 0);
        if ($id > 0 && Capsule::table('tblcustomfields')->where('id', $id)->exists()) {
            return self::$fieldId = $id;
        }
        self::$fieldId = (int) self::findCustomField();
        return self::$fieldId;
    }

    /**
     * Look for an existing client custom field that looks like a GSTIN field.
     */
    public static function findCustomField()
    {
        $row = Capsule::table('tblcustomfields')
            ->where('type', 'client')
            ->where(function ($q) {
                $q->whereRaw('LOWER(fieldname) IN (?, ?, ?, ?, ?)', ['gstin', 'gst', 'gst number', 'gst no', 'gst no.'])
                    ->orWhereRaw('LOWER(fieldname) LIKE ?', ['gstin%'])
                    ->orWhereRaw('LOWER(fieldname) LIKE ?', ['gst no%']);
            })
            ->orderBy('id')
            ->first(['id']);
        return $row ? (int) $row->id : 0;
    }

    public static function hasTaxIdColumn()
    {
        if (self::$hasTaxIdColumn === null) {
            try {
                self::$hasTaxIdColumn = Capsule::schema()->hasColumn('tblclients', 'tax_id');
            } catch (\Exception $e) {
                self::$hasTaxIdColumn = false;
            }
        }
        return self::$hasTaxIdColumn;
    }

    /**
     * GSTIN stored for a client, normalised (may be empty or invalid).
     */
    public static function gstin($userId, $taxId = null)
    {
        $source = Settings::get('gstin_source');
        $native = '';
        if ($source !== 'customfield' && self::hasTaxIdColumn()) {
            if ($taxId === null) {
                $row = Capsule::table('tblclients')->where('id', (int) $userId)->first(['tax_id']);
                $taxId = $row ? $row->tax_id : '';
            }
            $native = Gstin::normalise($taxId);
            if ($source === 'taxid' || $native !== '') {
                return $native;
            }
        }
        $fieldId = self::customFieldId();
        if ($fieldId <= 0) {
            return $native;
        }
        $value = Capsule::table('tblcustomfieldsvalues')
            ->where('fieldid', $fieldId)
            ->where('relid', (int) $userId)
            ->value('value');
        return Gstin::normalise($value);
    }

    /**
     * Bulk GSTIN lookup for reports: userid => gstin.
     */
    public static function gstinMap(array $userIds)
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        $map = array_fill_keys($userIds, '');
        if (!$userIds) {
            return $map;
        }
        $source = Settings::get('gstin_source');
        $fieldId = self::customFieldId();
        if ($source !== 'taxid' && $fieldId > 0) {
            foreach (Capsule::table('tblcustomfieldsvalues')->where('fieldid', $fieldId)->whereIn('relid', $userIds)->get(['relid', 'value']) as $row) {
                $map[(int) $row->relid] = Gstin::normalise($row->value);
            }
        }
        if ($source !== 'customfield' && self::hasTaxIdColumn()) {
            foreach (Capsule::table('tblclients')->whereIn('id', $userIds)->where('tax_id', '!=', '')->get(['id', 'tax_id']) as $row) {
                $map[(int) $row->id] = Gstin::normalise($row->tax_id);
            }
        }
        return $map;
    }
}
