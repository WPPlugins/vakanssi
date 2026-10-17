<?php
/**
 * Keeps per-visitor responses out of full-page caches.
 *
 * `nocache_headers()` only tells browsers and well-behaved proxies. The common
 * WordPress page-cache plugins (WP Rocket, W3 Total Cache, WP Super Cache,
 * LiteSpeed Cache and others) key off the `DONOTCACHEPAGE` constant instead,
 * so a response that carries a one-person token, a nonce or a download must
 * define it before the page is stored.
 *
 * Call this only for those responses. Never globally: the public careers and
 * job pages are meant to be cached.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Page-cache bypass helper.
 */
final class PageCache {

	/**
	 * Mark the current response as uncacheable.
	 *
	 * @return void
	 */
	public static function bypass() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page-cache plugins' documented constant.
		}
	}
}
