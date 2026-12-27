<?php
defined('ABSPATH') || exit;

/**
 * Load the installed TCPDF library on demand. A failure in CiviCRM's
 * web-request bootstrap or autoloader must not prevent a verified local
 * copy being tried. Never load a path supplied in a download request.
 */
function facewall_load_tcpdf() {
    if (class_exists('TCPDF', false)) {
        return true;
    }

    $attempts = [];
    $record_failure = static function ($stage, Throwable $error) use (&$attempts) {
        // Log stage and exception type only, not potentially private error
        // messages, query text, request parameters or absolute paths.
        $attempts[] = $stage . ':' . get_class($error);
    };

    try {
        if (class_exists('TCPDF')) {
            return true;
        }
        $attempts[] = 'autoload:not-loaded';
    } catch (Throwable $error) {
        $record_failure('autoload', $error);
    }

    if (!function_exists('civicrm_initialize') && !defined('CIVICRM_VERSION')) {
        $attempts[] = 'civicrm:not-active';
    } else {
        // Try the standard CiviCRM vendor file before bootstrapping CiviCRM:
        // poster rendering itself uses WordPress's existing DB connection.
        // In particular, admin-post may not be a valid CiviCRM web route.
        if (defined('WP_PLUGIN_DIR')) {
            $path = WP_PLUGIN_DIR . '/civicrm/civicrm/vendor/tecnickcom/tcpdf/tcpdf.php';
            try {
                if (is_file($path) && is_readable($path)) {
                    require_once $path;
                    if (class_exists('TCPDF', false)) {
                        return true;
                    }
                    $attempts[] = 'standard:class-not-defined';
                } else {
                    $attempts[] = 'standard:missing-or-unreadable';
                }
            } catch (Throwable $error) {
                $record_failure('standard', $error);
            }
        } else {
            $attempts[] = 'standard:plugin-directory-undefined';
        }

        // Non-standard installs may make TCPDF available only after booting
        // CiviCRM or via its configured vendor path.
        if (function_exists('civicrm_initialize')) {
            try {
                civicrm_initialize();
                if (class_exists('TCPDF')) {
                    return true;
                }
                $attempts[] = 'bootstrap:not-loaded';
            } catch (Throwable $error) {
                $record_failure('bootstrap', $error);
            }
        }

        try {
            if (class_exists('TCPDF', false)) {
                return true;
            }
            if (class_exists('Civi')) {
                $path = Civi::paths()->getPath('[civicrm.vendor]/tecnickcom/tcpdf/tcpdf.php');
                if (is_string($path) && is_file($path) && is_readable($path)) {
                    require_once $path;
                    if (class_exists('TCPDF', false)) {
                        return true;
                    }
                    $attempts[] = 'vendor:class-not-defined';
                } else {
                    $attempts[] = 'vendor:missing-or-unreadable';
                }
            } else {
                $attempts[] = 'vendor:path-service-unavailable';
            }
        } catch (Throwable $error) {
            $record_failure('vendor', $error);
        }
    }

    error_log('FaceWall TCPDF loader [1.1.21; PHP ' . PHP_VERSION . '; ' . PHP_SAPI . ']: '
        . implode(', ', $attempts));
    return false;
}
