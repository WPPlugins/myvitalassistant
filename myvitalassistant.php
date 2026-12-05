<?php
/**
 * Plugin Name:       MyVitalAssistant
 * Description:       Serves MyVitalAssistant's ad-attribution tracking from your own domain, so Safari stops deleting your visitors' attribution after seven days. Captures form submissions from Contact Form 7, WPForms, Gravity Forms, Fluent Forms, Ninja Forms, Formidable, Elementor, and Keap's own Opt-in Forms plugin so attribution reaches your CRM without any field wiring.
 * Version:           1.6.10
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

const MYVITA_VERSION        = '1.6.10';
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
/**
 * The settings page's slug, the one name every link to it is built from.
 *
 * Until 1.6.2 the page registered as myvita-tracking while the forms list's
 * "Refresh this list" link and the editor block's "Set up forms" button were
 * built by hand as page=myvitalassistant, a page that does not exist, so both
 * answered "Sorry, you are not allowed to access this page." Found on a
 * WordPress 7.1.1 install on 2026-10-07. The slug itself is kept, because it
 * is the address anybody who bookmarked the page already has.
 */
const MYVITA_SETTINGS_PAGE  = 'myvita-tracking';

/**
 * Endpoints we are willing to forward. Anything else 404s here.
 *
 * /fm.js and /fm since 1.6.3: on an account with Tracking Forms switched on,
 * the tracking script loads a small reader once per page per visitor per day
 * that reports the shape of the forms on the page (questions, never answers),
 * so the account can recreate one. Relayed like the beacon so the browser
 * never sees a second host.
 */
const MYVITA_ROUTES = ['/e', '/c', '/s.js', '/call', '/fm', '/fm.js'];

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
        admin_url('admin.php?page=' . MYVITA_SETTINGS_PAGE . '&myvita_refresh_forms=1'),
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
            'build' => admin_url('admin.php?page=' . MYVITA_SETTINGS_PAGE),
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
 * InfusedWoo settings export
 *
 * A site moving off InfusedWoo needs its mapping read out of the database:
 * which Keap product, tags, trial and fee each WooCommerce product carries,
 * and the plugin's own options. This builds that as ONE file the site admin
 * downloads. Nothing is sent anywhere: it is created here and handed to the
 * browser, so there is nothing to disclose as an external call.
 *
 * Read only: it changes nothing on the site. Customers and orders are never
 * included (an order is only COUNTED), and any value whose name says it is a
 * password, key, token, licence or signature is blanked, as is any long
 * token-shaped string, before it goes into the file.
 * ---------------------------------------------------------------------- */

/** True when a setting's NAME says its value is a credential. */
function myvita_iw_secret_key(string $key): bool
{
    return (bool) preg_match(
        '/(password|passwd|secret|token|api[_\- ]?key|app[_\- ]?key|licen[sc]e|private|signature|auth(?!or)|share[_\- ]?(url|link)|webhook[_\- ]?url|(^|[_\-\s])key($|[_\-\s])|[a-z]key$)/i',
        $key
    );
}

/**
 * A copy of a value that is safe to hand over: credentials blanked by NAME,
 * token-shaped strings blanked by SHAPE, query-string secrets blanked inside
 * addresses, and anything very long cut. Objects become arrays; nothing is
 * ever unserialised into a class.
 */
function myvita_iw_redact($value, string $key = '', int $depth = 0)
{
    if ($key !== '' && myvita_iw_secret_key($key)) {
        return (is_string($value) && $value === '') ? '' : '[redacted]';
    }
    if (is_object($value)) {
        $value = (array) $value;
    }
    if (is_array($value)) {
        if ($depth >= 8) {
            return '[too deep]';
        }
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = myvita_iw_redact($v, (string) $k, $depth + 1);
        }
        return $out;
    }
    if (is_string($value)) {
        if (preg_match('/^[A-Za-z0-9_\-]{32,}$/', $value)) {
            return '[redacted: long token-like value]';
        }
        $value = preg_replace('/([?&](?:key|token|api_?key|secret|password|sig|signature)=)[^&\s"\']+/i', '$1[redacted]', $value);
        if (strlen($value) > 4000) {
            $value = substr($value, 0, 4000) . '... [cut at 4000 characters]';
        }
        return $value;
    }
    return $value;
}

/** A stored value as data: serialised text is read without creating any object. */
function myvita_iw_stored($raw)
{
    if (is_string($raw) && is_serialized($raw)) {
        $data = @unserialize($raw, ['allowed_classes' => false]);
        return $data === false && $raw !== 'b:0;' ? $raw : $data;
    }
    return $raw;
}

/** Whether InfusedWoo is installed and active on this site. */
function myvita_iw_present(): bool
{
    $active = (array) get_option('active_plugins', []);
    if (is_multisite()) {
        $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
    }
    foreach ($active as $file) {
        if (stripos((string) $file, 'infusedwoo') !== false) {
            return true;
        }
    }
    return false;
}

/** The whole export as an array. Reads only. */
function myvita_iw_collect(): array
{
    global $wpdb;

    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $found = [];
    $names = [];
    foreach (get_plugins() as $file => $data) {
        $active = is_plugin_active($file);
        if ($active) {
            $names[] = $data['Name'] . ' ' . $data['Version'];
        }
        if (stripos($file . $data['Name'], 'infusedwoo') !== false) {
            $found[] = ['name' => $data['Name'], 'version' => $data['Version'], 'file' => $file, 'active' => $active];
        }
    }

    $out = [
        'about' => [
            'made_by'     => 'MyVitalAssistant plugin ' . MYVITA_VERSION . ' on ' . home_url(),
            'made_at'     => gmdate('c'),
            'note'        => 'Read only. Credentials are blanked by name and by shape; customers and orders are not included. Look it over before you send it.',
            'wordpress'   => get_bloginfo('version'),
            'woocommerce' => defined('WC_VERSION') ? WC_VERSION : null,
            'infusedwoo'  => $found,
            'active_plugins' => $names,
        ],
        'options' => [],
        'products' => [],
        'orders' => [],
        'posts' => [],
        'tables' => [],
    ];

    // 1. The plugin's own options, by the prefixes it is known to use.
    $likes = [];
    foreach (['infusedwoo', 'iw_', 'infusionsoft', 'woocommerce_infusionsoft', 'wc_infusionsoft'] as $prefix) {
        $likes[] = $wpdb->esc_like($prefix) . '%';
    }
    $where = implode(' OR ', array_fill(0, count($likes), 'option_name LIKE %s'));
    $rows = $wpdb->get_results($wpdb->prepare("SELECT option_name, option_value FROM {$wpdb->options} WHERE {$where} ORDER BY option_name LIMIT 600", $likes));
    foreach ((array) $rows as $row) {
        $out['options'][$row->option_name] = myvita_iw_redact(myvita_iw_stored($row->option_value), $row->option_name);
    }

    // 2. What each product and variation carries: the Keap product, plan, tags,
    //    trial, fee and the rest of the product tab, all plain post meta.
    $meta = $wpdb->get_results($wpdb->prepare(
        "SELECT pm.post_id, pm.meta_key, pm.meta_value FROM {$wpdb->postmeta} pm
         INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
         WHERE p.post_type IN ('product','product_variation')
           AND (pm.meta_key LIKE %s OR pm.meta_key LIKE %s)
         ORDER BY pm.post_id, pm.meta_key LIMIT 8000",
        $wpdb->esc_like('infusionsoft_') . '%',
        $wpdb->esc_like('iw_') . '%'
    ));
    $byPost = [];
    foreach ((array) $meta as $row) {
        $byPost[(int) $row->post_id][$row->meta_key] = myvita_iw_redact(myvita_iw_stored($row->meta_value), $row->meta_key);
    }
    foreach ($byPost as $id => $keys) {
        $post = get_post($id);
        $out['products'][] = [
            'id'     => $id,
            'type'   => $post ? $post->post_type : null,
            'parent' => $post ? (int) $post->post_parent : null,
            'name'   => $post ? $post->post_title : null,
            'status' => $post ? $post->post_status : null,
            'sku'    => (string) get_post_meta($id, '_sku', true),
            'keap'   => $keys,
        ];
    }

    // 3. Orders are only COUNTED, never read: how many carry Keap ids already.
    $out['orders'] = [
        'with_keap_meta' => (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT pm.post_id) FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE p.post_type LIKE %s AND pm.meta_key LIKE %s",
            $wpdb->esc_like('shop_order') . '%',
            $wpdb->esc_like('infusionsoft_') . '%'
        )),
    ];

    // 4. Records of the plugin's own post types (recipes and the like). Found
    //    in the posts table itself, because a type InfusedWoo registers only
    //    on its own admin screens is not in get_post_types() when this runs,
    //    which is how a store's active recipes were missed from the first export.
    $types = array_merge(
        array_values(get_post_types([], 'names')),
        (array) $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT post_type FROM {$wpdb->posts} WHERE post_type LIKE %s OR post_type LIKE %s OR post_type LIKE %s",
            '%' . $wpdb->esc_like('recipe') . '%',
            $wpdb->esc_like('iw') . '%',
            $wpdb->esc_like('infusedwoo') . '%'
        ))
    );
    foreach (array_values(array_unique($types)) as $type) {
        if (!preg_match('/^(iw|infusedwoo|infusionsoft)/i', $type) && stripos($type, 'recipe') === false) {
            continue;
        }
        $items = get_posts(['post_type' => $type, 'post_status' => 'any', 'numberposts' => 300, 'suppress_filters' => true]);
        foreach ($items as $item) {
            $fields = [];
            foreach ((array) get_post_meta($item->ID) as $k => $vals) {
                $fields[$k] = myvita_iw_redact(array_map('myvita_iw_stored', (array) $vals), (string) $k);
            }
            $out['posts'][] = [
                'type'     => $type,
                'id'       => $item->ID,
                'title'    => $item->post_title,
                'status'   => $item->post_status,
                'modified' => $item->post_modified_gmt,
                'content'  => myvita_iw_redact(myvita_iw_stored($item->post_content)),
                'meta'     => $fields,
            ];
        }
    }

    // 5. The plugin's own tables: names, columns and row counts. Rows are not
    //    read, since a log or queue table holds customers.
    foreach (['iw', 'infusedwoo'] as $prefix) {
        $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . $prefix) . '%'));
        foreach ((array) $tables as $table) {
            $quoted = '`' . str_replace('`', '``', $table) . '`';
            $columns = $wpdb->get_col("SHOW COLUMNS FROM {$quoted}", 0);
            $out['tables'][$table] = [
                'rows'    => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$quoted}"),
                'columns' => (array) $columns,
            ];
        }
    }

    return $out;
}

add_action('admin_post_myvita_iw_export', function (): void {
    if (!current_user_can('manage_options')) {
        wp_die('You need to be an administrator to do this.', '', ['response' => 403]);
    }
    check_admin_referer('myvita_iw_export');
    $json = wp_json_encode(myvita_iw_collect(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    $host = sanitize_file_name((string) wp_parse_url(home_url(), PHP_URL_HOST));
    nocache_headers();
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="myvitalassistant-infusedwoo-' . $host . '-' . gmdate('Y-m-d') . '.json"');
    echo $json; // phpcs:ignore WordPress.Security.EscapeOutput -- a JSON download, not a page
    exit;
});

/**
 * Migration read-outs are for a site MyVitalAssistant support is setting up, never for a
 * store owner browsing settings. Support turns them on with
 * define('MYVITA_SUPPORT_TOOLS', true); in wp-config.php.
 */
function myvita_support_tools(): bool
{
    return defined('MYVITA_SUPPORT_TOOLS') && MYVITA_SUPPORT_TOOLS;
}

/** The card on the settings page, shown only where InfusedWoo is active. */
function myvita_iw_card(): void
{
    if (!current_user_can('manage_options') || !myvita_iw_present()) {
        return;
    }
    ?>
    <h2>InfusedWoo settings</h2>
    <p class="description" style="max-width:640px">
        Moving off InfusedWoo? This downloads one file with the Keap setup InfusedWoo keeps on your products and in its own settings, so it can be rebuilt without retyping. It is made on this site and handed to your browser: nothing is sent anywhere, nothing is changed, and customers and orders are not in it. Passwords, keys, tokens and licence keys are blanked. Look it over before you send it to anyone.
    </p>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="myvita_iw_export" />
        <?php wp_nonce_field('myvita_iw_export'); ?>
        <?php submit_button('Download InfusedWoo settings', 'secondary', 'submit', false); ?>
    </form>
    <?php
}

/* -------------------------------------------------------------------------
 * SUMO Payment Plans read-out
 *
 * A store moving its deposits and instalments into MyVitalAssistant needs to
 * know how SUMO really stores a booking: its settings, its own records and how
 * a deposit order relates to the balance orders. This builds that as ONE file
 * the site admin downloads, the same way as the InfusedWoo export above:
 * created here, handed to the browser, nothing sent anywhere and nothing
 * changed.
 *
 * It reads a handful of example bookings and never a customer: no name,
 * address, phone, email or user id is included, anything that looks like an
 * email address is blanked, and credentials are blanked by name and shape.
 * ---------------------------------------------------------------------- */

/** Whether SUMO Payment Plans is installed and active on this site. */
function myvita_sumo_present(): bool
{
    $active = (array) get_option('active_plugins', []);
    if (is_multisite()) {
        $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
    }
    foreach ($active as $file) {
        if (stripos((string) $file, 'sumo') !== false && stripos((string) $file, 'payment') !== false) {
            return true;
        }
    }
    return false;
}

/** The same redaction as the InfusedWoo export, plus any email address and any user or customer id. */
function myvita_sumo_clean($value, string $key = '')
{
    if ($key !== '' && preg_match('/(email|e_mail|phone|address|first_?name|last_?name|billing|shipping|user_?id|customer_?id|buyer|ip_?address)/i', $key)) {
        return '[left out]';
    }
    $value = myvita_iw_redact($value, $key);
    if (is_array($value)) {
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = myvita_sumo_clean($v, (string) $k);
        }
        return $out;
    }
    if (is_string($value)) {
        $value = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[email]', $value);
    }
    return $value;
}

/** Everything SUMO keeps under a post's meta, cleaned. */
function myvita_sumo_meta(int $post_id): array
{
    $fields = [];
    foreach ((array) get_post_meta($post_id) as $k => $vals) {
        $fields[$k] = myvita_sumo_clean(array_map('myvita_iw_stored', (array) $vals), (string) $k);
    }
    return $fields;
}

/** One order as a booking sample: amounts, lines and SUMO's own fields, never the buyer. */
function myvita_sumo_order($order): array
{
    $lines = [];
    foreach ($order->get_items() as $item) {
        $lines[] = [
            'name'     => $item->get_name(),
            'sku'      => method_exists($item, 'get_product') && $item->get_product() ? $item->get_product()->get_sku() : '',
            'quantity' => $item->get_quantity(),
            'subtotal' => $item->get_subtotal(),
            'total'    => $item->get_total(),
        ];
    }
    $fees = [];
    foreach ($order->get_fees() as $fee) {
        $fees[] = ['name' => $fee->get_name(), 'total' => $fee->get_total()];
    }
    $meta = [];
    foreach ($order->get_meta_data() as $entry) {
        $data = $entry->get_data();
        $name = (string) $data['key'];
        if (stripos($name, 'sumo') !== false || stripos($name, 'payment_plan') !== false) {
            $meta[$name] = myvita_sumo_clean(myvita_iw_stored($data['value']), $name);
        }
    }
    $created = $order->get_date_created();
    $paid    = $order->get_date_paid();
    return [
        'id'             => $order->get_id(),
        'parent_id'      => $order->get_parent_id(),
        'status'         => $order->get_status(),
        'total'          => $order->get_total(),
        'currency'       => $order->get_currency(),
        'created'        => $created ? $created->date('c') : null,
        'paid'           => $paid ? $paid->date('c') : null,
        'gateway'        => $order->get_payment_method(),
        'lines'          => $lines,
        'fees'           => $fees,
        'sumo_order_meta' => $meta,
    ];
}

/** The whole read-out as an array. Reads only. */
/**
 * SUMO's per-product plan settings: for each product and variation that holds
 * any `_sumo_pp_` post meta, those keys only (deposit rule, balance due date,
 * plan choice, whatever SUMO stored), cleaned like every other value here. A
 * product's title is a trip name, not a person. Capped: the count is always
 * the whole, the rows the first 150 by id. Read only.
 */
function myvita_sumo_products(): array
{
    global $wpdb;

    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT p.ID, p.post_parent, p.post_type, p.post_title, m.meta_key, m.meta_value
           FROM {$wpdb->posts} p
           JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
          WHERE p.post_type IN ('product', 'product_variation')
            AND p.post_status <> 'trash'
            AND m.meta_key LIKE %s
          ORDER BY p.ID ASC
          LIMIT 6000",
        $wpdb->esc_like('_sumo_pp_') . '%'
    ));

    $byId = [];
    foreach ((array) $rows as $r) {
        $id = (int) $r->ID;
        if (!isset($byId[$id])) {
            $byId[$id] = [
                'id'     => $id,
                'parent' => (int) $r->post_parent,
                'type'   => $r->post_type,
                'title'  => myvita_sumo_clean($r->post_title),
                'meta'   => [],
            ];
        }
        $byId[$id]['meta'][$r->meta_key] = myvita_sumo_clean(myvita_iw_stored(maybe_unserialize($r->meta_value)), (string) $r->meta_key);
    }

    return ['count' => count($byId), 'rows' => array_slice(array_values($byId), 0, 150)];
}

function myvita_sumo_collect(): array
{
    global $wpdb;

    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $found = [];
    foreach (get_plugins() as $file => $data) {
        if (stripos($file . $data['Name'], 'sumo') !== false) {
            $found[] = ['name' => $data['Name'], 'version' => $data['Version'], 'active' => is_plugin_active($file)];
        }
    }
    $out = [
        'about' => [
            'made_by'     => 'MyVitalAssistant plugin ' . MYVITA_VERSION . ' on ' . home_url(),
            'made_at'     => gmdate('c'),
            'note'        => 'Read only. A few example bookings, SUMO\'s own settings and records, and each product\'s own plan settings. No customer name, contact detail or user id is included; look it over before you send it.',
            'woocommerce' => defined('WC_VERSION') ? WC_VERSION : null,
        ],
        'plugins'     => $found,
        'options'     => [],
        'post_types'  => [],
        'tables'      => [],
        'products'    => [],
        'bookings'    => [],
    ];

    // 1. SUMO's options, by name. Values are cleaned; long lists are cut.
    $names = $wpdb->get_col($wpdb->prepare(
        "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s ORDER BY option_name LIMIT 400",
        $wpdb->esc_like('sumo') . '%',
        $wpdb->esc_like('_sumo') . '%'
    ));
    foreach ((array) $names as $name) {
        $out['options'][$name] = myvita_sumo_clean(myvita_iw_stored(get_option($name)), (string) $name);
    }

    // 2. SUMO's own post types: how many, and three whole examples of each.
    $types = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT post_type FROM {$wpdb->posts} WHERE post_type LIKE %s",
        '%' . $wpdb->esc_like('sumo') . '%'
    ));
    foreach ((array) $types as $type) {
        $count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s", $type));
        $items = [];
        foreach (get_posts(['post_type' => $type, 'post_status' => 'any', 'numberposts' => 3, 'orderby' => 'ID', 'order' => 'DESC', 'suppress_filters' => true]) as $item) {
            $items[] = [
                'id'       => $item->ID,
                'status'   => $item->post_status,
                'parent'   => $item->post_parent,
                'title'    => myvita_sumo_clean($item->post_title),
                'modified' => $item->post_modified_gmt,
                'meta'     => myvita_sumo_meta($item->ID),
            ];
        }
        $out['post_types'][$type] = ['count' => $count, 'examples' => $items];
    }

    // 3. SUMO's own tables: names, columns, row counts. Rows are not read.
    $tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', '%' . $wpdb->esc_like('sumo') . '%'));
    foreach ((array) $tables as $table) {
        $quoted = '`' . str_replace('`', '``', $table) . '`';
        $out['tables'][$table] = [
            'rows'    => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$quoted}"),
            'columns' => (array) $wpdb->get_col("SHOW COLUMNS FROM {$quoted}", 0),
        ];
    }

    // 3b. Each product's own plan settings (deposit rule, balance due date).
    $out['products'] = myvita_sumo_products();

    // 4. Example bookings: recent orders SUMO flagged, each with the orders
    //    that name it as their parent. Up to four that have children, then up
    //    to two that stand alone.
    if (function_exists('wc_get_orders')) {
        $flagged = wc_get_orders([
            'limit'      => 40,
            'orderby'    => 'date',
            'order'      => 'DESC',
            'meta_query' => [['key' => 'is_sumo_pp_order', 'compare' => 'EXISTS']],
        ]);
        $with = [];
        $alone = [];
        foreach ((array) $flagged as $order) {
            $children = wc_get_orders(['parent' => $order->get_id(), 'limit' => 12, 'orderby' => 'date', 'order' => 'ASC']);
            $row = ['booking' => myvita_sumo_order($order), 'children' => []];
            foreach ((array) $children as $child) {
                $row['children'][] = myvita_sumo_order($child);
            }
            if ($row['children'] && count($with) < 4) {
                $with[] = $row;
            } elseif (!$row['children'] && count($alone) < 2) {
                $alone[] = $row;
            }
        }
        $out['bookings'] = array_merge($with, $alone);
    }

    return $out;
}

add_action('admin_post_myvita_sumo_export', function (): void {
    if (!current_user_can('manage_options')) {
        wp_die('You need to be an administrator to do this.', '', ['response' => 403]);
    }
    check_admin_referer('myvita_sumo_export');
    $json = wp_json_encode(myvita_sumo_collect(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    $host = sanitize_file_name((string) wp_parse_url(home_url(), PHP_URL_HOST));
    nocache_headers();
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="myvitalassistant-sumo-' . $host . '-' . gmdate('Y-m-d') . '.json"');
    echo $json; // phpcs:ignore WordPress.Security.EscapeOutput -- a JSON download, not a page
    exit;
});

/** The card on the settings page, shown only where SUMO Payment Plans is active. */
function myvita_sumo_card(): void
{
    if (!current_user_can('manage_options') || !myvita_sumo_present()) {
        return;
    }
    ?>
    <h2>Payment plan details</h2>
    <p class="description" style="max-width:640px">
        Planning to take deposits and instalments through MyVitalAssistant instead? This downloads one file showing how your payment plans plugin stores a booking: its settings, its own records and a few example bookings with their deposit and balance orders. It is made on this site and handed to your browser: nothing is sent anywhere and nothing is changed. No customer name, contact detail or user id is included. Look it over before you send it to anyone.
    </p>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="myvita_sumo_export" />
        <?php wp_nonce_field('myvita_sumo_export'); ?>
        <?php submit_button('Download payment plan details', 'secondary', 'submit', false); ?>
    </form>
    <?php
}

/* -------------------------------------------------------------------------
 * Settings
 * ---------------------------------------------------------------------- */

add_action('admin_menu', function (): void {
    // A menu item of its own, wearing the MyVitalAssistant mark. The mark is a
    // full colour image shipped inside the plugin and drawn as a background of
    // fixed size (see the style below): WordPress recolours an SVG data URI to
    // grey, and an <img> icon is resized by themes and other plugins.
    add_menu_page('MyVitalAssistant', 'MyVitalAssistant', 'manage_options', MYVITA_SETTINGS_PAGE, 'myvita_settings_page', 'none', 59);
});

add_action('admin_enqueue_scripts', function (): void {
    wp_register_style('myvita-menu', false, [], MYVITA_VERSION);
    wp_enqueue_style('myvita-menu');
    $url = esc_url_raw(plugins_url('assets/menu-icon.png', __FILE__));
    wp_add_inline_style(
        'myvita-menu',
        '#adminmenu .toplevel_page_' . MYVITA_SETTINGS_PAGE . ' div.wp-menu-image{background:url("' . $url . '") no-repeat center center;background-size:20px 20px;}'
        . '#adminmenu .toplevel_page_' . MYVITA_SETTINGS_PAGE . ' div.wp-menu-image:before{content:"";}'
    );
});


// A Settings link on the plugin's own row of the Plugins screen, so the page is
// found where people look for it as well as under Settings.
add_filter('plugin_action_links_' . plugin_basename(__FILE__), function (array $links): array {
    if (!current_user_can('manage_options')) {
        return $links;
    }
    $url = admin_url('admin.php?page=' . MYVITA_SETTINGS_PAGE);
    array_unshift($links, '<a href="' . esc_url($url) . '">' . 'Settings' . '</a>');
    return $links;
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
    wp_unschedule_hook('myvita_resend_check');
    wp_unschedule_hook('myvita_trips_push');
    wp_unschedule_hook('myvita_trips_hourly');
    wp_unschedule_hook('myvita_backfill_tick');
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
        <?php settings_errors('myvita_tracking'); ?>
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
        <?php if (myvita_support_tools()) { myvita_iw_card(); myvita_sumo_card(); } ?>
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

/**
 * The checkout meta keys a person mapped on the Worker's settings page, which
 * are the ONLY extra order meta whose values may leave this site.
 *
 * Asked of the collector (`GET /order/field-keys`, same token as an order) and
 * kept for ten minutes. Nothing is sent when the answer is missing, late or
 * malformed: a failed lookup means no extra values, never a guess.
 */
function myvita_checkout_keys(): array
{
    $cached = get_transient('myvita_field_keys');
    if (is_array($cached)) {
        return $cached;
    }
    $options = myvita_options();
    if ($options['account'] === '' || $options['ingest'] === '') {
        return [];
    }
    $res = wp_remote_get(
        $options['origin'] . '/order/field-keys?a=' . rawurlencode($options['account']),
        [
            'headers' => ['Authorization' => 'Bearer ' . $options['ingest']],
            'timeout' => 2,
        ]
    );
    if (is_wp_error($res) || (int) wp_remote_retrieve_response_code($res) !== 200) {
        return [];
    }
    $body = json_decode((string) wp_remote_retrieve_body($res), true);
    $keys = [];
    if (is_array($body) && isset($body['resend'])) {
        myvita_note_resend($body['resend']);
    }
    if (is_array($body) && isset($body['keys']) && is_array($body['keys'])) {
        foreach ($body['keys'] as $k) {
            if (is_string($k) && preg_match('/^[A-Za-z0-9_\-. ]{1,100}$/', $k)) {
                $keys[] = $k;
            }
        }
    }
    set_transient('myvita_field_keys', $keys, 10 * MINUTE_IN_SECONDS);
    return $keys;
}

/**
 * PAST ORDERS, SENT AGAIN WHEN THE ACCOUNT ASKS.
 *
 * Orders sent before a checkout field was mapped carried none of its values,
 * which still sit in this store's database. The collector's answer to the
 * lookup above can carry `resend`, a moment (set when a mapping is saved with
 * automatic resend on, or when the owner presses the button there). When it
 * differs from the one this site last acted on, the history walk below runs
 * again from the first order. A redelivery overwrites by key, so nothing is
 * duplicated. The lookup also runs hourly on its own, so a site with no new
 * orders still notices.
 */
const MYVITA_RESEND_SEEN = 'myvita_resend_seen';

function myvita_note_resend($stamp): void
{
    if (!is_string($stamp) || !preg_match('/^\d{4}-\d{2}-\d{2}T[0-9:.]{8,14}Z$/', $stamp)) {
        return;
    }
    if (get_option(MYVITA_RESEND_SEEN, '') === $stamp) {
        return;
    }
    update_option(MYVITA_RESEND_SEEN, $stamp, false);
    $options = myvita_options();
    if ($options['account'] === '' || $options['ingest'] === '' || !myvita_sync_enabled('sync_orders') || !function_exists('wc_get_orders')) {
        return;
    }
    update_option(MYVITA_BACKFILL_OPTION, ['started' => time(), 'offset' => 0, 'sent' => 0, 'done' => 0], false);
    if (!wp_next_scheduled('myvita_backfill_tick')) {
        wp_schedule_single_event(time() + 30, 'myvita_backfill_tick');
    }
}

function myvita_resend_check(): void
{
    delete_transient('myvita_field_keys');
    myvita_checkout_keys();
}
add_action('myvita_resend_check', 'myvita_resend_check');
add_action('init', function (): void {
    if (!wp_next_scheduled('myvita_resend_check')) {
        wp_schedule_event(time() + 600, 'hourly', 'myvita_resend_check');
    }
});

/**
 * THE TRIPS THIS STORE HAS ON SALE, TOLD TO THE ACCOUNT.
 *
 * A form on the MyVitalAssistant side can ask "which trip are you interested
 * in" and offer the products that are for sale right now. For that the
 * account needs the store's product categories and its published products:
 * each product's title, its stock status and the ids of its categories. No
 * price, no description, no customer, nothing about an order. Only with the
 * order sync key, like the checkout field names. Sent when a product or a
 * category is added, changed, unpublished or removed (coalesced into one send
 * a minute later) and once an hour as a backstop; an unchanged list is not
 * sent again for a day. A failed send is simply tried at the next change or
 * the next hour.
 */
const MYVITA_TRIPS_HASH = 'myvita_trips_hash';

function myvita_trips_payload(): array
{
    $categories = [];
    $terms = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false, 'number' => 300]);
    if (is_array($terms)) {
        foreach ($terms as $term) {
            $categories[] = [
                'id'     => (int) $term->term_id,
                'name'   => (string) $term->name,
                'parent' => (int) $term->parent,
                'count'  => (int) $term->count,
            ];
        }
    }
    $trips = [];
    $ids = get_posts([
        'post_type'        => 'product',
        'post_status'      => 'publish',
        'numberposts'      => 500,
        'fields'           => 'ids',
        'orderby'          => 'title',
        'order'            => 'ASC',
        'suppress_filters' => true,
    ]);
    foreach ((array) $ids as $id) {
        $product = wc_get_product($id);
        if (!$product || $product->get_catalog_visibility() === 'hidden') {
            continue;
        }
        $trips[] = [
            'id'    => (int) $id,
            'title' => wp_strip_all_tags((string) $product->get_name()),
            'stock' => (string) $product->get_stock_status(),
            'cats'  => array_map('intval', (array) $product->get_category_ids()),
        ];
    }
    return ['categories' => $categories, 'trips' => $trips];
}

function myvita_push_trips(): void
{
    $options = myvita_options();
    if ($options['account'] === '' || $options['ingest'] === '' || !function_exists('wc_get_product')) {
        return;
    }
    $body = wp_json_encode(myvita_trips_payload());
    if (!is_string($body)) {
        return;
    }
    $hash = md5($body);
    $last = get_option(MYVITA_TRIPS_HASH, []);
    if (is_array($last) && ($last['hash'] ?? '') === $hash && (int) ($last['at'] ?? 0) > time() - DAY_IN_SECONDS) {
        return;
    }
    $res = wp_remote_post(
        $options['origin'] . '/order/trips?a=' . rawurlencode($options['account']),
        [
            'headers' => ['Authorization' => 'Bearer ' . $options['ingest'], 'Content-Type' => 'application/json'],
            'body'    => $body,
            'timeout' => 8,
        ]
    );
    if (!is_wp_error($res) && (int) wp_remote_retrieve_response_code($res) === 200) {
        update_option(MYVITA_TRIPS_HASH, ['hash' => $hash, 'at' => time()], false);
    }
}
add_action('myvita_trips_push', 'myvita_push_trips');

/** One send a minute after the last change, however many changes there were. */
function myvita_queue_trips_push(): void
{
    if (!wp_next_scheduled('myvita_trips_push')) {
        wp_schedule_single_event(time() + 60, 'myvita_trips_push');
    }
}
add_action('woocommerce_update_product', 'myvita_queue_trips_push');
add_action('woocommerce_new_product', 'myvita_queue_trips_push');
add_action('woocommerce_product_set_stock_status', 'myvita_queue_trips_push');
add_action('woocommerce_delete_product', 'myvita_queue_trips_push');
add_action('woocommerce_trash_product', 'myvita_queue_trips_push');
add_action('woocommerce_untrash_product', 'myvita_queue_trips_push');
add_action('created_product_cat', 'myvita_queue_trips_push');
add_action('edited_product_cat', 'myvita_queue_trips_push');
add_action('delete_product_cat', 'myvita_queue_trips_push');
add_action('transition_post_status', function ($new, $old, $post): void {
    if ($new !== $old && is_object($post) && $post->post_type === 'product') {
        myvita_queue_trips_push();
    }
}, 10, 3);
add_action('myvita_trips_hourly', 'myvita_push_trips');
add_action('init', function (): void {
    if (!wp_next_scheduled('myvita_trips_hourly')) {
        wp_schedule_event(time() + 900, 'hourly', 'myvita_trips_hourly');
    }
});

/**
 * The NAMES of the meta on an order (never the values), so the settings page
 * can list them instead of asking for each to be typed. Internal and
 * attribution keys are left out; at most 150 are sent.
 */
function myvita_order_meta_names(\WC_Order $order): array
{
    $names = [];
    foreach ($order->get_meta_data() as $m) {
        $k = (string) $m->key;
        if ($k === '' || strpos($k, '_wc_order_attribution_') === 0 || strpos($k, '_edit_') === 0) {
            continue;
        }
        if (preg_match('/^[A-Za-z0-9_\-. ]{1,100}$/', $k)) {
            $names[$k] = true;
        }
        if (count($names) >= 150) {
            break;
        }
    }
    return array_keys($names);
}

function myvita_order_payload(\WC_Order $order): array
{
    $lines = [];
    foreach ($order->get_items() as $item_id => $item) {
        $product = method_exists($item, 'get_product') ? $item->get_product() : null;
        $line = [
            'id'           => (int) $item_id,
            'name'         => (string) $item->get_name(),
            'sku'          => $product && method_exists($product, 'get_sku') ? (string) $product->get_sku() : '',
            'quantity'     => (int) $item->get_quantity(),
            'subtotal'     => (string) $item->get_subtotal(),
            'subtotal_tax' => (string) $item->get_subtotal_tax(),
        ];
        // The CRM product and tags chosen on the product's MyVitalAssistant
        // tab (or InfusedWoo's, which are read and never written).
        $crm = myvita_line_crm($product);
        if ($crm !== null) {
            $line['crm'] = $crm;
        }
        $lines[] = $line;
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
    // The allowlist plus the keys a person mapped on the settings page. Nothing
    // else crosses the wire: a passport number stays here unless mapped.
    foreach (array_values(array_unique(array_merge(myvita_order_meta_allowlist(), myvita_checkout_keys()))) as $key) {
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
        'meta_keys'     => myvita_order_meta_names($order),
        'line_items'    => $lines,
        'shipping_lines' => $shipping,
        'fee_lines'     => $fees,
        'coupon_lines'  => $coupons,
        'refunds'       => $refunds,
        'meta_data'     => $meta,
    ];
}

/* -------------------------------------------------------------------------
 * The MyVitalAssistant tab on a WooCommerce product and variation
 *
 * Which CRM product (or subscription plan) a sale of this product is, and
 * which tags the buyer gets once it is paid. The same two choices InfusedWoo's
 * own product tab holds, read from MyVitalAssistant's list of the CRM's
 * products, plans and tags rather than from the CRM itself, so this site never
 * holds a CRM credential.
 *
 * Order of use, the order InfusedWoo itself uses: a choice made here first,
 * then the fields InfusedWoo saved on the same product, then the SKU. A
 * variation's own choice wins over its product's for the CRM product, and the
 * tags are the product's plus the variation's.
 * ---------------------------------------------------------------------- */

const MYVITA_META_TYPE    = '_myvita_crm_type';
const MYVITA_META_PRODUCT = '_myvita_crm_product';
const MYVITA_META_PLAN    = '_myvita_crm_plan';
const MYVITA_META_TAGS    = '_myvita_crm_tags';

/** Digits only: a CRM id is a number, and anything else is not one. */
function myvita_crm_id($value): string
{
    if (!is_scalar($value)) {
        return '';
    }
    $text = trim((string) $value);
    return preg_match('/^[0-9]{1,12}$/', $text) === 1 ? $text : '';
}

/** A list of CRM ids, digits only, no blanks, no repeats, at most twenty. */
function myvita_crm_ids($value): array
{
    if (is_string($value) && $value !== '') {
        $value = [$value];
    }
    if (!is_array($value)) {
        return [];
    }
    $out = [];
    foreach ($value as $one) {
        $id = myvita_crm_id($one);
        if ($id !== '' && !in_array($id, $out, true)) {
            $out[] = $id;
        }
    }
    return array_slice($out, 0, 20);
}

/**
 * Whether the tab is offered: WooCommerce is here and this site is linked to an
 * account. The order sync key is NOT required: choices are saved on the site
 * and nothing leaves it until orders are switched on, and without the key the
 * pickers simply cannot look up names.
 */
function myvita_crm_tab_enabled(): bool
{
    if (!class_exists('WooCommerce') || !current_user_can('edit_products')) {
        return false;
    }
    $options = myvita_options();
    return $options['account'] !== '';
}

/** What this plugin saved on a product or variation. */
function myvita_crm_saved(int $post_id): array
{
    return [
        'type'    => get_post_meta($post_id, MYVITA_META_TYPE, true) === 'subscription' ? 'subscription' : 'product',
        'product' => myvita_crm_id(get_post_meta($post_id, MYVITA_META_PRODUCT, true)),
        'plan'    => myvita_crm_id(get_post_meta($post_id, MYVITA_META_PLAN, true)),
        'tags'    => myvita_crm_ids(get_post_meta($post_id, MYVITA_META_TAGS, true)),
    ];
}

/** What InfusedWoo saved on the same product, read and never written. */
function myvita_crm_infusedwoo(int $post_id): array
{
    $type = get_post_meta($post_id, 'infusionsoft_type', true);
    return [
        'type'    => $type === 'Subscription' ? 'subscription' : 'product',
        'product' => myvita_crm_id(get_post_meta($post_id, 'infusionsoft_product', true)),
        'plan'    => myvita_crm_id(get_post_meta($post_id, 'infusionsoft_sub', true)),
        'tags'    => myvita_crm_ids(get_post_meta($post_id, 'infusionsoft_tag', true)),
    ];
}

/**
 * The choice for one product or variation: ours when it has anything, else
 * InfusedWoo's, and where each came from.
 */
function myvita_crm_choice(int $post_id): array
{
    $mine = myvita_crm_saved($post_id);
    if ($mine['product'] !== '' || $mine['plan'] !== '' || $mine['tags']) {
        return $mine + ['from' => 'mva'];
    }
    $theirs = myvita_crm_infusedwoo($post_id);
    if ($theirs['product'] !== '' || $theirs['plan'] !== '' || $theirs['tags']) {
        return $theirs + ['from' => 'infusedwoo'];
    }
    return $mine + ['from' => ''];
}

/**
 * What an order line tells the collector about its CRM product, or null when
 * nothing was chosen anywhere and the SKU has to do.
 */
function myvita_line_crm($product): ?array
{
    if (!is_object($product) || !method_exists($product, 'get_id')) {
        return null;
    }
    $own    = myvita_crm_choice((int) $product->get_id());
    $parent = method_exists($product, 'get_parent_id') ? (int) $product->get_parent_id() : 0;
    $up     = $parent > 0 ? myvita_crm_choice($parent) : ['type' => 'product', 'product' => '', 'plan' => '', 'tags' => [], 'from' => ''];

    $product_id = $own['product'] !== '' ? $own['product'] : $up['product'];
    $plan_id    = $own['plan'] !== '' ? $own['plan'] : $up['plan'];
    $tags       = myvita_crm_ids(array_merge($up['tags'], $own['tags']));
    $from       = $own['from'] !== '' ? $own['from'] : $up['from'];
    if ($product_id === '' && $plan_id === '' && !$tags) {
        return null;
    }
    $out = [];
    if ($product_id !== '') {
        $out['product_id'] = $product_id;
    }
    if ($plan_id !== '') {
        $out['plan_id'] = $plan_id;
    }
    if ($tags) {
        $out['tag_ids'] = $tags;
    }
    if ($from !== '') {
        $out['from'] = $from;
    }
    return $out;
}

/**
 * Ask the collector for a page of the account's CRM products, plans or tags.
 * Read only, and only the account id and the access token this site was given
 * when it linked leave the site.
 */
function myvita_catalogue_fetch(array $query): array
{
    $options = myvita_options();
    if ($options['account'] === '' || $options['token'] === '') {
        return ['ok' => false];
    }
    $args = ['a' => $options['account'], 't' => $options['token']] + $query;
    $res  = wp_remote_get(
        $options['origin'] . '/wp/catalogue?' . http_build_query($args, '', '&'),
        ['timeout' => 8]
    );
    if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) {
        return ['ok' => false];
    }
    $body = json_decode((string) wp_remote_retrieve_body($res), true);
    return is_array($body) && !empty($body['ok']) ? $body : ['ok' => false];
}

/** The picker's data, shaped for selectWoo. */
add_action('wp_ajax_myvita_catalogue', function (): void {
    if (!current_user_can('edit_products')) {
        wp_send_json_error(null, 403);
    }
    check_ajax_referer('myvita_catalogue', 'nonce');
    $kind = isset($_GET['kind']) ? sanitize_key(wp_unslash($_GET['kind'])) : 'product';
    $kind = in_array($kind, ['product', 'plan', 'tag'], true) ? $kind : 'product';
    $query = ['kind' => $kind];
    if (isset($_GET['q'])) {
        $query['q'] = sanitize_text_field(wp_unslash($_GET['q']));
    }
    if (isset($_GET['page'])) {
        $query['page'] = max(1, (int) $_GET['page']);
    }
    if (isset($_GET['ids'])) {
        $query['ids'] = implode(',', myvita_crm_ids(explode(',', sanitize_text_field(wp_unslash($_GET['ids'])))));
    }
    if (isset($_GET['product'])) {
        $query['product'] = myvita_crm_id(wp_unslash($_GET['product']));
    }
    $body = myvita_catalogue_fetch($query);
    if (empty($body['ok'])) {
        wp_send_json(['results' => [], 'pagination' => ['more' => false], 'crm' => '']);
    }
    $names = ['keap' => 'Keap', 'ghl' => 'HighLevel'];
    $crm   = isset($body['crm'], $names[$body['crm']]) ? $names[$body['crm']] : '';
    wp_send_json([
        'results'    => isset($body['results']) && is_array($body['results']) ? $body['results'] : [],
        'pagination' => ['more' => !empty($body['more'])],
        'crm'        => $crm,
    ]);
});

add_filter('woocommerce_product_data_tabs', function (array $tabs): array {
    if (!myvita_crm_tab_enabled()) {
        return $tabs;
    }
    $tabs['myvita_crm'] = [
        'label'    => 'MyVitalAssistant',
        'target'   => 'myvita_crm_data',
        'class'    => ['show_if_simple', 'show_if_variable'],
        'priority' => 85,
    ];
    return $tabs;
});

/**
 * The pickers, the same for a product and for a variation. The saved choice is
 * drawn as bare ids, and a script fills in their names once the page is up,
 * so opening a product never waits on the collector.
 */
function myvita_crm_fields(array $choice, string $prefix, bool $variation): void
{
    $type = $choice['type'];
    ?>
    <div class="myvita-crm" data-variation="<?php echo $variation ? '1' : '0'; ?>">
        <?php if (!$variation) : ?>
            <p class="form-field">
                <label for="<?php echo esc_attr($prefix); ?>_type">Product or subscription?</label>
                <select id="<?php echo esc_attr($prefix); ?>_type" name="<?php echo esc_attr($prefix); ?>_type" class="myvita-type">
                    <option value="product"<?php selected($type, 'product'); ?>>Product</option>
                    <option value="subscription"<?php selected($type, 'subscription'); ?>>Subscription</option>
                </select>
            </p>
        <?php endif; ?>
        <p class="form-field">
            <label for="<?php echo esc_attr($prefix); ?>_product">Product being sold</label>
            <select id="<?php echo esc_attr($prefix); ?>_product" name="<?php echo esc_attr($prefix); ?>_product" class="myvita-pick" data-kind="product" data-placeholder="Leave empty to match by SKU" style="width:50%">
                <?php if ($choice['product'] !== '') : ?>
                    <option value="<?php echo esc_attr($choice['product']); ?>" selected="selected">#<?php echo esc_html($choice['product']); ?></option>
                <?php endif; ?>
            </select>
        </p>
        <?php if (!$variation) : ?>
            <p class="form-field myvita-plan-row"<?php echo $type === 'subscription' ? '' : ' style="display:none"'; ?>>
                <label for="<?php echo esc_attr($prefix); ?>_plan">Subscription plan</label>
                <select id="<?php echo esc_attr($prefix); ?>_plan" name="<?php echo esc_attr($prefix); ?>_plan" class="myvita-pick" data-kind="plan" data-placeholder="Choose the product first, then its plan" style="width:50%">
                    <?php if ($choice['plan'] !== '') : ?>
                        <option value="<?php echo esc_attr($choice['plan']); ?>" selected="selected">#<?php echo esc_html($choice['plan']); ?></option>
                    <?php endif; ?>
                </select>
            </p>
        <?php endif; ?>
        <p class="form-field">
            <label for="<?php echo esc_attr($prefix); ?>_tags">Tags to apply upon successful purchase</label>
            <select id="<?php echo esc_attr($prefix); ?>_tags" name="<?php echo esc_attr($prefix); ?>_tags[]" class="myvita-pick" data-kind="tag" multiple="multiple" data-placeholder="Search tags" style="width:50%">
                <?php foreach ($choice['tags'] as $tag_id) : ?>
                    <option value="<?php echo esc_attr($tag_id); ?>" selected="selected">#<?php echo esc_html($tag_id); ?></option>
                <?php endforeach; ?>
            </select>
        </p>
    </div>
    <?php
}

add_action('woocommerce_product_data_panels', function (): void {
    global $post;
    if (!myvita_crm_tab_enabled() || !$post) {
        return;
    }
    $choice = myvita_crm_choice((int) $post->ID);
    ?>
    <div id="myvita_crm_data" class="panel woocommerce_options_panel">
        <div class="options_group">
            <h4 style="padding:0 12px"><span class="myvita-crm-name">Your CRM</span></h4>
            <p class="description" style="padding:0 12px">Which product in your CRM this sells, and the tags a buyer gets once they have paid. With no product chosen here, the SKU is used.</p>
            <?php if ($choice['from'] === 'infusedwoo') : ?>
                <p style="padding:0 12px"><strong>These are filled in from InfusedWoo.</strong> Saving this product keeps them here.</p>
            <?php endif; ?>
            <?php wp_nonce_field('myvita_crm_save', 'myvita_crm_nonce'); ?>
            <?php myvita_crm_fields($choice, 'myvita_crm', false); ?>
        </div>
    </div>
    <?php
});

add_action('woocommerce_process_product_meta', function ($post_id): void {
    $post_id = (int) $post_id;
    if (!isset($_POST['myvita_crm_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['myvita_crm_nonce'])), 'myvita_crm_save')) {
        return;
    }
    if (!current_user_can('edit_post', $post_id)) {
        return;
    }
    $type = isset($_POST['myvita_crm_type']) && sanitize_key(wp_unslash($_POST['myvita_crm_type'])) === 'subscription' ? 'subscription' : 'product';
    update_post_meta($post_id, MYVITA_META_TYPE, $type);
    update_post_meta($post_id, MYVITA_META_PRODUCT, isset($_POST['myvita_crm_product']) ? myvita_crm_id(wp_unslash($_POST['myvita_crm_product'])) : '');
    update_post_meta($post_id, MYVITA_META_PLAN, $type === 'subscription' && isset($_POST['myvita_crm_plan']) ? myvita_crm_id(wp_unslash($_POST['myvita_crm_plan'])) : '');
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every value is reduced to digits by myvita_crm_ids
    $tags = isset($_POST['myvita_crm_tags']) ? myvita_crm_ids(wp_unslash($_POST['myvita_crm_tags'])) : [];
    update_post_meta($post_id, MYVITA_META_TAGS, $tags);
});

/** A variation's own choices: its CRM product and any extra tags. */
add_action('woocommerce_product_after_variable_attributes', function ($loop, $variation_data, $variation): void {
    if (!myvita_crm_tab_enabled() || !is_object($variation)) {
        return;
    }
    $choice = myvita_crm_choice((int) $variation->ID);
    ?>
    <div class="myvita-crm-variation">
        <p><strong>MyVitalAssistant</strong><?php echo $choice['from'] === 'infusedwoo' ? ' (filled in from InfusedWoo; saving keeps it here)' : ''; ?></p>
        <?php wp_nonce_field('myvita_crm_var_save', 'myvita_crm_var_nonce[' . (int) $loop . ']'); ?>
        <?php myvita_crm_fields($choice, 'myvita_crm_var_' . (int) $loop, true); ?>
    </div>
    <?php
}, 20, 3);

add_action('woocommerce_save_product_variation', function ($variation_id, $i): void {
    $variation_id = (int) $variation_id;
    $i            = (int) $i;
    $nonce        = isset($_POST['myvita_crm_var_nonce'][$i]) ? sanitize_text_field(wp_unslash($_POST['myvita_crm_var_nonce'][$i])) : '';
    if ($nonce === '' || !wp_verify_nonce($nonce, 'myvita_crm_var_save')) {
        return;
    }
    if (!current_user_can('edit_post', $variation_id)) {
        return;
    }
    $key = 'myvita_crm_var_' . $i;
    update_post_meta($variation_id, MYVITA_META_PRODUCT, isset($_POST[$key . '_product']) ? myvita_crm_id(wp_unslash($_POST[$key . '_product'])) : '');
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every value is reduced to digits by myvita_crm_ids
    update_post_meta($variation_id, MYVITA_META_TAGS, isset($_POST[$key . '_tags']) ? myvita_crm_ids(wp_unslash($_POST[$key . '_tags'])) : []);
}, 10, 2);

/** The pickers' script, only on the product editor. */
add_action('admin_enqueue_scripts', function ($hook): void {
    if (!in_array($hook, ['post.php', 'post-new.php'], true) || !myvita_crm_tab_enabled()) {
        return;
    }
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen || $screen->post_type !== 'product') {
        return;
    }
    wp_enqueue_script('selectWoo');
    $cfg = wp_json_encode([
        'url'   => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('myvita_catalogue'),
    ]);
    $js = <<<'JS'
(function ($) {
    var cfg = __CFG__;
    function productOf($el) {
        return $el.closest('.myvita-crm').find('select[data-kind="product"]').val() || '';
    }
    function showCrm(name) {
        if (name) { $('.myvita-crm-name').text(name); }
    }
    function nameThem($el) {
        var ids = $el.val();
        if (!ids || !ids.length) { return; }
        ids = $.isArray(ids) ? ids : [ids];
        $.getJSON(cfg.url, {
            action: 'myvita_catalogue', nonce: cfg.nonce, kind: $el.data('kind'),
            ids: ids.join(','), product: productOf($el)
        }, function (d) {
            showCrm(d && d.crm);
            $.each((d && d.results) || [], function (_, row) {
                $el.find('option').filter(function () { return this.value === String(row.id); }).text(row.text);
            });
            $el.trigger('change.select2');
        });
    }
    function start(scope) {
        $(scope).find('select.myvita-pick').each(function () {
            var $el = $(this);
            if ($el.data('myvitaStarted')) { return; }
            $el.data('myvitaStarted', 1);
            $el.selectWoo({
                allowClear: true,
                width: '50%',
                placeholder: $el.data('placeholder') || '',
                tags: true,
                createTag: function (p) {
                    var t = $.trim(p.term);
                    return /^[0-9]{1,12}$/.test(t) ? { id: t, text: t + ' (id)' } : null;
                },
                ajax: {
                    url: cfg.url, dataType: 'json', delay: 250,
                    data: function (p) {
                        return { action: 'myvita_catalogue', nonce: cfg.nonce, kind: $el.data('kind'), q: p.term || '', page: p.page || 1, product: productOf($el) };
                    },
                    processResults: function (d) {
                        showCrm(d && d.crm);
                        return { results: (d && d.results) || [], pagination: { more: !!(d && d.pagination && d.pagination.more) } };
                    }
                }
            });
            nameThem($el);
        });
    }
    $(function () {
        start(document);
        $('#woocommerce-product-data').on('change', '.myvita-type', function () {
            $('.myvita-plan-row').toggle($(this).val() === 'subscription');
        });
    });
    $(document.body).on('woocommerce_variations_loaded', function () { start(document); });
})(jQuery);
JS;
    wp_add_inline_script('selectWoo', str_replace('__CFG__', (string) $cfg, $js));
});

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
        echo '<details style="margin-top:1.5em"><summary><strong>Troubleshooting: form capture activity</strong></summary><p>No captures yet. Submit any form on the site and it appears here.</p></details>';
        return;
    }
    echo '<details style="margin-top:1.5em"><summary><strong>Troubleshooting: form capture activity</strong></summary>';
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
    echo '</tbody></table></details>';
}
