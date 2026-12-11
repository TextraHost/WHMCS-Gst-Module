<?php
/**
 * TextraHost GST - schema, activation, deactivation and legacy import.
 */

namespace TextraHost\Gst;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Installer
{
    const LEGACY_MODULE = 'mbgstmodule';
    const LEGACY_TABLE = 'mod_mbgstmodule';

    public static function activate()
    {
        self::ensureSchema();

        if (SacCodes::get('default') === '') {
            SacCodes::set('default', 0, SacCodes::DEFAULT_CODE);
        }
        if (SacCodes::get('domain') === '') {
            SacCodes::set('domain', 0, SacCodes::DEFAULT_CODE);
        }

        $fieldId = Client::findCustomField();
        if ($fieldId === 0) {
            $fieldId = self::createCustomField();
        }
        Settings::setMeta('gstin_field_id', $fieldId);

        $imported = self::legacyAvailable() ? self::importLegacy() : [];
        return $imported;
    }

    public static function deactivate($purge)
    {
        if (!$purge) {
            return;
        }
        TaxRules::remove();
        Signature::delete();
        $schema = Capsule::schema();
        $schema->dropIfExists(Settings::TABLE_INVOICES);
        $schema->dropIfExists(Settings::TABLE_CODES);
        $schema->dropIfExists(Settings::TABLE_META);
    }

    public static function ensureSchema()
    {
        $schema = Capsule::schema();

        if (!$schema->hasTable(Settings::TABLE_META)) {
            $schema->create(Settings::TABLE_META, function ($table) {
                $table->increments('id');
                $table->string('name', 100)->unique();
                $table->text('value')->nullable();
            });
        }

        if (!$schema->hasTable(Settings::TABLE_CODES)) {
            $schema->create(Settings::TABLE_CODES, function ($table) {
                $table->increments('id');
                $table->string('type', 20);
                $table->unsignedInteger('relid')->default(0);
                $table->string('code', 16);
                $table->unique(['type', 'relid']);
            });
        }

        if (!$schema->hasTable(Settings::TABLE_INVOICES)) {
            $schema->create(Settings::TABLE_INVOICES, function ($table) {
                $table->unsignedInteger('invoiceid')->primary();
                $table->unsignedInteger('userid')->index();
                $table->string('gstin', 20)->default('');
                $table->string('country', 4)->default('');
                $table->string('client_state', 100)->default('');
                $table->string('place_of_supply', 4)->default('');
                $table->string('supply_type', 10)->default('')->index();
                $table->boolean('is_b2b')->default(0);
                $table->decimal('rate', 6, 3)->default(0);
                $table->decimal('taxable', 16, 2)->default(0);
                $table->decimal('exempt', 16, 2)->default(0);
                $table->decimal('cgst', 16, 2)->default(0);
                $table->decimal('sgst', 16, 2)->default(0);
                $table->decimal('igst', 16, 2)->default(0);
                $table->decimal('total_tax', 16, 2)->default(0);
                $table->dateTime('updated_at')->nullable();
            });
        }
    }

    public static function createCustomField()
    {
        $row = [
            'type' => 'client',
            'relid' => 0,
            'fieldname' => 'GSTIN',
            'fieldtype' => 'text',
            'description' => 'GST Identification Number (15 characters), leave blank if not registered',
            'fieldoptions' => '',
            'regexpr' => '',
            'adminonly' => '',
            'required' => '',
            'showorder' => 'on',
            'showinvoice' => 'on',
            'sortorder' => 0,
        ];
        if (Capsule::schema()->hasColumn('tblcustomfields', 'created_at')) {
            $row['created_at'] = date('Y-m-d H:i:s');
            $row['updated_at'] = date('Y-m-d H:i:s');
        }
        return (int) Capsule::table('tblcustomfields')->insertGetId($row);
    }

    /* --------------------------------------------------------------- legacy */

    public static function legacyAvailable()
    {
        try {
            return Capsule::schema()->hasTable(self::LEGACY_TABLE) || is_file(self::legacySignaturePath());
        } catch (\Exception $e) {
            return false;
        }
    }

    public static function legacyActive()
    {
        return Capsule::table('tbladdonmodules')->where('module', self::LEGACY_MODULE)->where('setting', 'version')->exists();
    }

    private static function legacySignaturePath()
    {
        return dirname(Settings::moduleDir()) . DIRECTORY_SEPARATOR . self::LEGACY_MODULE
            . DIRECTORY_SEPARATOR . 'include' . DIRECTORY_SEPARATOR . 'signs' . DIRECTORY_SEPARATOR . 'sign.png';
    }

    /**
     * Import SAC codes and the signature from the old "mbgstmodule" addon.
     *
     * @return string[] human readable summary lines
     */
    public static function importLegacy()
    {
        $summary = [];
        if (Capsule::schema()->hasTable(self::LEGACY_TABLE)) {
            $count = 0;
            foreach (Capsule::table(self::LEGACY_TABLE)->where('name', 'sac')->get() as $row) {
                $code = trim((string) $row->codes);
                if (!SacCodes::isValidCode($code)) {
                    continue;
                }
                if ((string) $row->domainid === '1') {
                    SacCodes::set('domain', 0, $code);
                } elseif ((string) $row->manualid === '1') {
                    SacCodes::set('default', 0, $code);
                } elseif ((int) $row->groupid > 0) {
                    SacCodes::set('group', (int) $row->groupid, $code);
                } elseif ((int) $row->addonid > 0) {
                    SacCodes::set('addon', (int) $row->addonid, $code);
                } else {
                    continue;
                }
                $count++;
            }
            $summary[] = 'Imported ' . $count . ' SAC/HSN code(s) from the old GST module.';
        }
        if (Signature::file() === '' && Signature::importFrom(self::legacySignaturePath())) {
            $summary[] = 'Imported the signature image from the old GST module.';
        }
        return $summary;
    }

    /**
     * Tax rules the old module created (level 2 "IGST" / "CGST+SGST").
     */
    public static function legacyTaxRules()
    {
        $managed = TaxRules::managedIds();
        return Capsule::table('tbltax')
            ->where('country', 'IN')
            ->whereIn('name', ['IGST', 'CGST+SGST'])
            ->where('level', 2)
            ->get()
            ->filter(function ($row) use ($managed) {
                return !in_array((int) $row->id, $managed, true);
            })
            ->values();
    }

    public static function removeLegacyTaxRules()
    {
        $ids = [];
        foreach (self::legacyTaxRules() as $row) {
            $ids[] = (int) $row->id;
        }
        if ($ids) {
            Capsule::table('tbltax')->whereIn('id', $ids)->delete();
        }
        return count($ids);
    }
}
