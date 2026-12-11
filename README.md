# TextraHost GST — GST Suite for WHMCS

By **[TextraHost](https://textrahost.com)** · [Documentation](https://my.textrahost.in/index.php?rp=/knowledgebase) · [Support](https://my.textrahost.in/submitticket.php) · [Client Area](https://my.textrahost.in/)

GST (India) addon module for WHMCS 8.x (PHP 7.2 – 8.3).

## Features

- **Automatic GST tax rules**: creates and maintains the WHMCS tax rules so clients in your state pay
  CGST + SGST (UTGST for union territories) and other Indian clients pay IGST. Clients outside India pay no GST (export).
  Every common full-name spelling of your state (Odisha/Orissa, Chhattisgarh/Chattisgarh, ...) gets a rule; abbreviations such as "JH" do not, because WHMCS stores full state names.
- **Correct GST split per invoice**: CGST / SGST / IGST, taxable value, place of supply and B2B/B2C are stored for
  every invoice. The module never changes invoice totals; WHMCS charges the tax, the module records it.
- **SAC / HSN codes** per default, domain, product group, product and addon, added to invoice item descriptions
  so they show on the invoice page and PDF without template changes.
- **GSTIN validation** (format, checksum, optional state match) when clients register or edit their profile.
  Reads the GSTIN from the WHMCS Tax ID field or a "GSTIN" client custom field (created on activation).
- **Authorised signatory** image for invoices.
- **GST register** with filters (status, GST type, invoice/paid date, B2B/B2C, search), totals and CSV export.
- **GSTR-1 summary** for a month: B2B, B2C Large, B2C Small (state + rate wise), exports and HSN/SAC summary,
  each with CSV export.
- **Admin invoice panel** with the GST breakdown, `{$gst}` for `viewinvoice.tpl`, `{$gst_*}` merge fields for
  invoice emails, and a one-line helper for `invoicepdf.tpl`.
- Optional: change the invoice date to the payment date.
- Imports SAC codes and signature from the old `mbgstmodule` addon.

## Installation

1. Download this repository and upload the `modules` folder into your WHMCS root, so the module ends up in
   `<whmcs>/modules/addons/textrahost_gst/`.
2. Make `modules/addons/textrahost_gst/uploads/` writable by the web server (for the signature image).
3. WHMCS Admin → Configuration → System Settings → **Addon Modules** → activate **TextraHost GST**,
   tick the admin roles that may use it, and fill in:
   - Your GSTIN, Your State, GST Rate (18% for hosting / domains / IT services).
4. Configuration → System Settings → **Tax Configuration**: turn on **Tax Support**. In the default
   "separate lines" layout, keep **Compound Tax** off.
5. Addons → TextraHost GST → **Tools** → **Recalculate GST breakdown** (fills in existing invoices).
6. Optional: add the PDF / invoice page snippets from `templates/` to your theme.

### Upgrading from the old GST module (mbgstmodule)

1. Activate TextraHost GST (codes and signature are imported automatically if found).
2. **Deactivate the old module**, its hooks rewrite invoice tax and would conflict.
3. Tools → **Remove old module tax rules**, then **Recalculate GST breakdown**.

## How tax rules are set up

| Layout | Level 1 | Level 2 |
|---|---|---|
| Separate lines (default) | `IGST` rate, India, all states<br>`CGST` rate/2, India, your state | `SGST`/`UTGST` rate/2, India, your state |
| Single line | `IGST` rate, India, all states<br>`CGST+SGST` rate, India, your state | (unused) |

WHMCS uses the most specific rule for each level, so in-state clients get CGST + SGST and out-of-state
clients get IGST only. Rules are re-created automatically when you change the state, rate or layout. Turn off
**Manage Tax Rules** if you prefer to maintain them yourself.

Place of supply is the state in the client's GSTIN when it is valid, otherwise the state in the client address.
Turn on **GSTIN Must Match State** to prevent the two differing.

## Template variables

### viewinvoice.tpl
`{$gst}` keys: `seller_gstin`, `seller_name`, `seller_state`, `client_gstin`, `is_b2b`, `supply_type`
(`intra`/`inter`/`export`), `place_of_supply_code`, `place_of_supply`, `rate`, `half_rate`, `taxable`, `exempt`,
`cgst`, `sgst`, `igst`, `total_tax`, `sgst_label`, `currency_code`, `currency_prefix`, `reverse_charge`, `sac_label`, `sac_codes` (item id → code),
`signature_url`. Ready-made block: `templates/viewinvoice-gst-snippet.tpl`.

### Tax line names ("18% IGST" / "18% CGST+SGST")
By default WHMCS prints the totals as e.g. "18.00% Tax". TextraHost GST renames them by GST type:

| Client | Single line layout | Separate lines layout |
|---|---|---|
| Same state as you | `18% CGST+SGST` | `9% CGST` and `9% SGST` |
| Other Indian state | `18% IGST` | `18% IGST` |

- **Invoice web page**: this is automatic, no template change needed.
- **PDF invoice**: in Addons → TextraHost GST → **Tools**, click **Install PDF tax names**. It adds the line
  below to your active theme's `invoicepdf.tpl` and saves a backup first. To do it by hand instead, add this line
  near the top of `invoicepdf.tpl` (just after the `if (!defined('WHMCS'))` check):
  ```php
  if (function_exists('textrahost_gst_tax_labels')) { extract(textrahost_gst_tax_labels($invoiceid)); }
  ```

To show one combined `18% CGST+SGST` line for in-state clients, choose **Tax Rule Layout → Single line** in the
module settings.

### invoicepdf.tpl
```php
if (function_exists('textrahost_gst_pdf_summary')) {
    textrahost_gst_pdf_summary($pdf, $invoiceid);
}
```
Or `textrahost_gst_invoice_data($invoiceid)` for the raw array. See `templates/invoicepdf-gst-snippet.php`.

### Invoice emails
`{$gst_seller_gstin}`, `{$gst_client_gstin}`, `{$gst_place_of_supply}`, `{$gst_supply_type}`, `{$gst_rate}`,
`{$gst_taxable}`, `{$gst_cgst}`, `{$gst_sgst}`, `{$gst_igst}`, `{$gst_total}`.

## Currencies

WHMCS bills each client in their own currency. TextraHost GST shows every amount in the currency of its
invoice (e.g. `₹1,180.00` or `$118.00 USD`), and totals in the GST register, dashboard and GSTR-1 summary are
shown separately per currency rather than added together. CSV exports include a `Currency` column. Convert
foreign-currency exports to INR at the applicable exchange rate when filing.

## Database

| Table | Purpose |
|---|---|
| `mod_textrahost_gst_invoices` | GST breakdown per invoice |
| `mod_textrahost_gst_codes` | SAC/HSN codes |
| `mod_textrahost_gst_meta` | internal state (managed tax rule ids, custom field id, signature) |

Nothing is added to WHMCS core tables except the tax rules and the GSTIN custom field. With
**Delete Data on Deactivate** ticked, deactivation removes the tables, managed tax rules and signature.

## Notes

- The GSTR-1 summary is a reference built from WHMCS invoices; verify it against your books before filing.
- Credit notes / refunds are not reported separately.
- Errors inside hooks are written to the WHMCS Activity Log and never stop invoicing.

## Branding

All names, links, colours and the header logo come from `lib/Brand.php`:

| Constant | Used for |
|---|---|
| `PRODUCT`, `COMPANY`, `TAGLINE` | module name, header, footer, sidebar, activation messages |
| `WEBSITE`, `CLIENT_AREA`, `SUPPORT`, `KNOWLEDGEBASE` | header / footer / sidebar links and the config page |
| `LOGO_LOCAL`, `LOGO_URL` | header logo: the bundled `assets/textrahost-logo.png`, falling back to the official logo at textrahost.com |
| `COLOR_PRIMARY`, `COLOR_PRIMARY_DARK`, `COLOR_ACCENT` | admin theme colours and the admin invoice panel |

`logo.png` in the module root is the image WHMCS shows in the Addon Modules list. Replace it with your own
(transparent PNG, about 340 × 60) if you prefer.

Client-facing output (invoice page, PDF, emails) carries **your** company details only, with no TextraHost
branding, because those are your tax invoices.

## License

**Free to use, no modification. © 2026 TextraHost. All rights reserved.**

- ✅ **Free** to download, install and use on any number of WHMCS installations, including commercially.
- ✅ You can change the module's settings, SAC/HSN codes and signature, add the provided snippets to your own
  WHMCS theme templates, and add language files.
- ❌ You may **not modify the module's files**, create derivative works, or remove the TextraHost branding.
- ❌ You may **not sell or redistribute** it. Link to this repository instead.

The source code is visible, but this is not an open-source licence. GST reports are for reference only: you remain
responsible for your rates, codes and returns. See [LICENSE](LICENSE) for the full terms.
To ask for permission to modify or redistribute, contact [textrahost.com](https://textrahost.com) · support@textrahost.com
