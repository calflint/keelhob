<?php
/**
 * Test bootstrap: just enough WordPress to load and exercise Keelhob's pure
 * logic outside a WordPress install.
 *
 * This is deliberately NOT a WordPress test harness. It covers the decision
 * logic — policy, capability gating, budget caps, retry/backoff, scheduling,
 * key normalization — which is where the bugs that matter live and which needs
 * no database. Anything that genuinely talks to WordPress or WooCommerce is
 * covered by tests/live-smoke.mjs against a real site instead.
 */

define('ABSPATH', __DIR__ . '/fake-wp/');
define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
define('KEELHOB_VERSION', '1.4.0-test');
define('KEELHOB_FILE', dirname(__DIR__) . '/keelhob.php');
define('KEELHOB_DIR', dirname(__DIR__) . '/');
define('KEELHOB_URL', 'http://example.test/wp-content/plugins/keelhob/');
define('KEELHOB_BASENAME', 'keelhob/keelhob.php');
define('KEELHOB_REST_NAMESPACE', 'keelhob/v1');
define('KEELHOB_SANDBOX_DIR', WP_CONTENT_DIR . '/keelhob-sandbox');
define('KEELHOB_MAX_EXECUTION_TIME', 120);

// Fixed test salts. Keelhob_Secrets derives its encryption key from
// these, so they must be defined before any settings are read.
define('AUTH_KEY', 'kh-test-auth-key-0000000000000001');
define('SECURE_AUTH_KEY', 'kh-test-secure-auth-key-000000002');
define('AUTH_SALT', 'kh-test-auth-salt-000000000000003');

// ---- in-memory option store ------------------------------------------------

$GLOBALS['kh_test_options']  = [];
$GLOBALS['kh_test_autoload']   = [];
$GLOBALS['kh_test_users']      = [];
$GLOBALS['kh_test_transients'] = [];

function kh_test_reset_options(array $options = []): void
{
    $GLOBALS['kh_test_options'] = $options;
}

function get_option(string $name, $default = false)
{
    return array_key_exists($name, $GLOBALS['kh_test_options']) ? $GLOBALS['kh_test_options'][$name] : $default;
}

function update_option(string $name, $value, $autoload = null): bool
{
    $GLOBALS['kh_test_autoload'][$name] = $autoload;
    $GLOBALS['kh_test_options'][$name] = $value;
    return true;
}

function delete_option(string $name): bool
{
    unset($GLOBALS['kh_test_options'][$name]);
    return true;
}

// ---- in-memory user-meta store ---------------------------------------------
//
// Added for tests/unit/test-abilities-notice.php. The abilities banner stores
// its dismissal PER USER rather than per site, precisely so one administrator
// cannot hide a safety warning from a colleague - and a suite that could only
// model site options would have had no way to assert that.
//
// Keyed [user_id][meta_key], single values only. Keelhob stores one string
// per user here and nothing else.

$GLOBALS['kh_test_user_meta'] = [];

function get_user_meta(int $user_id, string $key = '', bool $single = false)
{
    $value = $GLOBALS['kh_test_user_meta'][$user_id][$key] ?? '';
    return $single ? $value : ($value === '' ? [] : [$value]);
}

function update_user_meta(int $user_id, string $key, $value): bool
{
    $GLOBALS['kh_test_user_meta'][$user_id][$key] = $value;
    return true;
}

function delete_user_meta(int $user_id, string $key, $value = ''): bool
{
    unset($GLOBALS['kh_test_user_meta'][$user_id][$key]);
    return true;
}

/**
 * The whole-site clear.
 *
 * Only the $delete_all shape Keelhob uses - object type 'user', id 0, and
 * $delete_all true. Anything narrower is not modelled, because nothing in the
 * plugin asks for it and a stub that pretends to support what it has not
 * implemented is how a test passes against behaviour that does not exist.
 */
function delete_metadata(string $meta_type, int $object_id, string $meta_key, $meta_value = '', bool $delete_all = false): bool
{
    if ($meta_type !== 'user' || !$delete_all) {
        return false;
    }
    foreach ($GLOBALS['kh_test_user_meta'] as $uid => $_) {
        unset($GLOBALS['kh_test_user_meta'][$uid][$meta_key]);
    }
    return true;
}

// No get_current_user_id() here: this file already defines one further down,
// and tests drive it to switch between "an administrator" and "nobody signed
// in". A second definition shadowed it and quietly broke three unrelated tests.

// ---- WordPress helpers used by the code under test -------------------------

/**
 * Real (if minimal) filter dispatch.
 *
 * Filters are part of the plugin's public extension contract — 'keelhob_
 * model_prices', 'keelhob_operating_protocol' and friends are documented for
 * site owners to override. A pass-through stub would let those break silently,
 * so the suite runs callbacks for real, in priority order.
 *
 * @var array<string, array<int, array<int, callable>>> $GLOBALS['kh_test_filters']
 */
$GLOBALS['kh_test_filters'] = [];

function apply_filters(string $hook, $value, ...$args)
{
    if (empty($GLOBALS['kh_test_filters'][$hook])) {
        return $value;
    }
    $by_priority = $GLOBALS['kh_test_filters'][$hook];
    ksort($by_priority);
    foreach ($by_priority as $callbacks) {
        foreach ($callbacks as $cb) {
            $value = $cb($value, ...$args);
        }
    }
    return $value;
}

function add_filter(string $hook, $cb, int $priority = 10, int $args = 1): bool
{
    $GLOBALS['kh_test_filters'][$hook][$priority][] = $cb;
    return true;
}

/** Drop registered filters so one test cannot leak into the next. */
function kh_test_reset_filters(): void
{
    $GLOBALS['kh_test_filters'] = [];
}

function add_action(string $hook, $cb, int $priority = 10, int $args = 1): bool
{
    return true;
}

function remove_action(string $hook, $cb, int $priority = 10): bool
{
    return true;
}

function do_action(string $hook, ...$args): void
{
}

function sanitize_key(string $key): string
{
    return preg_replace('/[^a-z0-9_\-]/', '', strtolower($key));
}

function sanitize_text_field($str): string
{
    return trim(strip_tags((string) $str));
}

function sanitize_email($email): string
{
    $email = trim((string) $email);
    return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
}

function sanitize_title(string $s): string
{
    return trim(preg_replace('/-+/', '-', preg_replace('/[^a-z0-9]+/', '-', strtolower($s))), '-');
}

function wp_json_encode($data, int $flags = 0)
{
    return json_encode($data, $flags);
}

/*
 * A SITE THAT IS NOT IN LONDON.
 *
 * This stub used to return plain UTC whatever was asked of it, which made an
 * entire class of bug unreachable from the unit suite: WordPress stores local
 * wall-clock strings and pins PHP's timezone to UTC, so any code that reads one
 * back with a bare strtotime() is off by the site's offset. That shipped, and
 * turned an HOURLY digest into a four-to-five-hourly one on a UTC+4 site.
 *
 * $GLOBALS['kh_test_gmt_offset'] (hours) lets a test put the site somewhere
 * real. It defaults to 0, so every existing test behaves exactly as before.
 */
function kh_test_offset(): int
{
    return (int) ($GLOBALS['kh_test_gmt_offset'] ?? 0) * 3600;
}

function current_time(string $type = 'mysql', $gmt = 0)
{
    if ($type === 'timestamp' || $type === 'U') {
        return $gmt ? time() : time() + kh_test_offset();
    }
    if ($type === 'G') {
        return (int) gmdate('G', time() + ($gmt ? 0 : kh_test_offset()));
    }
    return gmdate('Y-m-d H:i:s', time() + ($gmt ? 0 : kh_test_offset()));
}

/** WordPress's local-to-GMT conversion: subtract the offset the string carries. */
function get_gmt_from_date(string $date, string $format = 'Y-m-d H:i:s')
{
    return gmdate($format, (int) strtotime($date) - kh_test_offset());
}

function get_bloginfo(string $show = 'name'): string
{
    return 'Test Site';
}

function get_locale(): string
{
    return $GLOBALS['kh_test_locale'] ?? 'en_US';
}

function is_multisite(): bool
{
    return !empty($GLOBALS['kh_test_multisite']);
}

function home_url(string $path = ''): string
{
    return ($GLOBALS['kh_test_home_url'] ?? 'https://example.test') . $path;
}

function number_format_i18n($number, $decimals = 0): string
{
    return number_format((float) $number, (int) $decimals);
}

function wp_strip_all_tags($text): string
{
    return strip_tags((string) $text);
}

// ---- Escaping / i18n, so admin markup can be rendered and asserted ----------
// Deliberately real (if simplified) rather than pass-through: a test that
// renders admin HTML should fail if output stops being escaped.

function esc_html($t) { return htmlspecialchars((string) $t, ENT_QUOTES, 'UTF-8'); }
function esc_attr($t) { return htmlspecialchars((string) $t, ENT_QUOTES, 'UTF-8'); }
function esc_url($u) { return htmlspecialchars((string) $u, ENT_QUOTES, 'UTF-8'); }
function esc_url_raw($u) { return (string) $u; }

/** Captures what Keelhob_Brand::styles() attaches, so a test can read it. */
function wp_add_inline_style(string $handle, string $css): bool
{
    $GLOBALS['kh_test_inline_styles'][$handle] = ($GLOBALS['kh_test_inline_styles'][$handle] ?? '') . $css;
    return true;
}
function __($t, $d = null) { return (string) $t; }
function esc_html__($t, $d = null) { return esc_html($t); }
function esc_attr__($t, $d = null) { return esc_attr($t); }
function esc_html_e($t, $d = null) { echo esc_html($t); }
function esc_attr_e($t, $d = null) { echo esc_attr($t); }
function _e($t, $d = null) { echo (string) $t; }
function untrailingslashit($s) { return rtrim((string) $s, '/\\'); }
function esc_js($t) { return str_replace(["'", '"', "\n"], ["\\'", '&quot;', ''], (string) $t); }
function esc_textarea($t) { return htmlspecialchars((string) $t, ENT_QUOTES, 'UTF-8'); }

function selected($a, $b = true, $echo = true)
{
    $out = ((string) $a === (string) $b) ? " selected='selected'" : '';
    if ($echo) {
        echo $out;
    }
    return $out;
}

function checked($a, $b = true, $echo = true)
{
    $out = ((string) $a === (string) $b) ? " checked='checked'" : '';
    if ($echo) {
        echo $out;
    }
    return $out;
}

function disabled($a, $b = true, $echo = true)
{
    $out = ((string) $a === (string) $b) ? " disabled='disabled'" : '';
    if ($echo) {
        echo $out;
    }
    return $out;
}

function wp_kses_post($content) { return (string) $content; }

function is_wp_error($thing): bool
{
    return $thing instanceof WP_Error;
}

class WP_Error
{
    private string $code;
    private string $message;
    /** @var mixed */
    private $data;

    /**
     * Real WP_Error takes ($code, $message, $data) and exposes all three. This
     * stub used to keep only the message, so a test asserting WHICH error came
     * back fatalled on an undefined method — and a test that can only say "an
     * error happened" cannot tell `invalid_redirect_uri` from
     * `unsupported_response_type`, which on an auth endpoint is the difference
     * that matters.
     *
     * @param mixed $data
     */
    public function __construct(string $code = '', string $message = '', $data = null)
    {
        $this->code    = $code;
        $this->message = $message;
        $this->data    = $data;
    }

    public function get_error_code(): string
    {
        return $this->code;
    }

    public function get_error_message(): string
    {
        return $this->message;
    }

    /** @return mixed */
    public function get_error_data()
    {
        return $this->data;
    }
}

// A minimal $wpdb so classes that reference it at load time don't explode.
class KH_Test_WPDB
{
    public string $prefix = 'wp_';

    /** Real $wpdb has these; the adoption step uses them to probe for a table. */
    public string $last_error = '';

    /*
     * Real $wpdb names its core tables as properties, and code that rewrites
     * post meta or sweeps transients reads them. Leaving them off made every
     * such run emit "Undefined property" into the suite output, which is noise
     * that a genuine warning then hides behind.
     */
    public string $postmeta = 'wp_postmeta';
    public string $options  = 'wp_options';

    /** Real $wpdb sets this after every insert; callers read it straight back. */
    public int $insert_id = 0;

    public function suppress_errors($suppress = true)
    {
        return false;
    }

    public function get_charset_collate(): string
    {
        // What a modern WordPress install actually returns. Returning '' would
        // let a CREATE TABLE that forgot the charset still look correct here.
        return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
    }

    public function prepare(string $query, ...$args): string
    {
        return $query;
    }

    public function get_row($query, $output = null)
    {
        return null;
    }

    public function get_results($query, $output = null)
    {
        // Opt-in fixture. Default stays [] so no existing test changes
        // behaviour; a test that genuinely needs rows sets the global and
        // clears it again afterwards.
        if (isset($GLOBALS['kh_test_db_results']) && is_array($GLOBALS['kh_test_db_results'])) {
            return $GLOBALS['kh_test_db_results'];
        }
        return [];
    }

    public function get_var($query, $column = 0, $row = 0)
    {
        return null;
    }

    public function get_col($query, $column = 0)
    {
        return [];
    }

    public function esc_like($text)
    {
        return addcslashes((string) $text, '_%\\');
    }

    public function query($query)
    {
        return 0;
    }

    public function insert($table, $data)
    {
        return 0;
    }

    public function update($table, $data, $where)
    {
        return 0;
    }

    public function delete($table, $where)
    {
        return 0;
    }
}

$GLOBALS['wpdb'] = new KH_Test_WPDB();

if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

// ---- Schema installation: dbDelta() ----------------------------------------
// Every install_table() in the plugin does the WordPress-standard two-step:
//
//     require_once ABSPATH . 'wp-admin/includes/upgrade.php';
//     dbDelta("CREATE TABLE ...");
//
// Both halves have to be answered here or Keelhob::maybe_upgrade() — the
// real production upgrade entry point — cannot be called at all, which is why
// it went untested for so long. The require_once is the harder half: a missing
// file is a fatal error, not a warning, so defining dbDelta() alone is not
// enough. The stub file below is written into the fake ABSPATH at the exact
// path WordPress uses, and removed again at shutdown so a test run never
// leaves anything behind in the working tree.

/** @var array<int, string> Every CREATE TABLE dbDelta() was handed, in order. */
$GLOBALS['kh_test_dbdelta'] = [];

function kh_test_reset_dbdelta(): void
{
    $GLOBALS['kh_test_dbdelta'] = [];
}

if (!function_exists('dbDelta')) {
    /**
     * Record the schema instead of applying it.
     *
     * The real dbDelta() returns a map of "what I changed" keyed by table or
     * column; nothing in this plugin reads the return value, so an empty array
     * is a faithful "nothing needed changing". The recorded queries are the
     * useful part: a test can assert that maybe_upgrade() installed the table
     * it claims to, without a database.
     *
     * @return array<string, string>
     */
    function dbDelta($queries = '', $execute = true): array
    {
        foreach ((array) $queries as $query) {
            $GLOBALS['kh_test_dbdelta'][] = (string) $query;
        }
        return [];
    }
}

/**
 * Paths this bootstrap (or a test that runs maybe_upgrade()) materialises
 * inside the fake WordPress tree. Removed at shutdown, deepest first, so
 * `git status` is as clean after a test run as it was before one.
 */
$GLOBALS['kh_test_scratch_paths'] = [
    ABSPATH . 'wp-admin/includes/upgrade.php',
    ABSPATH . 'wp-admin/includes',
    ABSPATH . 'wp-admin',
    KEELHOB_SANDBOX_DIR . '/index.php',
    KEELHOB_SANDBOX_DIR . '/.htaccess',
    KEELHOB_SANDBOX_DIR,
];

if (!is_dir(ABSPATH . 'wp-admin/includes')) {
    @mkdir(ABSPATH . 'wp-admin/includes', 0777, true);
}
// Written unconditionally, so a stub left behind by a run that died before its
// shutdown handler cannot poison the next one.
@file_put_contents(
    ABSPATH . 'wp-admin/includes/upgrade.php',
    "<?php\n"
    . "// Test scratch file, rewritten by tests/bootstrap.php on every run and\n"
    . "// removed at shutdown. dbDelta() itself is defined in the bootstrap; this\n"
    . "// exists only so the plugin's require_once of this path resolves.\n"
);

register_shutdown_function(static function (): void {
    foreach ($GLOBALS['kh_test_scratch_paths'] as $path) {
        if (is_file($path)) {
            @unlink($path);
        } elseif (is_dir($path)) {
            // Fails harmlessly if a test left something else in there.
            @rmdir($path);
        }
    }
});

// ---- Admin-render helpers --------------------------------------------------
// Enough of the admin surface for the settings pages to render end to end.
// Rendering them is the only way to catch broken markup in the interleaved
// PHP/HTML templates — `php -l` only proves the file parses.

function admin_url($path = '') { return 'https://example.test/wp-admin/' . $path; }
function rest_url($path = '') { return 'https://example.test/wp-json/' . $path; }
// Needed by the security-baseline gatherer in site_readiness(). Without these
// the whole tool fatals on an undefined function the moment scope=site runs.
function site_url($path = '') { return 'https://example.test' . $path; }
function content_url($path = '') { return 'https://example.test/wp-content' . $path; }
function wp_upload_dir() { return ['baseurl' => 'https://example.test/wp-content/uploads']; }
function wp_is_file_mod_allowed($context = '') { return !empty($GLOBALS['kh_test_file_mods_allowed']); }
function wp_nonce_field($action = '') { echo '<input type="hidden" name="_wpnonce" value="test">'; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function wp_timezone_string() { return 'UTC'; }
function wp_next_scheduled($hook) { return time() + 3600; }
function wp_clear_scheduled_hook($hook) { $GLOBALS['kh_test_cleared_hooks'][] = $hook; return 1; }

/* ---- a fake request, for the snippet conditions engine ---------------------
 *
 * Conditional tags are the only way to ask "what page is this?", and they read
 * global query state that does not exist outside WordPress. So the whole of it
 * is one array, $GLOBALS['kh_test_request'], and kh_test_request() sets it.
 *
 * Everything defaults to false / empty, which is a 404-ish request nobody is
 * logged in to. A test then names only what it cares about, and a rule that
 * accidentally depends on something else fails loudly instead of passing
 * because the fixture happened to be true.
 */
function kh_test_request(array $state = []): void
{
    $GLOBALS['kh_test_request'] = $state + [
        'logged_in'  => false,
        'roles'      => [],
        'mobile'     => false,
        'singular'   => false,
        'front_page' => false,
        'home'       => false,
        'single'     => false,
        'page'       => false,
        'archive'    => false,
        'search'     => false,
        'is_404'     => false,
        'post_type'  => '',
        'object_id'  => 0,
        'uri'        => '/',
    ];
    $_SERVER['REQUEST_URI'] = $GLOBALS['kh_test_request']['uri'];
}

function kh_test_req(string $key)
{
    if (!isset($GLOBALS['kh_test_request'])) {
        kh_test_request();
    }
    return $GLOBALS['kh_test_request'][$key] ?? null;
}

function is_user_logged_in() { return (bool) kh_test_req('logged_in'); }
function wp_get_current_user() { return (object) ['roles' => (array) kh_test_req('roles')]; }
function wp_is_mobile() { return (bool) kh_test_req('mobile'); }
function is_singular($t = '') { return (bool) kh_test_req('singular'); }
function is_front_page() { return (bool) kh_test_req('front_page'); }
function is_home() { return (bool) kh_test_req('home'); }
function is_single($p = '') { return (bool) kh_test_req('single'); }
function is_page($p = '') { return (bool) kh_test_req('page'); }
function is_archive() { return (bool) kh_test_req('archive'); }
function is_search() { return (bool) kh_test_req('search'); }
function is_404() { return (bool) kh_test_req('is_404'); }
function get_queried_object_id() { return (int) kh_test_req('object_id'); }
/**
 * Two callers, one stub.
 *
 * test-undo-and-events.php keeps a table of fake posts in $GLOBALS['kh_posts']
 * and asks for a specific post's type by id. The conditions engine asks about
 * the CURRENT request and passes the queried object id. Both go through
 * get_post_type(), so a second copy in a test file is a fatal redeclare — which
 * is exactly what happened when this one was added.
 *
 * A real post wins, because naming an id is the more specific question.
 */
function get_post_type($post = null)
{
    $id = is_object($post) ? (int) ($post->ID ?? 0) : (int) $post;
    if ($id && isset($GLOBALS['kh_posts'][$id])) {
        return $GLOBALS['kh_posts'][$id]->post_type;
    }
    if (!empty($GLOBALS['kh_posts']) && $id) {
        return false; // the undo test's world: an id it does not know is not a post
    }
    return kh_test_req('post_type') ?: false;
}

function wp_roles()
{
    return new class {
        /** @return array<string, string> */
        public function get_names(): array
        {
            return ['administrator' => 'Administrator', 'editor' => 'Editor', 'subscriber' => 'Subscriber'];
        }
    };
}

function get_post_types($args = [], $output = 'names')
{
    $types = [
        'post' => (object) ['name' => 'post', 'labels' => (object) ['singular_name' => 'Post']],
        'page' => (object) ['name' => 'page', 'labels' => (object) ['singular_name' => 'Page']],
    ];
    return $output === 'objects' ? $types : array_keys($types);
}

/*
 * Cron, as an in-memory array.
 *
 * Only uninstall.php reads it, to unschedule this plugin's own jobs before the
 * plugin files go away. $GLOBALS['kh_test_cron'] is the whole store, shaped the
 * way WordPress shapes it: timestamp => hook => signature => event.
 */
function _get_cron_array() { return $GLOBALS['kh_test_cron'] ?? []; }
function wp_unschedule_event($timestamp, $hook, $args = [])
{
    foreach (($GLOBALS['kh_test_cron'][$timestamp][$hook] ?? []) as $sig => $_) {
        unset($GLOBALS['kh_test_cron'][$timestamp][$hook][$sig]);
    }
    if (empty($GLOBALS['kh_test_cron'][$timestamp][$hook])) {
        unset($GLOBALS['kh_test_cron'][$timestamp][$hook]);
    }
    return true;
}
function delete_site_option($name)
{
    unset($GLOBALS['kh_test_site_options'][$name]);
    return true;
}
function human_time_diff($from, $to = 0) { return '1 hour'; }
function get_current_screen() { return null; }
function get_permalink($id = 0) { return 'https://example.test/?p=' . (int) $id; }
function set_transient($key, $value, $ttl = 0)
{
    $GLOBALS['kh_test_transients'][$key] = $value;
    return true;
}

function get_transient($key)
{
    return $GLOBALS['kh_test_transients'][$key] ?? false;
}

function delete_transient($key) { unset($GLOBALS['kh_test_transients'][$key]); return true; }
function wp_unslash($v) { return is_string($v) ? stripslashes($v) : $v; }

function wp_trim_words($text, $num_words = 55, $more = null)
{
    $words = preg_split('/\s+/', trim((string) $text));
    return implode(' ', array_slice($words, 0, $num_words));
}

function wp_set_current_user($id) { $GLOBALS['kh_test_current_user'] = (int) $id; return true; }
function get_users($args = []) { return [1]; }
/*
 * Users, enough of them to test an authorization rule against.
 *
 * `user_can()` used to return true unconditionally, which is fine for the
 * tests that only need SOME user to exist — and useless for a rule that says
 * "this account must STILL be an administrator". Asserting rule 4 against a
 * stub that cannot say no is asserting nothing.
 *
 * So: a registry a test can fill, consulted only for users it put there.
 * Anything else keeps the old permissive behaviour, so no existing test
 * changes meaning.
 */
class WP_User
{
    public int $ID = 0;
    public string $user_login = '';
    public string $display_name = '';
    /** @var array<string, bool> */
    public array $allcaps = [];

    /** @param array<string, bool> $caps */
    public function __construct(int $id = 0, array $caps = [], string $login = '')
    {
        $this->ID           = $id;
        $this->allcaps      = $caps;
        $this->user_login   = $login !== '' ? $login : ('user' . $id);
        $this->display_name = $this->user_login;
    }
}

/**
 * Register test users. Pass [id => ['manage_options' => true], ...].
 *
 * @param array<int, array<string, bool>> $users
 */
function kh_test_set_users(array $users): void
{
    $GLOBALS['kh_test_users'] = [];
    foreach ($users as $id => $caps) {
        $GLOBALS['kh_test_users'][(int) $id] = new WP_User((int) $id, $caps);
    }
}

function get_userdata($user_id)
{
    $id = (int) $user_id;
    if ($id <= 0) {
        return false;
    }
    // Only users a test registered exist. An unregistered id is a user that
    // was deleted, which is a case rule 4 has to handle.
    return $GLOBALS['kh_test_users'][$id] ?? false;
}

function user_can($user, $cap)
{
    if ($user instanceof WP_User && isset($GLOBALS['kh_test_users'][$user->ID])) {
        return !empty($user->allcaps[$cap]);
    }

    return true;
}
function wp_authenticate_application_password($input, $username, $password) { return new WP_Error('bad', 'no'); }
function is_ssl() { return false; }

if (!defined('MINUTE_IN_SECONDS')) { define('MINUTE_IN_SECONDS', 60); }
if (!defined('HOUR_IN_SECONDS')) { define('HOUR_IN_SECONDS', 3600); }
if (!defined('DAY_IN_SECONDS')) { define('DAY_IN_SECONDS', 86400); }
if (!defined('WEEK_IN_SECONDS')) { define('WEEK_IN_SECONDS', 604800); }

function wp_normalize_path($path)
{
    $path = str_replace(chr(92), '/', (string) $path);
    $path = preg_replace('|(?<=.)/+|', '/', $path);
    if (':' === substr($path, 1, 1)) { $path = ucfirst($path); }
    return $path;
}

function wp_mkdir_p($dir) { return is_dir($dir) ? true : @mkdir($dir, 0777, true); }

function trailingslashit($s) { return rtrim((string) $s, '/') . '/'; }

// ---- AJAX + HTTP, so the provider endpoints can be exercised ---------------
// The two provider endpoints accept an API key, so their nonce and capability
// checks are the thing most worth asserting. These stubs record every check
// rather than performing one, and wp_send_json_* unwinds the way wp_die() does
// in production, so a handler that "returns" after refusing cannot be mistaken
// for one that stopped.

$GLOBALS['kh_test_ajax'] = ['nonces' => [], 'caps' => []];
$GLOBALS['kh_test_http'] = [];

/** Queue one canned HTTP response for the next wp_remote_* call. */
function kh_test_http_queue(int $code, $body, array $headers = []): void
{
    $GLOBALS['kh_test_http'][] = [
        'code'    => $code,
        'body'    => is_string($body) ? $body : json_encode($body),
        'headers' => $headers,
    ];
}

function kh_test_reset_ajax(): void
{
    $GLOBALS['kh_test_ajax'] = ['nonces' => [], 'caps' => []];
    $GLOBALS['kh_test_http'] = [];
    unset($GLOBALS['kh_test_cap_allow']);
}

/** Thrown in place of the wp_die() that ends a real wp_send_json_* response. */
class KH_Test_Json_Sent extends Exception
{
    public bool $success;
    public array $data;
    public int $status;

    public function __construct(bool $success, array $data, int $status)
    {
        parent::__construct($success ? 'success' : 'error');
        $this->success = $success;
        $this->data    = $data;
        $this->status  = $status;
    }
}

if (!function_exists('current_user_can')) {
    function current_user_can($cap, ...$args)
    {
        $GLOBALS['kh_test_ajax']['caps'][] = (string) $cap;
        return $GLOBALS['kh_test_cap_allow'] ?? true;
    }
}

if (!function_exists('check_ajax_referer')) {
    function check_ajax_referer($action = -1, $query_arg = false, $stop = true)
    {
        $GLOBALS['kh_test_ajax']['nonces'][] = (string) $action;
        return 1;
    }
}

if (!function_exists('wp_create_nonce')) {
    function wp_create_nonce($action = -1) { return 'nonce-' . md5((string) $action); }
}

if (!function_exists('wp_verify_nonce')) {
    function wp_verify_nonce($nonce, $action = -1) { return 1; }
}

if (!function_exists('wp_send_json_success')) {
    function wp_send_json_success($data = null, $status = 200)
    {
        throw new KH_Test_Json_Sent(true, (array) $data, (int) $status);
    }
}

if (!function_exists('wp_send_json_error')) {
    function wp_send_json_error($data = null, $status = 400)
    {
        throw new KH_Test_Json_Sent(false, (array) $data, (int) $status);
    }
}

if (!function_exists('wp_generate_uuid4')) {
    function wp_generate_uuid4() {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
        );
    }
}

if (!function_exists('_n')) {
    function _n($single, $plural, $number, $domain = null) { return ((int) $number === 1) ? $single : $plural; }
}

/** The next queued response, or a 200 with an empty body when nothing is queued. */
function kh_test_http_next(string $url, array $args)
{
    $GLOBALS['kh_test_http_last'] = ['url' => $url, 'args' => $args];
    if (!$GLOBALS['kh_test_http']) {
        return ['response' => ['code' => 200], 'body' => '{}', 'headers' => []];
    }
    $next = array_shift($GLOBALS['kh_test_http']);
    if ($next instanceof WP_Error) {
        return $next;
    }
    return ['response' => ['code' => $next['code']], 'body' => $next['body'], 'headers' => $next['headers']];
}

if (!function_exists('wp_remote_get')) {
    function wp_remote_get($url, $args = []) { return kh_test_http_next((string) $url, (array) $args); }
}

if (!function_exists('wp_remote_post')) {
    function wp_remote_post($url, $args = []) { return kh_test_http_next((string) $url, (array) $args); }
}

if (!function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code($resp) { return is_array($resp) ? ($resp['response']['code'] ?? 0) : 0; }
}

if (!function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body($resp) { return is_array($resp) ? (string) ($resp['body'] ?? '') : ''; }
}

if (!function_exists('wp_remote_retrieve_header')) {
    function wp_remote_retrieve_header($resp, $header) { return is_array($resp) ? ($resp['headers'][$header] ?? '') : ''; }
}

// ---- Pagination + current-user stubs ---------------------------------------
// Guarded: these are generic enough that a future bootstrap edit (or a test
// file that needs them earlier) could define them too, and a redeclare is fatal.

if (!function_exists('get_current_user_id')) {
    function get_current_user_id() { return (int) ($GLOBALS['kh_test_current_user'] ?? 0); }
}

if (!function_exists('_n')) {
    function _n($single, $plural, $number, $domain = null) { return (int) $number === 1 ? (string) $single : (string) $plural; }
}

if (!function_exists('add_query_arg')) {
    // Mirrors the real one in the way that matters here: values are NOT
    // urlencoded, which is what lets paginate_links() find its '%#%' token.
    function add_query_arg($args, $url = '') {
        $parts = [];
        foreach ((array) $args as $k => $v) { $parts[] = $k . '=' . $v; }
        return $url . (strpos((string) $url, '?') === false ? '?' : '&') . implode('&', $parts);
    }
}

if (!function_exists('paginate_links')) {
    function paginate_links($args = []) {
        $total   = max(1, (int) ($args['total'] ?? 1));
        $current = max(1, (int) ($args['current'] ?? 1));
        $base    = (string) ($args['base'] ?? '');
        $out     = '';
        for ($i = 1; $i <= $total; $i++) {
            $href = str_replace('%#%', (string) $i, $base);
            $out .= $i === $current
                ? '<span class="page-numbers current">' . $i . '</span>'
                : '<a class="page-numbers" href="' . esc_url($href) . '">' . $i . '</a>';
        }
        return $out;
    }
}

require_once KEELHOB_DIR . 'includes/class-secrets.php';
require_once KEELHOB_DIR . 'includes/class-legacy-adopt.php';
require_once KEELHOB_DIR . 'includes/class-keelhob.php';
require_once KEELHOB_DIR . 'includes/class-auth.php';
require_once KEELHOB_DIR . 'includes/class-connect.php';
require_once KEELHOB_DIR . 'includes/class-oauth.php';
require_once KEELHOB_DIR . 'includes/class-oauth-clients.php';
require_once KEELHOB_DIR . 'includes/class-oauth-authorize.php';
require_once KEELHOB_DIR . 'includes/class-oauth-token.php';
require_once KEELHOB_DIR . 'includes/class-logger.php';
require_once KEELHOB_DIR . 'includes/class-snippet-log.php';
require_once KEELHOB_DIR . 'includes/class-feedback.php';
require_once KEELHOB_DIR . 'includes/tools/class-tools-feedback.php';
require_once KEELHOB_DIR . 'includes/class-tool-registry.php';
require_once KEELHOB_DIR . 'includes/class-capabilities.php';
require_once KEELHOB_DIR . 'includes/class-skill-catalog.php';
require_once KEELHOB_DIR . 'includes/class-skill-standard.php';
require_once KEELHOB_DIR . 'includes/class-memory.php';
require_once KEELHOB_DIR . 'includes/class-policy.php';
require_once KEELHOB_DIR . 'includes/class-agent-runs.php';
require_once KEELHOB_DIR . 'includes/class-mcp-server.php';
require_once KEELHOB_DIR . 'includes/class-provider.php';
require_once KEELHOB_DIR . 'includes/class-provider-anthropic.php';
require_once KEELHOB_DIR . 'includes/class-provider-openai.php';
require_once KEELHOB_DIR . 'includes/class-provider-google.php';
require_once KEELHOB_DIR . 'includes/class-image-provider.php';
require_once KEELHOB_DIR . 'includes/class-image-provider-openai.php';
require_once KEELHOB_DIR . 'includes/class-image-provider-google.php';
require_once KEELHOB_DIR . 'includes/class-media-check.php';
require_once KEELHOB_DIR . 'includes/class-transcribe-provider.php';
require_once KEELHOB_DIR . 'includes/class-transcribe-provider-openai.php';
require_once KEELHOB_DIR . 'includes/class-transcribe-provider-google.php';
require_once KEELHOB_DIR . 'includes/class-agent-runtime.php';
// The ratings/lessons track. Keelhob_Tool_Registry::list() names both of these
// on every call, so they have to be loaded before any test builds a registry.
require_once KEELHOB_DIR . 'includes/class-tool-stats.php';
require_once KEELHOB_DIR . 'includes/class-lessons.php';
require_once KEELHOB_DIR . 'includes/class-undo.php';
require_once KEELHOB_DIR . 'includes/class-events.php';
require_once KEELHOB_DIR . 'includes/class-telegram.php';
require_once KEELHOB_DIR . 'includes/class-telegram-api.php';
require_once KEELHOB_DIR . 'includes/class-telegram-router.php';
require_once KEELHOB_DIR . 'includes/class-rest.php';
require_once KEELHOB_DIR . 'includes/class-tasks.php';
require_once KEELHOB_DIR . 'includes/class-migration.php';
require_once KEELHOB_DIR . 'includes/class-health.php';
require_once KEELHOB_DIR . 'includes/class-snippet-conditions.php';
require_once KEELHOB_DIR . 'includes/class-snippets.php';
// Agent-written abilities. Keelhob_Tool_Registry's constructor names
// Keelhob_Abilities, so these have to be loaded before any test builds a
// registry — and class-admin-abilities.php before any test renders the Connect
// screen, which now carries the review queue.
require_once KEELHOB_DIR . 'includes/class-abilities.php';
require_once KEELHOB_DIR . 'includes/tools/class-tools-abilities.php';
require_once KEELHOB_DIR . 'includes/class-admin-abilities.php';
require_once KEELHOB_DIR . 'includes/class-skills.php';
require_once KEELHOB_DIR . 'includes/class-skills-remote.php';
// Project links, matching the defaults in keelhob.php.
if (!defined('KEELHOB_DONATE_URL')) {
    define('KEELHOB_DONATE_URL', 'https://ko-fi.com/keelhob');
}
if (!defined('KEELHOB_SERVICES_URL')) {
    define('KEELHOB_SERVICES_URL', 'https://keelhob.com/services');
}
if (!defined('KEELHOB_REPO_URL')) {
    define('KEELHOB_REPO_URL', 'https://github.com/calflint/keelhob');
}

require_once KEELHOB_DIR . 'includes/class-updater.php';
// Every admin screen prints the brand mark in its <h1>, so this must load
// before any of them.
require_once KEELHOB_DIR . 'includes/class-brand.php';
require_once KEELHOB_DIR . 'includes/class-donate.php';
require_once KEELHOB_DIR . 'includes/class-admin.php';
require_once KEELHOB_DIR . 'includes/class-admin-providers.php';
require_once KEELHOB_DIR . 'includes/class-admin-settings.php';
require_once KEELHOB_DIR . 'includes/class-admin-screens.php';
require_once KEELHOB_DIR . 'includes/class-admin-automation.php';
require_once KEELHOB_DIR . 'includes/class-admin-ratings.php';
require_once KEELHOB_DIR . 'includes/tools/class-tools-filesystem.php';
require_once KEELHOB_DIR . 'includes/class-image-sources.php';
require_once KEELHOB_DIR . 'includes/tools/class-tools-ops.php';

// --- notifier -------------------------------------------------------------
if (!function_exists('wp_mail')) {
    function wp_mail($to, $subject, $message, $headers = [], $attachments = [])
    {
        $GLOBALS['kh_test_mail'][] = compact('to', 'subject', 'message');

        // Hosts where mail cannot leave the box are the whole reason the
        // notifier records outcomes, so the stub has to be able to be one.
        return empty($GLOBALS['kh_test_mail_fails']);
    }
}
if (!function_exists('wp_remote_post')) {
    function wp_remote_post($url, $args = [])
    {
        $GLOBALS['kh_test_posts'][] = ['url' => $url, 'args' => $args];
        return ['response' => ['code' => 200], 'body' => '{}'];
    }
}
if (!function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code($r) { return $r['response']['code'] ?? 0; }
}
if (!function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body($r) { return $r['body'] ?? ''; }
}
if (!class_exists('WP_Error')) {
    class WP_Error
    {
        private $code;
        private $message;
        public function __construct($code = '', $message = '', $data = []) { $this->code = $code; $this->message = $message; }
        public function get_error_code() { return $this->code; }
        public function get_error_message() { return $this->message; }
    }
}
$GLOBALS['kh_test_mail']  = [];
$GLOBALS['kh_test_posts'] = [];

require_once KEELHOB_DIR . 'includes/class-notifier.php';


// Studio helpers are pure functions, so they belong in the fast suite
// rather than only in the rig.
// Keelhob_Studio is needed for its SLUG constant: the Plugins-row links
// point at the Snippets screen, and hard-coding the slug there would make
// renaming the page silently produce a dead link on the Plugins screen.
require_once KEELHOB_DIR . 'includes/class-studio.php';
require_once KEELHOB_DIR . 'includes/class-studio-ai.php';
require_once KEELHOB_DIR . 'includes/class-studio-chat.php';

/**
 * A stand-in for WP_Admin_Bar.
 *
 * Only the two methods Keelhob touches. It exists so
 * tests/unit/test-abilities-notice.php can assert the `Keelhob: ON` chip is
 * really registered — the chip is the entire reason the abilities banner is
 * allowed to be dismissed, so "it is still there" has to be a test rather than
 * a belief.
 */
class KH_Test_Admin_Bar
{
    /** @var array<string, array<string, mixed>> */
    public array $nodes = [];

    /** @param array<string, mixed> $node */
    public function add_node(array $node): void
    {
        $this->nodes[(string) ($node['id'] ?? '')] = $node;
    }

    /** @return array<string, mixed>|null */
    public function get_node(string $id): ?array
    {
        return $this->nodes[$id] ?? null;
    }
}

/*
 * Stubs added for the admin design system (assets/css/admin.css).
 *
 * Guarded with function_exists because two lanes work on this branch at once
 * and a bare redeclaration of the same stub from the other side would be a
 * fatal error rather than a merge conflict anybody notices.
 */
if (!function_exists('get_user_option')) {
    /** The admin colour scheme. '' unless a test sets it, which means light. */
    function get_user_option($option, $user = 0)
    {
        return $GLOBALS['kh_test_user_options'][$option] ?? '';
    }
}
if (!function_exists('wp_enqueue_style')) {
    function wp_enqueue_style($handle, $src = '', $deps = [], $ver = false, $media = 'all')
    {
        $GLOBALS['kh_test_styles'][(string) $handle] = ['src' => $src, 'ver' => $ver];
        return true;
    }
}
if (!function_exists('is_rtl')) {
    function is_rtl() { return !empty($GLOBALS['kh_test_rtl']); }
}
