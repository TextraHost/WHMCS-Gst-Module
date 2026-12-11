<?php
/**
 * TextraHost GST - authorised signatory image for invoices.
 */

namespace TextraHost\Gst;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

class Signature
{
    const MAX_BYTES = 1048576; // 1 MB
    const MAX_DIMENSION = 2000;

    public static function dir()
    {
        return Settings::moduleDir() . DIRECTORY_SEPARATOR . 'uploads';
    }

    public static function file()
    {
        $file = basename((string) Settings::meta('signature_file', ''));
        if ($file === '' || !preg_match('/^signature-[a-f0-9]{8}\.(png|jpg)$/', $file)) {
            return '';
        }
        return is_file(self::dir() . DIRECTORY_SEPARATOR . $file) ? $file : '';
    }

    public static function path()
    {
        $file = self::file();
        return $file === '' ? '' : self::dir() . DIRECTORY_SEPARATOR . $file;
    }

    public static function url()
    {
        $file = self::file();
        return $file === '' ? '' : Settings::moduleUrl() . 'uploads/' . $file;
    }

    /**
     * Validate and store an uploaded image ($_FILES entry).
     *
     * @return string|true error message or true
     */
    public static function upload(array $upload)
    {
        if (!isset($upload['error']) || $upload['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])) {
            return 'No file was uploaded, or the upload failed.';
        }
        if ($upload['size'] > self::MAX_BYTES) {
            return 'The image must be smaller than 1 MB.';
        }
        $info = @getimagesize($upload['tmp_name']);
        if ($info === false || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            return 'Only PNG or JPEG images are allowed.';
        }
        if ($info[0] > self::MAX_DIMENSION || $info[1] > self::MAX_DIMENSION) {
            return 'The image must be at most ' . self::MAX_DIMENSION . ' x ' . self::MAX_DIMENSION . ' pixels.';
        }
        if (!is_dir(self::dir()) || !is_writable(self::dir())) {
            return 'The folder modules/addons/' . Settings::MODULE . '/uploads is not writable.';
        }

        $ext = $info[2] === IMAGETYPE_PNG ? 'png' : 'jpg';
        // A random name prevents stale cached copies after replacing the image.
        $name = 'signature-' . bin2hex(random_bytes(4)) . '.' . $ext;
        $target = self::dir() . DIRECTORY_SEPARATOR . $name;
        if (!move_uploaded_file($upload['tmp_name'], $target)) {
            return 'Could not save the uploaded image.';
        }
        @chmod($target, 0644);

        self::delete();
        Settings::setMeta('signature_file', $name);
        return true;
    }

    /**
     * Copy an image from disk (used when importing from the legacy module).
     */
    public static function importFrom($source)
    {
        if (!is_file($source) || !is_writable(self::dir())) {
            return false;
        }
        $info = @getimagesize($source);
        if ($info === false || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            return false;
        }
        $name = 'signature-' . bin2hex(random_bytes(4)) . '.' . ($info[2] === IMAGETYPE_PNG ? 'png' : 'jpg');
        if (!@copy($source, self::dir() . DIRECTORY_SEPARATOR . $name)) {
            return false;
        }
        self::delete();
        Settings::setMeta('signature_file', $name);
        return true;
    }

    public static function delete()
    {
        $path = self::path();
        if ($path !== '') {
            @unlink($path);
        }
        Settings::setMeta('signature_file', '');
    }
}
