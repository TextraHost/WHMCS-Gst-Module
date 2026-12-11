<?php
/**
 * TextraHost GST - per invoice GST breakdown.
 *
 * WHMCS computes the tax itself from the tax rules this module maintains;
 * the calculator reads what WHMCS charged and records how it splits into
 * CGST / SGST(UTGST) / IGST, with place of supply and B2B/B2C details, in
 * mod_textrahost_gst_invoices. It never changes invoice totals.
 */

namespace TextraHost\Gst;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Calculator
{
    const SUPPLY_INTRA = 'intra';
    const SUPPLY_INTER = 'inter';
    const SUPPLY_EXPORT = 'export';

    /**
     * Recalculate and store the breakdown for one invoice.
     *
     * @return array|null the stored row, or null when the invoice is missing
     */
    public static function calculate($invoiceId)
    {
        $invoiceId = (int) $invoiceId;
        $invoice = Capsule::table('tblinvoices')->where('id', $invoiceId)
            ->first(['id', 'userid', 'subtotal', 'tax', 'tax2', 'taxrate', 'taxrate2', 'total']);
        if (!$invoice) {
            return null;
        }

        $columns = ['id', 'country', 'state'];
        if (Client::hasTaxIdColumn()) {
            $columns[] = 'tax_id';
        }
        $client = Capsule::table('tblclients')->where('id', (int) $invoice->userid)->first($columns);
        $country = $client ? strtoupper((string) $client->country) : '';
        $clientState = $client ? (string) $client->state : '';

        $gstin = Client::gstin($invoice->userid, ($client && isset($client->tax_id)) ? $client->tax_id : null);
        $validGstin = Gstin::isValid($gstin);
        $home = Settings::homeState();

        if ($country !== 'IN') {
            $supply = self::SUPPLY_EXPORT;
            $pos = '96';
        } else {
            $pos = $validGstin ? Gstin::stateCode($gstin) : States::codeFor($clientState);
            $supply = ($home !== '' && $pos === $home) ? self::SUPPLY_INTRA : self::SUPPLY_INTER;
        }

        $tax1 = round((float) $invoice->tax, 2);
        $tax2 = round((float) $invoice->tax2, 2);
        $tax = round($tax1 + $tax2, 2);
        $subtotal = round((float) $invoice->subtotal, 2);

        $taxedSum = round((float) Capsule::table('tblinvoiceitems')->where('invoiceid', $invoiceId)->where('taxed', 1)->sum('amount'), 2);
        $inclusive = Settings::whmcs('TaxType') === 'Inclusive';
        if ($tax > 0) {
            $taxable = $inclusive ? round($taxedSum - $tax, 2) : $taxedSum;
            if ($taxable <= 0) {
                $taxable = $subtotal;
            }
            $exempt = max(0, round($subtotal - $taxable, 2));
        } else {
            $taxable = $subtotal;
            $exempt = 0;
        }

        $cgst = $sgst = $igst = 0.0;
        if ($supply === self::SUPPLY_INTRA) {
            if ($tax2 > 0 && Settings::get('tax_mode') !== 'combined') {
                $cgst = $tax1;
                $sgst = $tax2;
            } else {
                $cgst = round($tax / 2, 2);
                $sgst = round($tax - $cgst, 2);
            }
        } else {
            $igst = $tax;
        }

        $rate = 0.0;
        if ($tax > 0) {
            $rate = round((float) $invoice->taxrate + (float) $invoice->taxrate2, 3);
            if ($rate <= 0 && $taxable > 0) {
                $rate = round($tax / $taxable * 100, 2);
            }
        }

        $row = [
            'invoiceid' => $invoiceId,
            'userid' => (int) $invoice->userid,
            'gstin' => $validGstin ? $gstin : '',
            'country' => $country,
            'client_state' => substr($clientState, 0, 100),
            'place_of_supply' => (string) $pos,
            'supply_type' => $supply,
            'is_b2b' => $validGstin ? 1 : 0,
            'rate' => $rate,
            'taxable' => $taxable,
            'exempt' => $exempt,
            'cgst' => $cgst,
            'sgst' => $sgst,
            'igst' => $igst,
            'total_tax' => $tax,
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        if (Capsule::table(Settings::TABLE_INVOICES)->where('invoiceid', $invoiceId)->exists()) {
            Capsule::table(Settings::TABLE_INVOICES)->where('invoiceid', $invoiceId)->update($row);
        } else {
            Capsule::table(Settings::TABLE_INVOICES)->insert($row);
        }
        return $row;
    }

    /**
     * Recalculate every invoice (optionally within an invoice date range).
     *
     * @return int number of invoices processed
     */
    public static function recalculateAll($from = null, $to = null)
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        $count = 0;
        $query = Capsule::table('tblinvoices')->select('id')->orderBy('id');
        if ($from) {
            $query->where('date', '>=', $from);
        }
        if ($to) {
            $query->where('date', '<=', $to);
        }
        $query->chunk(250, function ($rows) use (&$count) {
            foreach ($rows as $row) {
                self::calculate($row->id);
                $count++;
            }
        });
        return $count;
    }

    /**
     * Everything an invoice template / email / PDF needs.
     */
    public static function invoiceData($invoiceId, $recalculate = false)
    {
        $invoiceId = (int) $invoiceId;
        $row = $recalculate ? null : Capsule::table(Settings::TABLE_INVOICES)->where('invoiceid', $invoiceId)->first();
        if ($row) {
            $row = (array) $row;
        } else {
            $row = self::calculate($invoiceId);
        }
        if (!$row) {
            return [];
        }

        $home = Settings::homeState();
        $stateLabel = States::usesUtgst($home) ? 'UTGST' : 'SGST';
        $pos = (string) $row['place_of_supply'];
        $rate = (float) $row['rate'];

        return [
            'invoiceid' => $invoiceId,
            'seller_gstin' => Gstin::normalise(Settings::get('gstin')),
            'seller_name' => (string) Settings::get('legal_name'),
            'seller_state_code' => $home,
            'seller_state' => States::name($home),
            'client_gstin' => (string) $row['gstin'],
            'is_b2b' => (bool) $row['is_b2b'],
            'supply_type' => (string) $row['supply_type'],
            'place_of_supply_code' => $pos,
            'place_of_supply' => $pos === '96' ? 'Other Country' : States::name($pos),
            'rate' => $rate,
            'half_rate' => round($rate / 2, 3),
            'taxable' => (float) $row['taxable'],
            'exempt' => (float) $row['exempt'],
            'cgst' => (float) $row['cgst'],
            'sgst' => (float) $row['sgst'],
            'igst' => (float) $row['igst'],
            'total_tax' => (float) $row['total_tax'],
            'sgst_label' => $stateLabel,
            'currency' => $currency = (isset($row['userid']) ? Currency::forClient($row['userid']) : Currency::defaultCurrency()),
            'currency_code' => $currency->code,
            'currency_prefix' => $currency->prefix,
            'reverse_charge' => 'No',
            'sac_label' => Settings::sacLabel(),
            'sac_codes' => SacCodes::mapForInvoice($invoiceId),
            'signature_url' => Signature::url(),
            'signature_path' => Signature::path(),
        ];
    }

    /**
     * GST-aware replacements for the WHMCS invoice tax variables, so the
     * totals read "18% IGST", "18% CGST+SGST" or "9% CGST" / "9% SGST"
     * instead of a generic "18.00% Tax".
     *
     * @return array taxname, taxrate, taxname2, taxrate2 (empty when the invoice has no GST)
     */
    public static function taxLabels($invoiceId)
    {
        $invoiceId = (int) $invoiceId;
        $invoice = Capsule::table('tblinvoices')->where('id', $invoiceId)->first(['tax', 'tax2', 'taxrate', 'taxrate2']);
        if (!$invoice) {
            return [];
        }
        $gst = self::invoiceData($invoiceId);
        if (!$gst || $gst['total_tax'] <= 0) {
            return [];
        }

        $tax1 = (float) $invoice->tax;
        $tax2 = (float) $invoice->tax2;
        $rate1 = (float) $invoice->taxrate;
        $rate2 = (float) $invoice->taxrate2;

        // WHMCS templates only print a tax line when its name is set
        // ({if $taxname} / if ($taxname)), so a level with no tax gets an
        // empty name and disappears instead of showing "18% IGST ₹0.00".
        $labels = ['taxname' => '', 'taxrate' => '', 'taxname2' => '', 'taxrate2' => ''];

        if ($gst['supply_type'] === self::SUPPLY_INTRA && $tax1 > 0 && $tax2 > 0) {
            // Two tax levels: show each half on its own line.
            $labels['taxname'] = 'CGST';
            $labels['taxrate'] = self::formatRate($rate1 > 0 ? $rate1 : $gst['half_rate']);
            $labels['taxname2'] = $gst['sgst_label'];
            $labels['taxrate2'] = self::formatRate($rate2 > 0 ? $rate2 : $gst['half_rate']);
            return $labels;
        }

        $name = $gst['supply_type'] === self::SUPPLY_INTRA ? 'CGST+' . $gst['sgst_label'] : 'IGST';
        if ($tax1 > 0) {
            $labels['taxname'] = $name;
            $labels['taxrate'] = self::formatRate($rate1 > 0 ? $rate1 : $gst['rate']);
        }
        if ($tax2 > 0) {
            // Tax in level 2 (e.g. from a legacy level-2 rule): label that line instead.
            $labels['taxname2'] = $name;
            $labels['taxrate2'] = self::formatRate($rate2 > 0 ? $rate2 : $gst['rate']);
        }
        return $labels;
    }

    /**
     * 18.000 -> "18", 0.250 -> "0.25", 9.5 -> "9.5"
     */
    public static function formatRate($rate)
    {
        $formatted = rtrim(rtrim(number_format((float) $rate, 3, '.', ''), '0'), '.');
        return $formatted === '' ? '0' : $formatted;
    }
}
