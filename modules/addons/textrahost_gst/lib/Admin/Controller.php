<?php
/**
 * TextraHost GST - admin area pages (Addons > TextraHost GST).
 */

namespace TextraHost\Gst\Admin;

use TextraHost\Gst\Brand;
use TextraHost\Gst\Calculator;
use TextraHost\Gst\Client;
use TextraHost\Gst\Currency;
use TextraHost\Gst\Gstin;
use TextraHost\Gst\Installer;
use TextraHost\Gst\PdfTemplate;
use TextraHost\Gst\Report;
use TextraHost\Gst\SacCodes;
use TextraHost\Gst\Settings;
use TextraHost\Gst\Signature;
use TextraHost\Gst\States;
use TextraHost\Gst\TaxRules;
use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Controller
{
    const PER_PAGE = 50;

    private $vars;
    private $link;
    private $messages = [];

    private static $tabs = [
        'dashboard' => ['Dashboard', 'fa-tachometer-alt'],
        'report' => ['GST Register', 'fa-list'],
        'gstr1' => ['GSTR-1 Summary', 'fa-file-alt'],
        'codes' => ['SAC / HSN Codes', 'fa-barcode'],
        'signature' => ['Signature', 'fa-signature'],
        'tools' => ['Tools', 'fa-tools'],
    ];

    public function __construct(array $vars)
    {
        $this->vars = $vars;
        $this->link = $vars['modulelink'];
    }

    public function dispatch()
    {
        Installer::ensureSchema();
        try {
            TaxRules::syncIfNeeded();
        } catch (\Exception $e) {
            $this->flash('danger', 'Could not update the GST tax rules: ' . $e->getMessage());
        }

        $action = isset($_REQUEST['action']) ? (string) $_REQUEST['action'] : 'dashboard';
        if (!isset(self::$tabs[$action])) {
            $action = 'dashboard';
        }

        // CSV downloads must run before any HTML is printed.
        if ($action === 'report' && !empty($_GET['export'])) {
            Report::exportRegister(Report::filters($_GET));
        }
        if ($action === 'gstr1' && !empty($_GET['export'])) {
            $this->exportGstr1((string) $_GET['export']);
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            check_token('WHMCS.admin.default');
            $this->handlePost($action);
        }

        echo '<link rel="stylesheet" href="../modules/addons/' . Settings::MODULE . '/assets/admin.css?v=' . Settings::VERSION . '">';
        echo '<div class="thgst" style="--thgst-primary:' . Brand::COLOR_PRIMARY . ';--thgst-dark:' . Brand::COLOR_PRIMARY_DARK . ';--thgst-accent:' . Brand::COLOR_ACCENT . ';">';
        $this->renderHeader();
        $this->renderTabs($action);
        foreach ($this->messages as $m) {
            echo '<div class="alert alert-' . $m[0] . '">' . $m[1] . '</div>';
        }
        $method = 'page' . ucfirst($action);
        $this->$method();
        $this->renderFooter();
        echo '</div>';
    }

    /* =============================================================== POST */

    private function handlePost($action)
    {
        switch ($action) {
            case 'codes':
                $this->saveCodes();
                break;
            case 'signature':
                if (isset($_POST['delete'])) {
                    Signature::delete();
                    $this->flash('success', 'The signature image has been removed.');
                } elseif (isset($_FILES['signature'])) {
                    $result = Signature::upload($_FILES['signature']);
                    if ($result === true) {
                        $this->flash('success', 'The signature image has been saved.');
                    } else {
                        $this->flash('danger', self::e($result));
                    }
                }
                break;
            case 'tools':
                $this->runTool(isset($_POST['tool']) ? (string) $_POST['tool'] : '');
                break;
        }
    }

    private function saveCodes()
    {
        $posted = isset($_POST['codes']) && is_array($_POST['codes']) ? $_POST['codes'] : [];
        $invalid = [];
        $saved = 0;
        foreach ($posted as $type => $entries) {
            if (!in_array($type, SacCodes::TYPES, true) || !is_array($entries)) {
                continue;
            }
            foreach ($entries as $relid => $code) {
                $code = trim((string) $code);
                if ($code !== '' && !SacCodes::isValidCode($code)) {
                    $invalid[] = $code;
                    continue;
                }
                if (in_array($type, ['default', 'domain'], true) && $code === '') {
                    $code = SacCodes::DEFAULT_CODE;
                }
                SacCodes::set($type, (int) $relid, $code);
                $saved++;
            }
        }
        if ($invalid) {
            $this->flash('warning', 'These codes were not saved because a SAC/HSN code must be 4 to 8 digits: '
                . self::e(implode(', ', array_unique($invalid))));
        }
        $this->flash('success', 'SAC / HSN codes saved. New invoices will use them; existing invoice descriptions are not changed.');
    }

    private function runTool($tool)
    {
        switch ($tool) {
            case 'sync':
                $count = TaxRules::sync();
                $this->flash($count ? 'success' : 'warning', $count
                    ? 'Tax rules updated: ' . $count . ' rule(s) are now managed by TextraHost GST.'
                    : 'No tax rules were created. Set your state and a GST rate in the module configuration first.');
                break;
            case 'unmanage':
                TaxRules::remove();
                $this->flash('success', 'The tax rules created by TextraHost GST were removed. Turn off "Manage Tax Rules" in the module configuration to stop them being created again.');
                break;
            case 'recalc':
                $filters = Report::filters($_POST);
                $count = Calculator::recalculateAll($filters['from'] ?: null, $filters['to'] ?: null);
                $this->flash('success', 'GST breakdown recalculated for ' . $count . ' invoice(s). Invoice totals were not changed.');
                break;
            case 'import':
                $lines = Installer::importLegacy();
                $this->flash('info', $lines ? self::e(implode(' ', $lines)) : 'Nothing found to import.');
                break;
            case 'legacy_rules':
                $count = Installer::removeLegacyTaxRules();
                $this->flash('success', 'Removed ' . $count . ' tax rule(s) left by the old GST module.');
                break;
            case 'create_field':
                if (Client::customFieldId() > 0) {
                    $this->flash('info', 'A GSTIN custom field already exists.');
                } else {
                    Settings::setMeta('gstin_field_id', Installer::createCustomField());
                    $this->flash('success', 'The GSTIN client custom field has been created.');
                }
                break;
            case 'pdf_patch':
                $result = PdfTemplate::patch();
                if ($result === true) {
                    $this->flash('success', 'The invoice PDF template (' . self::e(PdfTemplate::theme()) . '/invoicepdf.tpl) now shows GST tax names such as "18% IGST" and "18% CGST+SGST". '
                        . 'A backup of the original was saved next to it as invoicepdf.tpl' . PdfTemplate::BACKUP_SUFFIX . '.');
                } else {
                    $this->flash('danger', self::e($result));
                }
                break;
            case 'pdf_unpatch':
                $result = PdfTemplate::unpatch();
                $this->flash($result === true ? 'success' : 'danger', $result === true ? 'The GST tax name line was removed from the invoice PDF template.' : self::e($result));
                break;
        }
    }

    /* ========================================================== dashboard */

    private function pageDashboard()
    {
        $checks = $this->healthChecks();
        echo '<div class="row"><div class="col-md-7">';
        echo '<div class="panel panel-default"><div class="panel-heading"><strong>Setup checklist</strong></div><ul class="list-group">';
        foreach ($checks as $c) {
            $icon = $c[0] === 'ok' ? 'fa-check-circle text-success' : ($c[0] === 'warn' ? 'fa-exclamation-triangle text-warning' : 'fa-times-circle text-danger');
            echo '<li class="list-group-item"><i class="fas ' . $icon . '"></i> ' . $c[1] . '</li>';
        }
        echo '</ul></div></div>';

        echo '<div class="col-md-5">';
        $fyStart = (int) date('n') >= 4 ? date('Y') . '-04-01' : (date('Y') - 1) . '-04-01';
        $this->statsBox('This month (paid invoices)', date('Y-m-01'), date('Y-m-t'));
        $this->statsBox('Financial year to date (paid invoices)', $fyStart, date('Y-m-d'));
        echo '</div></div>';
    }

    private function statsBox($title, $from, $to)
    {
        $t = Report::totals(Report::filters(['status' => 'Paid', 'basis' => 'datepaid', 'from' => $from, 'to' => $to, 'scope' => 'all']));
        echo '<div class="panel panel-default"><div class="panel-heading"><strong>' . self::e($title) . '</strong>'
            . '<span class="pull-right text-muted small">' . self::e(date('d M Y', strtotime($from)) . ' - ' . date('d M Y', strtotime($to))) . '</span></div>'
            . '<table class="table table-condensed thgst-stats">'
            . '<tr><td>Invoices</td><td>' . $t['invoices'] . '</td></tr>'
            . '<tr><td>Taxable value</td><td>' . self::moneyBuckets($t['currencies'], 'taxable') . '</td></tr>'
            . '<tr><td>CGST</td><td>' . self::moneyBuckets($t['currencies'], 'cgst') . '</td></tr>'
            . '<tr><td>SGST / UTGST</td><td>' . self::moneyBuckets($t['currencies'], 'sgst') . '</td></tr>'
            . '<tr><td>IGST</td><td>' . self::moneyBuckets($t['currencies'], 'igst') . '</td></tr>'
            . '<tr class="active"><td><strong>Total GST</strong></td><td><strong>' . self::moneyBuckets($t['currencies'], 'total_tax') . '</strong></td></tr>'
            . '</table></div>';
    }

    /**
     * @return array [status ok|warn|bad, html message]
     */
    private function healthChecks()
    {
        $checks = [];
        $configLink = 'configaddonmods.php#' . Settings::MODULE;

        $gstin = Gstin::normalise(Settings::get('gstin'));
        if ($gstin === '') {
            $checks[] = ['bad', 'Your GSTIN is not set. <a href="' . $configLink . '">Configure the module</a>.'];
        } elseif (!Gstin::isValid($gstin)) {
            $checks[] = ['bad', 'Your GSTIN <code>' . self::e($gstin) . '</code> fails the GSTIN checksum. Please check it.'];
        } else {
            $checks[] = ['ok', 'GSTIN <code>' . self::e($gstin) . '</code> is valid.'];
        }

        $home = Settings::homeState();
        if ($home === '') {
            $checks[] = ['bad', 'Your state is not set. <a href="' . $configLink . '">Configure the module</a>.'];
        } else {
            $msg = 'Home state: <strong>' . self::e($home . ' - ' . States::name($home)) . '</strong>, GST rate <strong>' . self::e(Settings::rate()) . '%</strong>.';
            if ($gstin !== '' && Gstin::isValid($gstin) && Gstin::stateCode($gstin) !== $home) {
                $checks[] = ['warn', $msg . ' Your GSTIN belongs to state ' . self::e(Gstin::stateCode($gstin)) . ', not your selected state.'];
            } else {
                $checks[] = ['ok', $msg];
            }
        }

        if (Settings::whmcs('TaxEnabled') !== 'on') {
            $checks[] = ['bad', 'Tax support is turned off in WHMCS, so no GST is charged. Enable it in <a href="configtax.php">Configuration &gt; Tax Configuration</a>.'];
        } else {
            $type = Settings::whmcs('TaxType') === 'Inclusive' ? 'inclusive' : 'exclusive';
            $checks[] = ['ok', 'WHMCS tax is enabled (prices are tax ' . $type . ').'];
        }
        if (Settings::get('tax_mode') !== 'combined' && Settings::whmcs('TaxL2Compound') === 'on') {
            $checks[] = ['bad', 'Compound tax for level 2 is on. GST must not be compounded: turn off "Compound Tax" in <a href="configtax.php">Tax Configuration</a>.'];
        }

        if (!Settings::enabled('manage_tax_rules')) {
            $checks[] = ['warn', 'Automatic tax rule management is off. Make sure your GST rules in <a href="configtax.php">Tax Configuration</a> are correct.'];
        } else {
            $managed = count(TaxRules::managedIds());
            $checks[] = [$managed ? 'ok' : 'warn', $managed ? $managed . ' GST tax rule(s) are managed automatically.' : 'No GST tax rules yet: set your state and rate, then use Tools &gt; Sync tax rules.'];
        }
        $conflicts = TaxRules::conflicts();
        if ($conflicts) {
            $names = [];
            foreach ($conflicts as $r) {
                $names[] = self::e('L' . $r->level . ' ' . $r->name . ' ' . (float) $r->taxrate . '% ' . ($r->country ?: 'all countries') . ($r->state ? ' / ' . $r->state : ''));
            }
            $checks[] = ['warn', 'Other tax rules also apply to Indian clients and may add extra tax: ' . implode('; ', $names) . '. Review them in <a href="configtax.php">Tax Configuration</a> or under Tools.'];
        }

        $fieldId = Client::customFieldId();
        if (Settings::get('gstin_source') !== 'taxid' && $fieldId <= 0) {
            $checks[] = ['warn', 'No GSTIN client custom field found. Create one from Tools.'];
        } elseif (Settings::get('gstin_source') === 'taxid' && Settings::whmcs('TaxIDDisabled')) {
            $checks[] = ['bad', 'The WHMCS Tax ID field is disabled, but the module is set to read the GSTIN from it.'];
        } else {
            $checks[] = ['ok', 'Client GSTINs are read from ' . (Settings::get('gstin_source') === 'taxid' ? 'the Tax ID field.' : ($fieldId > 0 ? 'custom field #' . $fieldId . (Settings::get('gstin_source') === 'auto' ? ' (or Tax ID when filled).' : '.') : 'the Tax ID field.'))];
        }

        $pending = Capsule::table('tblinvoices as i')
            ->leftJoin(Settings::TABLE_INVOICES . ' as g', 'g.invoiceid', '=', 'i.id')
            ->whereNull('g.invoiceid')->count();
        if ($pending > 0) {
            $checks[] = ['warn', $pending . ' invoice(s) have no GST breakdown yet. Run <a href="' . self::e($this->link . '&action=tools') . '">Tools &gt; Recalculate</a>.'];
        }

        $pdf = PdfTemplate::status();
        if ($pdf['exists'] && !$pdf['patched']) {
            $checks[] = ['warn', 'The invoice PDF still shows "18.00% Tax". Use <a href="' . self::e($this->link . '&action=tools') . '">Tools &gt; Install PDF tax names</a> to show "18% IGST" / "18% CGST+SGST".'];
        } elseif ($pdf['patched']) {
            $checks[] = ['ok', 'Invoice PDF shows GST tax names (theme ' . self::e($pdf['theme']) . ').'];
        }

        if (Installer::legacyActive()) {
            $checks[] = ['bad', 'The old GST module (mbgstmodule) is still active. Its hooks change invoice tax too, so deactivate it in Addon Modules.'];
        }
        if (count(Installer::legacyTaxRules()) > 0) {
            $checks[] = ['warn', 'Tax rules left by the old GST module are still present. Remove them from Tools.'];
        }
        return $checks;
    }

    /* ============================================================= report */

    private function pageReport()
    {
        $f = Report::filters($_GET);
        $page = max(1, isset($_GET['page']) ? (int) $_GET['page'] : 1);
        $totals = Report::totals($f);
        $rows = Report::rows($f, $page, self::PER_PAGE);

        echo '<form method="get" action="addonmodules.php" class="thgst-filters well well-sm">'
            . '<input type="hidden" name="module" value="' . Settings::MODULE . '"><input type="hidden" name="action" value="report">'
            . '<div class="row">'
            . $this->select('status', 'Status', ['' => 'Any status'] + array_combine(Report::STATUSES, Report::STATUSES), $f['status'], 2)
            . $this->select('supply', 'GST type', ['' => 'All'] + Report::SUPPLY_FILTERS, $f['supply'], 2)
            . $this->select('basis', 'Date basis', ['date' => 'Invoice date', 'datepaid' => 'Date paid'], $f['basis'], 2)
            . '<div class="col-sm-2"><label>From</label><input type="date" name="from" class="form-control input-sm" value="' . self::e($f['from']) . '"></div>'
            . '<div class="col-sm-2"><label>To</label><input type="date" name="to" class="form-control input-sm" value="' . self::e($f['to']) . '"></div>'
            . $this->select('scope', 'Clients', ['IN' => 'India only', 'all' => 'All countries'], $f['scope'], 2)
            . '</div><div class="row thgst-filter-actions">'
            . '<div class="col-sm-4"><input type="text" name="q" class="form-control input-sm" placeholder="Invoice #, client, email or GSTIN" value="' . self::e($f['q']) . '"></div>'
            . '<div class="col-sm-8 text-right">'
            . '<button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-search"></i> Search</button> '
            . '<a href="' . self::e($this->link . '&action=report') . '" class="btn btn-default btn-sm">Reset</a> '
            . '<a href="' . self::e($this->url('report', $f + ['export' => 1])) . '" class="btn btn-success btn-sm"><i class="fas fa-file-csv"></i> Export CSV</a>'
            . '</div></div></form>';

        echo '<div class="row thgst-summary">'
            . $this->tile('Invoices', number_format($totals['invoices']))
            . $this->tile('Taxable value', self::moneyBuckets($totals['currencies'], 'taxable'))
            . $this->tile('CGST', self::moneyBuckets($totals['currencies'], 'cgst'))
            . $this->tile('SGST / UTGST', self::moneyBuckets($totals['currencies'], 'sgst'))
            . $this->tile('IGST', self::moneyBuckets($totals['currencies'], 'igst'))
            . $this->tile('Total GST', self::moneyBuckets($totals['currencies'], 'total_tax'))
            . '</div>';
        if ($totals['pending'] > 0) {
            echo '<div class="alert alert-warning">' . $totals['pending'] . ' invoice(s) in this list have no GST breakdown yet. '
                . '<a href="' . self::e($this->link . '&action=tools') . '">Recalculate them from Tools</a>.</div>';
        }

        echo '<div class="table-responsive"><table class="table table-striped table-condensed table-hover thgst-table"><thead><tr>'
            . '<th>Invoice</th><th>Date</th><th>Paid</th><th>Client</th><th>GSTIN</th><th>Place of Supply</th><th>Type</th>'
            . '<th class="text-right">Taxable</th><th class="text-right">CGST</th><th class="text-right">SGST</th><th class="text-right">IGST</th>'
            . '<th class="text-right">GST</th><th class="text-right">Total</th><th>Status</th></tr></thead><tbody>';
        if (count($rows) === 0) {
            echo '<tr><td colspan="14" class="text-center text-muted">No invoices match these filters.</td></tr>';
        }
        foreach ($rows as $r) {
            $cur = Currency::fromRow($r);
            $client = trim($r->firstname . ' ' . $r->lastname);
            $number = $r->invoicenum !== '' ? $r->invoicenum : $r->id;
            echo '<tr>'
                . '<td><a href="invoices.php?action=edit&id=' . (int) $r->id . '" target="_blank">' . self::e($number) . '</a></td>'
                . '<td>' . self::e($r->date) . '</td>'
                . '<td>' . self::e(Report::paidDate($r->datepaid)) . '</td>'
                . '<td><a href="clientssummary.php?userid=' . (int) $r->userid . '" target="_blank">' . self::e($client) . '</a>'
                . ($r->companyname !== '' ? '<br><small class="text-muted">' . self::e($r->companyname) . '</small>' : '') . '</td>'
                . '<td>' . ($r->gstin ? '<code>' . self::e($r->gstin) . '</code>' : '<span class="text-muted">-</span>') . '</td>'
                . '<td>' . self::e($r->gst_id === null ? ($r->state ?: '-') : Report::posLabel($r->place_of_supply)) . '</td>'
                . '<td>' . ($r->gst_id === null ? '<span class="label label-default">pending</span>' : self::supplyBadge($r->supply_type, $r->is_b2b)) . '</td>'
                . '<td class="text-right">' . self::money($r->taxable, $cur) . '</td>'
                . '<td class="text-right">' . self::money($r->cgst, $cur) . '</td>'
                . '<td class="text-right">' . self::money($r->sgst, $cur) . '</td>'
                . '<td class="text-right">' . self::money($r->igst, $cur) . '</td>'
                . '<td class="text-right"><strong>' . self::money($r->total_tax, $cur) . '</strong></td>'
                . '<td class="text-right">' . self::money($r->total, $cur) . '</td>'
                . '<td>' . self::statusBadge($r->status) . '</td>'
                . '</tr>';
        }
        echo '</tbody></table></div>';
        $this->pagination($totals['invoices'], $page, $f);
    }

    private function pagination($total, $page, array $f)
    {
        $pages = (int) ceil($total / self::PER_PAGE);
        $first = $total ? ($page - 1) * self::PER_PAGE + 1 : 0;
        $last = min($total, $page * self::PER_PAGE);
        echo '<div class="clearfix"><div class="pull-left text-muted">Showing ' . $first . ' to ' . $last . ' of ' . $total . ' invoices</div>';
        if ($pages > 1) {
            echo '<ul class="pagination pagination-sm pull-right thgst-pagination">';
            $link = function ($p, $label, $disabled = false, $active = false) use ($f) {
                $cls = $disabled ? ' class="disabled"' : ($active ? ' class="active"' : '');
                $href = $disabled ? '#' : self::e($this->url('report', $f + ['page' => $p]));
                return '<li' . $cls . '><a href="' . $href . '">' . $label . '</a></li>';
            };
            echo $link($page - 1, '&laquo;', $page <= 1);
            for ($p = max(1, $page - 3); $p <= min($pages, $page + 3); $p++) {
                echo $link($p, $p, false, $p === $page);
            }
            echo $link($page + 1, '&raquo;', $page >= $pages);
            echo '</ul>';
        }
        echo '</div>';
    }

    /* ============================================================= GSTR-1 */

    private function gstr1Period()
    {
        $month = isset($_REQUEST['month']) && preg_match('/^\d{4}-\d{2}$/', $_REQUEST['month'])
            ? $_REQUEST['month'] : date('Y-m', strtotime('first day of last month'));
        $statuses = isset($_REQUEST['statuses']) && is_array($_REQUEST['statuses']) ? array_map('strval', $_REQUEST['statuses']) : ['Paid'];
        $statuses = array_values(array_intersect($statuses, Report::STATUSES)) ?: ['Paid'];
        $from = $month . '-01';
        return [$month, $from, date('Y-m-t', strtotime($from)), $statuses];
    }

    private function pageGstr1()
    {
        list($month, $from, $to, $statuses) = $this->gstr1Period();
        $data = Report::gstr1($from, $to, $statuses);
        $query = ['month' => $month, 'statuses' => $statuses];

        echo '<form method="get" action="addonmodules.php" class="well well-sm form-inline thgst-filters">'
            . '<input type="hidden" name="module" value="' . Settings::MODULE . '"><input type="hidden" name="action" value="gstr1">'
            . '<label>Return period</label> <input type="month" name="month" class="form-control input-sm" value="' . self::e($month) . '"> &nbsp; ';
        foreach (['Paid', 'Unpaid', 'Collections'] as $s) {
            echo '<label class="checkbox-inline"><input type="checkbox" name="statuses[]" value="' . $s . '"' . (in_array($s, $statuses, true) ? ' checked' : '') . '> ' . $s . '</label> ';
        }
        echo ' &nbsp; <button type="submit" class="btn btn-primary btn-sm">Show</button>'
            . '<span class="help-block small">Invoices dated ' . self::e(date('d M Y', strtotime($from))) . ' to ' . self::e(date('d M Y', strtotime($to)))
            . '. Prepared from WHMCS invoices for reference while filing: verify against your books before submitting the return.</span></form>';

        if ($data['pending'] > 0) {
            echo '<div class="alert alert-warning">' . (int) $data['pending'] . ' invoice(s) in this period have no GST breakdown and are not included. '
                . '<a href="' . self::e($this->link . '&action=tools') . '">Recalculate from Tools</a>.</div>';
        }

        $t = ['invoices' => $data['invoices'], 'currencies' => $data['totals']];
        echo '<div class="row thgst-summary">'
            . $this->tile('Invoices', $t['invoices'])
            . $this->tile('Taxable value', self::moneyBuckets($t['currencies'], 'taxable'))
            . $this->tile('CGST', self::moneyBuckets($t['currencies'], 'cgst'))
            . $this->tile('SGST / UTGST', self::moneyBuckets($t['currencies'], 'sgst'))
            . $this->tile('IGST', self::moneyBuckets($t['currencies'], 'igst'))
            . $this->tile('Nil / zero tax', self::moneyBuckets($data['nil'], 'taxable'))
            . '</div>';

        // 4A - B2B
        $this->sectionHeader('4A - B2B invoices (registered recipients)', count($data['b2b']), $query + ['export' => 'b2b']);
        $this->invoiceTable($data['b2b'], true);

        // 5 - B2C Large
        $this->sectionHeader('5 - B2C Large (inter-state, invoice value above ' . 'Rs. 1,00,000' . ')', count($data['b2cl']), $query + ['export' => 'b2cl']);
        $this->invoiceTable($data['b2cl'], false);

        // 7 - B2C Small
        $this->sectionHeader('7 - B2C Small (state and rate wise)', count($data['b2cs']), $query + ['export' => 'b2cs']);
        echo '<table class="table table-condensed table-striped thgst-table"><thead><tr><th>Place of Supply</th><th>Type</th><th class="text-right">Rate</th>'
            . '<th class="text-right">Invoices</th><th class="text-right">Taxable</th><th class="text-right">CGST</th><th class="text-right">SGST</th><th class="text-right">IGST</th></tr></thead><tbody>';
        if (!$data['b2cs']) {
            echo '<tr><td colspan="8" class="text-muted text-center">None</td></tr>';
        }
        foreach ($data['b2cs'] as $r) {
            echo '<tr><td>' . self::e(Report::posLabel($r['pos'])) . '</td><td>' . self::e(Report::supplyLabel($r['type'])) . '</td>'
                . '<td class="text-right">' . self::e((float) $r['rate']) . '%</td><td class="text-right">' . (int) $r['invoices'] . '</td>'
                . '<td class="text-right">' . self::money($r['taxable'], $r['currency']) . '</td><td class="text-right">' . self::money($r['cgst'], $r['currency']) . '</td>'
                . '<td class="text-right">' . self::money($r['sgst'], $r['currency']) . '</td><td class="text-right">' . self::money($r['igst'], $r['currency']) . '</td></tr>';
        }
        echo '</tbody></table>';

        // 6A - Exports
        $this->sectionHeader('6A - Exports (clients outside India)', count($data['export']), $query + ['export' => 'export']);
        $this->invoiceTable($data['export'], false);

        // 12 - HSN summary
        $this->sectionHeader('12 - HSN / SAC wise summary', count($data['hsn']), $query + ['export' => 'hsn']);
        echo '<table class="table table-condensed table-striped thgst-table"><thead><tr><th>HSN / SAC</th><th class="text-right">Rate</th><th class="text-right">Items</th>'
            . '<th class="text-right">Taxable</th><th class="text-right">CGST</th><th class="text-right">SGST</th><th class="text-right">IGST</th><th class="text-right">Total tax</th></tr></thead><tbody>';
        if (!$data['hsn']) {
            echo '<tr><td colspan="8" class="text-muted text-center">None</td></tr>';
        }
        foreach ($data['hsn'] as $r) {
            echo '<tr><td><code>' . self::e($r['code']) . '</code></td><td class="text-right">' . self::e((float) $r['rate']) . '%</td>'
                . '<td class="text-right">' . (int) $r['qty'] . '</td><td class="text-right">' . self::money($r['taxable'], $r['currency']) . '</td>'
                . '<td class="text-right">' . self::money($r['cgst'], $r['currency']) . '</td><td class="text-right">' . self::money($r['sgst'], $r['currency']) . '</td>'
                . '<td class="text-right">' . self::money($r['igst'], $r['currency']) . '</td><td class="text-right">' . self::money($r['cgst'] + $r['sgst'] + $r['igst'], $r['currency']) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private function sectionHeader($title, $count, array $exportQuery)
    {
        echo '<h3 class="thgst-section">' . self::e($title) . ' <span class="badge">' . (int) $count . '</span>';
        if ($count) {
            echo ' <a class="btn btn-default btn-xs" href="' . self::e($this->url('gstr1', $exportQuery)) . '"><i class="fas fa-file-csv"></i> CSV</a>';
        }
        echo '</h3>';
    }

    private function invoiceTable(array $rows, $withGstin)
    {
        echo '<table class="table table-condensed table-striped thgst-table"><thead><tr>'
            . ($withGstin ? '<th>GSTIN</th>' : '') . '<th>Recipient</th><th>Invoice</th><th>Date</th><th>Place of Supply</th>'
            . '<th class="text-right">Rate</th><th class="text-right">Invoice value</th><th class="text-right">Taxable</th>'
            . '<th class="text-right">CGST</th><th class="text-right">SGST</th><th class="text-right">IGST</th></tr></thead><tbody>';
        if (!$rows) {
            echo '<tr><td colspan="' . ($withGstin ? 11 : 10) . '" class="text-muted text-center">None</td></tr>';
        }
        foreach ($rows as $r) {
            $cur = $r->currency;
            $name = $r->companyname !== '' ? $r->companyname : trim($r->firstname . ' ' . $r->lastname);
            echo '<tr>' . ($withGstin ? '<td><code>' . self::e($r->gstin) . '</code></td>' : '')
                . '<td>' . self::e($name) . '</td>'
                . '<td><a href="invoices.php?action=edit&id=' . (int) $r->id . '" target="_blank">' . self::e($r->invoicenum !== '' ? $r->invoicenum : $r->id) . '</a></td>'
                . '<td>' . self::e($r->date) . '</td><td>' . self::e(Report::posLabel($r->place_of_supply)) . '</td>'
                . '<td class="text-right">' . self::e((float) $r->rate) . '%</td><td class="text-right">' . self::money($r->total, $cur) . '</td>'
                . '<td class="text-right">' . self::money($r->taxable, $cur) . '</td><td class="text-right">' . self::money($r->cgst, $cur) . '</td>'
                . '<td class="text-right">' . self::money($r->sgst, $cur) . '</td><td class="text-right">' . self::money($r->igst, $cur) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private function exportGstr1($section)
    {
        list($month, $from, $to, $statuses) = $this->gstr1Period();
        $data = Report::gstr1($from, $to, $statuses);
        $n = [Report::class, 'num'];
        $rows = [];
        switch ($section) {
            case 'b2b':
            case 'b2cl':
            case 'export':
                $header = ['GSTIN of Recipient', 'Receiver Name', 'Invoice Number', 'Invoice Date', 'Invoice Value', 'Place Of Supply',
                    'Reverse Charge', 'Invoice Type', 'Rate', 'Taxable Value', 'CGST', 'SGST/UTGST', 'IGST', 'Currency'];
                foreach ($data[$section] as $r) {
                    $rows[] = [$r->gstin, $r->companyname !== '' ? $r->companyname : trim($r->firstname . ' ' . $r->lastname),
                        $r->invoicenum !== '' ? $r->invoicenum : $r->id, date('d-M-Y', strtotime($r->date)), $n($r->total),
                        Report::posLabel($r->place_of_supply), 'N', $section === 'export' ? 'WOPAY' : 'Regular B2B',
                        (float) $r->rate, $n($r->taxable), $n($r->cgst), $n($r->sgst), $n($r->igst), $r->currency->code];
                }
                break;
            case 'b2cs':
                $header = ['Type', 'Place Of Supply', 'Rate', 'Invoices', 'Taxable Value', 'CGST', 'SGST/UTGST', 'IGST', 'Currency'];
                foreach ($data['b2cs'] as $r) {
                    $rows[] = ['OE', Report::posLabel($r['pos']), (float) $r['rate'], $r['invoices'], $n($r['taxable']), $n($r['cgst']), $n($r['sgst']), $n($r['igst']), $r['currency']->code];
                }
                break;
            case 'hsn':
                $header = ['HSN/SAC', 'Description', 'UQC', 'Total Quantity', 'Rate', 'Taxable Value', 'Integrated Tax Amount', 'Central Tax Amount', 'State/UT Tax Amount', 'Currency'];
                foreach ($data['hsn'] as $r) {
                    $rows[] = [$r['code'], '', 'NA', $r['qty'], (float) $r['rate'], $n($r['taxable']), $n($r['igst']), $n($r['cgst']), $n($r['sgst']), $r['currency']->code];
                }
                break;
            default:
                return;
        }
        Report::sendCsv('textrahost-gstr1-' . $section . '-' . $month . '.csv', $header, $rows);
    }

    /* ============================================================== codes */

    private function pageCodes()
    {
        $codes = SacCodes::all();
        $default = SacCodes::defaultCode();
        $groups = Capsule::table('tblproductgroups')->orderBy('order')->orderBy('id')->get(['id', 'name']);
        $products = [];
        foreach (Capsule::table('tblproducts')->orderBy('order')->orderBy('name')->get(['id', 'gid', 'name']) as $p) {
            $products[(int) $p->gid][] = $p;
        }
        $addons = Capsule::table('tbladdons')->orderBy('name')->get(['id', 'name']);
        $input = function ($type, $relid, $placeholder = '') use ($codes) {
            $value = isset($codes[$type][$relid]) ? $codes[$type][$relid] : '';
            return '<input type="text" class="form-control input-sm thgst-code" name="codes[' . $type . '][' . (int) $relid . ']" value="'
                . self::e($value) . '" placeholder="' . self::e($placeholder) . '" maxlength="8" pattern="\d{4,8}" inputmode="numeric">';
        };

        echo '<p class="text-muted">SAC (services) / HSN (goods) codes are printed against each invoice item. Common SACs: '
            . '<code>998315</code> hosting &amp; IT infrastructure, <code>998319</code> other IT services, <code>997331</code> software licensing, '
            . '<code>998314</code> IT design &amp; development. Leave a product or addon blank to inherit.</p>';
        echo '<form method="post" action="' . self::e($this->link . '&action=codes') . '">' . self::csrf();

        echo '<div class="panel panel-default"><div class="panel-heading"><strong>General</strong></div><table class="table table-condensed">'
            . '<tr><td width="60%">Default code (manual items, late fees, credit, anything not matched below)</td><td>' . $input('default', 0, SacCodes::DEFAULT_CODE) . '</td></tr>'
            . '<tr><td>Domain registrations, transfers, renewals and domain addons</td><td>' . $input('domain', 0, $default) . '</td></tr>'
            . '</table></div>';

        echo '<div class="panel panel-default"><div class="panel-heading"><strong>Product groups and products</strong></div><table class="table table-condensed">';
        if (count($groups) === 0) {
            echo '<tr><td class="text-muted">No product groups found.</td></tr>';
        }
        foreach ($groups as $g) {
            $groupCode = isset($codes['group'][(int) $g->id]) ? $codes['group'][(int) $g->id] : $default;
            echo '<tr class="active"><td width="60%"><strong>' . self::e($g->name) . '</strong> <small class="text-muted">group</small></td><td>' . $input('group', $g->id, $default) . '</td></tr>';
            if (!empty($products[(int) $g->id])) {
                foreach ($products[(int) $g->id] as $p) {
                    echo '<tr><td class="thgst-indent">' . self::e($p->name) . '</td><td>' . $input('product', $p->id, 'inherit (' . $groupCode . ')') . '</td></tr>';
                }
            }
        }
        echo '</table></div>';

        echo '<div class="panel panel-default"><div class="panel-heading"><strong>Product addons</strong></div><table class="table table-condensed">';
        if (count($addons) === 0) {
            echo '<tr><td class="text-muted">No product addons found.</td></tr>';
        }
        foreach ($addons as $a) {
            echo '<tr><td width="60%">' . self::e($a->name) . '</td><td>' . $input('addon', $a->id, 'inherit (' . $default . ')') . '</td></tr>';
        }
        echo '</table></div>';

        echo '<div class="text-center"><button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Save codes</button></div></form>';
    }

    /* ========================================================== signature */

    private function pageSignature()
    {
        $url = Signature::url();
        echo '<div class="row"><div class="col-md-6"><div class="panel panel-default"><div class="panel-heading"><strong>Authorised signatory</strong></div><div class="panel-body">';
        if ($url !== '') {
            echo '<div class="thgst-signature"><img src="' . self::e($url) . '" alt="Signature"></div>';
        } else {
            echo '<p class="text-muted">No signature uploaded yet.</p>';
        }
        echo '<form method="post" enctype="multipart/form-data" action="' . self::e($this->link . '&action=signature') . '">' . self::csrf()
            . '<div class="form-group"><label>Upload image (PNG with transparent background recommended, JPEG accepted, max 1 MB)</label>'
            . '<input type="file" name="signature" accept="image/png,image/jpeg" class="form-control" required></div>'
            . '<button type="submit" class="btn btn-primary"><i class="fas fa-upload"></i> Upload</button></form>';
        if ($url !== '') {
            echo '<form method="post" action="' . self::e($this->link . '&action=signature') . '" class="thgst-inline" onsubmit="return confirm(\'Remove the signature image?\');">'
                . self::csrf() . '<button type="submit" name="delete" value="1" class="btn btn-danger btn-sm"><i class="fas fa-trash"></i> Remove</button></form>';
        }
        echo '</div></div></div>';

        echo '<div class="col-md-6"><div class="panel panel-default"><div class="panel-heading"><strong>Showing it on invoices</strong></div><div class="panel-body small">'
            . '<p><strong>Tax line names on the PDF</strong> ("18% IGST" / "18% CGST+SGST" instead of "18.00% Tax"): add near the top of '
            . '<code>invoicepdf.tpl</code>, after the <code>if (!defined(\'WHMCS\'))</code> check:</p>'
            . '<pre>if (function_exists(\'textrahost_gst_tax_labels\')) { extract(textrahost_gst_tax_labels($invoiceid)); }</pre>'
            . '<p>The invoice web page is renamed automatically.</p>'
            . '<p><strong>PDF invoice</strong>: add this line to <code>templates/&lt;your theme&gt;/invoicepdf.tpl</code>, after the totals table:</p>'
            . '<pre>if (function_exists(\'textrahost_gst_pdf_summary\')) {' . "\n" . '    textrahost_gst_pdf_summary($pdf, $invoiceid);' . "\n" . '}</pre>'
            . '<p>It prints a GST summary (GSTINs, place of supply, CGST/SGST/IGST) and this signature.</p>'
            . '<p><strong>Invoice web page</strong>: in <code>viewinvoice.tpl</code> use <code>{$gst.cgst}</code>, <code>{$gst.sgst}</code>, <code>{$gst.igst}</code>, '
            . '<code>{$gst.place_of_supply}</code>, <code>{$gst.client_gstin}</code>, <code>{$gst.seller_gstin}</code> and '
            . '<code>{if $gst.signature_url}&lt;img src="{$gst.signature_url}"&gt;{/if}</code>. See <code>templates/</code> in the module folder for ready-made snippets.</p>'
            . '</div></div></div></div>';
    }

    /* ============================================================== tools */

    private function pageTools()
    {
        $form = function ($tool, $label, $btn, $help, $extra = '', $confirm = '') {
            return '<div class="panel panel-default"><div class="panel-body"><form method="post" action="' . self::e($this->link . '&action=tools') . '"'
                . ($confirm !== '' ? ' onsubmit="return confirm(\'' . self::e($confirm) . '\');"' : '') . '>' . self::csrf()
                . '<input type="hidden" name="tool" value="' . $tool . '"><h4>' . $label . '</h4><p class="text-muted">' . $help . '</p>' . $extra
                . '<button type="submit" class="btn ' . $btn . ' btn-sm">' . $label . '</button></form></div></div>';
        };

        echo '<div class="row"><div class="col-md-6">';
        echo $form('recalc', 'Recalculate GST breakdown', 'btn-primary',
            'Re-reads every invoice and records its CGST / SGST / IGST split, place of supply and GSTIN. Invoice totals are never changed. '
            . 'Run this after installing, after changing your state, or after clients update their GSTIN.',
            '<div class="row thgst-tool-dates"><div class="col-xs-6"><label class="small">From invoice date (optional)</label><input type="date" name="from" class="form-control input-sm"></div>'
            . '<div class="col-xs-6"><label class="small">To (optional)</label><input type="date" name="to" class="form-control input-sm"></div></div>');
        echo $form('sync', 'Sync tax rules now', 'btn-default',
            'Re-creates the GST rules in Tax Configuration from the module settings. This happens automatically when the settings change.');
        echo $form('unmanage', 'Remove managed tax rules', 'btn-danger',
            'Deletes the tax rules this module created. GST stops being charged until rules exist again.', '', 'Remove the GST tax rules? GST will not be charged on new invoices.');
        echo '</div><div class="col-md-6">';

        // Tax rule overview
        echo '<div class="panel panel-default"><div class="panel-heading"><strong>Tax rules that apply to Indian clients</strong></div>'
            . '<table class="table table-condensed"><thead><tr><th>Level</th><th>Name</th><th>Country</th><th>State</th><th class="text-right">Rate</th><th></th></tr></thead><tbody>';
        $rules = TaxRules::rulesForIndia();
        if (!$rules) {
            echo '<tr><td colspan="6" class="text-muted text-center">No tax rules.</td></tr>';
        }
        foreach ($rules as $r) {
            echo '<tr' . ($r->managed ? '' : ' class="warning"') . '><td>' . (int) $r->level . '</td><td>' . self::e($r->name) . '</td>'
                . '<td>' . self::e($r->country ?: 'All') . '</td><td>' . self::e($r->state ?: 'All') . '</td><td class="text-right">' . self::e((float) $r->taxrate) . '%</td>'
                . '<td>' . ($r->managed ? '<span class="label label-success">managed</span>' : '<span class="label label-warning">other</span>') . '</td></tr>';
        }
        echo '</tbody></table><div class="panel-footer small text-muted">Edit or delete "other" rules in <a href="configtax.php">Tax Configuration</a> if they should not apply to Indian clients.</div></div>';

        $pdf = PdfTemplate::status();
        $pdfHelp = 'Theme <code>' . self::e($pdf['theme']) . '</code>, file <code>templates/' . self::e($pdf['theme']) . '/invoicepdf.tpl</code>. ';
        if (!$pdf['exists']) {
            $pdfHelp .= '<span class="text-danger">The file was not found.</span>';
        } elseif ($pdf['patched']) {
            $pdfHelp .= '<span class="text-success"><i class="fas fa-check"></i> Installed: PDF totals show "18% IGST" / "18% CGST+SGST".</span> '
                . 'Theme updates can overwrite the file, so check here after updating WHMCS.';
        } else {
            $pdfHelp .= ($pdf['misplaced'] ? '<span class="text-warning">The line is in the file but below the totals, so it has no effect.</span> ' : '')
                . 'Makes the PDF totals read "18% IGST" or "18% CGST+SGST" instead of "18.00% Tax". A backup is saved first.'
                . ($pdf['writable'] ? '' : ' <span class="text-danger">The file is not writable.</span>');
        }
        if ($pdf['exists'] && !$pdf['uses_taxname']) {
            $pdfHelp .= ' <span class="text-warning">This template does not print <code>$taxname</code>, so its tax wording is fixed text. Send it to TextraHost support to adapt it.</span>';
        }
        echo $pdf['patched']
            ? $form('pdf_unpatch', 'Remove PDF tax names', 'btn-default', $pdfHelp, '', 'Remove the GST tax name line from invoicepdf.tpl?')
            : $form('pdf_patch', 'Install PDF tax names', 'btn-primary', $pdfHelp);

        if (Client::customFieldId() <= 0) {
            echo $form('create_field', 'Create GSTIN custom field', 'btn-default', 'Adds a "GSTIN" client custom field shown on the order form and invoices.');
        }
        if (Installer::legacyAvailable()) {
            echo $form('import', 'Import from old GST module', 'btn-default', 'Copies SAC/HSN codes and the signature image from the previous "mbgstmodule" addon.');
        }
        if (count(Installer::legacyTaxRules()) > 0) {
            echo $form('legacy_rules', 'Remove old module tax rules', 'btn-warning',
                'Deletes the level 2 "IGST" and "CGST+SGST" rules created by the old GST module so tax is not charged twice.', '', 'Delete the old GST module tax rules?');
        }
        echo '</div></div>';
    }

    /* ===================================================== invoice panel */

    /**
     * Small GST box for the admin "view invoice" page.
     */
    public static function invoicePanel(array $gst)
    {
        if (!$gst) {
            return '';
        }
        $rows = '<tr><td>Place of supply</td><td>' . self::e(Report::posLabel($gst['place_of_supply_code'])) . '</td></tr>'
            . '<tr><td>Client GSTIN</td><td>' . ($gst['client_gstin'] !== '' ? '<code>' . self::e($gst['client_gstin']) . '</code> (B2B)' : '<span class="text-muted">none (B2C)</span>') . '</td></tr>'
            . '<tr><td>Supply</td><td>' . self::e(Report::supplyLabel($gst['supply_type'])) . ($gst['rate'] > 0 ? ' @ ' . self::e($gst['rate']) . '%' : '') . '</td></tr>'
            . '<tr><td>Taxable value</td><td>' . self::money($gst['taxable'], $gst['currency']) . '</td></tr>';
        if ($gst['supply_type'] === Calculator::SUPPLY_INTRA) {
            $rows .= '<tr><td>CGST</td><td>' . self::money($gst['cgst'], $gst['currency']) . '</td></tr>'
                . '<tr><td>' . self::e($gst['sgst_label']) . '</td><td>' . self::money($gst['sgst'], $gst['currency']) . '</td></tr>';
        } else {
            $rows .= '<tr><td>IGST</td><td>' . self::money($gst['igst'], $gst['currency']) . '</td></tr>';
        }
        $rows .= '<tr><td><strong>Total GST</strong></td><td><strong>' . self::money($gst['total_tax'], $gst['currency']) . '</strong></td></tr>';
        return '<div class="panel panel-default" style="max-width:420px;margin:10px auto;border-top:3px solid ' . Brand::COLOR_PRIMARY_DARK . ';">'
            . '<div class="panel-heading" style="background:' . Brand::COLOR_PRIMARY . ';color:#fff;"><strong>GST breakdown</strong>'
            . '<span style="float:right;font-size:11px;opacity:.8;">' . self::e(Brand::PRODUCT) . '</span></div>'
            . '<table class="table table-condensed" style="margin:0">' . $rows . '</table></div>';
    }

    /* ============================================================ helpers */

    private function renderHeader()
    {
        $links = '';
        foreach (Brand::links() as $l) {
            $links .= '<a href="' . self::e($l[1]) . '" target="_blank" rel="noopener"><i class="fas ' . $l[2] . '"></i> ' . self::e($l[0]) . '</a>';
        }
        echo '<div class="thgst-header">'
            . '<div class="thgst-brand">' . Brand::logoHtml(40)
            . '<div class="thgst-brand-text"><strong>' . self::e(Brand::PRODUCT) . '</strong><span>' . self::e(Brand::TAGLINE) . '</span></div>'
            . '<span class="thgst-version">v' . self::e(Settings::VERSION) . '</span></div>'
            . '<nav class="thgst-links">' . $links . '</nav>'
            . '</div>';
    }

    private function renderFooter()
    {
        $links = [];
        foreach (Brand::links() as $l) {
            $links[] = '<a href="' . self::e($l[1]) . '" target="_blank" rel="noopener">' . self::e($l[0]) . '</a>';
        }
        echo '<div class="thgst-footer"><span>' . self::e(Brand::PRODUCT) . ' v' . self::e(Settings::VERSION)
            . ' &middot; &copy; ' . date('Y') . ' <a href="' . self::e(Brand::WEBSITE) . '" target="_blank" rel="noopener">' . self::e(Brand::COMPANY) . '</a>. All rights reserved.</span>'
            . '<span>' . implode(' &middot; ', $links) . '</span></div>';
    }

    private function renderTabs($active)
    {
        echo '<ul class="nav nav-tabs thgst-tabs">';
        foreach (self::$tabs as $action => $tab) {
            $href = $action === 'dashboard' ? $this->link : $this->link . '&action=' . $action;
            echo '<li' . ($action === $active ? ' class="active"' : '') . '><a href="' . self::e($href) . '"><i class="fas ' . $tab[1] . '"></i> ' . $tab[0] . '</a></li>';
        }
        echo '</ul>';
    }

    private function url($action, array $params = [])
    {
        $params = array_filter($params, function ($v) {
            return $v !== '' && $v !== null && $v !== [];
        });
        return $this->link . '&action=' . $action . ($params ? '&' . http_build_query($params) : '');
    }

    private function flash($type, $html)
    {
        $this->messages[] = [$type, $html];
    }

    private function select($name, $label, array $options, $selected, $cols)
    {
        $html = '<div class="col-sm-' . (int) $cols . '"><label>' . self::e($label) . '</label><select name="' . $name . '" class="form-control input-sm">';
        foreach ($options as $value => $text) {
            $html .= '<option value="' . self::e($value) . '"' . ((string) $value === (string) $selected ? ' selected' : '') . '>' . self::e($text) . '</option>';
        }
        return $html . '</select></div>';
    }

    private function tile($label, $value)
    {
        return '<div class="col-sm-2 col-xs-6"><div class="thgst-tile"><span>' . self::e($label) . '</span><strong>' . $value . '</strong></div></div>';
    }

    private static function supplyBadge($type, $isB2b)
    {
        $map = [
            Calculator::SUPPLY_INTRA => ['info', 'CGST+SGST'],
            Calculator::SUPPLY_INTER => ['primary', 'IGST'],
            Calculator::SUPPLY_EXPORT => ['default', 'Export'],
        ];
        $badge = isset($map[$type]) ? $map[$type] : ['default', '-'];
        return '<span class="label label-' . $badge[0] . '">' . $badge[1] . '</span> <small class="text-muted">' . ($isB2b ? 'B2B' : 'B2C') . '</small>';
    }

    private static function statusBadge($status)
    {
        $cls = ['Paid' => 'success', 'Unpaid' => 'danger', 'Cancelled' => 'default', 'Refunded' => 'warning', 'Collections' => 'warning', 'Draft' => 'default'];
        return '<span class="label label-' . (isset($cls[$status]) ? $cls[$status] : 'default') . '">' . self::e($status) . '</span>';
    }

    public static function e($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Amount in the given currency (default currency when omitted).
     */
    public static function money($value, $cur = null)
    {
        return Currency::format($value, $cur);
    }

    /**
     * One figure per currency, never summed across currencies:
     * "₹45,000.00" or "₹45,000.00<br>$1,200.00 USD".
     */
    public static function moneyBuckets(array $buckets, $key)
    {
        if (!$buckets) {
            return self::money(0);
        }
        $parts = [];
        foreach ($buckets as $bucket) {
            $parts[] = self::money($bucket[$key], $bucket['currency']);
        }
        return implode('<br>', $parts);
    }

    private static function csrf()
    {
        return '<input type="hidden" name="token" value="' . self::e(generate_token('plain')) . '">';
    }
}
