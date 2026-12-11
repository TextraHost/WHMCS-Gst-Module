<?php
/**
 * TextraHost GST - GST Suite for WHMCS (India).
 *
 * Upload this folder to: <whmcs>/modules/addons/textrahost_gst/
 * Then activate it under Configuration > System Settings > Addon Modules.
 *
 * @package   TextraHost GST
 * @author    TextraHost
 * @copyright (c) TextraHost. All rights reserved.
 * @link      https://textrahost.com
 * @support   https://my.textrahost.in/submitticket.php
 */

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/bootstrap.php';

use TextraHost\Gst\Admin\Controller;
use TextraHost\Gst\Brand;
use TextraHost\Gst\Installer;
use TextraHost\Gst\Settings;
use TextraHost\Gst\States;
use TextraHost\Gst\TaxRules;

function textrahost_gst_config()
{
    // Runs every time the Addon Modules page loads, including straight after
    // the settings are saved, so this is where tax rules follow the settings.
    try {
        if (Settings::isActive() && WHMCS\Database\Capsule::schema()->hasTable(Settings::TABLE_META)) {
            TaxRules::syncIfNeeded();
        }
    } catch (\Exception $e) {
        // Never break the Addon Modules page.
    }

    return [
        'name' => Brand::PRODUCT,
        'description' => Brand::PRODUCT . ' - the complete ' . Brand::TAGLINE . ' by ' . Brand::COMPANY . '. '
            . 'Automatic CGST / SGST / IGST tax rules, SAC/HSN codes on invoices, GSTIN validation, authorised signatory, '
            . 'GST register and GSTR-1 summary with CSV export. '
            . '<a href="' . Brand::KNOWLEDGEBASE . '" target="_blank">Documentation</a> | '
            . '<a href="' . Brand::SUPPORT . '" target="_blank">Support</a>',
        'author' => '<a href="' . Brand::WEBSITE . '" target="_blank" title="' . Brand::COMPANY . '">'
            . '<img src="../modules/addons/' . Settings::MODULE . '/' . Brand::LOGO_LOCAL . '" alt="' . Brand::COMPANY . '" style="height:22px;width:auto;"></a>',
        'language' => 'english',
        'version' => Settings::VERSION,
        'fields' => [
            'gstin' => [
                'FriendlyName' => 'Your GSTIN',
                'Type' => 'text',
                'Size' => '20',
                'Description' => '15 character GSTIN of your business (shown on invoices).',
            ],
            'legal_name' => [
                'FriendlyName' => 'Legal Business Name',
                'Type' => 'text',
                'Size' => '40',
                'Description' => 'Printed under the authorised signatory (optional).',
            ],
            'state' => [
                'FriendlyName' => 'Your State',
                'Type' => 'dropdown',
                'Options' => States::options(),
                'Description' => 'State where your business is registered. Clients in this state are charged CGST + SGST, others IGST.',
            ],
            'gst_rate' => [
                'FriendlyName' => 'GST Rate',
                'Type' => 'dropdown',
                'Options' => ['0.25' => '0.25%', '3' => '3%', '5' => '5%', '12' => '12%', '18' => '18%', '28' => '28%', '40' => '40%'],
                'Default' => '18',
                'Description' => 'Most hosting, domain and IT services are 18% (SAC 9983).',
            ],
            'tax_mode' => [
                'FriendlyName' => 'Tax Rule Layout',
                'Type' => 'dropdown',
                'Options' => [
                    'split' => 'Separate lines: CGST (level 1) + SGST (level 2) / IGST (level 1)',
                    'combined' => 'Single line: CGST+SGST / IGST (level 1 only)',
                ],
                'Default' => 'split',
                'Description' => 'Separate lines is recommended. Use single line if you need tax level 2 for something else.',
            ],
            'manage_tax_rules' => [
                'FriendlyName' => 'Manage Tax Rules',
                'Type' => 'yesno',
                'Default' => 'on',
                'Description' => 'Create and update the GST tax rules in Configuration > Tax Configuration automatically.',
            ],
            'gstin_source' => [
                'FriendlyName' => 'Client GSTIN Field',
                'Type' => 'dropdown',
                'Options' => [
                    'auto' => 'Tax ID if filled, otherwise the GSTIN custom field',
                    'taxid' => 'WHMCS Tax ID field only',
                    'customfield' => 'GSTIN custom field only',
                ],
                'Default' => 'auto',
            ],
            'validate_gstin' => [
                'FriendlyName' => 'Validate GSTIN',
                'Type' => 'yesno',
                'Default' => 'on',
                'Description' => 'Reject invalid GSTINs (format and checksum) when Indian clients register or edit their profile.',
            ],
            'gstin_state_match' => [
                'FriendlyName' => 'GSTIN Must Match State',
                'Type' => 'yesno',
                'Description' => 'Also require the GSTIN state code to match the state in the client address.',
            ],
            'append_sac' => [
                'FriendlyName' => 'SAC/HSN on Invoice Items',
                'Type' => 'yesno',
                'Default' => 'on',
                'Description' => 'Add the SAC/HSN code under each invoice item description (shows on the invoice page and PDF).',
            ],
            'sac_label' => [
                'FriendlyName' => 'SAC/HSN Label',
                'Type' => 'text',
                'Size' => '10',
                'Default' => 'SAC',
                'Description' => 'Text before the code, e.g. "SAC" or "HSN/SAC".',
            ],
            'update_invoice_date' => [
                'FriendlyName' => 'Invoice Date = Paid Date',
                'Type' => 'yesno',
                'Description' => 'Change the invoice date to the payment date when an invoice is paid.',
            ],
            'delete_on_deactivate' => [
                'FriendlyName' => 'Delete Data on Deactivate',
                'Type' => 'yesno',
                'Description' => 'Remove the module tables, managed tax rules and signature when the module is deactivated.',
            ],
        ],
    ];
}

function textrahost_gst_activate()
{
    try {
        $summary = Installer::activate();
        $message = 'Thank you for choosing ' . Brand::PRODUCT . '! Set your GSTIN, state and GST rate in the module configuration, '
            . 'then run "Recalculate GST breakdown" from Addons > ' . Brand::PRODUCT . ' > Tools. Need help? ' . Brand::SUPPORT;
        if ($summary) {
            $message .= ' ' . implode(' ', $summary);
        }
        return ['status' => 'success', 'description' => $message];
    } catch (\Exception $e) {
        return ['status' => 'error', 'description' => 'Activation failed: ' . $e->getMessage()];
    }
}

function textrahost_gst_deactivate()
{
    try {
        Installer::deactivate(Settings::enabled('delete_on_deactivate'));
        return ['status' => 'success', 'description' => Brand::PRODUCT . ' has been deactivated.'];
    } catch (\Exception $e) {
        return ['status' => 'error', 'description' => 'Deactivation failed: ' . $e->getMessage()];
    }
}

function textrahost_gst_upgrade($vars)
{
    Installer::ensureSchema();
}

function textrahost_gst_output($vars)
{
    (new Controller($vars))->dispatch();
}

function textrahost_gst_sidebar($vars)
{
    $link = $vars['modulelink'];
    $items = [
        '' => 'Dashboard',
        'report' => 'GST Register',
        'gstr1' => 'GSTR-1 Summary',
        'codes' => 'SAC / HSN Codes',
        'signature' => 'Signature',
        'tools' => 'Tools',
    ];
    $html = '<span class="header"><i class="fas fa-file-invoice"></i> ' . Brand::PRODUCT . '</span><ul class="menu">';
    foreach ($items as $action => $label) {
        $href = $action === '' ? $link : $link . '&action=' . $action;
        $html .= '<li><a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . $label . '</a></li>';
    }
    $html .= '</ul><span class="header"><i class="fas fa-life-ring"></i> ' . Brand::COMPANY . '</span><ul class="menu">';
    foreach (Brand::links() as $l) {
        $html .= '<li><a href="' . htmlspecialchars($l[1], ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">' . $l[0] . '</a></li>';
    }
    return $html . '</ul>';
}
