{*
    TextraHost GST - snippet for templates/<your theme>/viewinvoice.tpl

    Paste it below the invoice totals table (search for "invoice-totals" or
    "{$LANG.invoicestotal}"). The {$gst} variable is provided by the
    TextraHost GST hook on every invoice page.
*}
{if $gst}
<div class="panel panel-default card mb-3 gst-summary">
    <div class="panel-heading card-header"><strong>GST Summary</strong></div>
    <table class="table table-condensed table-sm mb-0">
        {if $gst.seller_gstin}<tr><td>Supplier GSTIN</td><td>{$gst.seller_gstin}</td></tr>{/if}
        {if $gst.client_gstin}<tr><td>Recipient GSTIN</td><td>{$gst.client_gstin}</td></tr>{/if}
        <tr><td>Place of Supply</td><td>{$gst.place_of_supply_code} - {$gst.place_of_supply}</td></tr>
        <tr><td>Reverse Charge</td><td>{$gst.reverse_charge}</td></tr>
        <tr><td>Taxable Value</td><td>{$gst.currency_prefix}{$gst.taxable|string_format:"%.2f"}{if $gst.currency_code neq "INR"} {$gst.currency_code}{/if}</td></tr>
        {if $gst.supply_type eq 'intra'}
            <tr><td>CGST @ {$gst.half_rate}%</td><td>{$gst.currency_prefix}{$gst.cgst|string_format:"%.2f"}{if $gst.currency_code neq "INR"} {$gst.currency_code}{/if}</td></tr>
            <tr><td>{$gst.sgst_label} @ {$gst.half_rate}%</td><td>{$gst.currency_prefix}{$gst.sgst|string_format:"%.2f"}{if $gst.currency_code neq "INR"} {$gst.currency_code}{/if}</td></tr>
        {elseif $gst.total_tax > 0}
            <tr><td>IGST @ {$gst.rate}%</td><td>{$gst.currency_prefix}{$gst.igst|string_format:"%.2f"}{if $gst.currency_code neq "INR"} {$gst.currency_code}{/if}</td></tr>
        {elseif $gst.supply_type eq 'export'}
            <tr><td colspan="2"><em>Export of services - zero rated supply</em></td></tr>
        {/if}
        <tr><td><strong>Total GST</strong></td><td><strong>{$gst.currency_prefix}{$gst.total_tax|string_format:"%.2f"}{if $gst.currency_code neq "INR"} {$gst.currency_code}{/if}</strong></td></tr>
    </table>
</div>
{if $gst.signature_url}
<div class="text-right gst-signature">
    <img src="{$gst.signature_url}" alt="Authorised Signatory" style="max-width:180px;max-height:90px;"><br>
    <small>Authorised Signatory{if $gst.seller_name}<br>For {$gst.seller_name}{/if}</small>
</div>
{/if}
{/if}
