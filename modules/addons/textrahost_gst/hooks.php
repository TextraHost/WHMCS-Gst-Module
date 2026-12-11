<?php
/**
 * TextraHost GST - WHMCS hooks.
 *
 * - Records the CGST / SGST / IGST split whenever an invoice is created or its total changes
 * - Appends SAC/HSN codes to invoice item descriptions (optional)
 * - Moves the invoice date to the payment date (optional)
 * - Shows a GST panel on the admin invoice page
 * - Exposes {$gst} to viewinvoice.tpl and {$gst_*} merge fields to invoice emails
 * - Validates client GSTINs (format, checksum and state) on registration / profile edit
 * - Keeps the WHMCS tax rules in sync from the daily cron
 */

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/bootstrap.php';

use TextraHost\Gst\Calculator;
use TextraHost\Gst\Client;
use TextraHost\Gst\Gstin;
use TextraHost\Gst\Lang;
use TextraHost\Gst\SacCodes;
use TextraHost\Gst\Settings;
use TextraHost\Gst\States;
use TextraHost\Gst\TaxRules;
use WHMCS\Database\Capsule;

/**
 * Run a hook body without ever breaking WHMCS billing on failure.
 */
if (!function_exists('textrahost_gst_safely')) {
    function textrahost_gst_safely($label, callable $fn, $fallback = null)
    {
        try {
            return $fn();
        } catch (\Exception $e) {
            $message = $e->getMessage();
        } catch (\Error $e) {
            $message = $e->getMessage();
        }
        if (function_exists('logActivity')) {
            logActivity('TextraHost GST: ' . $label . ' failed - ' . $message);
        }
        return $fallback;
    }
}

if (!function_exists('textrahost_gst_process_invoice')) {
    function textrahost_gst_process_invoice($invoiceId)
    {
        $invoiceId = (int) $invoiceId;
        if ($invoiceId <= 0) {
            return;
        }
        textrahost_gst_safely('invoice #' . $invoiceId, function () use ($invoiceId) {
            if (Settings::enabled('append_sac')) {
                SacCodes::appendToInvoice($invoiceId);
            }
            Calculator::calculate($invoiceId);
        });
    }
}

/* ------------------------------------------------------------ invoice data */

add_hook('InvoiceCreation', 1, function ($vars) {
    textrahost_gst_process_invoice(isset($vars['invoiceid']) ? $vars['invoiceid'] : 0);
});

add_hook('InvoiceCreated', 1, function ($vars) {
    textrahost_gst_process_invoice(isset($vars['invoiceid']) ? $vars['invoiceid'] : 0);
});

add_hook('UpdateInvoiceTotal', 1, function ($vars) {
    textrahost_gst_process_invoice(isset($vars['invoiceid']) ? $vars['invoiceid'] : 0);
});

add_hook('InvoicePaidPreEmail', 1, function ($vars) {
    $invoiceId = isset($vars['invoiceid']) ? (int) $vars['invoiceid'] : 0;
    if ($invoiceId <= 0 || !Settings::enabled('update_invoice_date')) {
        return;
    }
    textrahost_gst_safely('invoice date update #' . $invoiceId, function () use ($invoiceId) {
        Capsule::table('tblinvoices')->where('id', $invoiceId)->update(['date' => date('Y-m-d')]);
    });
});

/* --------------------------------------------------------------- admin UI */

add_hook('AdminInvoicesControlsOutput', 1, function ($vars) {
    $invoiceId = isset($vars['invoiceid']) ? (int) $vars['invoiceid'] : 0;
    return textrahost_gst_safely('admin invoice panel', function () use ($invoiceId) {
        $gst = Calculator::invoiceData($invoiceId, true);
        return \TextraHost\Gst\Admin\Controller::invoicePanel($gst);
    }, '');
});

/*
 * Admin invoice page tax labels. WHMCS names the admin totals from the tax
 * rule that matches the client today and falls back to "Tax Due" when no
 * named rule matches. There is no hook for those labels, so a small script
 * relabels the tax rows from the module's own calculation: "18% IGST",
 * "18% CGST+SGST" or "9% CGST" / "9% SGST". Rows for an empty tax level are
 * hidden. Works on invoices.php?action=edit&id=N and /admin/billing/invoice/N.
 */
add_hook('AdminAreaFooterOutput', 1, function ($vars) {
    return textrahost_gst_safely('admin invoice tax labels', function () use ($vars) {
        $invoiceId = 0;
        $filename = isset($vars['filename']) ? (string) $vars['filename'] : '';
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
        if (preg_match('#/billing/invoice/(\d+)#', $uri, $m)) {
            $invoiceId = (int) $m[1];
        } elseif ($filename === 'invoices' && isset($_REQUEST['action'], $_REQUEST['id']) && $_REQUEST['action'] === 'edit') {
            $invoiceId = (int) $_REQUEST['id'];
        }
        if ($invoiceId <= 0) {
            return '';
        }
        $labels = Calculator::taxLabels($invoiceId);
        if (!$labels) {
            return '';
        }
        $line = function ($name, $rate) {
            return $name === '' ? '' : $rate . '% ' . $name;
        };
        // Names WHMCS may currently print in those rows: tax rule names plus its fallbacks.
        $known = ['tax due', 'tax', 'gst', 'vat', 'igst', 'cgst', 'sgst', 'utgst', 'cgst+sgst', 'cgst+utgst'];
        foreach (Capsule::table('tbltax')->get(['name']) as $rule) {
            $known[] = strtolower(trim((string) $rule->name));
        }
        $data = json_encode([
            'l1' => $line($labels['taxname'], $labels['taxrate']),
            'l2' => $line($labels['taxname2'], $labels['taxrate2']),
            'known' => array_values(array_unique(array_filter($known))),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return <<<HTML
<script>
/* TextraHost GST: GST names for the invoice tax rows */
(function (cfg) {
    function run() {
        var re = /^(\s*)(\d+(?:\.\d+)?)\s*%\s*(.+?)(\s*:?\s*)$/;
        var walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, null, false);
        var hits = [], node;
        while ((node = walker.nextNode())) {
            var p = node.parentNode;
            if (!p || /^(SCRIPT|STYLE|TEXTAREA|OPTION|INPUT|SELECT)$/.test(p.nodeName)) { continue; }
            var m = re.exec(node.nodeValue);
            if (m && cfg.known.indexOf(m[3].toLowerCase()) !== -1) { hits.push({ node: node, m: m }); }
        }
        if (!hits.length) { return; }
        var labels = hits.length >= 2 ? [cfg.l1, cfg.l2] : [cfg.l1 || cfg.l2];
        hits.slice(0, 2).forEach(function (hit, i) {
            var label = labels[i] || '';
            if (label) {
                hit.node.nodeValue = hit.m[1] + label + hit.m[4];
            } else {
                var row = hit.node.parentNode.closest ? hit.node.parentNode.closest('tr') : null;
                (row || hit.node.parentNode).style.display = 'none';
            }
        });
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', run); } else { run(); }
})({$data});
</script>
HTML;
    }, '');
});

/* ------------------------------------------------------------ client area */

add_hook('ClientAreaPageViewInvoice', 1, function ($vars) {
    $invoiceId = isset($vars['invoiceid']) ? (int) $vars['invoiceid'] : 0;
    return textrahost_gst_safely('client invoice view', function () use ($invoiceId) {
        $gst = Calculator::invoiceData($invoiceId);
        if (!$gst) {
            return [];
        }
        // Override {$taxname}/{$taxrate} so the totals read "18% IGST" or "18% CGST+SGST".
        return array_merge(Calculator::taxLabels($invoiceId), ['gst' => $gst]);
    }, []);
});

add_hook('EmailPreSend', 1, function ($vars) {
    return textrahost_gst_safely('email merge fields', function () use ($vars) {
        $invoiceId = isset($vars['relid']) ? (int) $vars['relid'] : 0;
        $name = isset($vars['messagename']) ? (string) $vars['messagename'] : '';
        if ($invoiceId <= 0 || $name === '') {
            return [];
        }
        $type = Capsule::table('tblemailtemplates')->where('name', $name)->where('language', '')->value('type');
        if ($type !== 'invoice') {
            return [];
        }
        $gst = Calculator::invoiceData($invoiceId);
        if (!$gst) {
            return [];
        }
        $fmt = function ($v) {
            return number_format((float) $v, 2);
        };
        return [
            'gst_seller_gstin' => $gst['seller_gstin'],
            'gst_client_gstin' => $gst['client_gstin'],
            'gst_place_of_supply' => $gst['place_of_supply'],
            'gst_supply_type' => $gst['supply_type'],
            'gst_rate' => $gst['rate'],
            'gst_taxable' => $fmt($gst['taxable']),
            'gst_cgst' => $fmt($gst['cgst']),
            'gst_sgst' => $fmt($gst['sgst']),
            'gst_igst' => $fmt($gst['igst']),
            'gst_total' => $fmt($gst['total_tax']),
        ];
    }, []);
});

/* ------------------------------------------------------- GSTIN validation */

add_hook('ClientDetailsValidation', 1, function ($vars) {
    return textrahost_gst_safely('GSTIN validation', function () use ($vars) {
        if (!Settings::enabled('validate_gstin')) {
            return [];
        }
        $input = function ($key) use ($vars) {
            if (isset($vars[$key])) {
                return $vars[$key];
            }
            return isset($_POST[$key]) ? $_POST[$key] : null;
        };
        $country = strtoupper((string) $input('country'));
        if ($country !== 'IN') {
            return [];
        }

        $candidates = [];
        $source = Settings::get('gstin_source');
        if ($source !== 'customfield') {
            $candidates[] = (string) $input('tax_id');
        }
        $fieldId = Client::customFieldId();
        if ($source !== 'taxid' && $fieldId > 0) {
            $custom = $input('customfield');
            if (is_array($custom) && isset($custom[$fieldId])) {
                $candidates[] = (string) $custom[$fieldId];
            }
        }

        $errors = [];
        $state = (string) $input('state');
        foreach ($candidates as $raw) {
            $gstin = Gstin::normalise($raw);
            if ($gstin === '') {
                continue;
            }
            if (!Gstin::isValid($gstin)) {
                $errors[] = Lang::get('gstin_invalid', ['gstin' => $gstin]);
                continue;
            }
            if (Settings::enabled('gstin_state_match')) {
                $stateCode = States::codeFor($state);
                if ($stateCode !== '' && $stateCode !== Gstin::stateCode($gstin)) {
                    $errors[] = Lang::get('gstin_state_mismatch', [
                        'gstin' => $gstin,
                        'gstin_state' => States::name(Gstin::stateCode($gstin)),
                        'state' => States::name($stateCode),
                    ]);
                }
            }
        }
        return array_values(array_unique($errors));
    }, []);
});

/* ------------------------------------------------------------------ cron */

add_hook('DailyCronJob', 1, function ($vars) {
    textrahost_gst_safely('tax rule sync', function () {
        TaxRules::syncIfNeeded();
    });
});
