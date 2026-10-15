<?php
/**
 * Resolve the real client IP, honoring an opt-in trusted-proxy mode.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Central client-IP resolver used by rate-limiting, audit, and captcha.
 *
 * Everything this returns is spent on an anti-abuse boundary: the per-IP apply
 * throttle, the site-wide burst backstop, the CV-download limiter, the captcha
 * `remoteip`, and the audit log. So the question this class answers is not "what
 * address would be nicest to display" but "which address can an anonymous
 * submitter NOT choose for themselves". A forwarded header the sender picks is
 * worth nothing: a fresh value per request is a fresh rate-limit bucket, and the
 * only throttle on the plugin's one anonymous write path then enforces nothing.
 *
 * Three rules follow from that.
 *
 * **1. Nothing forwarded is read unless the operator opted in.** `proxy_mode`
 * (Settings, "Visitor IP source") defaults to `off`, which returns `REMOTE_ADDR`
 * and ignores every header. Unchanged.
 *
 * **2. The immediate peer must be a proxy we trust before its header counts.**
 * In `cloudflare` mode the header is believed only when the connection actually
 * arrived from a Cloudflare edge address ({@see CLOUDFLARE_RANGES}) or from a
 * proxy the operator declared. Otherwise anybody on the internet could send
 * `CF-Connecting-IP: <anything>` straight to the origin and mint themselves an
 * unlimited supply of buckets. In `forwarded` mode the peer IS the reverse proxy
 * the operator said sits in front of the site, so it is trusted by definition
 * and the ordinary single-proxy install needs no configuration at all.
 *
 * **3. The value taken from `X-Forwarded-For` is the right-most untrusted hop.**
 * Each proxy APPENDS the address it saw, so entries to the left of the first
 * untrusted one are whatever the client chose to send. Walking from the right
 * and stopping at the first hop that is not a declared proxy is the only reading
 * an attacker cannot lengthen at will. (If every hop is a declared proxy, the
 * chain vouches for the left-most entry, so that is the client.) The previous
 * left-most reading returned the attacker's own first list entry verbatim.
 *
 * ## Declaring extra proxies
 *
 * A site behind a CDN AND a load balancer, or behind Cloudflare AND a local
 * reverse proxy, has more than one hop in front of it. Declare them either way:
 *
 *     // wp-config.php — array or comma-separated string, IPs or CIDR ranges.
 *     define( 'VAKANSSI_TRUSTED_PROXIES', array( '10.0.0.0/8', '192.0.2.7' ) );
 *
 *     // or, from a plugin / mu-plugin:
 *     add_filter( 'vakanssi/http/trusted_proxies', function ( $proxies, $mode ) {
 *         $proxies[] = '10.0.0.0/8';
 *         return $proxies;
 *     }, 10, 2 );
 *
 * When the peer is not trusted the forwarded headers are ignored and
 * `REMOTE_ADDR` is used, so the limiter keeps working (bucketed by the proxy)
 * rather than failing open. Site Health's "Visitor IP source" test reports that
 * state explicitly, because silently bucketing an entire site into one address
 * is exactly the kind of degradation nobody notices.
 */
final class ClientIp {

	/**
	 * Cloudflare's published edge ranges, which are the only addresses a
	 * genuine `CF-Connecting-IP` header can arrive from.
	 *
	 * Kept as data rather than fetched: this runs on the public apply path, and
	 * a network call there would be both a latency cost and a fail-open risk.
	 * The list changes rarely; `VAKANSSI_TRUSTED_PROXIES` and
	 * `vakanssi/http/trusted_proxies` are the supported way to add an address
	 * this list has not caught up with yet.
	 *
	 * @var string[]
	 */
	const CLOUDFLARE_RANGES = array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	);

	/**
	 * Best-effort real client IP.
	 *
	 * Default mode ('off') returns REMOTE_ADDR and ignores forwarded headers —
	 * those are only trusted when the site owner opts in AND the request
	 * actually arrived from a proxy we trust, because they are client-spoofable
	 * otherwise. See the class docblock.
	 *
	 * @return string Validated IP, or '' when none is determinable.
	 */
	public static function current() {
		$mode = (string) vakanssi_setting( 'proxy_mode', 'off' );
		$peer = self::remote_addr();
		$ip   = '';

		if ( 'off' !== $mode && self::peer_is_trusted( $peer, $mode ) ) {
			if ( 'cloudflare' === $mode && ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
				$ip = self::clean( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) );
			} elseif ( 'forwarded' === $mode && ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
				$ip = self::forwarded_client( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ), self::trusted_proxies( $mode ) );
			}
		}

		if ( '' === $ip ) {
			$ip = $peer;
		}

		/**
		 * Filter the resolved client IP.
		 *
		 * @param string $ip   Resolved IP (may be '').
		 * @param string $mode Active proxy_mode ('off', 'cloudflare', or 'forwarded').
		 */
		return (string) apply_filters( 'vakanssi/http/client_ip', $ip, $mode );
	}

	/**
	 * Whether the machine that opened this connection is a proxy whose
	 * forwarded headers may be believed.
	 *
	 * `forwarded` mode trusts the peer: choosing that mode is the operator
	 * stating that a reverse proxy fronts this site, and the peer is that
	 * proxy. Requiring them to also name its address would break every site
	 * that upgrades into this code, and it would buy nothing — an attacker who
	 * can reach the origin directly is the peer, so any set that includes the
	 * peer includes them too. The declared set therefore only ever extends the
	 * chain, for the hops FURTHER out that this site cannot observe.
	 *
	 * `cloudflare` mode never trusts the peer implicitly. The whole point is
	 * that `CF-Connecting-IP` means something only from a Cloudflare edge, and
	 * unlike a reverse proxy on your own network those addresses are knowable,
	 * so its set is always non-empty ({@see CLOUDFLARE_RANGES}).
	 *
	 * @param string $peer REMOTE_ADDR, already validated.
	 * @param string $mode Active proxy_mode.
	 * @return bool
	 */
	public static function peer_is_trusted( $peer, $mode ) {
		if ( '' === (string) $peer ) {
			return false;
		}

		if ( 'forwarded' === $mode ) {
			return true;
		}

		return self::matches_any( (string) $peer, self::trusted_proxies( $mode ) );
	}

	/**
	 * The proxies whose forwarded headers this site believes, as IPs or CIDR
	 * ranges.
	 *
	 * @param string $mode Active proxy_mode.
	 * @return string[]
	 */
	public static function trusted_proxies( $mode ) {
		$declared = array();

		if ( defined( 'VAKANSSI_TRUSTED_PROXIES' ) ) {
			$raw      = constant( 'VAKANSSI_TRUSTED_PROXIES' );
			$declared = is_array( $raw ) ? $raw : explode( ',', (string) $raw );
		}

		$list = ( 'cloudflare' === $mode )
			? array_merge( self::CLOUDFLARE_RANGES, $declared )
			: $declared;

		/**
		 * Filters the proxies whose forwarded client-IP headers are believed.
		 *
		 * Entries are IPv4/IPv6 addresses or CIDR ranges. In `cloudflare` mode
		 * the list arrives pre-seeded with the published edge ranges; return a
		 * narrower list to override them entirely.
		 *
		 * Adding an address here means "a request arriving FROM this address
		 * has a trustworthy forwarded header", so only ever list infrastructure
		 * you control or contract with. It is not a list of clients.
		 *
		 * @since 0.33.40
		 *
		 * @param string[] $proxies Trusted proxy addresses / CIDR ranges.
		 * @param string   $mode    Active proxy_mode ('cloudflare' or 'forwarded').
		 */
		$list = (array) apply_filters( 'vakanssi/http/trusted_proxies', $list, $mode );

		$out = array();
		foreach ( $list as $entry ) {
			if ( ! is_string( $entry ) && ! is_numeric( $entry ) ) {
				continue;
			}
			$entry = trim( (string) $entry );
			if ( '' !== $entry ) {
				$out[] = $entry;
			}
		}

		return $out;
	}

	/**
	 * The validated direct connection address.
	 *
	 * @return string Valid IP or ''.
	 */
	private static function remote_addr() {
		if ( empty( $_SERVER['REMOTE_ADDR'] ) ) {
			return '';
		}

		return self::clean( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) );
	}

	/**
	 * Sanitize + validate a single IP candidate.
	 *
	 * @param string $raw Raw header value.
	 * @return string Valid IP or ''.
	 */
	private static function clean( $raw ) {
		$ip = sanitize_text_field( $raw );
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * The right-most entry of an X-Forwarded-For list that is not a trusted
	 * proxy: the closest hop whose address the chain actually observed rather
	 * than merely relayed.
	 *
	 * A hop that does not parse as an IP ends the walk. Everything to its left
	 * is unverifiable once the chain is broken, and crediting it would hand the
	 * choice of bucket back to whoever wrote the malformed entry. Returning ''
	 * from here falls back to REMOTE_ADDR, which is the old behaviour for a
	 * malformed header.
	 *
	 * @param string   $raw     Raw header value.
	 * @param string[] $trusted Trusted proxy addresses / CIDR ranges.
	 * @return string Valid IP or ''.
	 */
	private static function forwarded_client( $raw, array $trusted ) {
		$hops   = array_reverse( explode( ',', (string) $raw ) );
		$client = '';

		foreach ( $hops as $hop ) {
			$ip = self::clean( trim( (string) $hop ) );
			if ( '' === $ip ) {
				break;
			}

			// Kept as the answer for the "every hop was a declared proxy" case,
			// where the outermost trusted proxy wrote the left-most entry and
			// the chain therefore vouches for it.
			$client = $ip;

			if ( ! self::matches_any( $ip, $trusted ) ) {
				break;
			}
		}

		return $client;
	}

	/**
	 * Whether an IP matches any entry of a trusted-proxy list.
	 *
	 * @param string   $ip      Validated IP.
	 * @param string[] $ranges  IPs or CIDR ranges.
	 * @return bool
	 */
	private static function matches_any( $ip, array $ranges ) {
		foreach ( $ranges as $range ) {
			if ( self::in_range( $ip, $range ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an IP falls inside a single IP or CIDR range, for both families.
	 *
	 * Compares packed addresses, so an IPv4 entry can never match an IPv6
	 * address (their packed forms differ in length) and abbreviated IPv6
	 * notations compare equal to their expanded forms.
	 *
	 * @param string $ip    Validated IP.
	 * @param string $range IP or CIDR range.
	 * @return bool
	 */
	private static function in_range( $ip, $range ) {
		$slash  = strpos( $range, '/' );
		$subnet = ( false === $slash ) ? $range : substr( $range, 0, $slash );

		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) || ! filter_var( $subnet, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		$packed_ip     = inet_pton( $ip );
		$packed_subnet = inet_pton( $subnet );

		if ( false === $packed_ip || false === $packed_subnet || strlen( $packed_ip ) !== strlen( $packed_subnet ) ) {
			return false;
		}

		if ( false === $slash ) {
			return $packed_ip === $packed_subnet;
		}

		$bits = (int) substr( $range, $slash + 1 );
		$max  = strlen( $packed_ip ) * 8;

		if ( $bits < 0 || $bits > $max ) {
			return false;
		}

		$whole = intdiv( $bits, 8 );
		$rest  = $bits % 8;

		if ( $whole > 0 && substr( $packed_ip, 0, $whole ) !== substr( $packed_subnet, 0, $whole ) ) {
			return false;
		}

		if ( 0 === $rest ) {
			return true;
		}

		$mask = chr( ( 0xFF << ( 8 - $rest ) ) & 0xFF );

		return ( $packed_ip[ $whole ] & $mask ) === ( $packed_subnet[ $whole ] & $mask );
	}
}
