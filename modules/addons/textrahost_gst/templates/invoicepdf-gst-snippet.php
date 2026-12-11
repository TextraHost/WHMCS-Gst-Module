<?php
/*
 * TextraHost GST - snippet for templates/<your theme>/invoicepdf.tpl
 *
 * invoicepdf.tpl is plain PHP using TCPDF ($pdf). Paste ONE of the options
 * below after the block that writes the totals table (look for the
 * "$pdf->writeHTML($tblhtml ..." call that prints Sub Total / Tax / Total).
 * This file itself is documentation and is not loaded by the module.
 * (Do not copy the next line into invoicepdf.tpl.)
 */
if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

// ---------------------------------------------------------------------------
// GST tax line names: put this near the TOP of invoicepdf.tpl (right after
// the opening "<?php" line / the "if (!defined('WHMCS'))" check). It replaces
// "18.00% Tax" in the totals with "18% IGST", "18% CGST+SGST" or
// "9% CGST" + "9% SGST" (separate-lines layout).
// ---------------------------------------------------------------------------
if (function_exists('textrahost_gst_tax_labels')) {
    extract(textrahost_gst_tax_labels($invoiceid));
}

// ---------------------------------------------------------------------------
// Option 1 (recommended): GST summary box + authorised signatory in one call
// ---------------------------------------------------------------------------
if (function_exists('textrahost_gst_pdf_summary')) {
    textrahost_gst_pdf_summary($pdf, $invoiceid);
}

// ---------------------------------------------------------------------------
// Option 2: build your own layout from the data array
// ---------------------------------------------------------------------------
if (function_exists('textrahost_gst_invoice_data')) {
    $gst = textrahost_gst_invoice_data($invoiceid);
    if ($gst) {
        // Available keys:
        // seller_gstin, seller_name, seller_state, client_gstin, is_b2b, supply_type (intra|inter|export),
        // place_of_supply_code, place_of_supply, rate, half_rate, taxable, exempt, cgst, sgst, igst,
        // total_tax, sgst_label (SGST|UTGST), reverse_charge, sac_label, sac_codes [itemid => code],
        // signature_url, signature_path
        $pdf->Ln(2);
        $pdf->SetFont('', '', 9);
        $pdf->Cell(0, 5, 'GSTIN: ' . $gst['seller_gstin'] . '    Place of Supply: ' . $gst['place_of_supply'], 0, 1);
        if ($gst['signature_path']) {
            $pdf->Image($gst['signature_path'], 150, $pdf->GetY() + 2, 40);
        }
    }
}
