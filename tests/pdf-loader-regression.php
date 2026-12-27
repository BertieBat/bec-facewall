<?php
/**
 * Isolated process per scenario: TCPDF classes cannot be unloaded in PHP.
 * No live WordPress or CiviCRM, and no WPCode dependency.
 */
error_reporting(E_ALL);
define('ABSPATH', dirname(__DIR__) . '/');
$mode = $argv[1] ?? '';
$modes = ['preloaded', 'bootstrap', 'vendor', 'fallback', 'legacy-constant', 'missing', 'no-civi', 'exception', 'standard-no-bootstrap', 'autoload-exception', 'vendor-after-exception'];
if (!in_array($mode, $modes, true)) {
    throw new RuntimeException('Unknown loader fixture');
}
$root = sys_get_temp_dir() . '/facewall-tcpdf-' . getmypid() . '-' . bin2hex(random_bytes(4));
define('WP_PLUGIN_DIR', $root);
$GLOBALS['loader_mode'] = $mode;
$GLOBALS['loader_boots'] = 0;
$GLOBALS['loader_paths'] = 0;
$GLOBALS['loader_root'] = $root;

if (!in_array($mode, ['no-civi', 'legacy-constant'], true)) {
    function civicrm_initialize() {
        ++$GLOBALS['loader_boots'];
        if (in_array($GLOBALS['loader_mode'], ['exception', 'standard-no-bootstrap', 'vendor-after-exception'], true)) {
            throw new RuntimeException('Simulated CiviCRM failure');
        }
        if ($GLOBALS['loader_mode'] === 'bootstrap') {
            spl_autoload_register(static function ($class) {
                if ($class === 'TCPDF') {
                    require $GLOBALS['loader_root'] . '/autoload-tcpdf.php';
                }
            });
        }
    }
}

if ($mode === 'preloaded') {
    class TCPDF {}
}
if ($mode === 'legacy-constant') {
    define('CIVICRM_VERSION', 'test');
}
if (in_array($mode, ['vendor', 'fallback', 'vendor-after-exception'], true)) {
    class Civi {
        public static function paths() { return new self(); }
        public function getPath($alias) {
            ++$GLOBALS['loader_paths'];
            if ($alias !== '[civicrm.vendor]/tecnickcom/tcpdf/tcpdf.php') {
                throw new LogicException('Wrong configured vendor alias');
            }
            if ($GLOBALS['loader_mode'] === 'fallback') {
                throw new RuntimeException('Vendor alias not available');
            }
            return $GLOBALS['loader_root'] . '/custom/vendor/tcpdf.php';
        }
    }
}

if ($mode === 'autoload-exception') {
    spl_autoload_register(static function ($class) {
        if ($class === 'TCPDF') {
            throw new RuntimeException('Simulated broken autoloader');
        }
    });
}

$fixture = null;
switch ($mode) {
    case 'bootstrap': $fixture = $root . '/autoload-tcpdf.php'; break;
    case 'vendor-after-exception':
    case 'vendor': $fixture = $root . '/custom/vendor/tcpdf.php'; break;
    case 'legacy-constant':
    case 'standard-no-bootstrap':
    case 'autoload-exception':
    case 'fallback': $fixture = $root . '/civicrm/civicrm/vendor/tecnickcom/tcpdf/tcpdf.php'; break;
}
if ($fixture !== null) {
    mkdir(dirname($fixture), 0700, true);
    file_put_contents($fixture, '<?php class TCPDF {}');
}
require dirname(__DIR__) . '/includes/pdf.php';

try {
    $expected = in_array($mode, ['preloaded', 'bootstrap', 'vendor', 'fallback', 'legacy-constant', 'standard-no-bootstrap', 'autoload-exception', 'vendor-after-exception'], true);
    if (facewall_load_tcpdf() !== $expected || class_exists('TCPDF', false) !== $expected) {
        throw new RuntimeException('Unexpected loader result: ' . $mode);
    }
    $boots = in_array($mode, ['preloaded', 'no-civi', 'legacy-constant', 'fallback', 'standard-no-bootstrap', 'autoload-exception'], true) ? 0 : 1;
    if ($GLOBALS['loader_boots'] !== $boots) {
        throw new RuntimeException('Unexpected CiviCRM bootstrap count: ' . $mode);
    }
    $paths = in_array($mode, ['vendor', 'vendor-after-exception'], true) ? 1 : 0;
    if ($GLOBALS['loader_paths'] !== $paths) {
        throw new RuntimeException('Unexpected configured path lookup count: ' . $mode);
    }
    if ($expected && (!facewall_load_tcpdf() || $GLOBALS['loader_boots'] !== $boots)) {
        throw new RuntimeException('Already loaded library should not bootstrap again');
    }
    echo 'TCPDF loader regression passed: ' . $mode . PHP_EOL;
} finally {
    if ($fixture !== null) {
        unlink($fixture);
        $dir = dirname($fixture);
        while ($dir !== dirname($root)) {
            rmdir($dir);
            $dir = dirname($dir);
        }
    }
}
