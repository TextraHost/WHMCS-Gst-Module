<?php
/**
 * TextraHost GST - invoice register, totals, CSV export and GSTR-1 summary.
 */

namespace TextraHost\Gst;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Report
{
    const STATUSES = ['Paid', 'Unpaid', 'Cancelled', 'Refunded', 'Collections', 'Payment Pending', 'Draft'];
    const SUPPLY_FILTERS = [
        'intra' => 'Intra-state (CGST + SGST)',
        'inter' => 'Inter-state (IGST)',
        'export' => 'Export / outside India',
        'b2b' => 'B2B (valid GSTIN)',
        'b2c' => 'B2C (no GSTIN)',
        'pending' => 'Not yet calculated',
    ];
    const B2CL_LIMIT = 100000; // inter-state B2C invoices above this go to B2CL
    const CURRENCY_COLUMNS = ['cur.code as currency_code', 'cur.prefix as currency_prefix', 'cur.suffix as currency_suffix'];
    const MONEY_KEYS = ['taxable', 'cgst', 'sgst', 'igst', 'total_tax', 'total'];

    /**
     * Add one currency bucket of sums to a per-currency totals array.
     */
    private static function addToBucket(array &$buckets, $cur, array $values)
    {
        $code = $cur->code;
        if (!isset($buckets[$code])) {
            $buckets[$code] = ['currency' => $cur, 'invoices' => 0] + array_fill_keys(self::MONEY_KEYS, 0.0);
        }
        foreach ($values as $k => $v) {
            if ($k === 'invoices') {
                $buckets[$code]['invoices'] += (int) $v;
            } elseif (in_array($k, self::MONEY_KEYS, true)) {
                $buckets[$code][$k] += (float) $v;
            }
        }
    }

    /** Domestic (INR) first, then other currencies alphabetically. */
    private static function sortBuckets(array &$buckets)
    {
        uksort($buckets, function ($a, $b) {
            if ($a === 'INR' || $b === 'INR') {
                return $a === 'INR' ? -1 : ($b === 'INR' ? 1 : 0);
            }
            return strcmp($a, $b);
        });
    }

    /**
     * Sanitise filter input (from $_REQUEST).
     */
    public static function filters(array $src)
    {
        $date = function ($v) {
            $v = trim((string) $v);
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) !== false ? $v : '';
        };
        $status = isset($src['status']) ? (string) $src['status'] : '';
        $supply = isset($src['supply']) ? (string) $src['supply'] : '';
        return [
            'status' => in_array($status, self::STATUSES, true) ? $status : '',
            'supply' => array_key_exists($supply, self::SUPPLY_FILTERS) ? $supply : '',
            'basis' => (isset($src['basis']) && $src['basis'] === 'datepaid') ? 'datepaid' : 'date',
            'from' => $date(isset($src['from']) ? $src['from'] : ''),
            'to' => $date(isset($src['to']) ? $src['to'] : ''),
            'scope' => (isset($src['scope']) && $src['scope'] === 'all') ? 'all' : 'IN',
            'q' => substr(trim(isset($src['q']) ? (string) $src['q'] : ''), 0, 100),
        ];
    }

    public static function query(array $f)
    {
        $q = Capsule::table('tblinvoices as i')
            ->join('tblclients as c', 'c.id', '=', 'i.userid')
            ->leftJoin('tblcurrencies as cur', 'cur.id', '=', 'c.currency')
            ->leftJoin(Settings::TABLE_INVOICES . ' as g', 'g.invoiceid', '=', 'i.id');

        if ($f['scope'] === 'IN') {
            $q->where('c.country', 'IN');
        }
        if ($f['status'] !== '') {
            $q->where('i.status', $f['status']);
        }
        if ($f['basis'] === 'datepaid') {
            if ($f['from'] !== '') {
                $q->where('i.datepaid', '>=', $f['from'] . ' 00:00:00');
            }
            if ($f['to'] !== '') {
                $q->where('i.datepaid', '<=', $f['to'] . ' 23:59:59');
            }
        } else {
            if ($f['from'] !== '') {
                $q->where('i.date', '>=', $f['from']);
            }
            if ($f['to'] !== '') {
                $q->where('i.date', '<=', $f['to']);
            }
        }
        switch ($f['supply']) {
            case 'intra':
            case 'inter':
            case 'export':
                $q->where('g.supply_type', $f['supply']);
                break;
            case 'b2b':
                $q->where('g.is_b2b', 1);
                break;
            case 'b2c':
                $q->where('g.is_b2b', 0);
                break;
            case 'pending':
                $q->whereNull('g.invoiceid');
                break;
        }
        if ($f['q'] !== '') {
            $term = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $f['q']) . '%';
            $q->where(function ($w) use ($term, $f) {
                if (ctype_digit($f['q'])) {
                    $w->orWhere('i.id', (int) $f['q']);
                }
                $w->orWhere('i.invoicenum', 'like', $term)
                    ->orWhere('c.firstname', 'like', $term)
                    ->orWhere('c.lastname', 'like', $term)
                    ->orWhere('c.companyname', 'like', $term)
                    ->orWhere('c.email', 'like', $term)
                    ->orWhere('g.gstin', 'like', $term);
            });
        }
        return $q;
    }

    public static function rows(array $f, $page = 1, $perPage = 50)
    {
        $q = self::query($f)->select(array_merge([
            'i.id', 'i.userid', 'i.invoicenum', 'i.date', 'i.datepaid', 'i.status', 'i.subtotal', 'i.total',
            'c.firstname', 'c.lastname', 'c.companyname', 'c.state', 'c.country',
            'g.invoiceid as gst_id', 'g.gstin', 'g.place_of_supply', 'g.supply_type', 'g.is_b2b', 'g.rate',
            'g.taxable', 'g.cgst', 'g.sgst', 'g.igst', 'g.total_tax',
        ], self::CURRENCY_COLUMNS))->orderBy('i.id', 'desc');
        if ($perPage > 0) {
            $q->offset((max(1, (int) $page) - 1) * $perPage)->limit($perPage);
        }
        return $q->get();
    }

    /**
     * Totals for the filtered invoices, kept apart per currency.
     *
     * @return array invoices, pending, currencies [code => [currency, invoices, taxable, cgst, sgst, igst, total_tax, total]]
     */
    public static function totals(array $f)
    {
        $rows = self::query($f)->selectRaw(
            'cur.code AS currency_code, cur.prefix AS currency_prefix, cur.suffix AS currency_suffix, '
            . 'COUNT(*) AS invoices, COALESCE(SUM(g.taxable),0) AS taxable, COALESCE(SUM(g.cgst),0) AS cgst, '
            . 'COALESCE(SUM(g.sgst),0) AS sgst, COALESCE(SUM(g.igst),0) AS igst, COALESCE(SUM(g.total_tax),0) AS total_tax, '
            . 'COALESCE(SUM(i.total),0) AS total, SUM(CASE WHEN g.invoiceid IS NULL THEN 1 ELSE 0 END) AS pending'
        )->groupBy('cur.code', 'cur.prefix', 'cur.suffix')->get();

        $out = ['invoices' => 0, 'pending' => 0, 'currencies' => []];
        foreach ($rows as $row) {
            $out['invoices'] += (int) $row->invoices;
            $out['pending'] += (int) $row->pending;
            self::addToBucket($out['currencies'], Currency::fromRow($row), (array) $row);
        }
        self::sortBuckets($out['currencies']);
        return $out;
    }

    public static function supplyLabel($type)
    {
        switch ($type) {
            case Calculator::SUPPLY_INTRA:
                return 'Intra-state';
            case Calculator::SUPPLY_INTER:
                return 'Inter-state';
            case Calculator::SUPPLY_EXPORT:
                return 'Export';
        }
        return '-';
    }

    public static function posLabel($code)
    {
        if ($code === null || $code === '') {
            return '-';
        }
        if ($code === '96') {
            return '96 - Other Country';
        }
        $name = States::name($code);
        return $name === '' ? (string) $code : $code . ' - ' . $name;
    }

    /* ------------------------------------------------------------------ CSV */

    public static function sendCsv($filename, array $header, $rows)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) . '"');
        header('Cache-Control: no-store, no-cache');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel detects the encoding
        fputcsv($out, $header);
        foreach ($rows as $row) {
            fputcsv($out, array_map([__CLASS__, 'csvSafe'], $row));
        }
        fclose($out);
        exit;
    }

    /** Neutralise spreadsheet formula injection in text cells. */
    public static function csvSafe($value)
    {
        if (is_string($value) && $value !== '' && !is_numeric($value) && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }
        return $value;
    }

    public static function exportRegister(array $f)
    {
        $header = ['Invoice ID', 'Invoice Number', 'Invoice Date', 'Date Paid', 'Status', 'Client', 'Company', 'GSTIN',
            'Country', 'State', 'Place of Supply', 'Supply Type', 'B2B/B2C', 'Rate %', 'Taxable Value', 'CGST', 'SGST/UTGST',
            'IGST', 'Total GST', 'Invoice Total', 'Currency'];
        $rows = [];
        foreach (self::rows($f, 1, 0) as $r) {
            $rows[] = [
                $r->id, $r->invoicenum !== '' ? $r->invoicenum : $r->id, $r->date, self::paidDate($r->datepaid), $r->status,
                trim($r->firstname . ' ' . $r->lastname), $r->companyname, $r->gstin, $r->country, $r->state,
                self::posLabel($r->place_of_supply), self::supplyLabel($r->supply_type),
                $r->gst_id === null ? '' : ($r->is_b2b ? 'B2B' : 'B2C'),
                self::num($r->rate), self::num($r->taxable), self::num($r->cgst), self::num($r->sgst), self::num($r->igst),
                self::num($r->total_tax), self::num($r->total), Currency::fromRow($r)->code,
            ];
        }
        self::sendCsv('textrahost-gst-register-' . date('Ymd-His') . '.csv', $header, $rows);
    }

    public static function paidDate($value)
    {
        return ($value === null || strpos((string) $value, '0000-00-00') === 0) ? '' : substr((string) $value, 0, 10);
    }

    public static function num($value)
    {
        return number_format((float) $value, 2, '.', '');
    }

    /* -------------------------------------------------------------- GSTR-1 */

    /**
     * Build a GSTR-1 style summary for invoices dated within the period.
     */
    public static function gstr1($from, $to, array $statuses)
    {
        $statuses = array_values(array_intersect($statuses, self::STATUSES));
        if (!$statuses) {
            $statuses = ['Paid'];
        }
        $base = Capsule::table('tblinvoices as i')
            ->join('tblclients as c', 'c.id', '=', 'i.userid')
            ->leftJoin('tblcurrencies as cur', 'cur.id', '=', 'c.currency')
            ->join(Settings::TABLE_INVOICES . ' as g', 'g.invoiceid', '=', 'i.id')
            ->whereIn('i.status', $statuses)
            ->where('i.date', '>=', $from)
            ->where('i.date', '<=', $to)
            ->select(array_merge(['i.id', 'i.invoicenum', 'i.date', 'i.total', 'c.firstname', 'c.lastname', 'c.companyname', 'c.country',
                'g.gstin', 'g.place_of_supply', 'g.supply_type', 'g.is_b2b', 'g.rate', 'g.taxable', 'g.exempt',
                'g.cgst', 'g.sgst', 'g.igst', 'g.total_tax'], self::CURRENCY_COLUMNS))
            ->orderBy('i.date')->orderBy('i.id');

        // Every money figure is kept per currency: an export billed in USD is never added to INR sales.
        $out = ['b2b' => [], 'b2cl' => [], 'b2cs' => [], 'export' => [], 'hsn' => [], 'nil' => [],
            'pending' => 0, 'invoices' => 0, 'totals' => []];
        $taxedInvoices = [];

        foreach ($base->get() as $r) {
            $r->currency = Currency::fromRow($r);
            $code = $r->currency->code;
            $out['invoices']++;
            self::addToBucket($out['totals'], $r->currency, ['invoices' => 1] + (array) $r);

            if ($r->supply_type === Calculator::SUPPLY_EXPORT) {
                $out['export'][] = $r;
            } elseif ((float) $r->total_tax <= 0) {
                self::addToBucket($out['nil'], $r->currency, ['invoices' => 1, 'taxable' => $r->taxable]);
            } elseif ($r->is_b2b) {
                $out['b2b'][] = $r;
            } elseif ($r->supply_type === Calculator::SUPPLY_INTER && Currency::isInr($r->currency) && (float) $r->total > self::B2CL_LIMIT) {
                $out['b2cl'][] = $r;
            } else {
                $key = $code . '|' . $r->place_of_supply . '|' . $r->supply_type . '|' . self::num($r->rate);
                if (!isset($out['b2cs'][$key])) {
                    $out['b2cs'][$key] = ['pos' => $r->place_of_supply, 'type' => $r->supply_type, 'rate' => (float) $r->rate,
                        'currency' => $r->currency, 'invoices' => 0, 'taxable' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0, 'igst' => 0.0];
                }
                $out['b2cs'][$key]['invoices']++;
                foreach (['taxable', 'cgst', 'sgst', 'igst'] as $k) {
                    $out['b2cs'][$key][$k] += (float) $r->$k;
                }
            }
            $taxedInvoices[(int) $r->id] = $r;
        }
        ksort($out['b2cs']);
        self::sortBuckets($out['totals']);
        self::sortBuckets($out['nil']);
        $out['hsn'] = self::hsnSummary($taxedInvoices);

        $out['pending'] = Capsule::table('tblinvoices as i')
            ->leftJoin(Settings::TABLE_INVOICES . ' as g', 'g.invoiceid', '=', 'i.id')
            ->whereNull('g.invoiceid')
            ->whereIn('i.status', $statuses)
            ->where('i.date', '>=', $from)->where('i.date', '<=', $to)
            ->count();
        return $out;
    }

    /**
     * HSN/SAC wise summary: tax of each invoice is spread over its taxed items
     * in proportion to their amounts.
     */
    private static function hsnSummary(array $invoices)
    {
        $summary = [];
        foreach (array_chunk(array_keys($invoices), 500) as $chunk) {
            $items = Capsule::table('tblinvoiceitems')->whereIn('invoiceid', $chunk)->get(['id', 'invoiceid', 'type', 'relid', 'amount', 'taxed']);
            $byInvoice = [];
            foreach ($items as $item) {
                $byInvoice[(int) $item->invoiceid][] = $item;
            }
            foreach ($byInvoice as $invoiceId => $list) {
                $inv = $invoices[$invoiceId];
                $taxedSum = 0.0;
                foreach ($list as $item) {
                    if ($item->taxed) {
                        $taxedSum += (float) $item->amount;
                    }
                }
                $hasTax = (float) $inv->total_tax > 0 && $taxedSum > 0;
                foreach ($list as $item) {
                    $code = SacCodes::forItem($item);
                    $taxedItem = $hasTax && $item->taxed;
                    $rate = $taxedItem ? (float) $inv->rate : 0.0;
                    $cur = $inv->currency;
                    $key = ($cur->code === 'INR' ? '0' : '1' . $cur->code) . '|' . $code . '|' . self::num($rate);
                    if (!isset($summary[$key])) {
                        $summary[$key] = ['code' => $code, 'rate' => $rate, 'currency' => $cur, 'qty' => 0,
                            'taxable' => 0.0, 'cgst' => 0.0, 'sgst' => 0.0, 'igst' => 0.0];
                    }
                    $summary[$key]['qty']++;
                    if ($taxedItem) {
                        $share = (float) $item->amount / $taxedSum;
                        $summary[$key]['taxable'] += $share * (float) $inv->taxable;
                        $summary[$key]['cgst'] += $share * (float) $inv->cgst;
                        $summary[$key]['sgst'] += $share * (float) $inv->sgst;
                        $summary[$key]['igst'] += $share * (float) $inv->igst;
                    } else {
                        $summary[$key]['taxable'] += (float) $item->amount;
                    }
                }
            }
        }
        ksort($summary);
        return array_values($summary);
    }
}
