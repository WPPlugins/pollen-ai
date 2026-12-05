<?php
/**
 * Pollen uninstall cleanup — removes every option and transient the plugin
 * created. Enrichment lives in pollen_* product meta written by the Pollen
 * service over the WC REST API; that data belongs to the merchant's catalog
 * and is deliberately left in place (deleting it would strip structured data
 * the merchant may still be serving).
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('pollen_enable_jsonld');
delete_option('pollen_enable_llms_txt');
delete_option('pollen_enable_mcp_card');
delete_option('pollen_enable_webmcp');
delete_option('pollen_enable_analytics');
delete_option('pollen_enable_details');
delete_option('pollen_enable_poppy');
delete_option('pollen_poppy_stale');
delete_option('pollen_llms_txt_stale');
delete_option('pollen_mcp_card_stale');
delete_option('pollen_cache_adapter');

delete_transient('pollen_llms_txt_cache');
delete_transient('pollen_webmcp_token');
delete_transient('pollen_mcp_card_cache');
delete_transient('pollen_poppy_cache');
delete_transient('pollen_gsv_tag');
delete_transient('pollen_enriched_count');
