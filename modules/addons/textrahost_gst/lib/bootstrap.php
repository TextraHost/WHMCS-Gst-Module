<?php
/**
 * TextraHost GST - class loader and global helpers.
 *
 * The helpers below are safe to call from invoice templates (viewinvoice.tpl,
 * invoicepdf.tpl) and other modules:
 *
 *   textrahost_gst_invoice_data($invoiceId)       array with the GST breakdown
 *   textrahost_gst_pdf_summary($pdf, $invoiceId)  writes a GST box + signature into the TCPDF invoice
 */

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

if (!defined('TEXTRAHOST_GST_LOADED')) {
    define('TEXTRAHOST_GST_LOADED', true);

    foreach (['Brand', 'States','Gstin', 'Settings', 'Client', 'SacCodes', 'Signature', 'TaxRules', 'Calculator', 'Report', 'Installer', 'Lang', 'PdfTemplate', 'Currency'] as $class) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . $class . '.php';
    }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'Admin' . DIRECTORY_SEPARATOR . 'Controller.php';
}

if (!function_exists('textrahost_gst_invoice_data')) {
    /**
     * @return array GST breakdown for an invoice, or [] when unavailable
     */
    function textrahost_gst_invoice_data($invoiceId, $recalculate = false)
    {
        try {
            return \TextraHost\Gst\Calculator::invoiceData($invoiceId, $recalculate);
        } catch (\Exception $e) {
            return [];
        }
    }
}

if (!function_exists('textrahost_gst_tax_labels')) {
    /**
     * GST names and clean rates for the invoice tax lines:
     * ['taxname' => 'IGST', 'taxrate' => '18', 'taxname2' => '', 'taxrate2' => ''].
     *
     * In invoicepdf.tpl, put this near the top so the totals read "18% IGST" / "18% CGST+SGST":
     *   if (function_exists('textrahost_gst_tax_labels')) { extract(textrahost_gst_tax_labels($invoiceid)); }
     */
    function textrahost_gst_tax_labels($invoiceId)
    {
        try {
            return \TextraHost\Gst\Calculator::taxLabels($invoiceId);
        } catch (\Exception $e) {
            return [];
        }
    }
}

if (!function_exists('textrahost_gst_pdf_summary')) {
    /**
     * Render a GST summary table (and the signature image, if uploaded) into
     * the invoice PDF. Call it from invoicepdf.tpl after the totals table:
     *
     *   if (function_exists('textrahost_gst_pdf_summary')) { textrahost_gst_pdf_summary($pdf, $invoiceid); }
     */
    function textrahost_gst_pdf_summary($pdf, $invoiceId, $currencyPrefix = null)
    {
        $gst = textrahost_gst_invoice_data($invoiceId);
        if (!$gst || !is_object($pdf)) {
            return;
        }
        $e = function ($v) {
            return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        };
        // Amounts use the invoice's own currency ("Rs. 1,180.00" or "$118.00 USD")
        // unless a prefix is passed explicitly.
        $money = function ($v) use ($currencyPrefix, $e, $gst) {
            if ($currencyPrefix !== null) {
                return $e($currencyPrefix . number_format((float) $v, 2));
            }
            return $e(\TextraHost\Gst\Currency::format($v, $gst['currency'], false));
        };

        $rows = '';
        if ($gst['seller_gstin'] !== '') {
            $rows .= '<tr><td width="45%"><b>Supplier GSTIN</b></td><td width="55%">' . $e($gst['seller_gstin']) . '</td></tr>';
        }
        if ($gst['client_gstin'] !== '') {
            $rows .= '<tr><td><b>Recipient GSTIN</b></td><td>' . $e($gst['client_gstin']) . '</td></tr>';
        }
        $rows .= '<tr><td><b>Place of Supply</b></td><td>' . $e(trim($gst['place_of_supply_code'] . ' - ' . $gst['place_of_supply'], ' -')) . '</td></tr>';
        $rows .= '<tr><td><b>Reverse Charge</b></td><td>' . $e($gst['reverse_charge']) . '</td></tr>';
        $rows .= '<tr><td><b>Taxable Value</b></td><td>' . $money($gst['taxable']) . '</td></tr>';
        if ($gst['supply_type'] === 'intra') {
            $rows .= '<tr><td><b>CGST @ ' . $e($gst['half_rate']) . '%</b></td><td>' . $money($gst['cgst']) . '</td></tr>';
            $rows .= '<tr><td><b>' . $e($gst['sgst_label']) . ' @ ' . $e($gst['half_rate']) . '%</b></td><td>' . $money($gst['sgst']) . '</td></tr>';
        } elseif ($gst['total_tax'] > 0) {
            $rows .= '<tr><td><b>IGST @ ' . $e($gst['rate']) . '%</b></td><td>' . $money($gst['igst']) . '</td></tr>';
        } elseif ($gst['supply_type'] === 'export') {
            $rows .= '<tr><td colspan="2"><i>Export of services - zero rated supply</i></td></tr>';
        }
        $rows .= '<tr><td><b>Total GST</b></td><td>' . $money($gst['total_tax']) . '</td></tr>';

        $pdf->Ln(4);
        $pdf->SetFont('', '', 9);
        $pdf->writeHTML('<table cellspacing="0" cellpadding="3" border="1" width="60%"><tr><td colspan="2" bgcolor="#efefef"><b>GST Summary</b></td></tr>' . $rows . '</table>', true, false, false, false, '');

        if ($gst['signature_path'] !== '') {
            $pdf->Ln(4);
            $y = $pdf->GetY();
            $x = $pdf->getPageWidth() - $pdf->getMargins()['right'] - 50;
            $pdf->Image($gst['signature_path'], $x, $y, 45, 0, '', '', 'N', true, 300);
            $pdf->SetX($x);
            $label = 'Authorised Signatory' . ($gst['seller_name'] !== '' ? "\nFor " . $gst['seller_name'] : '');
            $pdf->MultiCell(50, 0, $label, 0, 'C', false, 1, $x);
        }
    }
}
