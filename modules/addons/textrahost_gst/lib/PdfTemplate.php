<?php
/**
 * TextraHost GST - invoice PDF template patcher.
 *
 * WHMCS has no hook for the variables of invoicepdf.tpl, so the GST tax line
 * names ("18% IGST" / "18% CGST+SGST") need one line inside the template.
 * This class adds or removes that line in the active theme's invoicepdf.tpl
 * and keeps a backup of the original file.
 */

namespace TextraHost\Gst;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class PdfTemplate
{
    const MARKER = '// TextraHost GST: GST tax line names';
    const BACKUP_SUFFIX = '.textrahost-backup';

    public static function snippet()
    {
        return self::MARKER . " (18% IGST / 18% CGST+SGST)\n"
            . "if (function_exists('textrahost_gst_tax_labels')) { extract(textrahost_gst_tax_labels(\$invoiceid)); }\n";
    }

    public static function theme()
    {
        $theme = preg_replace('/[^A-Za-z0-9_.-]/', '', (string) Settings::whmcs('Template'));
        return $theme === '' ? 'twenty-one' : $theme;
    }

    public static function path($theme = null)
    {
        $root = defined('ROOTDIR') ? ROOTDIR : dirname(dirname(dirname(Settings::moduleDir())));
        return $root . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . ($theme ?: self::theme())
            . DIRECTORY_SEPARATOR . 'invoicepdf.tpl';
    }

    /**
     * @return array exists, writable, patched, uses_taxname, path, theme
     */
    public static function status($path = null)
    {
        $path = $path ?: self::path();
        $exists = is_file($path);
        $content = $exists ? (string) @file_get_contents($path) : '';
        $labelsAt = strpos($content, 'textrahost_gst_tax_labels');
        $taxnameAt = strpos($content, '$taxname');
        return [
            'theme' => self::theme(),
            'path' => $path,
            'exists' => $exists,
            'writable' => $exists && is_writable($path),
            // The line only works when it runs before the totals use $taxname.
            'patched' => $labelsAt !== false && ($taxnameAt === false || $labelsAt < $taxnameAt),
            'misplaced' => $labelsAt !== false && $taxnameAt !== false && $labelsAt > $taxnameAt,
            'uses_taxname' => $taxnameAt !== false,
        ];
    }

    /**
     * Insert the snippet right after the "defined('WHMCS')" guard (or the
     * opening PHP tag). Returns true or an error message.
     */
    public static function patch($path = null)
    {
        $path = $path ?: self::path();
        $status = self::status($path);
        if (!$status['exists']) {
            return 'The PDF template was not found at ' . $path . '.';
        }
        if ($status['patched']) {
            return true;
        }
        if (!$status['writable']) {
            return 'The PDF template is not writable: ' . $path . '. Make it writable, or add the line by hand.';
        }
        $content = (string) file_get_contents($path);
        $patched = self::insert($content);
        if ($patched === null) {
            return 'Could not find the start of the PHP code in ' . $path . '. Add the line by hand.';
        }
        $backup = $path . self::BACKUP_SUFFIX;
        if (!is_file($backup) && @file_put_contents($backup, $content) === false) {
            return 'Could not write the backup file ' . $backup . '.';
        }
        if (@file_put_contents($path, $patched) === false) {
            return 'Could not write ' . $path . '.';
        }
        return true;
    }

    /**
     * Pure string transform used by patch(); null when no PHP block is found.
     */
    public static function insert($content)
    {
        $guard = '/if\s*\(\s*!\s*defined\s*\(\s*[\'"]WHMCS[\'"]\s*\)\s*\)\s*(\{[^}]*\}|[^;\r\n]*;)[^\n]*\n?/i';
        if (preg_match($guard, $content, $m, PREG_OFFSET_CAPTURE)) {
            $at = $m[0][1] + strlen($m[0][0]);
            $prefix = substr($content, 0, $at);
            if (substr($prefix, -1) !== "\n") {
                $prefix .= "\n";
            }
            return $prefix . "\n" . self::snippet() . substr($content, $at);
        }
        if (preg_match('/<\?php[^\n]*\n?/', $content, $m, PREG_OFFSET_CAPTURE)) {
            $at = $m[0][1] + strlen($m[0][0]);
            $prefix = substr($content, 0, $at);
            if (substr($prefix, -1) !== "\n") {
                $prefix .= "\n";
            }
            return $prefix . "\n" . self::snippet() . substr($content, $at);
        }
        return null;
    }

    /**
     * Remove the snippet again. Returns true or an error message.
     */
    public static function unpatch($path = null)
    {
        $path = $path ?: self::path();
        if (!is_file($path)) {
            return 'The PDF template was not found at ' . $path . '.';
        }
        $content = (string) file_get_contents($path);
        $clean = self::remove($content);
        if ($clean === $content) {
            return true;
        }
        if (!is_writable($path) || @file_put_contents($path, $clean) === false) {
            return 'Could not write ' . $path . '.';
        }
        return true;
    }

    public static function remove($content)
    {
        $pattern = '/\n?' . preg_quote(self::MARKER, '/') . '[^\n]*\nif \(function_exists\(\'textrahost_gst_tax_labels\'\)\)[^\n]*\n/';
        return preg_replace($pattern, '', $content);
    }
}
