<?php
/**
 * Plugin Name:       MyVitalAssistant
 * Description:       Serves MyVitalAssistant's ad-attribution tracking from your own domain, so Safari stops deleting your visitors' attribution after seven days. Captures form submissions from Contact Form 7, WPForms, Gravity Forms, Fluent Forms, Ninja Forms, Formidable, Elementor, and Keap's own Opt-in Forms plugin so attribution reaches your CRM without any field wiring.
 * Version:           1.6.1
 * Plugin URI:        https://help.myvitalassistant.com/cookie-lifetime
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            Vital Consulting
 * Author URI:        https://vitalconsulting.net
 *
 * WordPress prints this field as "By {Author}", so it supplies the "by"
 * and a name containing one reads doubled. It does not need the product
 * name either: the Plugins screen shows "MyVitalAssistant" on the line
 * above, so the pair already reads as the product attributed to the
 * company. The name is the bare brand on purpose: the plugin is the
 * platform's on-site half (tracking, form capture, order sync), and the
 * wordpress.org slug derives from this line, permanently.
 * License:           GPL-2.0-or-later
 *
 * No Update URI header, per the wordpress.org review: directory-hosted
 * plugins receive updates from the directory by slug, and the header is
 * only for plugins hosted elsewhere.
 *
 * What this does, in one paragraph, because a site owner deserves to know
 * before they activate it: it claims one URL path on this site, /vt/, and
 * forwards anything arriving there to the MyVitalAssistant collector. It
 * enqueues the tracking script on every page. And when a form plugin (Contact
 * Form 7, WPForms, Gravity Forms, Fluent Forms, Ninja Forms, Formidable,
 * Elementor, or Keap's own Opt-in Forms plugin) accepts a submission, it sends the submitted email plus the
 * visitor's attribution cookie to that same collector, so the ad that earned
 * the lead gets credited in your CRM without any hidden-field wiring. No
 * database tables are created: what it keeps is three WordPress options, the
 * settings themselves, the stray tag check, and an activity log of the last
 * 100 captures which includes the submitted email address so a site owner can
 * see what was sent. uninstall.php removes all three.
 *
 * Why the pipe exists: when tracking is served from t.yoursite.com, that
 * hostname answers from someone else's network, and Safari treats a
 * first-party name on a third-party network as cloaking. It caps the cookie
 * at seven days. Served from yoursite.com/vt/, the browser only ever sees
 * this site, so the cookie lives its full term.
 */

if (!defined('ABSPATH')) {
    exit;
}

const MYVITA_VERSION        = '1.6.1';
const MYVITA_PREFIX         = '/vt';
const MYVITA_DEFAULT_ORIGIN = 'https://t.myvitalassistant.com';
const MYVITA_TIMEOUT        = 5;
/**
 * The attribution cookie, and the ONLY cookie this plugin forwards or accepts.
 *
 * It has to match COOKIE_NAME in the collector's shared package, because that
 * is the single cookie the tracking path reads on the way in and sets on the
 * way out. Everything else in a visitor's jar is somebody else's business.
 */
const MYVITA_COOKIE         = '_vt';

/** Endpoints we are willing to forward. Anything else 404s here. */
const MYVITA_ROUTES = ['/e', '/c', '/s.js', '/call'];

/**
 * The attribution cookie out of a request jar, and nothing else.
 *
 * Name compared exactly rather than by prefix or by needle search: a cookie
 * called `not_vt` or `_vtx` is not ours, and `strpos` would have taken both.
 * Returns an empty string when the visitor carries no attribution cookie,
 * which is the ordinary first visit and means the header is omitted rather
 * than sent empty.
 */
function myvita_only_our_cookie(string $jar): string
{
    $keep = [];
    foreach (explode(';', $jar) as $pair) {
        $pair = trim($pair);
        $eq   = strpos($pair, '=');
        if ($eq === false) {
            continue;
        }
        if (substr($pair, 0, $eq) !== MYVITA_COOKIE) {
            continue;
        }
        $keep[] = $pair;
    }
    return implode('; ', $keep);
}

/** True when a Set-Cookie line names the attribution cookie and nothing else. */
function myvita_is_our_cookie(string $header): bool
{
    $eq = strpos($header, '=');
    if ($eq === false) {
        return false;
    }
    return trim(substr($header, 0, $eq)) === MYVITA_COOKIE;
}

function myvita_options(): array
{
    $saved = get_option('myvita_tracking', []);
    return [
        // Resolved from the email once and kept: the account is what this
        // site IS, the address was only how it was found.
        'account'   => isset($saved['account']) ? trim((string) $saved['account']) : '',
        'email'     => isset($saved['email']) ? trim((string) $saved['email']) : '',
        'name'      => isset($saved['name']) ? trim((string) $saved['name']) : '',
        'linked_at' => isset($saved['linked_at']) ? trim((string) $saved['linked_at']) : '',
        // Pasted by the site owner, never handed out by the email lookup.
        // Order sync is what leads to writes into a CRM and a ledger, so it
        // is opt in per site and takes a deliberate act to switch on.
        'ingest'    => isset($saved['ingest']) ? trim((string) $saved['ingest']) : '',
        // Minted by the collector when this site linked and handed back once.
        // Nobody types it. It is what lets the site READ its own account's
        // form list; everything else the plugin sends is a write of a
        // timestamp against an id that is already public.
        'token'     => isset($saved['token']) ? trim((string) $saved['token']) : '',
        'origin'    => isset($saved['origin']) && $saved['origin'] !== ''
            ? untrailingslashit((string) $saved['origin'])
            : MYVITA_DEFAULT_ORIGIN,
    ];
}

/* -------------------------------------------------------------------------
 * The proxy
 * ---------------------------------------------------------------------- */

/**
 * Hooked early, before WordPress resolves the URL to a post, so the beacon
 * never pays for a query it does not use. Rewrite rules are deliberately not
 * used: they depend on permalink settings, and a tracking pixel that stops
 * working when someone changes their permalink structure is a support ticket
 * waiting to happen.
 */
add_action('parse_request', 'myvita_maybe_proxy', 0);

function myvita_maybe_proxy(): void
{
    $uri  = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_URI'])) : '';
    $path = (string) wp_parse_url($uri, PHP_URL_PATH);

    if (strpos($path, MYVITA_PREFIX . '/') !== 0) {
        return;
    }

    $route = substr($path, strlen(MYVITA_PREFIX));
    if (!in_array($route, MYVITA_ROUTES, true)) {
        status_header(404);
        exit;
    }

    $options = myvita_options();
    if ($options['account'] === '') {
        // Not configured yet. 204 rather than an error: a half-set-up plugin
        // must never put a red line in a visitor's console.
        status_header(204);
        exit;
    }

    myvita_forward($route, $options);
    exit;
}

function myvita_forward(string $route, array $options): void
{
    // Unslashed because WordPress slashes every superglobal; sanitized no
    // further because the query string IS the beacon payload, forwarded
    // byte for byte.
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
    $query = isset($_SERVER['QUERY_STRING']) ? wp_unslash((string) $_SERVER['QUERY_STRING']) : '';
    $url   = $options['origin'] . $route;

    if ($route === '/s.js') {
        // The script must come back configured to beacon through this same
        // path, and `c` is a query parameter so the edge cache keys on it.
        $query = 'a=' . rawurlencode($options['account']) . '&c=' . rawurlencode(MYVITA_PREFIX);
    }
    if ($query !== '') {
        $url .= '?' . $query;
    }

    $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_METHOD']))) : 'GET';
    if (!in_array($method, ['GET', 'POST', 'OPTIONS'], true)) {
        status_header(405);
        return;
    }

    $headers = [
        // Who the browser thinks it is talking to. The collector needs this to
        // scope the cookie to this site rather than to the tracking subdomain.
        'X-Forwarded-Host'  => myvita_host(),
        'X-Forwarded-Proto' => is_ssl() ? 'https' : 'http',
    ];
    foreach (['CONTENT_TYPE' => 'Content-Type', 'HTTP_ORIGIN' => 'Origin', 'HTTP_USER_AGENT' => 'User-Agent', 'HTTP_REFERER' => 'Referer'] as $server => $header) {
        if (!empty($_SERVER[$server])) {
            // Forwarded verbatim: reshaping an Origin here would corrupt
            // exactly the attribution this plugin exists to carry.
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            $headers[$header] = wp_unslash((string) $_SERVER[$server]);
        }
    }
    // ONE COOKIE CROSSES, NEVER THE JAR.
    //
    // This path is same origin with the rest of the site, so the browser
    // attaches EVERY cookie it holds for this domain, and on a WordPress site
    // that includes wordpress_logged_in_<hash> whenever an administrator or a
    // subscriber is signed in. That value is a bearer credential: whoever
    // holds it can act as that user until it expires. Forwarding the whole
    // header sent it to another host on every page view of every signed in
    // session, and nothing on the far side ever wanted it.
    //
    // The collector reads exactly one cookie on this path, the attribution
    // cookie, so exactly one is sent. This loses nothing: the value the
    // tracking depends on is still there, byte for byte.
    if (!empty($_SERVER['HTTP_COOKIE'])) {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $mine = myvita_only_our_cookie(wp_unslash((string) $_SERVER['HTTP_COOKIE']));
        if ($mine !== '') {
            $headers['Cookie'] = $mine;
        }
    }

    $args = [
        'method'      => $method,
        'headers'     => $headers,
        'timeout'     => MYVITA_TIMEOUT,
        'redirection' => 0,
        // Cookies are forwarded verbatim in the header above; letting WordPress
        // manage a cookie jar as well would only give it a chance to rewrite
        // the attribution payload.
        'cookies'     => [],
    ];
    if ($method === 'POST') {
        // Raw body, forwarded byte for byte: this is a reverse proxy for the
        // beacon endpoint, and reshaping the payload here would corrupt it.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        $args['body'] = file_get_contents('php://input');
    }

    $response = wp_remote_request($url, $args);

    if (is_wp_error($response)) {
        // Collector unreachable. The visitor's page is not our hostage: the
        // snippet has already written its cookie client-side and losing a
        // beacon costs one raw event, so answer 204 and move on.
        status_header(204);
        return;
    }

    status_header((int) wp_remote_retrieve_response_code($response));

    $passthrough = ['content-type', 'cache-control', 'access-control-allow-origin', 'access-control-allow-credentials', 'access-control-allow-headers', 'access-control-allow-methods', 'x-content-type-options'];
    foreach (wp_remote_retrieve_headers($response)->getAll() as $name => $value) {
        $lower = strtolower((string) $name);
        if ($lower === 'set-cookie') {
            // The whole point of the plugin. Several may come back; each has
            // to be sent as its own header line or the browser takes the first
            // and discards the rest. Raw header() because WordPress offers no
            // API that appends rather than replaces.
            //
            // NAME CHECKED, because these are written under the SITE's own
            // domain rather than the collector's. Passing any name through
            // meant an origin typed into the settings field could set
            // wordpress_logged_in_<hash> on visitors of the site that
            // proxies it. The attribution cookie is the only one this
            // plugin exists to carry, so it is the only one it will relay.
            foreach ((array) $value as $cookie) {
                if (!myvita_is_our_cookie((string) $cookie)) {
                    continue;
                }
                header('Set-Cookie: ' . $cookie, false); // phpcs:ignore
            }
            continue;
        }
        if (in_array($lower, $passthrough, true)) {
            header($name . ': ' . (is_array($value) ? implode(', ', $value) : $value));
        }
    }

    // SENT WHATEVER THE COLLECTOR SAID, because this response is served from
    // the site's own domain. Sniffing turns a mislabelled body into script
    // running with the site's authority, and the passthrough list above only
    // relayed this header when the far side happened to send it.
    header('X-Content-Type-Options: nosniff');

    // The proxied response body, verbatim. It is the tracking script or a
    // beacon acknowledgement, served under the content type passed through
    // above; escaping it would break the JavaScript it exists to deliver.
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    echo wp_remote_retrieve_body($response);
}

function myvita_host(): string
{
    $host = isset($_SERVER['HTTP_HOST']) ? sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_HOST'])) : '';
    if ($host === '') {
        $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
    }
    return strtolower(preg_replace('/:\d+$/', '', $host));
}

/* -------------------------------------------------------------------------
 * The script tag
 * ---------------------------------------------------------------------- */

/**
 * Enqueued from this site's own path, which means the script is first-party
 * too — content blockers that match on known tracking hostnames have nothing
 * to match. Site owners who pasted the subdomain tag in by hand should remove
 * it; two copies would double-count pageviews.
 *
 * The async strategy API is the reason Requires at least reads 6.3: a
 * tracking tag that blocks rendering would cost more than it measures, and
 * the array form of the fifth argument only means "async" from 6.3 on.
 */
add_action('wp_enqueue_scripts', 'myvita_enqueue_tag');

/* -------------------------------------------------------------------------
 * Tracking forms
 * ---------------------------------------------------------------------- */

/**
 * The forms this account has, for the shortcode and the editor picker.
 *
 * Cached, because it is read on every post edit screen and the answer
 * changes about as often as somebody builds a form. Twelve hours, cleared
 * on relink and clearable by hand from the settings page, so a form built
 * five minutes ago is never more than one click away.
 *
 * A failure returns whatever is cached and NEVER caches the failure. The
 * alternative is a network blip emptying the picker for twelve hours, and
 * an empty picker reads as "you have no forms" rather than as "we could not
 * ask", which sends somebody off to build one they already have.
 */
function myvita_forms(bool $fresh = false): array
{
    $cached = get_transient('myvita_forms');
    if (!$fresh && is_array($cached)) {
        return $cached;
    }
    $options = myvita_options();
    /**
     * A FAILED FETCH IS REMEMBERED, and it used not to be.
     *
     * set_transient was reached only on the success path, so every failure
     * left the cache unset and the NEXT front end page view tried again. This
     * function is called by the shortcode and the block, on the visitor's
     * render - so an unreachable collector, a DNS blackhole or any non-200
     * put a blocking ten second request in front of every single page view of
     * the customer's landing page, indefinitely, holding a PHP worker each
     * time. That is the ordinary route to a 504 on the page their ad traffic
     * lands on, caused by the very outage this code believed it was
     * tolerating.
     *
     * Backing off keeps whatever was last known good, so placed forms keep
     * rendering through a short outage rather than disappearing, and retries
     * once every few minutes instead of once per visitor.
     */
    $backoff = static function (array $keep): array {
        set_transient('myvita_forms', $keep, 5 * MINUTE_IN_SECONDS);
        return $keep;
    };
    $keep = is_array($cached) ? $cached : [];
    if ($options['account'] === '' || $options['token'] === '') {
        return $backoff($keep);
    }
    $res = wp_remote_get(
        $options['origin'] . '/wp/forms?a=' . rawurlencode($options['account'])
            . '&t=' . rawurlencode($options['token']),
        // Shorter on the front end than in admin: a visitor must never wait
        // ten seconds for a list the page can render without.
        ['timeout' => is_admin() ? 10 : 3]
    );
    if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) {
        return $backoff($keep);
    }
    $body = json_decode((string) wp_remote_retrieve_body($res), true);
    if (empty($body['ok']) || !isset($body['forms']) || !is_array($body['forms'])) {
        return $backoff($keep);
    }
    $out = [];
    foreach ($body['forms'] as $f) {
        if (!isset($f['code'])) {
            continue;
        }
        $code = preg_replace('/[^a-z0-9]/', '', strtolower((string) $f['code']));
        if ($code === '') {
            continue;
        }
        $out[] = [
            'code' => $code,
            'name' => sanitize_text_field((string) (isset($f['name']) ? $f['name'] : $code)),
        ];
    }
    set_transient('myvita_forms', $out, 12 * HOUR_IN_SECONDS);
    return $out;
}

/**
 * [myvitalassistant_form code="abc123"]
 *
 * Renders the same one line embed the app hands out, so a form placed here
 * behaves exactly like a form placed anywhere else: same capture, same
 * attribution, same collector. Nothing about the form lives in WordPress,
 * which is the point. Editing it in MyVitalAssistant changes it everywhere
 * it is placed, with nothing to re-paste.
 *
 * The code is validated against the account's OWN list rather than trusted
 * from the attribute. A typo would otherwise render a script tag for a form
 * that does not exist, which fails silently and leaves a blank space where
 * somebody thought they had a form.
 */
function myvita_form_shortcode($atts): string
{
    $atts = shortcode_atts(['code' => ''], is_array($atts) ? $atts : [], 'myvitalassistant_form');
    $code = preg_replace('/[^a-z0-9]/', '', strtolower((string) $atts['code']));
    if ($code === '') {
        return '';
    }
    $known = false;
    foreach (myvita_forms() as $f) {
        if ($f['code'] === $code) {
            $known = true;
            break;
        }
    }
    // An editor sees why nothing rendered; a visitor sees nothing at all,
    // because a stranger has no use for our diagnostics and every reason
    // not to learn this site talks to something.
    if (!$known) {
        return current_user_can('edit_posts')
            ? '<!-- MyVitalAssistant: no form with that code on this account -->'
            : '';
    }
    $options = myvita_options();
    // The SAME url the app's own Get the code dialog hands out. /f/<code> is
    // the hosted PAGE and renders nothing when used as a script src, which
    // fails silently and leaves a blank space where somebody thought they
    // had a form.
    $src = $options['origin'] . '/form.js?a=' . rawurlencode($options['account'])
        . '&f=' . rawurlencode($code);
    return '<script async src="' . esc_url($src) . '"></script>';
}
add_shortcode('myvitalassistant_form', 'myvita_form_shortcode');

/**
 * The forms this account has, and the shortcode for each.
 *
 * The block above is the way most people will place a form, so this panel
 * exists for the cases a block cannot reach: a theme template, a widget, a
 * page builder that eats blocks. Same shortcode either way.
 *
 * Refresh is a link rather than a background poll. The list changes when
 * somebody builds a form, which is not something worth checking for on a
 * schedule, and a twelve hour cache with a visible way to skip it is
 * honest about both.
 */
function myvita_forms_panel(): void
{
    $options = myvita_options();
    if ($options['account'] === '') {
        return;
    }
    if (isset($_GET['myvita_refresh_forms'])) {
        // Capability AND nonce. The nonce proves the request came from our
        // own screen; only this proves the person is allowed to act. The
        // menu already requires manage_options, so this is defence in depth
        // rather than the only gate, which is exactly where wordpress.org
        // expects to find it.
        if (!current_user_can('manage_options')) {
            return;
        }
        check_admin_referer('myvita_refresh_forms');
        myvita_forms(true);
        echo '<div class="notice notice-success is-dismissible"><p>Form list refreshed.</p></div>';
    }
    $forms = myvita_forms();
    echo '<h2>Your tracking forms</h2>';
    if ($options['token'] === '') {
        echo '<p class="description" style="max-width:640px">This site linked before form placement existed. Press <b>Save Changes</b> below with your email still in the field and the list appears, along with a block in the editor.</p>';
        return;
    }
    if (!$forms) {
        echo '<p class="description" style="max-width:640px">No forms on this account yet. Build one in MyVitalAssistant and it shows up here, in the editor block, and anywhere you paste its shortcode.</p>';
        return;
    }
    echo '<p class="description" style="max-width:640px">Place any of these with the <b>MyVitalAssistant Form</b> block in the editor, or paste its shortcode. The form itself lives in MyVitalAssistant, so editing it there updates every page it is on.</p>';
    echo '<table class="widefat striped" style="max-width:640px"><thead><tr><th>Form</th><th>Shortcode</th></tr></thead><tbody>';
    foreach ($forms as $f) {
        echo '<tr><td>' . esc_html($f['name']) . '</td><td><code>[myvitalassistant_form code="'
            . esc_html($f['code']) . '"]</code></td></tr>';
    }
    echo '</tbody></table>';
    $url = wp_nonce_url(
        admin_url('options-general.php?page=myvitalassistant&myvita_refresh_forms=1'),
        'myvita_refresh_forms'
    );
    echo '<p><a href="' . esc_url($url) . '">Refresh this list</a> if you just built one.</p>';
}

/**
 * A block that inserts a form, so nobody copies a code between two tabs.
 *
 * Registered from PHP with no build step and no JSX, because this plugin is
 * one file and adding a toolchain to it would cost more than the block is
 * worth. wp.blocks and wp.element are already on every editor screen.
 *
 * The list of forms is passed in from PHP at enqueue time rather than
 * fetched from the browser: the collector's forms endpoint answers to a
 * token this site holds and no editor session should ever carry it.
 *
 * It renders a shortcode, so a page saved with the block still works if the
 * block ever goes away, and somebody who prefers typing the shortcode by
 * hand gets exactly the same thing.
 */
function myvita_register_form_block(): void
{
    if (!function_exists('register_block_type')) {
        return;
    }
    wp_register_script(
        'myvita-form-block',
        plugins_url('block.js', __FILE__),
        ['wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components'],
        MYVITA_VERSION,
        true
    );
    // The form list is fetched ONLY in the admin, and this guard is load
    // bearing rather than tidy. register_block_type has to run on init so
    // the render callback exists on the front end, and myvita_forms() on a
    // cold cache is a blocking HTTP request with a ten second timeout. Left
    // ungated it sat in front of a visitor's page load, once every twelve
    // hours, for a list only the editor ever reads.
    if (is_admin()) {
        wp_localize_script('myvita-form-block', 'myvitaForms', [
            'forms' => myvita_forms(),
            'build' => admin_url('options-general.php?page=myvitalassistant'),
        ]);
    }
    register_block_type('myvitalassistant/form', [
        'editor_script' => 'myvita-form-block',
        'render_callback' => 'myvita_form_block_render',
        'attributes' => ['code' => ['type' => 'string', 'default' => '']],
    ]);
}
add_action('init', 'myvita_register_form_block');

/** The block renders through the shortcode, so both paths stay identical. */
function myvita_form_block_render($attributes): string
{
    $code = isset($attributes['code']) ? (string) $attributes['code'] : '';
    return myvita_form_shortcode(['code' => $code]);
}

/**
 * Which of the plugin's three jobs are on. ABSENT MEANS ON: every site
 * installed before these toggles existed keeps doing exactly what it was
 * doing, and a toggle only exists once somebody has actually chosen. Same
 * rule the collector's module flags follow.
 */
function myvita_sync_enabled(string $what): bool
{
    $options = get_option('myvita_tracking', []);
    return !isset($options[$what]) || $options[$what] !== 'off';
}

function myvita_enqueue_tag(): void
{
    if (!myvita_sync_enabled('sync_tag')) {
        return;
    }
    $options = myvita_options();
    if ($options['account'] === '') {
        return;
    }
    // The version only busts browser caches on plugin updates; day-to-day
    // freshness is the collector's own five minute cache on the script.
    wp_enqueue_script(
        'myvita-tracking',
        MYVITA_PREFIX . '/s.js?a=' . rawurlencode($options['account']),
        [],
        MYVITA_VERSION,
        ['in_footer' => false, 'strategy' => 'async']
    );
}

/* -------------------------------------------------------------------------
 * Settings
 * ---------------------------------------------------------------------- */

add_action('admin_menu', function (): void {
    add_options_page('MyVitalAssistant', 'MyVitalAssistant', 'manage_options', 'myvita-tracking', 'myvita_settings_page');
});

add_action('admin_init', function (): void {
    register_setting('myvita_tracking_group', 'myvita_tracking', ['sanitize_callback' => 'myvita_sanitize']);
});

/**
 * The email is how the account is FOUND, once. What gets stored is the
 * account it resolved to, so changing the login email later breaks nothing
 * here and asks nothing of anybody.
 */
function myvita_sanitize($input): array
{
    $existing = get_option('myvita_tracking', []);
    $email    = isset($input['email']) ? sanitize_email(trim((string) $input['email'])) : '';
    $origin   = isset($input['origin']) ? trim((string) $input['origin']) : '';
    $origin   = $origin === '' ? MYVITA_DEFAULT_ORIGIN : esc_url_raw(untrailingslashit($origin));

    $out = [
        'email'     => $email,
        'origin'    => $origin,
        'account'   => isset($existing['account']) ? (string) $existing['account'] : '',
        'name'      => isset($existing['name']) ? (string) $existing['name'] : '',
        'linked_at' => isset($existing['linked_at']) ? (string) $existing['linked_at'] : '',
        // CARRIED, like every other linked value beside it. This is the
        // sanitize_callback for register_setting, so whatever it returns
        // REPLACES the whole option - and the token was not in the list, so
        // every Save Changes wiped it. myvita_forms() refuses without one, so
        // placed forms stopped resolving and vanished from live pages as soon
        // as the twelve hour cache expired. A site linked before 1.6.0 could
        // never mint one either: with an email unchanged and an account
        // already present the re-link returns early, which is exactly what
        // the settings screen tells the owner to do.
        'token'     => isset($existing['token']) ? (string) $existing['token'] : '',
        'ingest'    => isset($input['ingest'])
            ? preg_replace('/[^A-Za-z0-9_\-]/', '', trim((string) $input['ingest']))
            : (isset($existing['ingest']) ? (string) $existing['ingest'] : ''),
    ];

    // The what-to-send toggles. An unticked checkbox posts NOTHING, so the
    // hidden marker is what separates "the panel said off" from "an older
    // form that never knew these existed" - without it, any save from a
    // stale tab would silently turn everything off.
    if (isset($input['sync_panel'])) {
        foreach (['sync_tag', 'sync_leads', 'sync_orders'] as $what) {
            $out[$what] = isset($input[$what]) ? 'on' : 'off';
        }
    } else {
        foreach (['sync_tag', 'sync_leads', 'sync_orders'] as $what) {
            if (isset($existing[$what])) {
                $out[$what] = (string) $existing[$what];
            }
        }
    }

    // Nothing typed, nothing to look up: keep whatever link exists.
    if ($email === '') {
        return $out;
    }
    // Same address as last time and already linked: no need to ask again.
    if ($email === (isset($existing['email']) ? $existing['email'] : '') && $out['account'] !== '') {
        return $out;
    }

    $res = wp_remote_post($origin . '/wp/link', [
        'timeout' => 10,
        'headers' => ['Content-Type' => 'application/json'],
        'body'    => wp_json_encode([
            'email'   => $email,
            'site'    => home_url('/'),
            'version' => MYVITA_VERSION,
        ]),
    ]);
    if (is_wp_error($res)) {
        add_settings_error('myvita_tracking', 'myvita_net', 'Could not reach MyVitalAssistant to check that address. Your settings were saved; press Save again to retry.');
        return $out;
    }
    $body = json_decode((string) wp_remote_retrieve_body($res), true);
    if (wp_remote_retrieve_response_code($res) !== 200 || empty($body['ok'])) {
        $msg = isset($body['errors'][0])
            ? (string) $body['errors'][0]
            : 'We could not find an account for that email address.';
        add_settings_error('myvita_tracking', 'myvita_nomatch', $msg);
        return $out;
    }

    $out['account']   = preg_replace('/[^A-Za-z0-9_]/', '', (string) $body['account']);
    $out['name']      = sanitize_text_field((string) (isset($body['name']) ? $body['name'] : ''));
    $out['linked_at'] = gmdate('c');
    $out['token']     = preg_replace('/[^A-Za-z0-9]/', '', (string) (isset($body['token']) ? $body['token'] : ''));
    // A fresh link means a fresh list. Without this, relinking to a
    // different account would offer the previous account's forms until the
    // cache expired, and the shortcode would render a form this site has no
    // business showing.
    delete_transient('myvita_forms');
    add_settings_error(
        'myvita_tracking',
        'myvita_linked',
        'Connected to ' . $out['name'] . '. Tracking now serves from your own domain.',
        'success'
    );
    return $out;
}

/**
 * A hand pasted script tag left in the theme is the single most likely
 * install mistake, and it double counts every pageview. Cheap to look for:
 * fetch the home page once a day and see whether our collector host appears
 * anywhere the plugin did not put it.
 */
function myvita_scan_for_stray_tag(): void
{
    $options = myvita_options();
    if ($options['account'] === '') {
        return;
    }
    $res = wp_remote_get(home_url('/'), ['timeout' => 10]);
    if (is_wp_error($res)) {
        return;
    }
    $html = (string) wp_remote_retrieve_body($res);
    $host = wp_parse_url($options['origin'], PHP_URL_HOST);
    // The plugin's own tag is a relative path, so any ABSOLUTE reference to
    // the collector host is somebody else's copy.
    $stray = $host && strpos($html, '//' . $host) !== false;
    update_option('myvita_stray_tag', $stray ? '1' : '');
}
add_action('myvita_daily_check', 'myvita_scan_for_stray_tag');

/**
 * Say we are still here, once a day.
 *
 * Without it the app can only report that a plugin was installed at some
 * point, which is the same thing it would say about a site that has since
 * been rebuilt without it. A heartbeat makes "connected" mean present
 * tense.
 */
/**
 * The store environment, as this install actually is.
 *
 * Sent because extensions ALTER WHAT THE ORDER DATA MEANS, not to take
 * inventory for its own sake. SUMO Payment Plans turns "paid" into "deposit
 * taken"; Deposits and partial-payment plugins do the same; MyWorks or
 * InfusedWoo mean another system is already writing these orders somewhere.
 * A sync that reads such a store naively records money that has not arrived,
 * which is the exact class of silent wrongness this product exists to avoid.
 * The collector uses this to warn, and later to read orders correctly.
 *
 * Names, slugs and versions only - never settings, keys or customer data.
 */
function myvita_commerce_env(): array
{
    $env = ['wp' => get_bloginfo('version'), 'plugin' => MYVITA_VERSION];
    if (class_exists('WooCommerce')) {
        $env['woo'] = [
            'version'  => defined('WC_VERSION') ? (string) WC_VERSION : '',
            'currency' => function_exists('get_woocommerce_currency') ? (string) get_woocommerce_currency() : '',
        ];
    }
    // SCANNED ONLY ON A STORE, because the scan has only one purpose.
    //
    // This list exists so the dashboard can warn when a commerce extension
    // changes what an order MEANS, which is a question that cannot arise on a
    // site with no orders. It used to run on every install: a Keap customer
    // with no shop anywhere reported their payment and CRM plugins daily, for
    // a warning that could never fire. Collecting something for a purpose that
    // does not apply is collecting it for no purpose.
    if (!class_exists('WooCommerce')) {
        $env['ext'] = [];
        return $env;
    }
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $active = (array) get_option('active_plugins', []);
    $all    = get_plugins();
    $keep   = '/woo|commerce|payment|subscription|deposit|partial|sumo|instalment|installment|myworks|infusedwoo|stripe|paypal|square|klarna|affirm|quickbooks|keap|infusionsoft/i';
    $ext    = [];
    foreach ($active as $file) {
        if (!isset($all[$file])) {
            continue;
        }
        $name = (string) ($all[$file]['Name'] ?? '');
        if (!preg_match($keep, $file) && !preg_match($keep, $name)) {
            continue;
        }
        $ext[] = [
            'slug' => substr((string) $file, 0, 80),
            'name' => substr($name, 0, 80),
            'ver'  => substr((string) ($all[$file]['Version'] ?? ''), 0, 20),
        ];
        if (count($ext) >= 40) {
            break;
        }
    }
    $env['ext'] = $ext;
    return $env;
}

function myvita_ping(): void
{
    $options = myvita_options();
    if ($options['account'] === '') {
        return;
    }
    wp_remote_post(
        $options['origin'] . '/wp/ping?a=' . rawurlencode($options['account']) . '&v=' . rawurlencode(MYVITA_VERSION),
        [
            'timeout'  => 5,
            'blocking' => false,
            'headers'  => ['Content-Type' => 'application/json'],
            'body'     => wp_json_encode(myvita_commerce_env()),
        ]
    );
}
add_action('myvita_daily_check', 'myvita_ping');

/**
 * Schedule the daily check on init, not only on activation.
 *
 * Activation does not re-fire on an upgrade performed by WP-CLI, by a file
 * sync deploy, or by a managed host, so a site that came from 1.1.0 would
 * never schedule this at all - and BOTH things hanging off it would be
 * silently dead: the heartbeat that tells the admin panel this install is
 * alive, and the scan that warns about a leftover hard-coded tag. A working
 * install would have reported itself as absent.
 *
 * Cheap enough to run on every request: wp_next_scheduled is a single lookup
 * in an option WordPress has already loaded.
 */
/**
 * Carry live installs across the 1.5.0 prefix rename. Versions before it
 * stored everything under a three character prefix; the wordpress.org
 * review requires four or more, so the names changed and the DATA has to
 * follow. Copy first and delete only after the copy is confirmed, so a
 * failed write cannot strand a site with neither. The old cron hook is
 * unscheduled here too; the new one is scheduled right below.
 */
function myvita_migrate_names(): void
{
    if (get_option('myvita_tracking', false) === false && get_option('mva_tracking', false) !== false) {
        $moved = update_option('myvita_tracking', get_option('mva_tracking'));
        if ($moved) {
            delete_option('mva_tracking');
            foreach (['stray_tag', 'tracking_log'] as $suffix) {
                $old = get_option('mva_' . $suffix, false);
                if ($old !== false) {
                    update_option('myvita_' . $suffix, $old, false);
                    delete_option('mva_' . $suffix);
                }
            }
        }
    }
    $old_cron = wp_next_scheduled('mva_daily_check');
    if ($old_cron) {
        wp_unschedule_event($old_cron, 'mva_daily_check');
    }
}
add_action('init', 'myvita_migrate_names', 5);

function myvita_ensure_schedule(): void
{
    if (!wp_next_scheduled('myvita_daily_check')) {
        wp_schedule_event(time() + 300, 'daily', 'myvita_daily_check');
    }
}
add_action('init', 'myvita_ensure_schedule');
register_activation_hook(__FILE__, 'myvita_ensure_schedule');
register_deactivation_hook(__FILE__, function (): void {
    $next = wp_next_scheduled('myvita_daily_check');
    if ($next) {
        wp_unschedule_event($next, 'myvita_daily_check');
    }
    // Any pending one-shot order retries go too; a deactivated plugin has
    // no business waking up to send. wp_unschedule_hook clears the hook
    // whatever args each event carries, which clear_scheduled_hook cannot.
    wp_unschedule_hook('myvita_retry_order');
});

function myvita_settings_page(): void
{
    if (!current_user_can('manage_options')) {
        return;
    }
    $options = myvita_options();
    $ready   = $options['account'] !== '';
    $stray   = get_option('myvita_stray_tag', '') === '1';
    ?>
    <div class="wrap">
        <h1>MyVitalAssistant</h1>
        <p>Serves tracking from <code><?php echo esc_html(home_url(MYVITA_PREFIX . '/')); ?></code> instead of a separate subdomain, so Safari keeps your visitors' attribution for 400 days instead of 7.</p>
        <?php if ($ready) : ?>
            <div class="notice notice-success inline"><p>
                <strong>Connected to <?php echo esc_html($options['name'] !== '' ? $options['name'] : $options['account']); ?>.</strong>
                Tracking is being added to your pages automatically.
            </p></div>
        <?php endif; ?>
        <?php if ($stray) : ?>
            <div class="notice notice-warning inline"><p>
                <strong>There is a second tracking script on this site.</strong>
                We found a MyVitalAssistant script tag pointing straight at the
                tracking domain, which is the old way of installing this. The
                plugin adds its own, so while both are present every pageview
                is counted twice and the visitor's cookie is still capped at
                seven days. Remove the pasted tag from your theme or header
                plugin, then check back tomorrow.
            </p></div>
        <?php endif; ?>
        <?php if ($ready) : ?>
            <p>Form capture is on: submissions from Contact Form 7, WPForms, Gravity Forms, Fluent Forms, Ninja Forms, Formidable, Elementor, and Keap's own Opt-in Forms popups carry their attribution into your CRM automatically. No hidden fields to wire.</p>
            <p>Confirm it is working in MyVitalAssistant under <em>Settings &rarr; Tracking</em>: "How long your cookie lives" should read <strong>400 DAYS</strong> within a few minutes of your next visitor.</p>
        <?php endif; ?>
        <form method="post" action="options.php">
            <?php settings_fields('myvita_tracking_group'); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="myvita-email">Your MyVitalAssistant email</label></th>
                    <td>
                        <input name="myvita_tracking[email]" id="myvita-email" type="email" class="regular-text" value="<?php echo esc_attr($options['email']); ?>" placeholder="you@yourcompany.com" />
                        <p class="description">
                            The address you sign in to MyVitalAssistant with. We look up your account once and connect this site to it.
                            <?php if ($ready) : ?>
                                <br />Connected to <strong><?php echo esc_html($options['name'] !== '' ? $options['name'] : $options['account']); ?></strong><?php if ($options['linked_at'] !== '') : ?> since <?php echo esc_html(substr($options['linked_at'], 0, 10)); ?><?php endif; ?>. Changing your sign in email later does not affect this site.
                            <?php endif; ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="myvita-ingest">Order sync key <span style="font-weight:400;color:#646970">(optional)</span></label></th>
                    <td>
                        <input name="myvita_tracking[ingest]" id="myvita-ingest" type="text" class="regular-text" autocomplete="off" spellcheck="false" value="<?php echo esc_attr($options['ingest']); ?>" placeholder="Leave blank to keep orders on this site" />
                        <p class="description">
                            Paste this from MyVitalAssistant to send your WooCommerce orders across, so your sales reach your CRM and your books with the ad that earned them already attached.
                            <br />Leave it blank and nothing changes: tracking keeps working and your orders stay here.
                            <?php if ($options['ingest'] !== '' && $ready) : ?>
                                <br /><strong>Order sync is on.</strong> Orders are sent when payment completes, when their status changes, and when one is refunded.
                            <?php endif; ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="myvita-origin">Collector</label></th>
                    <td>
                        <input name="myvita_tracking[origin]" id="myvita-origin" type="url" class="regular-text" value="<?php echo esc_attr($options['origin']); ?>" />
                        <p class="description">Leave this alone unless support tells you otherwise.</p>
                    </td>
                </tr>
            </table>
            <?php myvita_forms_panel(); ?>
            <h2>What this plugin sends</h2>
            <p class="description" style="max-width:640px">Three separate jobs, each with its own switch. Turning one off stops that data leaving this site immediately and touches nothing else. Everything already sent stays where it landed.</p>
            <input type="hidden" name="myvita_tracking[sync_panel]" value="1" />
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">Visitor tracking</th>
                    <td>
                        <label><input name="myvita_tracking[sync_tag]" type="checkbox" <?php checked(myvita_sync_enabled('sync_tag')); ?> /> Load the tracking tag on this site</label>
                        <p class="description">Captures which ad or search brought each visitor. Off means new visitors carry no attribution and your dashboard cannot say where they came from.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Form leads</th>
                    <td>
                        <label><input name="myvita_tracking[sync_leads]" type="checkbox" <?php checked(myvita_sync_enabled('sync_leads')); ?> /> Send form submissions to MyVitalAssistant</label>
                        <p class="description">Covers Contact Form 7, WPForms, Gravity Forms, Fluent Forms, Ninja Forms, Formidable, Elementor, and Keap's own Opt-in Forms. Off means submissions still reach wherever your forms already send them, but MyVitalAssistant never hears about the lead.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">WooCommerce sync</th>
                    <td>
                        <label><input name="myvita_tracking[sync_orders]" type="checkbox" <?php checked(myvita_sync_enabled('sync_orders')); ?> /> Send WooCommerce orders</label>
                        <p class="description">Also needs the order sync key above. Off means paid orders stay on this site and never join your revenue.</p>
                    </td>
                </tr>
            </table>
            <?php submit_button(); ?>
        </form>
        <?php myvita_render_log(); ?>
    </div>
    <?php
}

/* -------------------------------------------------------------------------
 * Form capture
 *
 * The site's forms rarely belong to Keap: they belong to Contact Form 7,
 * WPForms, Gravity Forms, Fluent Forms, Ninja Forms, Formidable, or
 * Elementor, and they reach Keap through whatever bridge the site already
 * uses. Attribution used to depend on wiring hidden fields through that
 * bridge. No more: when any of these plugins accepts a submission, we send
 * the submitted email plus the visitor's attribution cookie to the
 * collector, and MyVitalAssistant writes the attribution onto the Keap
 * contact itself once the bridge has created it.
 *
 * Fail-soft is the law here: every hook is wrapped, the outbound post is
 * non-blocking with a two second ceiling, and nothing in this section can
 * make a visitor's form submission slower or break it. No form data is
 * stored on this site.
 * ---------------------------------------------------------------------- */

function myvita_capture_lead(array $values, string $plugin, string $title = ''): void
{
    $options = myvita_options();
    if ($options['account'] === '') {
        return;
    }

    $email = '';
    $name  = '';
    $phone = '';
    foreach ($values as $key => $value) {
        if (is_array($value)) {
            $value = implode(' ', array_map('strval', $value));
        }
        $value = trim((string) $value);
        if ($value === '') {
            continue;
        }
        if ($email === '' && is_email($value)) {
            $email = $value;
            continue;
        }
        $k = strtolower((string) $key);
        if ($name === '' && strpos($k, 'name') !== false && strlen($value) < 120) {
            $name = $value;
        }
        if ($phone === '' && (strpos($k, 'phone') !== false || strpos($k, 'tel') !== false)) {
            $phone = $value;
        }
    }
    if ($email === '') {
        return;
    }

    $payload = [
        'email'  => $email,
        'name'   => $name,
        'phone'  => $phone,
        'page'   => isset($_SERVER['HTTP_REFERER']) ? esc_url_raw(wp_unslash((string) $_SERVER['HTTP_REFERER'])) : '',
        'form'   => ['plugin' => $plugin, 'title' => $title],
        // The attribution cookie, base64url exactly as the snippet wrote it.
        // The whitelist regex IS the sanitizer: anything outside base64url
        // is dropped before the value goes anywhere.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        'cookie' => isset($_COOKIE['_vt']) ? preg_replace('/[^A-Za-z0-9_\-]/', '', (string) wp_unslash($_COOKIE['_vt'])) : '',
    ];

    wp_remote_post(
        $options['origin'] . '/lead?a=' . rawurlencode($options['account']),
        [
            'headers'  => ['Content-Type' => 'application/json'],
            'body'     => wp_json_encode($payload),
            'timeout'  => 2,
            'blocking' => false,
        ]
    );

    myvita_log_capture([
        't' => time(),
        'e' => $email,
        'f' => $plugin,
        'n' => $title,
        'a' => $payload['cookie'] !== '' ? 1 : 0,
    ]);
}

/* -------------------------------------------------------------------------
 * WooCommerce orders
 *
 * The store hands over an order when the money arrives, when its status
 * changes, and when it is refunded. All three go to the same endpoint under
 * the same key, so a redelivery overwrites rather than duplicating.
 *
 * THE PAYLOAD IS BUILT HERE RATHER THAN FORWARDED WHOLESALE, and that is the
 * point of doing it this way. A checkout can be made to collect anything, and
 * whatever it collects lands in the order's meta - real stores out there are
 * holding passport numbers, dates of birth and emergency contacts in there.
 * A plugin that shipped the whole order and let the far end sort it out would
 * be putting all of that on the wire and asking somebody else to be careful
 * with it. Building the payload field by field means none of it leaves this
 * server: the only meta copied is WooCommerce's own attribution and the ids a
 * previous CRM integration stamped, both by name, on an allow list.
 * ---------------------------------------------------------------------- */

/** ISO 8601 in UTC, which is what the collector's canonical model expects. */
function myvita_order_gmt($date): string
{
    if (!$date || !is_object($date) || !method_exists($date, 'getTimestamp')) {
        return '';
    }
    return gmdate('Y-m-d\TH:i:s', $date->getTimestamp());
}

/** The ONLY order meta that crosses the wire. Everything else stays here. */
function myvita_order_meta_allowlist(): array
{
    return [
        '_wc_order_attribution_utm_source',
        '_wc_order_attribution_utm_medium',
        '_wc_order_attribution_utm_campaign',
        '_wc_order_attribution_utm_content',
        '_wc_order_attribution_utm_term',
        '_wc_order_attribution_source_type',
        '_wc_order_attribution_referrer',
        '_wc_order_attribution_session_entry',
        // What a previous integration already posted, so a first sync can skip
        // it instead of duplicating a year of history.
        'infusionsoft_order_id',
        'infusionsoft_contact_id',
        'infusionsoft_invoice_id',
    ];
}

function myvita_order_payload(\WC_Order $order): array
{
    $lines = [];
    foreach ($order->get_items() as $item_id => $item) {
        $product = method_exists($item, 'get_product') ? $item->get_product() : null;
        $lines[] = [
            'id'           => (int) $item_id,
            'name'         => (string) $item->get_name(),
            'sku'          => $product && method_exists($product, 'get_sku') ? (string) $product->get_sku() : '',
            'quantity'     => (int) $item->get_quantity(),
            'subtotal'     => (string) $item->get_subtotal(),
            'subtotal_tax' => (string) $item->get_subtotal_tax(),
        ];
    }

    $shipping = [];
    foreach ($order->get_items('shipping') as $item) {
        $shipping[] = [
            'method_title' => (string) $item->get_name(),
            'total'        => (string) $item->get_total(),
            'total_tax'    => (string) $item->get_total_tax(),
        ];
    }

    $fees = [];
    foreach ($order->get_items('fee') as $item) {
        $fees[] = [
            'name'      => (string) $item->get_name(),
            'total'     => (string) $item->get_total(),
            'total_tax' => (string) $item->get_total_tax(),
        ];
    }

    $coupons = [];
    foreach ($order->get_items('coupon') as $item) {
        $coupons[] = [
            'code'         => (string) $item->get_code(),
            'discount'     => (string) $item->get_discount(),
            'discount_tax' => (string) $item->get_discount_tax(),
        ];
    }

    $refunds = [];
    foreach ($order->get_refunds() as $refund) {
        $refunds[] = [
            'id'               => (int) $refund->get_id(),
            'total'            => (string) $refund->get_amount(),
            'reason'           => (string) $refund->get_reason(),
            'date_created_gmt' => myvita_order_gmt($refund->get_date_created()),
        ];
    }

    $meta = [];
    foreach (myvita_order_meta_allowlist() as $key) {
        $value = $order->get_meta($key, true);
        if ($value !== '' && $value !== null && !is_array($value)) {
            $meta[] = ['key' => $key, 'value' => (string) $value];
        }
    }

    return [
        'id'                 => (int) $order->get_id(),
        // SUMO Payment Plans links an instalment to its booking with this,
        // and it is WooCommerce's own field rather than a plugin key.
        'parent_id'          => (int) $order->get_parent_id(),
        'number'             => (string) $order->get_order_number(),
        'status'             => (string) $order->get_status(),
        'currency'           => (string) $order->get_currency(),
        'prices_include_tax' => (bool) $order->get_prices_include_tax(),
        'date_created_gmt'   => myvita_order_gmt($order->get_date_created()),
        'date_paid_gmt'      => myvita_order_gmt($order->get_date_paid()),
        'total'              => (string) $order->get_total(),
        'total_tax'          => (string) $order->get_total_tax(),
        'payment_method'     => (string) $order->get_payment_method(),
        'payment_method_title' => (string) $order->get_payment_method_title(),
        'transaction_id'     => (string) $order->get_transaction_id(),
        'customer_id'        => (int) $order->get_customer_id(),
        'billing'            => [
            'email'      => (string) $order->get_billing_email(),
            'phone'      => (string) $order->get_billing_phone(),
            'first_name' => (string) $order->get_billing_first_name(),
            'last_name'  => (string) $order->get_billing_last_name(),
            'company'    => (string) $order->get_billing_company(),
        ],
        'line_items'    => $lines,
        'shipping_lines' => $shipping,
        'fee_lines'     => $fees,
        'coupon_lines'  => $coupons,
        'refunds'       => $refunds,
        'meta_data'     => $meta,
    ];
}

/**
 * Send one order.
 *
 * BLOCKING, unlike the form capture above, and for a reason. A lost form
 * capture costs one attribution row; a lost order is a sale missing from a
 * customer's CRM and eventually from their books. Three seconds is worth it,
 * and the collector answers a 5xx when storage fails specifically so this
 * retries rather than silently succeeding.
 */
function myvita_send_order(int $order_id): void
{
    $options = myvita_options();
    if ($options['account'] === '' || $options['ingest'] === '') {
        return; // Not linked, or order sync not switched on.
    }
    if (!function_exists('wc_get_order')) {
        return;
    }
    $order = wc_get_order($order_id);
    if (!$order || !is_a($order, 'WC_Order')) {
        return; // Refunds and other order types arrive here; only orders go.
    }

    $res = wp_remote_post(
        $options['origin'] . '/order?a=' . rawurlencode($options['account']),
        [
            'headers'  => [
                'Content-Type'  => 'application/json',
                // The token rides in a header rather than the query string so
                // it stays out of this host's access logs.
                'Authorization' => 'Bearer ' . $options['ingest'],
            ],
            'body'     => wp_json_encode(myvita_order_payload($order)),
            'timeout'  => 3,
            'blocking' => true,
        ]
    );

    $code = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
    myvita_log_capture([
        't' => time(),
        'e' => 'order #' . $order_id,
        'f' => 'woocommerce',
        'n' => $code === 200 ? 'sent' : ('failed: HTTP ' . $code),
        'a' => $code === 200 ? 1 : 0,
    ]);

    // The comment above promises a retry and for a year nothing delivered
    // one: a 5xx or timeout only got another chance at the order's NEXT
    // status change, which for a completed sale may never come. One cron
    // retry, two minutes later, once. Redelivery is safe because the
    // collector stores orders under a deterministic key, so a duplicate
    // send overwrites rather than duplicates.
    if ($code !== 200 && empty($GLOBALS['myvita_is_retry']) && !wp_next_scheduled('myvita_retry_order', [$order_id])) {
        wp_schedule_single_event(time() + 120, 'myvita_retry_order', [$order_id]);
    }
}

/** The one scheduled retry. The flag stops a failed retry from scheduling
 *  another: two failures mean the collector is down, and the next status
 *  change is where that story continues. */
function myvita_retry_order($order_id): void
{
    $GLOBALS['myvita_is_retry'] = true;
    try {
        myvita_send_order_safely($order_id);
    } finally {
        $GLOBALS['myvita_is_retry'] = false;
    }
}
add_action('myvita_retry_order', 'myvita_retry_order', 10, 1);

/** Never let a sync take a checkout down. Same rule as the form captures. */
function myvita_send_order_safely($order_id): void
{
    if (!myvita_sync_enabled('sync_orders')) {
        return;
    }
    try {
        myvita_send_order((int) $order_id);
    } catch (\Throwable $e) {
        // A sale that completed is worth more than a sale we told anyone about.
    }
}

// The money arrived. This is the event that matters most.
/* -------------------------------------------------------------------------
 * The orders that were already here
 *
 * Sending only what happens from now on is how an integration arrives at a
 * store with five years of sales and reports zero revenue. Everything
 * downstream is then wrong in the flattering direction: ad spend with no
 * sales beneath it, a return on spend of nothing, and a dashboard that
 * looks broken on the first day somebody trusts it.
 *
 * So the first time order sync is switched on, the store's own history
 * goes across too. Standing rule: a connector backdates as far as the
 * platform allows, and here the platform is the same database this code
 * is running inside, so "as far as" means everything.
 *
 * IN BATCHES, ON WP-CRON, NEVER ON A PAGE LOAD. Each order is one blocking
 * HTTP post with a three second ceiling, so a store with two thousand of
 * them cannot be walked while somebody waits for an admin screen. Twenty
 * per tick, a minute apart, until it runs out.
 *
 * ASCENDING BY ID, WITH AN OFFSET. New orders only ever get higher ids, so
 * walking upward means a sale arriving mid-backfill cannot shift a row
 * into or out of a page that has already gone. Those new ones are sent by
 * the live hooks anyway, which is also why a re-send is harmless: the
 * collector keys an order by its id, so the same order twice is one row.
 * ---------------------------------------------------------------------- */

const MYVITA_BACKFILL_OPTION = 'myvita_order_backfill';
const MYVITA_BACKFILL_BATCH  = 20;

/** Statuses that mean money changed hands, matching what the live hooks send. */
function myvita_backfill_statuses(): array
{
    return ['wc-completed', 'wc-processing', 'wc-refunded'];
}

function myvita_backfill_state(): array
{
    $raw = get_option(MYVITA_BACKFILL_OPTION, []);
    return is_array($raw) ? $raw : [];
}

/**
 * Start one, unless this store has already had one. Called when order sync
 * becomes usable: both the switch and the key, because either alone sends
 * nothing.
 */
/**
 * HUNG OFF THE WRITE, NOT OFF THE SANITIZE, and that is the whole reason this
 * needs a comment. `sanitize_callback` runs BEFORE the option is stored, so
 * `myvita_options()` inside it reads the values being replaced and would
 * decide "order sync is off" on the very save that switched it on.
 * `update_option_{$option}` and `add_option_{$option}` both fire after the
 * row exists, which is when the question has an answer.
 *
 * Registered with 0 accepted arguments so the hook's own ($old, $new, $name)
 * never reach a function that takes none.
 */
add_action('update_option_myvita_tracking', 'myvita_backfill_maybe_start', 10, 0);
add_action('add_option_myvita_tracking', 'myvita_backfill_maybe_start', 10, 0);

function myvita_backfill_maybe_start(): void
{
    $options = myvita_options();
    if ($options['account'] === '' || $options['ingest'] === '' || !myvita_sync_enabled('sync_orders')) {
        return;
    }
    if (!function_exists('wc_get_orders')) {
        return; // No WooCommerce here, so there is no history to send.
    }
    $state = myvita_backfill_state();
    if (!empty($state['started'])) {
        return; // Once per store. Re-running would be harmless but pointless.
    }
    update_option(
        MYVITA_BACKFILL_OPTION,
        ['started' => time(), 'offset' => 0, 'sent' => 0, 'done' => 0],
        false
    );
    if (!wp_next_scheduled('myvita_backfill_tick')) {
        wp_schedule_single_event(time() + 30, 'myvita_backfill_tick');
    }
}

function myvita_backfill_tick(): void
{
    $state = myvita_backfill_state();
    if (empty($state['started']) || !empty($state['done'])) {
        return;
    }
    $options = myvita_options();
    // Switched off, or unlinked, part way through. Stop rather than carry on
    // sending from a store whose owner has just said not to.
    if ($options['account'] === '' || $options['ingest'] === '' || !myvita_sync_enabled('sync_orders')) {
        $state['done'] = time();
        $state['stopped'] = 'order sync was switched off';
        update_option(MYVITA_BACKFILL_OPTION, $state, false);
        return;
    }
    if (!function_exists('wc_get_orders')) {
        $state['done'] = time();
        update_option(MYVITA_BACKFILL_OPTION, $state, false);
        return;
    }

    $offset = isset($state['offset']) ? (int) $state['offset'] : 0;
    $ids = wc_get_orders([
        'limit'    => MYVITA_BACKFILL_BATCH,
        'offset'   => $offset,
        'orderby'  => 'ID',
        'order'    => 'ASC',
        'status'   => myvita_backfill_statuses(),
        'return'   => 'ids',
        'type'     => 'shop_order',
    ]);
    $ids = is_array($ids) ? $ids : [];

    foreach ($ids as $id) {
        // The same send the live hooks use, wrapped the same way: a store's
        // history is not worth taking its admin down for.
        myvita_send_order_safely($id);
    }

    $state['offset'] = $offset + count($ids);
    $state['sent']   = (isset($state['sent']) ? (int) $state['sent'] : 0) + count($ids);
    if (count($ids) < MYVITA_BACKFILL_BATCH) {
        $state['done'] = time();
    }
    update_option(MYVITA_BACKFILL_OPTION, $state, false);

    if (empty($state['done']) && !wp_next_scheduled('myvita_backfill_tick')) {
        wp_schedule_single_event(time() + 60, 'myvita_backfill_tick');
    }
}
add_action('myvita_backfill_tick', 'myvita_backfill_tick');

add_action('woocommerce_payment_complete', 'myvita_send_order_safely', 20, 1);
// Status moved - including into cancelled or failed, which are exactly the
// transitions that must NOT leave stale revenue sitting downstream.
add_action('woocommerce_order_status_changed', function ($order_id): void {
    myvita_send_order_safely($order_id);
}, 20, 1);
// A refund was recorded. Sent as the parent order, whose refunds array now
// carries it, so the far end sees the sale and its reversal together.
add_action('woocommerce_order_refunded', function ($order_id): void {
    myvita_send_order_safely($order_id);
}, 20, 1);

/* -------------------------------------------------------------------------
 * Activity log
 *
 * The last 100 captures, kept in a single autoload-off option so the site
 * owner can watch the capture working without leaving WordPress. A ring
 * buffer, not a table: the promise that this plugin creates no database
 * tables stays true.
 * ---------------------------------------------------------------------- */

const MYVITA_LOG_OPTION = 'myvita_tracking_log';
const MYVITA_LOG_MAX    = 100;

function myvita_log_capture(array $entry): void
{
    $log = get_option(MYVITA_LOG_OPTION, []);
    if (!is_array($log)) {
        $log = [];
    }
    array_unshift($log, $entry);
    if (count($log) > MYVITA_LOG_MAX) {
        $log = array_slice($log, 0, MYVITA_LOG_MAX);
    }
    update_option(MYVITA_LOG_OPTION, $log, false);
}

/** One guard to rule them all: a capture hook must never take a form down. */
function myvita_capture_safely(callable $extract, string $plugin, string $title = ''): void
{
    if (!myvita_sync_enabled('sync_leads')) {
        return;
    }
    try {
        $values = $extract();
        if (is_array($values) && $values !== []) {
            myvita_capture_lead($values, $plugin, $title);
        }
    } catch (\Throwable $e) {
        // Attribution is a bonus, never a blocker.
    }
}

// Contact Form 7
add_action('wpcf7_mail_sent', function ($form): void {
    myvita_capture_safely(function () {
        $submission = class_exists('WPCF7_Submission') ? \WPCF7_Submission::get_instance() : null;
        return $submission ? (array) $submission->get_posted_data() : [];
    }, 'contact-form-7', is_object($form) && method_exists($form, 'title') ? (string) $form->title() : '');
});

// WPForms
add_action('wpforms_process_complete', function ($fields, $entry, $form_data): void {
    myvita_capture_safely(function () use ($fields) {
        $values = [];
        foreach ((array) $fields as $field) {
            if (isset($field['value'])) {
                $values[isset($field['name']) ? (string) $field['name'] : count($values)] = $field['value'];
            }
        }
        return $values;
    }, 'wpforms', isset($form_data['settings']['form_title']) ? (string) $form_data['settings']['form_title'] : '');
}, 10, 3);

// Gravity Forms
add_action('gform_after_submission', function ($entry, $form): void {
    myvita_capture_safely(function () use ($entry) {
        return array_filter((array) $entry, 'is_scalar');
    }, 'gravity-forms', isset($form['title']) ? (string) $form['title'] : '');
}, 10, 2);

// Fluent Forms
add_action('fluentform/submission_inserted', function ($entryId, $formData, $form): void {
    myvita_capture_safely(function () use ($formData) {
        return (array) $formData;
    }, 'fluent-forms', is_object($form) && isset($form->title) ? (string) $form->title : '');
}, 10, 3);

// Ninja Forms
add_action('ninja_forms_after_submission', function ($form_data): void {
    myvita_capture_safely(function () use ($form_data) {
        $values = [];
        foreach ((array) ($form_data['fields'] ?? []) as $field) {
            if (isset($field['value'])) {
                $values[isset($field['key']) ? (string) $field['key'] : count($values)] = $field['value'];
            }
        }
        return $values;
    }, 'ninja-forms', isset($form_data['settings']['title']) ? (string) $form_data['settings']['title'] : '');
});

// Formidable Forms.
//
// Read through Formidable's own API rather than out of $_POST. The entry is
// already committed and its cache flushed by the time this hook fires, so
// FrmEntry::getOne is both the accurate source and the one that needs no
// assumptions about request shape. Two things come free with it: no
// superglobal is touched at all, and the values arrive keyed by the field's
// human name instead of the numeric ids $_POST['item_meta'] uses. That
// second one was a silent bug. The lead matcher below finds a name or a
// phone by looking for those words in the KEY, so every Formidable
// submission until now handed over an email and threw the name and phone
// away, and nothing reported it because an email is all a capture needs to
// count as successful.
add_action('frm_after_create_entry', function ($entry_id, $form_id = 0, $args = array()): void {
    // A repeater or embedded sub-entry is part of a submission, not one of
    // its own, and capturing it would double count the same person.
    if (is_array($args) && !empty($args['is_child'])) {
        return;
    }
    myvita_capture_safely(function () use ($entry_id) {
        if (!class_exists('FrmEntry') || !method_exists('FrmEntry', 'getOne')) {
            return [];
        }
        // The second argument MUST be true. It defaults to false and then
        // the entry comes back with no metas property whatsoever.
        $entry = \FrmEntry::getOne($entry_id, true);
        if (!is_object($entry) || empty($entry->metas) || !is_array($entry->metas)) {
            return [];
        }
        $values = [];
        foreach ($entry->metas as $field_id => $value) {
            // Formidable's frm_include_meta_keys filter, if some other
            // plugin turns it on, repeats every value under its field key
            // as well. Numeric ids only, so a filtered site does not see
            // each answer twice.
            if (!is_numeric($field_id)) {
                continue;
            }
            $label = '';
            if (class_exists('FrmField') && method_exists('FrmField', 'getOne')) {
                $field = \FrmField::getOne($field_id);
                if (is_object($field)) {
                    $label = isset($field->name) && (string) $field->name !== ''
                        ? (string) $field->name
                        : (isset($field->field_key) ? (string) $field->field_key : '');
                }
            }
            if ($label === '' || isset($values[$label])) {
                // Unlabelled, or two fields share a label. The id keeps
                // them distinct rather than one quietly overwriting the
                // other.
                $label = $label === '' ? (string) $field_id : $label . ' ' . $field_id;
            }
            // Checkboxes and multi selects come back as arrays, already
            // unserialized and unslashed by Formidable.
            $values[$label] = is_array($value) ? implode(' ', array_map('strval', $value)) : (string) $value;
        }
        return $values;
    }, 'formidable');
}, 30, 3);

// Keap Official Opt-in Forms. Its popups, slide-ins, and inline forms submit
// through admin-ajax and create the contact via the Keap API, and no hidden
// field exists anywhere in that path, so this hook is the only way those
// contacts get attribution.
//
// The request carries a nonce and this listener verifies it, with the same
// call and the same action string the Keap plugin's own handler uses as its
// first statement:
//
//     wp_verify_nonce( $_POST['subscribe_nonce'], 'subscribe' )
//
// The nonce is created in that plugin's load_scripts_styles() as
// wp_create_nonce('subscribe') and localized to its script as
// infusionsoftSettings.subscribe_nonce. The action string is a bare literal
// carrying no post, list or optin id, which is what makes it verifiable from
// here at all.
//
// So a request this listener accepts is exactly a request Keap accepts: it
// cannot process, forward or log anything Keap's handler would reject,
// because it applies that plugin's own test before reading a single value.
// A forged POST to admin-ajax.php fails the check and this returns nothing.
//
// It still has to run AHEAD of that handler rather than behind it. The
// handler ends in die(), and it fires no action or filter at any point, so
// there is no post-verification hook to attach to and nothing registered
// after it would ever run. Priority 5 is that, and only that.
//
// Registered only when the Keap plugin is actually present, and that is not
// tidiness. admin-ajax.php dispatches wp_ajax_nopriv_{action} whenever
// has_action() is true for it, so registering unconditionally would make
// infusionsoft_subscribe a live public endpoint on EVERY site running this
// plugin, including the ones with no Keap plugin at all, where the request
// would otherwise be refused outright. A guard inside the callback is too
// late to prevent that: by then the endpoint exists. INF_Infusionsoft is
// declared unconditionally by that plugin and its constructor is what
// registers the hook, so by plugins_loaded the class is there if it is ever
// going to be.
add_action('plugins_loaded', function (): void {
    if (!class_exists('INF_Infusionsoft')) {
        return;
    }
    add_action('wp_ajax_infusionsoft_subscribe', 'myvita_capture_keap_optin', 5);
    add_action('wp_ajax_nopriv_infusionsoft_subscribe', 'myvita_capture_keap_optin', 5);
});

function myvita_capture_keap_optin(): void
{
    // Verified FIRST, before any other value is read, so origin is settled
    // before anything is processed.
    $nonce = isset($_POST['subscribe_nonce'])
        ? sanitize_text_field(wp_unslash($_POST['subscribe_nonce']))
        : '';
    if ($nonce === '' || !wp_verify_nonce($nonce, 'subscribe')) {
        return;
    }
    // Read here, in the same scope as the check above, and NOT inside the
    // closure below. WordPress's own nonce sniff stops searching at the
    // nearest function or closure boundary, so a read one scope in reports
    // as unverified however carefully the scope outside it verified. The
    // sniff is right to: a closure can be called from anywhere.
    //
    // The payload is a JSON STRING, so it is decoded first and every value
    // that survives is sanitized individually. Sanitizing the string before
    // decoding would be worse than useless: a value containing a "<" makes
    // the tag stripper eat the rest of the document, json_decode then
    // returns null, and the capture is lost with nothing reporting why.
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON transport, decoded below and each value sanitized before use.
    $raw  = isset($_POST['subscribe_data_array']) ? wp_unslash($_POST['subscribe_data_array']) : '';
    $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        return;
    }
    // Only the three fields that describe the person. The rest of that
    // payload is plumbing (list_id, optin_id, page_id, service, cookie),
    // and one piece of it was quietly corrupting every capture: the lead
    // matcher takes the first key containing "name", the payload sends
    // account_name BEFORE name, so the name recorded against these leads
    // was the Keap application's name on every single one.
    $values = [];
    $first = isset($data['name']) && is_scalar($data['name']) ? sanitize_text_field((string) $data['name']) : '';
    $last  = isset($data['last_name']) && is_scalar($data['last_name']) ? sanitize_text_field((string) $data['last_name']) : '';
    $full  = trim($first . ' ' . $last);
    if ($full !== '') {
        $values['name'] = $full;
    }
    if (isset($data['email']) && is_scalar($data['email'])) {
        $values['email'] = sanitize_text_field((string) $data['email']);
    }
    myvita_capture_safely(function () use ($values) {
        // A burst cap on top of the nonce, and the reason it is still here:
        // this endpoint is nopriv, so the nonce is minted for user zero with
        // an empty session token, which makes it ONE site wide value sitting
        // in the page source for its whole lifetime. It proves the request
        // came from this site's own form. It cannot prove the request came
        // from a person. So the cap stays, kept inside this closure where
        // the try/catch covers it: a transient read that throws out here, at
        // priority 5, would take the customer's opt-in form down with it.
        $burst = (int) get_transient('myvita_optin_burst');
        if ($burst >= 30) {
            return [];
        }
        set_transient('myvita_optin_burst', $burst + 1, 5 * MINUTE_IN_SECONDS);
        return $values;
    }, 'keap-optin-forms');
}

// Elementor Pro forms
add_action('elementor_pro/forms/new_record', function ($record): void {
    myvita_capture_safely(function () use ($record) {
        $values = [];
        if (is_object($record) && method_exists($record, 'get')) {
            foreach ((array) $record->get('fields') as $id => $field) {
                if (isset($field['value'])) {
                    $values[(string) $id] = $field['value'];
                }
            }
        }
        return $values;
    }, 'elementor', is_object($record) && method_exists($record, 'get_form_settings') ? (string) $record->get_form_settings('form_name') : '');
}, 10, 2);

/** The activity log table on the settings page: the capture, visible. */
function myvita_render_log(): void
{
    $log = get_option(MYVITA_LOG_OPTION, []);
    if (!is_array($log) || $log === []) {
        echo '<h2>Form capture activity</h2><p>No captures yet. Submit any form on the site and it appears here.</p>';
        return;
    }
    echo '<h2>Form capture activity</h2>';
    echo '<p>The last ' . (int) count($log) . ' form submissions this plugin captured and sent along with their attribution. Newest first.</p>';
    echo '<table class="widefat striped" style="max-width:760px"><thead><tr>';
    echo '<th>When</th><th>Email</th><th>Form</th><th>Attribution</th>';
    echo '</tr></thead><tbody>';
    foreach ($log as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $when  = isset($entry['t']) ? wp_date('M j, g:i a', (int) $entry['t']) : '';
        $email = isset($entry['e']) ? (string) $entry['e'] : '';
        $form  = trim((isset($entry['f']) ? (string) $entry['f'] : '') . (isset($entry['n']) && $entry['n'] !== '' ? ' - ' . (string) $entry['n'] : ''));
        $attr  = !empty($entry['a']) ? 'captured' : 'none (direct visit or blocked cookie)';
        printf(
            '<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
            esc_html($when),
            esc_html($email),
            esc_html($form),
            esc_html($attr)
        );
    }
    echo '</tbody></table>';
}
