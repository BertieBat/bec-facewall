<?php
/**
 * Release A: deterministic AGM, under-30, poster-layout and view-boundary
 * checks with no live WordPress/CiviCRM database or PDF service.
 */
error_reporting(E_ALL);
define('ABSPATH', dirname(__DIR__) . '/');
define('PDF_UNIT', 'mm');
define('PDF_CREATOR', 'FaceWall test');
define('PDF_MARGIN_LEFT', 15.0);
define('PDF_MARGIN_RIGHT', 15.0);
define('PDF_MARGIN_BOTTOM', 15.0);
$GLOBALS['test_local_day'] = '2026-11-24';
function wp_date($format) {
    if ($format !== 'Y-m-d') { throw new RuntimeException('Unexpected wp_date format'); }
    return $GLOBALS['test_local_day'];
}
$GLOBALS['test_admin'] = true;
$GLOBALS['test_member'] = false;
function current_user_can($cap) { return $GLOBALS['test_admin'] && $cap === 'manage_options'; }
function get_current_user_id() { return 42; }
function civicrm_initialize() {}
class CRM_Core_BAO_UFMatch {
    public static function getContactId($id) { return $id === 42 ? 123 : 0; }
}
function wp_die($message) { throw new RuntimeException($message); }

function release_a_assert($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
}

/** Minimal TCPDF seam: captures real create_poster() positioning and SQL. */
class TCPDF {
    public static $instance;
    public $images = [];
    public $output_called = false;
    public $constructor_args;
    public $crop_marks = [];
    public $output_args;
    public function __construct(...$args) {
        self::$instance = $this;
        $this->constructor_args = $args;
    }
    public function __call($name, $args) {
        switch (strtolower($name)) {
            case 'gety': return 80.0;
            case 'getx': return 15.0;
            case 'getstringwidth': return 35.0;
            case 'image':
                $this->images[] = ['x' => $args[1], 'y' => $args[2],
                    'width' => $args[3], 'height' => $args[4]];
                return null;
            case 'cropmark':
                $this->crop_marks[] = [$args[0], $args[1], $args[4]];
                return null;
            case 'output':
                $this->output_args = $args;
                $this->output_called = true;
                return null;
            default: return null;
        }
    }
}
class FacewallReleaseADatabase {
    public $rows = [];
    public $last_query = '';
    public function prepare($sql, ...$args) {
        foreach ($args as $value) {
            $p = strpos($sql, '%d');
            if ($p === false) { throw new RuntimeException('Unexpected SQL parameter'); }
            $sql = substr_replace($sql, (string) (int) $value, $p, 2);
        }
        return $sql;
    }
    public function get_var($sql) {
        release_a_assert(strpos($sql, 'c.id = 123') !== false, 'Wrong contact for member access');
        return $GLOBALS['test_member'] ? '1' : null;
    }
    public function get_results($sql) {
        $this->last_query = $sql;
        return $this->rows;
    }
    public function query($sql) {
        throw new RuntimeException('Release A tests must not change CiviCRM data');
    }
}
global $wpdb;
$wpdb = new FacewallReleaseADatabase();
require dirname(__DIR__) . '/includes/calendar.php';
require dirname(__DIR__) . '/includes/poster-layout.php';
require dirname(__DIR__) . '/officer_grid_year.php';
require dirname(__DIR__) . '/poster.php';

foreach ([
    '2024' => '2024-10-05',
    '2025' => '2025-10-04',
    '2026' => '2026-10-03',
    '2027' => '2027-10-02',
] as $year => $expected) {
    release_a_assert(facewall_first_october_saturday((int) $year) === $expected,
        'First Saturday of October incorrect for ' . $year);
}

foreach ([
    '2026-01-01' => ['2025-10-04', 2026],
    '2026-10-02' => ['2025-10-04', 2026],
    '2026-10-03' => ['2026-10-03', 2027],
    '2026-10-04' => ['2026-10-03', 2027],
    '2026-11-24' => ['2026-10-03', 2027],
    '2026-12-31' => ['2026-10-03', 2027],
    '2027-01-01' => ['2026-10-03', 2027],
    '2027-10-01' => ['2026-10-03', 2027],
    '2027-10-02' => ['2027-10-02', 2028],
] as $today => [$agm, $committee_year]) {
    release_a_assert(facewall_most_recent_agm($today) === $agm,
        'Incorrect last AGM for ' . $today);
    release_a_assert(facewall_current_committee_year($today) === $committee_year,
        'Incorrect committee club year for ' . $today);
}
try {
    facewall_calendar_today('2026-02-30');
    throw new RuntimeException('Accepted a non-existent date');
} catch (InvalidArgumentException $expected) {
    // Correctly rejected.
}

// Real display functions must use the shared calendar instead of
// a previous-year assumption or raw calendar-year comparisons.
$GLOBALS['test_local_day'] = '2026-10-02';
$wpdb->rows = [];
display_facewall_under_30('Under 30', '< 4', '< 9');
release_a_assert(strpos($wpdb->last_query, "c.birth_date > DATE_SUB('2025-10-04', INTERVAL 30 YEAR)") !== false,
    'Under-30 view used the wrong AGM/date boundary before handover');

$GLOBALS['test_local_day'] = '2026-10-03';
display_facewall_under_30('Under 30', '< 4', '< 9');
release_a_assert(strpos($wpdb->last_query, "c.birth_date > DATE_SUB('2026-10-03', INTERVAL 30 YEAR)") !== false,
    'Under-30 view must exclude someone turning exactly 30 on AGM day');
display_officer_grid_year('current');
release_a_assert(preg_match('/`?club_year`?\\s*=\\s*2027/', $wpdb->last_query) === 1,
    'Current officer grid did not switch to 2027 on AGM day');
display_officer_grid_year('all');
release_a_assert(preg_match('/`?club_year`?\\s*<=\\s*2027/', $wpdb->last_query) === 1,
    'Historical officer grid used a different year boundary');
display_officer_list(0, 0, 0);
release_a_assert(strpos($wpdb->last_query, 'club_year') !== false &&
    strpos($wpdb->last_query, '<= 2027') !== false,
    'Officer list must include the new committee after AGM day');

// Preserve existing membership-type boundaries explicitly. These are BEC
// policy choices, not part of Release A's behaviour corrections.
$wpdb->rows = [];
display_facewall_normal_new('Current', '< 4', '<8');
release_a_assert(strpos($wpdb->last_query, 'mtype.id <8') !== false,
    'Current shortcode must retain its existing type<8 boundary');
display_facewall_normal('Admin', '< 4', '<9');
release_a_assert(strpos($wpdb->last_query, 'mtype.id <9') !== false,
    'Legacy admin grid must retain the existing type<9 boundary');
release_a_assert(strpos($wpdb->last_query, 'cust.facewall_public_84 = 1') !== false,
    'Public photo membership queries require opt-in consent');

// Pure grid maths, including 1-column and 1-row cases.
foreach ([1, 2, 7, 10, 11, 25, 50, 140, 300] as $members) {
    $usable_h = 445.0;
    $layout = facewall_poster_grid_layout($members, 841.0, $usable_h, 15.0, 15.0);
    release_a_assert($layout['rows'] === min(10, $members) &&
        $layout['columns'] === (int) ceil($members / $layout['rows']),
        'Poster row/column counts incorrect for ' . $members . ' members');
    foreach (['image_width','image_height','spacer_x','spacer_y','start_x'] as $key) {
        release_a_assert(is_finite($layout[$key]), 'Poster dimension is not finite: ' . $key);
    }
    release_a_assert($layout['image_width'] > 0 && $layout['image_height'] > 0 &&
        $layout['spacer_x'] >= 0 && $layout['spacer_y'] >= 0,
        'Poster dimensions negative/zero for ' . $members . ' members');
    release_a_assert($layout['image_height'] * $layout['rows'] +
        ($layout['rows'] - 1) * 5 + $layout['rows'] * 3 <= $usable_h + 0.001,
        'Poster images extend below printable area for ' . $members . ' members');
    if ($layout['columns'] === 1) {
        release_a_assert($layout['spacer_x'] === 0.0 && $layout['image_width'] <= 60,
            'Single-column poster was not bounded and centred');
    }
}
try {
    facewall_poster_grid_layout(0, 841, 440, 15, 15);
    throw new RuntimeException('Empty poster layout was allowed');
} catch (InvalidArgumentException $expected) {
    // Correctly rejected.
}

// Use the actual PDF entry point with fake TCPDF, rather than testing only the
// mathematical helper. Real PDF photos remain a staging/production check.
$expected_formats = [
    'A0' => [841, 1189, 841, 1189],
    'RA0' => [860, 1220, 841, 1189],
    'SRA0' => [900, 1280, 841, 1189],
    'A1' => [594, 841, 594, 841],
    'RA1' => [610, 860, 594, 841],
    'SRA1' => [640, 900, 594, 841],
];
release_a_assert(array_keys(facewall_poster_formats()) === array_keys($expected_formats),
    'Poster format catalog has unexpected sizes');
foreach ([null, [], 'A2', 'A0!', ''] as $invalid) {
    release_a_assert(!facewall_poster_format_is_supported($invalid), 'Invalid format was accepted');
    try {
        create_poster('', $invalid);
        throw new LogicException('Invalid poster generation was allowed');
    } catch (RuntimeException $error) {
        release_a_assert($error->getMessage() === 'Invalid FaceWall poster size.', 'Unexpected error');
    }
}
foreach ([1, 7, 10, 11, 160, 182, 300] as $members) {
    $rows = [];
    for ($i = 1; $i <= $members; $i++) {
        $rows[] = (object) [
            'first_name' => 'Test', 'last_name' => 'Member ' . $i,
            'image_URL' => '', 'historical_image_URL' => '', 'post' => '',
        ];
    }
    $wpdb->rows = $rows;
    foreach ($expected_formats as $size => [$short, $long, $trim_short, $trim_long]) {
        create_poster('', $size);
        $pdf = TCPDF::$instance;
        $bleed_x = ($long - $trim_long) / 2;
        $bleed_y = ($short - $trim_short) / 2;
        release_a_assert(array_slice($pdf->constructor_args, 0, 3) === ['L', 'mm', [$short, $long]],
            'Incorrect landscape paper dimensions for ' . $size);
        $expected_marks = $bleed_x > 0 ? [
            [$bleed_x, $bleed_y, 'TL'],
            [$long - $bleed_x, $bleed_y, 'TR'],
            [$bleed_x, $short - $bleed_y, 'BL'],
            [$long - $bleed_x, $short - $bleed_y, 'BR'],
        ] : [];
        release_a_assert($pdf->crop_marks == $expected_marks, 'Incorrect crop marks for ' . $size);
        release_a_assert($pdf->output_args === [date('Y') . '-BEC_Membership_Poster_' . $size . '.pdf', 'D'],
            'Poster must be downloaded, not persisted, with its format in the filename');
        release_a_assert(TCPDF::$instance->output_called &&
            count(TCPDF::$instance->images) === $members,
            'PDF poster did not render exactly one photo per member: ' . $size);
        release_a_assert(strpos($wpdb->last_query, 'club_year = 2027') !== false &&
            strpos($wpdb->last_query, 'mtype.id <9') !== false &&
            strpos($wpdb->last_query, 'cust.facewall_public_84 = 1') !== false,
            'Poster changed committee-year, membership-type, or privacy filter');
        foreach (TCPDF::$instance->images as $image) {
            release_a_assert(is_finite($image['width']) && is_finite($image['height']) &&
                $image['width'] > 0 && $image['height'] > 0,
                'PDF image dimensions invalid');
            release_a_assert($image['x'] >= $bleed_x + PDF_MARGIN_LEFT - 0.001 &&
                $image['x'] + $image['width'] <= $long - $bleed_x - PDF_MARGIN_RIGHT + 0.001 &&
                $image['y'] >= 80.0 &&
                $image['y'] + $image['height'] <= $short - $bleed_y - PDF_MARGIN_BOTTOM - 5 + 0.001,
                'Member image outside printable trim area for ' . $size);
        }
    }
}

// The nonce-protected frontend handler calls this same renderer. Exercise
// it without administrator privileges using the mapped current member.
$GLOBALS['test_admin'] = false;
$GLOBALS['test_member'] = true;
foreach (array_keys($expected_formats) as $size) {
    facewall_generate_poster_pdf('', $size);
    release_a_assert(TCPDF::$instance->output_called &&
        count(TCPDF::$instance->images) === count($wpdb->rows),
        'Member PDF rendering failed for ' . $size);
}
$GLOBALS['test_member'] = false;
try {
    facewall_generate_poster_pdf('', 'A0');
    throw new LogicException('Non-member PDF rendering was allowed');
} catch (RuntimeException $error) {
    release_a_assert($error->getMessage() === 'You do not have permission to create FaceWall posters.',
        'Unexpected denied renderer response');
}
echo "FaceWall Release A calendar, eligibility boundary and PDF layout regressions passed.\n";
