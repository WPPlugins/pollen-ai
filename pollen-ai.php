<?php
/**
 * Plugin Name: Pollen AI by Elytron Labs
 * Plugin URI: https://pollen.elytron.in
 * Description: Make your WooCommerce store agent-ready. Pollen enriches your catalog with AI, scores every product for agent readiness, and serves your store to AI agents (ChatGPT, Claude, Perplexity) — this plugin renders the enriched data on your storefront and connects your store in one click.
 * Version: 1.7.1
 * Author: Elytron Labs
 * Author URI: https://elytron.in
 * License: GPLv2 or later
 * Text Domain: pollen-ai
 * Requires at least: 6.3
 * Requires PHP: 7.4
 * WC requires at least: 7.0
 */

// No `Requires Plugins: woocommerce` header on purpose: the hard dependency
// block reads as "plugin doesn't work" anywhere WooCommerce isn't preinstalled.
// The plugin activates on any site and walks the user to WooCommerce itself
// (notice + guided settings screen); every WC call is runtime-guarded.

defined('ABSPATH') || exit;

define('POLLEN_VERSION', '1.7.1');
define('POLLEN_APP_URL', 'https://pollen.elytron.in');
define('POLLEN_LLMS_CACHE_KEY', 'pollen_llms_txt_cache');
define('POLLEN_LLMS_CACHE_TTL', 12 * HOUR_IN_SECONDS);

// HPOS / feature compatibility declaration.
add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

/* ─────────────────────────────────────────────────────────────────────────
 * WooCommerce dependency: activate anywhere, guide — never block
 * ──────────────────────────────────────────────────────────────────────── */

/**
 * Best next step toward a working WooCommerce, for the current user's caps:
 * install it, activate it, or ask an admin. Returns { url, label } or null.
 */
function pollen_wc_setup_action() {
    if (class_exists('WooCommerce')) {
        return null;
    }
    $installed = file_exists(WP_PLUGIN_DIR . '/woocommerce/woocommerce.php');
    if ($installed && current_user_can('activate_plugins')) {
        return array(
            'url'   => wp_nonce_url(self_admin_url('plugins.php?action=activate&plugin=woocommerce%2Fwoocommerce.php'), 'activate-plugin_woocommerce/woocommerce.php'),
            'label' => __('Activate WooCommerce', 'pollen-ai'),
        );
    }
    if (!$installed && current_user_can('install_plugins')) {
        return array(
            'url'   => wp_nonce_url(self_admin_url('update.php?action=install-plugin&plugin=woocommerce'), 'install-plugin_woocommerce'),
            'label' => __('Install WooCommerce', 'pollen-ai'),
        );
    }
    return null;
}

add_action('admin_notices', function () {
    if (class_exists('WooCommerce')) {
        return;
    }
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if ($screen && 'settings_page_pollen' === $screen->id) {
        return; // the settings page carries its own guided banner
    }
    $action = pollen_wc_setup_action();
    ?>
    <div class="notice notice-warning">
        <p>
            <strong>Pollen:</strong>
            <?php esc_html_e('Pollen makes your WooCommerce catalog readable by AI agents, and WooCommerce is not active on this site yet.', 'pollen-ai'); ?>
            <?php if ($action) : ?>
                <a href="<?php echo esc_url($action['url']); ?>"><?php echo esc_html($action['label']); ?></a>
            <?php else : ?>
                <?php esc_html_e('Ask a site administrator to install and activate WooCommerce.', 'pollen-ai'); ?>
            <?php endif; ?>
        </p>
    </div>
    <?php
});

/* ─────────────────────────────────────────────────────────────────────────
 * 1. Enriched Schema.org Product JSON-LD
 *
 * Pollen writes its enriched schema to the pollen_schema_org_jsonld product
 * meta at write-back time. We print it in <head> on single product pages —
 * ADDITIONAL to any theme/SEO-plugin schema (parsers merge JSON-LD blocks;
 * Pollen's block carries the enriched attributes the basic ones lack).
 * ──────────────────────────────────────────────────────────────────────── */

add_action('wp_head', function () {
    if ('yes' !== get_option('pollen_enable_jsonld', 'yes')) {
        return;
    }
    if (!function_exists('is_product') || !is_product()) {
        return;
    }
    global $post;
    if (!$post) {
        return;
    }
    $raw = get_post_meta($post->ID, 'pollen_schema_org_jsonld', true);
    if (empty($raw)) {
        return;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return;
    }
    echo "\n<!-- Pollen enriched Product schema -->\n";
    // Security: escape <, >, & (JSON_HEX_TAG|JSON_HEX_AMP) and keep default
    // slash-escaping (do NOT use JSON_UNESCAPED_SLASHES) so no product-derived
    // content can break out of the <script> tag via </script> or an injected tag.
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON_HEX_TAG|JSON_HEX_AMP make wp_json_encode safe inside <script> (no tag breakout).
    echo '<script type="application/ld+json">'
        . wp_json_encode($decoded, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE)
        . "</script>\n";
}, 20);

/* ─────────────────────────────────────────────────────────────────────────
 * 1a. Purge page cache when Pollen writes back
 *
 * Write-back updates product meta over the WC REST API, which does NOT bump
 * the post itself — so page caches (LiteSpeed etc.) keep serving the page
 * from BEFORE enrichment and the new JSON-LD never reaches agents (root-caused
 * live on bae6, 2026-07-13). When any pollen_* meta changes, purge that
 * product's cache. LiteSpeed listens on `litespeed_purge_post`; for other
 * cache plugins, `clean_post_cache` covers WP's own layer.
 * ──────────────────────────────────────────────────────────────────────── */
$pollen_purge_on_meta = function ($meta_id, $post_id, $meta_key) {
    if (strpos((string) $meta_key, 'pollen_') !== 0) {
        return;
    }
    if (get_post_type($post_id) !== 'product') {
        return;
    }
    do_action('litespeed_purge_post', $post_id); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- firing LiteSpeed Cache's own purge hook, not defining ours
    clean_post_cache($post_id);
};
add_action('updated_post_meta', $pollen_purge_on_meta, 10, 3);
add_action('added_post_meta', $pollen_purge_on_meta, 10, 3);

/* ─────────────────────────────────────────────────────────────────────────
 * 1b. Google site-verification tag
 *
 * Pollen provisions the store's Google Merchant Center listing under its own
 * aggregator account, so the merchant never logs into Google. To prove the
 * merchant owns this domain, Pollen issues a google-site-verification token and
 * this plugin serves it in <head>. Fetched from Pollen and cached 12h; the tag
 * is only printed once a token exists (i.e. after "Enable Google discovery").
 * ──────────────────────────────────────────────────────────────────────── */

add_action('wp_head', function () {
    $tag = get_transient('pollen_gsv_tag');
    if (false === $tag) {
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        $res = wp_remote_get(POLLEN_APP_URL . '/store/' . rawurlencode($host) . '/gsv', ['timeout' => 8]);
        if (!is_wp_error($res) && 200 === wp_remote_retrieve_response_code($res)) {
            $tag = trim(wp_remote_retrieve_body($res)); // Google returns the FULL meta tag
        } else {
            $tag = ''; // 204/none or unreachable → nothing to print
        }
        // Cache a real tag for 12h, but a "none yet" result only briefly so a
        // store that just enabled Google discovery serves its tag within minutes
        // (not up to 12h later).
        set_transient('pollen_gsv_tag', $tag, empty($tag) ? 15 * MINUTE_IN_SECONDS : 12 * HOUR_IN_SECONDS);
    }
    // Google's Site Verification getToken (META method) returns the full
    // <meta google-site-verification> tag; print it verbatim. Guard: only emit
    // if it matches exactly that tag, so we never inject arbitrary markup.
    if (!empty($tag) && preg_match('#^<meta name="google-site-verification" content="[A-Za-z0-9_\-]+"\s*/?>$#', $tag)) {
        echo "\n" . $tag . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- validated exact-match meta tag
    }
}, 5);

/* ─────────────────────────────────────────────────────────────────────────
 * 1c. WebMCP origin-trial token (merchant-supplied)
 *
 * A merchant who wants WebMCP live for their shoppers TODAY registers a Chrome
 * origin-trial token for their OWN domain and pastes it into the Pollen
 * dashboard. We fetch it (cached) and emit <meta http-equiv="origin-trial"> as
 * early in <head> as possible, which enables navigator.modelContext for their
 * visitors during Chrome's trial. Without a token the bundled bridge simply
 * no-ops until Chrome ships the API unflagged.
 * Guide: https://pollen.elytron.in/guides/webmcp
 * ──────────────────────────────────────────────────────────────────────── */

add_action('wp_head', function () {
    if ('yes' !== get_option('pollen_enable_webmcp', 'yes')) {
        return;
    }
    $token = get_transient('pollen_webmcp_token');
    if (false === $token) {
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        $res = wp_remote_get(POLLEN_APP_URL . '/store/' . rawurlencode($host) . '/webmcp-token', ['timeout' => 8]);
        if (!is_wp_error($res) && 200 === wp_remote_retrieve_response_code($res)) {
            $token = trim(wp_remote_retrieve_body($res));
        } else {
            $token = ''; // 204/none or unreachable
        }
        // Real token cached 1h so a renewal propagates within the hour; a
        // "none yet" result only 15 min so newly-added tokens go live quickly.
        set_transient('pollen_webmcp_token', $token, empty($token) ? 15 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS);
    }
    // Chrome origin-trial tokens are a base64 blob. Validate the shape (no markup
    // chars can pass) before emitting, then escape for the attribute.
    if (!empty($token) && preg_match('#^[A-Za-z0-9+/=_.\-]{40,}$#', $token)) {
        echo "\n" . '<meta http-equiv="origin-trial" content="' . esc_attr($token) . '">' . "\n";
    }
}, 2);

/* ─────────────────────────────────────────────────────────────────────────
 * 2. llms.txt
 *
 * Serves /llms.txt from Pollen's generated version (built from the enriched
 * catalog, refreshed as the catalog changes; advertises the store's agent
 * API endpoint). Cached locally for 12h; if Pollen is unreachable we serve
 * the last cached copy. A physical llms.txt file in the web root wins —
 * the request never reaches WordPress in that case.
 * ──────────────────────────────────────────────────────────────────────── */

add_action('init', function () {
    if ('yes' !== get_option('pollen_enable_llms_txt', 'yes')) {
        return;
    }
    $path = wp_parse_url(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'] ?? '')), PHP_URL_PATH);
    if ($path !== '/llms.txt') {
        return;
    }

    $body = get_transient(POLLEN_LLMS_CACHE_KEY);
    if (false === $body) {
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        $res = wp_remote_get(
            POLLEN_APP_URL . '/store/' . rawurlencode($host) . '/llms.txt',
            ['timeout' => 8]
        );
        if (!is_wp_error($res) && 200 === wp_remote_retrieve_response_code($res)) {
            $body = wp_remote_retrieve_body($res);
            set_transient(POLLEN_LLMS_CACHE_KEY, $body, POLLEN_LLMS_CACHE_TTL);
            // Keep a stale copy (no expiry) for outage fallback.
            update_option('pollen_llms_txt_stale', $body, false);
        } else {
            $body = get_option('pollen_llms_txt_stale', '');
        }
    }

    if (empty($body)) {
        return; // fall through to WP's normal 404 handling
    }
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    echo $body; // phpcs:ignore WordPress.Security.EscapeOutput -- plain-text passthrough
    exit;
}, 1);

/* ─────────────────────────────────────────────────────────────────────────
 * 2b. MCP discovery — /.well-known/mcp-server-card
 *
 * Serves the store's MCP server card (SEP-2127 draft shape) on the
 * merchant's OWN domain, pointing agents at the Pollen-hosted per-store MCP
 * endpoint. The pointer lives on the store; the server lives on Pollen —
 * same model as MX records. Cached like llms.txt with a stale fallback.
 * ──────────────────────────────────────────────────────────────────────── */

add_action('init', function () {
    if ('yes' !== get_option('pollen_enable_mcp_card', 'yes')) {
        return;
    }
    $path = wp_parse_url(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'] ?? '')), PHP_URL_PATH);
    if ($path !== '/.well-known/mcp-server-card') {
        return;
    }

    $body = get_transient('pollen_mcp_card_cache');
    if (false === $body) {
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        $res = wp_remote_get(
            POLLEN_APP_URL . '/store/' . rawurlencode($host) . '/mcp-server-card.json',
            ['timeout' => 8]
        );
        if (!is_wp_error($res) && 200 === wp_remote_retrieve_response_code($res)) {
            $body = wp_remote_retrieve_body($res);
            set_transient('pollen_mcp_card_cache', $body, POLLEN_LLMS_CACHE_TTL);
            update_option('pollen_mcp_card_stale', $body, false);
        } else {
            $body = get_option('pollen_mcp_card_stale', '');
        }
    }

    if (empty($body)) {
        return; // fall through to WP's normal 404 handling
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    header('Access-Control-Allow-Origin: *');
    echo $body; // phpcs:ignore WordPress.Security.EscapeOutput -- JSON passthrough from Pollen
    exit;
}, 1);

/* ─────────────────────────────────────────────────────────────────────────
 * 2c2. Multi-item cart handoff — /?pollen_cart=ID:QTY,ID:QTY
 *
 * The multi-item half of Pollen's cart handoff for AI agents. WooCommerce
 * core only supports one item per ?add-to-cart request; this endpoint lets
 * an agent hand a shopper ONE link that loads a whole cart and lands on
 * checkout. IDs are product ids (simple products) or variation ids —
 * exactly what Pollen's product feed publishes as g:id.
 *
 * Same trust model as core add-to-cart URLs: public, no auth, only
 * purchasable products land, quantities are capped, and WooCommerce
 * enforces stock/price at checkout as always.
 * ──────────────────────────────────────────────────────────────────────── */

add_action('wp_loaded', function () {
    if (empty($_GET['pollen_cart'])) {
        return;
    }
    if (!function_exists('WC') || null === WC()->cart) {
        return; // WooCommerce inactive - fall through to the homepage
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public storefront link, same model as WooCommerce's own ?add-to-cart
    $spec = sanitize_text_field(wp_unslash($_GET['pollen_cart']));
    if (!preg_match('/^\d+:\d+(,\d+:\d+)*$/', $spec)) {
        return; // malformed - ignore rather than error
    }

    // Guests need a session cookie for the cart to survive the redirect.
    if (WC()->session && !WC()->session->has_session()) {
        WC()->session->set_customer_session_cookie(true);
    }

    $added = 0;
    foreach (array_slice(explode(',', $spec), 0, 25) as $line) {
        list($id, $qty) = array_map('absint', explode(':', $line));
        if (!$id) {
            continue;
        }
        $qty     = max(1, min($qty, 99));
        $product = wc_get_product($id);
        if (!$product || !$product->is_purchasable()) {
            continue;
        }
        if ($product->is_type('variation')) {
            $added += WC()->cart->add_to_cart($product->get_parent_id(), $qty, $id) ? 1 : 0;
        } else {
            $added += WC()->cart->add_to_cart($id, $qty) ? 1 : 0;
        }
    }

    // Everything landed -> straight to checkout. Anything skipped (out of
    // stock, unpublished) -> cart page so the shopper sees what made it.
    $target = ($added > 0 && $added === count(explode(',', $spec)))
        ? wc_get_checkout_url()
        : wc_get_cart_url();
    wp_safe_redirect($target);
    exit;
}, 30);

/* ─────────────────────────────────────────────────────────────────────────
 * 2c. WebMCP bridge + discovery hint
 *
 * Loads Pollen's WebMCP bridge script on the frontend: when the visitor's
 * browser has an agent that speaks WebMCP (navigator.modelContext — Chrome
 * origin trial, Gemini-in-Chrome), the store's enriched catalog tools are
 * registered as page tools. The script feature-detects and no-ops elsewhere;
 * it's served by Pollen so tool definitions (and the Chrome origin-trial
 * token) update without a plugin release. Also prints a <link> hint at the
 * store's MCP endpoint for crawlers that look for one.
 * ──────────────────────────────────────────────────────────────────────── */

add_action('wp_enqueue_scripts', function () {
    if ('yes' !== get_option('pollen_enable_webmcp', 'yes')) {
        return;
    }
    $host = wp_parse_url(home_url(), PHP_URL_HOST);
    // Bundled bridge script (shipped IN the plugin, never downloaded). It reads
    // the store's per-store MCP endpoint from the inline config below and, only
    // in browsers that support WebMCP (navigator.modelContext), fetches the
    // tool LIST (JSON data) from that endpoint and registers the tools. No
    // remote code is loaded or executed.
    wp_enqueue_script(
        'pollen-webmcp',
        plugins_url('assets/webmcp.js', __FILE__),
        [],
        POLLEN_VERSION,
        ['in_footer' => true, 'strategy' => 'async']
    );
    $cfg = ['mcpUrl' => POLLEN_APP_URL . '/mcp/store/' . rawurlencode($host)];
    wp_add_inline_script(
        'pollen-webmcp',
        'window.POLLEN_WEBMCP=' . wp_json_encode($cfg) . ';',
        'before'
    );
});

add_action('wp_head', function () {
    if ('yes' !== get_option('pollen_enable_webmcp', 'yes')) {
        return;
    }
    $host = wp_parse_url(home_url(), PHP_URL_HOST);
    $mcp = POLLEN_APP_URL . '/mcp/store/' . rawurlencode($host);
    echo "\n" . '<link rel="mcp-server" href="' . esc_url($mcp) . '" />' . "\n";
}, 6);

/* Discovery links for index-gated retrievers (ChatGPT et al. only retrieve
 * what their crawler has seen; unlinked files are invisible). rel=alternate
 * from <head> is the established llms.txt linking pattern - machine-visible,
 * invisible to shoppers. */
add_action('wp_head', function () {
    if ('yes' === get_option('pollen_enable_llms_txt', 'yes')) {
        echo '<link rel="alternate" type="text/plain" title="llms.txt" href="' . esc_url(home_url('/llms.txt')) . '" />' . "\n";
    }
    if ('yes' === get_option('pollen_enable_mcp_card', 'yes')) {
        echo '<link rel="alternate" type="application/json" title="MCP server card" href="' . esc_url(home_url('/.well-known/mcp-server-card')) . '" />' . "\n";
    }
}, 6);

/* ─────────────────────────────────────────────────────────────────────────
 * 2a. AI-crawler analytics
 *
 * When an AI crawler/agent (GPTBot, ClaudeBot, PerplexityBot, …) fetches a
 * frontend page, report the hit to Pollen so the dashboard can show which
 * agents are reading the store. Also counts referral clicks: a human landing
 * here from chatgpt.com / perplexity.ai / claude.ai etc. is reported as
 * "referral:<host>". Fire-and-forget ('blocking' => false, 1s timeout) and
 * wrapped defensively — this must never affect page render.
 * ──────────────────────────────────────────────────────────────────────── */

// Substring (case-insensitive) → canonical bot name. Order matters:
// more specific tokens first (Meta-ExternalFetcher before meta-externalagent,
// Claude-SearchBot before ClaudeBot).
//
// Two classes matter downstream (the dashboard splits them):
//   CRAWL    — training/indexing bots: the piping works, AI systems ingest you.
//   RETRIEVE — user-initiated fetches: an AI pulled your store to answer a
//              LIVE question. That's the signal that converts.
//
// The KEYS double as the user-agent fragments registered with page-cache
// plugins (cache adapter below) so bot requests always reach PHP.
function pollen_ai_bot_table() {
    return [
        // OpenAI
        'GPTBot'                => 'gptbot',           // crawl (training)
        'OAI-SearchBot'         => 'oai-searchbot',    // crawl (search index)
        'ChatGPT-User'          => 'chatgpt-user',     // RETRIEVE
        // Anthropic
        'Claude-SearchBot'      => 'claude-searchbot', // crawl (search index)
        'ClaudeBot'             => 'claudebot',        // crawl (training)
        'Claude-User'           => 'claude-user',      // RETRIEVE
        'anthropic-ai'          => 'anthropic',        // crawl (legacy UA)
        // Perplexity
        'PerplexityBot'         => 'perplexitybot',    // crawl (index)
        'Perplexity-User'       => 'perplexity-user',  // RETRIEVE
        // Meta
        'Meta-ExternalFetcher'  => 'meta-fetch',       // RETRIEVE
        'meta-externalagent'    => 'meta',             // crawl (AI training/index)
        // Google
        'Google-CloudVertexBot' => 'google-vertex',    // crawl (Vertex AI grounding)
        'Google-Extended'       => 'google-extended',  // crawl (Gemini training)
        'GoogleOther'           => 'googleother',      // crawl
        // Others
        'MistralAI-User'        => 'mistral-user',     // RETRIEVE (Le Chat)
        'DuckAssistBot'         => 'duckassist',       // RETRIEVE (DuckAssist answers)
        'Amazonbot'             => 'amazonbot',        // crawl (Alexa/Rufus)
        'Applebot-Extended'     => 'applebot',         // crawl (Apple Intelligence)
        'Bytespider'            => 'bytespider',       // crawl (ByteDance/Doubao)
        'cohere-ai'             => 'cohere',           // crawl
        'CCBot'                 => 'ccbot',            // crawl (Common Crawl → many models)
    ];
}

function pollen_detect_ai_bot($user_agent) {
    foreach (pollen_ai_bot_table() as $needle => $canonical) {
        if (false !== stripos($user_agent, $needle)) {
            return $canonical;
        }
    }
    return null;
}

function pollen_detect_ai_referral($referer) {
    $host = wp_parse_url($referer, PHP_URL_HOST);
    if (empty($host)) {
        return null;
    }
    $host = strtolower($host);
    $ai_hosts = [
        'chatgpt.com',
        'chat.openai.com',
        'gemini.google.com',
        'perplexity.ai',
        'claude.ai',
        'copilot.microsoft.com',
    ];
    return in_array($host, $ai_hosts, true) ? 'referral:' . $host : null;
}

add_action('template_redirect', function () {
    try {
        if ('yes' !== get_option('pollen_enable_analytics', 'yes')) {
            return;
        }
        if (is_admin() || wp_doing_ajax() || wp_doing_cron()) {
            return;
        }

        $bot = pollen_detect_ai_bot(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'] ?? '')));
        if (null === $bot) {
            $bot = pollen_detect_ai_referral(sanitize_text_field(wp_unslash($_SERVER['HTTP_REFERER'] ?? '')));
        }
        if (null === $bot) {
            return;
        }

        $path = wp_parse_url(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'] ?? '/')), PHP_URL_PATH);
        wp_remote_post(POLLEN_APP_URL . '/api/crawler-hit', [
            'blocking' => false, // fire-and-forget; response is never read
            'timeout'  => 1,
            'headers'  => ['Content-Type' => 'application/json'],
            'body'     => wp_json_encode([
                'site' => wp_parse_url(home_url(), PHP_URL_HOST),
                'bot'  => $bot,
                'path' => is_string($path) && '' !== $path ? $path : '/',
            ]),
        ]);
    } catch (\Throwable $e) {
        // Analytics must never break the storefront — swallow everything.
    }
}, 1);

/* ─────────────────────────────────────────────────────────────────────────
 * 2b. Cache adapter: keep AI bots countable behind full-page caches
 *
 * Full-page caches serve HTML without executing PHP, so the crawler counter
 * above never runs on cache HITs (live-proven on bae6: LiteSpeed served
 * ChatGPT's fetches from cache and the dashboard logged nothing). Fix:
 * register our AI user-agent fragments as cache EXCLUSIONS through each
 * cache plugin's own API. Bots (roughly 20 requests/day) always reach PHP
 * and get counted; human visitors keep the full-speed cache. Zero merchant
 * configuration.
 *
 * Host-level caches (managed-WP Varnish, Cloudflare APO) are out of reach
 * from a plugin; the settings page states that honestly.
 * ──────────────────────────────────────────────────────────────────────── */

function pollen_cache_adapter_fragments() {
    return array_keys(pollen_ai_bot_table());
}

function pollen_cache_adapter_engine() {
    if (defined('LSCWP_V') || class_exists('\\LiteSpeed\\Core')) {
        return 'litespeed';
    }
    if (defined('WP_ROCKET_VERSION')) {
        return 'wp-rocket';
    }
    if (function_exists('w3tc_config')) {
        return 'w3tc';
    }
    if (function_exists('wp_cache_setting')) {
        return 'wp-super-cache';
    }
    return 'none';
}

// WP Rocket reads reject-UA through this filter when (re)generating its
// config file; registered unconditionally, inert without WP Rocket.
add_filter('rocket_cache_reject_ua', function ($ua) {
    return array_values(array_unique(array_merge((array) $ua, pollen_cache_adapter_fragments())));
});

function pollen_lscwp_read_exc_ua() {
    $cur = get_option('litespeed.conf.cache-exc_useragents', []);
    if (!is_array($cur)) {
        $cur = array_filter(array_map('trim', explode("\n", (string) $cur)));
    }
    return $cur;
}

function pollen_register_cache_exclusions() {
    $engine = pollen_cache_adapter_engine();
    $frag = pollen_cache_adapter_fragments();
    $state = ['engine' => $engine, 'registered' => false, 'version' => POLLEN_VERSION, 'at' => time()];
    try {
        if ('litespeed' === $engine && class_exists('\\LiteSpeed\\Conf') && method_exists('\\LiteSpeed\\Conf', 'cls')) {
            $merged = array_values(array_unique(array_merge(pollen_lscwp_read_exc_ua(), $frag)));
            \LiteSpeed\Conf::cls()->update_confs(['cache-exc_useragents' => $merged]);
            $state['registered'] = true;
        } elseif ('wp-rocket' === $engine) {
            if (function_exists('rocket_generate_config_file')) {
                rocket_generate_config_file();
                $state['registered'] = true;
            }
            if (function_exists('flush_rocket_htaccess')) {
                flush_rocket_htaccess();
            }
        } elseif ('w3tc' === $engine) {
            $config = w3tc_config();
            $cur = (array) $config->get_array('pgcache.reject.ua');
            $config->set('pgcache.reject.ua', array_values(array_unique(array_merge($cur, $frag))));
            $config->save();
            $state['registered'] = true;
        } elseif ('wp-super-cache' === $engine) {
            global $cache_rejected_user_agents;
            $cur = (array) $cache_rejected_user_agents;
            wp_cache_setting('cache_rejected_user_agents', array_values(array_unique(array_merge($cur, $frag))));
            $state['registered'] = true;
        }
    } catch (\Throwable $e) {
        $state['error'] = $e->getMessage();
    }
    update_option('pollen_cache_adapter', $state, false);
}

register_activation_hook(__FILE__, 'pollen_register_cache_exclusions');

// Re-register when the plugin version or the active cache engine changes
// (covers plugin updates and merchants switching cache plugins).
add_action('admin_init', function () {
    $state = get_option('pollen_cache_adapter', []);
    if (!is_array($state)
        || ($state['version'] ?? '') !== POLLEN_VERSION
        || ($state['engine'] ?? '') !== pollen_cache_adapter_engine()) {
        pollen_register_cache_exclusions();
    }
}, 20);

/* ─────────────────────────────────────────────────────────────────────────
 * 3. Admin page — Settings → Pollen
 * ──────────────────────────────────────────────────────────────────────── */

add_action('admin_menu', function () {
    add_options_page('Pollen', 'Pollen', 'manage_options', 'pollen', 'pollen_render_settings_page');
});

function pollen_sanitize_toggle($value) {
    return 'yes' === $value ? 'yes' : 'no';
}

add_action('admin_init', function () {
    $args = ['type' => 'string', 'sanitize_callback' => 'pollen_sanitize_toggle', 'default' => 'yes'];
    register_setting('pollen', 'pollen_enable_jsonld', $args);
    register_setting('pollen', 'pollen_enable_llms_txt', $args);
    register_setting('pollen', 'pollen_enable_mcp_card', $args);
    register_setting('pollen', 'pollen_enable_webmcp', $args);
    register_setting('pollen', 'pollen_enable_analytics', $args);
});

function pollen_connected_product_count() {
    $count = get_transient('pollen_enriched_count');
    if (false === $count) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- simple COUNT on postmeta for the admin settings page; result cached below.
        $count = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = 'pollen_enriched_at'"
        );
        set_transient('pollen_enriched_count', $count, 5 * MINUTE_IN_SECONDS);
    }
    return (int) $count;
}

function pollen_render_settings_page() {
    if (!current_user_can('manage_options')) {
        return;
    }
    $host = wp_parse_url(home_url(), PHP_URL_HOST);
    $enriched = pollen_connected_product_count();
    $connect_url = POLLEN_APP_URL . '/wc/auth/connect';
    $mcp_url = POLLEN_APP_URL . '/mcp/store/' . rawurlencode($host);
    ?>
    <div class="wrap">
        <h1>Pollen</h1>
        <p>Make your store discoverable, recommendable, and buyable by AI agents.</p>

        <?php if (!class_exists('WooCommerce')) : ?>
            <?php $wc_action = pollen_wc_setup_action(); ?>
            <div class="notice notice-warning inline"><p>
                <?php esc_html_e('Pollen enriches and serves a WooCommerce catalog, and WooCommerce is not active on this site yet. Set it up first — Pollen takes over from there.', 'pollen-ai'); ?>
            </p></div>
            <?php if ($wc_action) : ?>
                <p><a href="<?php echo esc_url($wc_action['url']); ?>" class="button button-primary">
                    <?php echo esc_html($wc_action['label']); ?>
                </a></p>
            <?php else : ?>
                <p><?php esc_html_e('Ask a site administrator to install and activate WooCommerce, then come back here to connect.', 'pollen-ai'); ?></p>
            <?php endif; ?>
        <?php elseif ($enriched > 0) : ?>
            <div class="notice notice-success inline"><p>
                <strong><?php echo esc_html($enriched); ?> products</strong> carry Pollen enrichment.
                Your agent API endpoint: <code><?php echo esc_html($mcp_url); ?></code>
            </p></div>
        <?php else : ?>
            <div class="notice notice-warning inline"><p>
                No enriched products found yet. Connect your store to Pollen to start -
                one click, no API keys to copy.
            </p></div>
            <p><a href="<?php echo esc_url($connect_url); ?>" class="button button-primary" target="_blank" rel="noopener">
                Connect to Pollen
            </a></p>
        <?php endif; ?>

        <?php
        $adapter = get_option('pollen_cache_adapter', []);
        $engine = is_array($adapter) ? ($adapter['engine'] ?? 'none') : 'none';
        $registered = is_array($adapter) && !empty($adapter['registered']);
        $engine_names = [
            'litespeed' => 'LiteSpeed Cache',
            'wp-rocket' => 'WP Rocket',
            'w3tc' => 'W3 Total Cache',
            'wp-super-cache' => 'WP Super Cache',
        ];
        ?>
        <p style="color:#646970;">
            <?php if ($registered) : ?>
                AI visit counting: cache exclusions active via
                <?php echo esc_html($engine_names[$engine] ?? $engine); ?>.
                AI agents always reach the counter; human visitors keep the full-speed cache.
            <?php elseif ('none' === $engine) : ?>
                AI visit counting: no page-cache plugin detected, every AI visit is counted.
            <?php else : ?>
                AI visit counting: your cache plugin
                (<?php echo esc_html($engine_names[$engine] ?? $engine); ?>) could not be
                configured automatically. AI visits to cached pages may be undercounted.
            <?php endif; ?>
        </p>

        <form method="post" action="options.php">
            <?php settings_fields('pollen'); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">Enriched product schema</th>
                    <td><label>
                        <input type="checkbox" name="pollen_enable_jsonld" value="yes"
                            <?php checked(get_option('pollen_enable_jsonld', 'yes'), 'yes'); ?> />
                        Print Pollen's enriched Schema.org JSON-LD on product pages
                        (what AI crawlers read to understand your products)
                    </label></td>
                </tr>
                <tr>
                    <th scope="row">llms.txt</th>
                    <td><label>
                        <input type="checkbox" name="pollen_enable_llms_txt" value="yes"
                            <?php checked(get_option('pollen_enable_llms_txt', 'yes'), 'yes'); ?> />
                        Serve <code>/llms.txt</code> generated from your enriched catalog
                        (guides AI crawlers; advertises your agent API)
                    </label></td>
                </tr>
                <tr>
                    <th scope="row">MCP discovery card</th>
                    <td><label>
                        <input type="checkbox" name="pollen_enable_mcp_card" value="yes"
                            <?php checked(get_option('pollen_enable_mcp_card', 'yes'), 'yes'); ?> />
                        Serve <code>/.well-known/mcp-server-card</code> so agents inspecting your
                        domain find your agent API endpoint
                    </label></td>
                </tr>
                <tr>
                    <th scope="row">WebMCP</th>
                    <td><label>
                        <input type="checkbox" name="pollen_enable_webmcp" value="yes"
                            <?php checked(get_option('pollen_enable_webmcp', 'yes'), 'yes'); ?> />
                        Serve the in-browser WebMCP bridge (lets Chrome's in-browser AI agents
                        use your catalog tools) - no effect on browsers without it
                    </label>
                    <p class="description">
                        Want it live for shoppers now? Add a free Chrome origin-trial token in your
                        <a href="<?php echo esc_url(POLLEN_APP_URL . '/wc/dashboard?view=surfaces'); ?>" target="_blank" rel="noopener">Pollen dashboard</a>.
                        Step-by-step guide: <a href="<?php echo esc_url(POLLEN_APP_URL . '/guides/webmcp'); ?>" target="_blank" rel="noopener">pollen.elytron.in/guides/webmcp</a>.
                        Otherwise it turns on automatically when Chrome ships WebMCP.
                    </p></td>
                </tr>
                <tr>
                    <th scope="row">AI visit analytics</th>
                    <td><label>
                        <input type="checkbox" name="pollen_enable_analytics" value="yes"
                            <?php checked(get_option('pollen_enable_analytics', 'yes'), 'yes'); ?> />
                        Report AI crawler visits and AI-assistant referrals to your Pollen
                        dashboard (bot name and page path only; never visitor personal data)
                    </label></td>
                </tr>
            </table>
            <?php submit_button(); ?>
        </form>
    </div>
    <?php
}

/* Deactivation: clear the llms.txt cache and remove our cache exclusions. */
register_deactivation_hook(__FILE__, function () {
    delete_transient(POLLEN_LLMS_CACHE_KEY);
    $frag = pollen_cache_adapter_fragments();
    try {
        $engine = pollen_cache_adapter_engine();
        if ('litespeed' === $engine && class_exists('\\LiteSpeed\\Conf') && method_exists('\\LiteSpeed\\Conf', 'cls')) {
            $rest = array_values(array_diff(pollen_lscwp_read_exc_ua(), $frag));
            \LiteSpeed\Conf::cls()->update_confs(['cache-exc_useragents' => $rest]);
        } elseif ('w3tc' === $engine && function_exists('w3tc_config')) {
            $config = w3tc_config();
            $config->set('pgcache.reject.ua', array_values(array_diff((array) $config->get_array('pgcache.reject.ua'), $frag)));
            $config->save();
        } elseif ('wp-super-cache' === $engine && function_exists('wp_cache_setting')) {
            global $cache_rejected_user_agents;
            wp_cache_setting('cache_rejected_user_agents', array_values(array_diff((array) $cache_rejected_user_agents, $frag)));
        } elseif ('wp-rocket' === $engine && function_exists('rocket_generate_config_file')) {
            // Our filter disappears with the plugin; regenerate to drop the UAs.
            rocket_generate_config_file();
        }
    } catch (\Throwable $e) {
        // best effort cleanup
    }
    delete_option('pollen_cache_adapter');
});
