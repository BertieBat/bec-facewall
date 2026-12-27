<?php
defined('ABSPATH') || exit;

/**
 * Load CiviCRM's installed TCPDF without relying on WPCode or on an earlier
 * page request. Run only when a PDF is explicitly requested.
 */
function facewall_load_tcpdf() {
    try {
        if (class_exists('TCPDF')) {
            return true;
        }

        // The admin-post endpoint does not necessarily bootstrap CiviCRM.
        // The version constant is not proof that its autoloader is ready.
        if (function_exists('civicrm_initialize')) {
            civicrm_initialize();
            if (class_exists('TCPDF')) {
                return true;
            }
        } elseif (!defined('CIVICRM_VERSION')) {
            return false;
        }

        // Prefer CiviCRM's configured vendor directory, including installs
        // whose Composer dependencies live outside the default WP path.
        if (class_exists('Civi')) {
            try {
                $path = Civi::paths()->getPath('[civicrm.vendor]/tecnickcom/tcpdf/tcpdf.php');
                if (is_string($path) && is_file($path) && is_readable($path)) {
                    require_once $path;
                    if (class_exists('TCPDF')) {
                        return true;
                    }
                }
            } catch (Throwable $error) {
                // Older/misconfigured path services may lack the vendor alias.
                // Fall back to the standard installed WordPress dependency.
                if (class_exists('TCPDF')) {
                    return true;
                }
            }
        }

        if (defined('WP_PLUGIN_DIR')) {
            $path = WP_PLUGIN_DIR . '/civicrm/civicrm/vendor/tecnickcom/tcpdf/tcpdf.php';
            if (is_file($path) && is_readable($path)) {
                require_once $path;
            }
        }

        return class_exists('TCPDF');
    } catch (Throwable $error) {
        // Missing/broken dependencies must produce the existing controlled
        // PDF-unavailable message rather than a fatal error or partial PDF.
        return false;
    }
}
