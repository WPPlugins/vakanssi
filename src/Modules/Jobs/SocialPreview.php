<?php
/**
 * Link previews (Open Graph) for single job pages.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Support\PlainText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gives a job link a title, description and image when it is pasted into
 * LinkedIn, Slack, Facebook or X.
 *
 * Without an SEO plugin a job page printed no Open Graph tags at all, so a
 * shared link showed a bare URL. With one, the plugin prints the tags but a
 * job usually has no image for it to use: jobs do not support featured images
 * unless a site adds them. So:
 *
 * - no Open Graph printer active: print the tags here;
 * - one is active: print nothing (two sets of tags would compete), and only
 *   offer our image to Yoast, Rank Math or All in One SEO when they found none.
 *
 * `vakanssi/jobs/social_preview` returning false turns all of it off.
 */
class SocialPreview {

	/**
	 * Longest description, in characters (not bytes).
	 */
	const DESCRIPTION_LENGTH = 200;

	/**
	 * SEO-plugin detector, injected so tests can swap it (a defined constant
	 * cannot be undefined again; see CareersPageCanonical::$seo).
	 *
	 * @var SeoCoexistence
	 */
	private $seo;

	/**
	 * Constructor.
	 *
	 * @param SeoCoexistence|null $seo SEO-plugin detector.
	 */
	public function __construct( ?SeoCoexistence $seo = null ) {
		$this->seo = $seo ? $seo : new SeoCoexistence();
	}

	/**
	 * Hook registration. The vendor hooks never fire without their plugin.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_head', array( $this, 'print_tags' ), 5 );
		// Yoast 28.2 src/generators/open-graph-image-generator.php:103 runs this
		// after the job's own image and before the post-type and site defaults.
		add_filter( 'wpseo_add_opengraph_additional_images', array( $this, 'yoast_image' ) );
		// Rank Math 1.0.282 includes/opengraph/class-image.php:339, same position.
		add_action( 'rank_math/opengraph/facebook/add_additional_images', array( $this, 'rank_math_image' ) );
		add_action( 'rank_math/opengraph/twitter/add_additional_images', array( $this, 'rank_math_image' ) );
		// AIOSEO 5.0.5.1 app/Common/Social/Output.php:103 and :147, after its own
		// image, which already fell back to its default (Image.php:113-115).
		add_filter( 'aioseo_facebook_tags', array( $this, 'aioseo_tags' ) );
		add_filter( 'aioseo_twitter_tags', array( $this, 'aioseo_tags' ) );
	}

	/**
	 * Print the tags when no other Open Graph printer is active.
	 *
	 * The og:type is `website`: a job is not an `article`, which carries
	 * article:author and article:published_time semantics nobody reads here.
	 *
	 * @return void
	 */
	public function print_tags() {
		$post = $this->job();
		if ( ! $post || $this->seo->seo_plugin_active() || false !== has_action( 'wp_head', 'jetpack_og_tags' ) ) {
			return;
		}

		$url   = wp_get_canonical_url( $post );
		$image = $this->image( $post );
		$tags  = array(
			'og:type'        => 'website',
			'og:title'       => PlainText::from_html( wp_strip_all_tags( get_the_title( $post ) ) ),
			'og:description' => self::description( $post ),
			'og:url'         => $url ? $url : get_permalink( $post ),
			'og:site_name'   => PlainText::from_html( get_bloginfo( 'name' ) ),
		);
		if ( $image ) {
			$tags['og:image']        = $image['url'];
			$tags['og:image:width']  = $image['width'] ? (string) $image['width'] : '';
			$tags['og:image:height'] = $image['height'] ? (string) $image['height'] : '';
		}
		$tags['twitter:card'] = $image && $image['width'] >= 1200 ? 'summary_large_image' : 'summary';

		foreach ( $tags as $property => $content ) {
			if ( '' === (string) $content ) {
				continue;
			}
			printf(
				'<meta %1$s="%2$s" content="%3$s" />' . "\n",
				0 === strpos( $property, 'twitter:' ) ? 'name' : 'property',
				esc_attr( $property ),
				in_array( $property, array( 'og:url', 'og:image' ), true ) ? esc_url( $content ) : esc_attr( $content )
			);
		}
	}

	/**
	 * Yoast: add our image when Yoast has none of its own and none coming.
	 *
	 * Yoast's later steps fill an empty container from a post-type image
	 * (whatever answers the `Yoast\WP\SEO\open_graph_image*_post` filters,
	 * src/helpers/open-graph/values-helper.php:64 and :83; free Yoast hooks
	 * neither) and then the site default (`wpseo_social` og_default_image_id /
	 * og_default_image, src/generators/open-graph-image-generator.php:178-193).
	 * Both are the owner's choice, so either one being possible means we stay
	 * out. Checked with has_filter(), not run: what those filters would answer
	 * belongs to whoever hooks them.
	 *
	 * @param mixed $container Yoast\WP\SEO\Values\Open_Graph\Images.
	 * @return mixed
	 */
	public function yoast_image( $container ) {
		$social = get_option( 'wpseo_social' );
		$owned  = ( is_array( $social ) && ( ! empty( $social['og_default_image_id'] ) || ! empty( $social['og_default_image'] ) ) )
			|| has_filter( 'Yoast\WP\SEO\open_graph_image_id_post' )
			|| has_filter( 'Yoast\WP\SEO\open_graph_image_post' );
		$this->add_to( $container, $owned );

		return $container;
	}

	/**
	 * Rank Math: same, unless its site default image (`titles.open_graph_image_id`,
	 * class-image.php:352) is set.
	 *
	 * @param mixed $container RankMath\OpenGraph\Image.
	 * @return void
	 */
	public function rank_math_image( $container ) {
		$titles = get_option( 'rank-math-options-titles' );
		$this->add_to( $container, is_array( $titles ) && ! empty( $titles['open_graph_image_id'] ) );
	}

	/**
	 * All in One SEO: fill og:image / twitter:image when AIOSEO left it empty.
	 * AIOSEO escapes every value on output (app/Common/Views/main/social.php).
	 *
	 * @param mixed $meta Tag name => content.
	 * @return mixed
	 */
	public function aioseo_tags( $meta ) {
		if ( ! is_array( $meta ) ) {
			return $meta;
		}
		// Only AIOSEO's Twitter set carries twitter:card (Output.php:119).
		$key   = isset( $meta['twitter:card'] ) ? 'twitter:image' : 'og:image';
		$job   = empty( $meta[ $key ] ) ? $this->job() : null;
		$image = $job ? $this->image( $job ) : null;
		if ( ! $image ) {
			return $meta;
		}

		$meta[ $key ] = esc_url_raw( $image['url'] );
		if ( 'og:image' === $key ) {
			$meta['og:image:width']  = $image['width'];
			$meta['og:image:height'] = $image['height'];
		}

		return $meta;
	}

	/**
	 * Hand our image to a Yoast or Rank Math image container that has none.
	 *
	 * @param mixed $container   Vendor image container.
	 * @param bool  $site_default Whether the vendor will fill it itself.
	 * @return void
	 */
	private function add_to( $container, $site_default ) {
		if ( $site_default || ! is_object( $container ) || ! method_exists( $container, 'has_images' ) || ! method_exists( $container, 'add_image_by_id' ) || $container->has_images() ) {
			return;
		}
		$job   = $this->job();
		$image = $job ? $this->image( $job ) : null;
		if ( $image ) {
			$container->add_image_by_id( $image['id'] );
		}
	}

	/**
	 * The job this request is the page of, when previews are on for it.
	 *
	 * @return \WP_Post|null
	 */
	private function job() {
		if ( is_admin() || ! is_singular( JobPostType::POST_TYPE ) ) {
			return null;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}

		/**
		 * Whether Vakanssi adds link-preview tags (and offers its image to SEO
		 * plugins) for a job page.
		 *
		 * @param bool     $enabled Default true.
		 * @param \WP_Post $post    The job.
		 */
		return apply_filters( 'vakanssi/jobs/social_preview', true, $post ) ? $post : null;
	}

	/**
	 * First image of: the job's featured image (only where jobs support one),
	 * the company logo (Settings → General), the site icon.
	 *
	 * @param \WP_Post $post Job.
	 * @return array{id: int, url: string, width: int, height: int}|null
	 */
	public function image( \WP_Post $post ) {
		$ids = array(
			post_type_supports( JobPostType::POST_TYPE, 'thumbnail' ) ? (int) get_post_thumbnail_id( $post ) : 0,
			absint( vakanssi_setting( 'company_logo_id', 0 ) ),
			(int) get_option( 'site_icon' ),
		);
		foreach ( array_filter( $ids ) as $id ) {
			// Raster formats only: link previews do not render an SVG logo,
			// so skip it and try the next source. Not wp_attachment_is_image():
			// that accepts any image/* type, SVG included.
			if ( ! in_array( get_post_mime_type( $id ), array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ), true ) ) {
				continue;
			}
			$src = wp_get_attachment_image_src( $id, 'full' );
			if ( $src && ! empty( $src[0] ) ) {
				return array(
					'id'     => $id,
					'url'    => (string) $src[0],
					'width'  => (int) $src[1],
					'height' => (int) $src[2],
				);
			}
		}

		return null;
	}

	/**
	 * Plain-text summary: the excerpt, else the body, cut at a word near
	 * {@see DESCRIPTION_LENGTH} characters. Built with the JSON-LD's
	 * {@see JobPostingSchema::description_html()}, which runs no shortcode,
	 * block callback or `the_content` (unsafe on wp_head; see its notes).
	 * Empty for a password-protected job, whose body is not public.
	 *
	 * @param \WP_Post $post Job.
	 * @return string
	 */
	public static function description( \WP_Post $post ) {
		if ( '' !== (string) $post->post_password ) {
			return '';
		}
		// A closed job whose page shows only the closed notice: the preview
		// must not publish what the page hides.
		if ( JobEligibility::hides_description( $post->ID, ( new JobFields() )->closing_date( $post->ID ) ) ) {
			return '';
		}
		$text = self::plain( $post->post_excerpt );
		if ( '' === $text ) {
			$text = self::plain( $post->post_content );
		}
		if ( mb_strlen( $text, 'UTF-8' ) <= self::DESCRIPTION_LENGTH ) {
			return $text;
		}

		$cut = mb_substr( $text, 0, self::DESCRIPTION_LENGTH, 'UTF-8' );
		// Drop the half word at the end. preg_* returns null on bad UTF-8.
		$word = preg_replace( '/\s+\S*$/u', '', $cut );
		$cut  = null !== $word && '' !== $word ? $word : $cut;

		// An ASCII-only mask is byte-safe: no UTF-8 continuation byte is ASCII.
		return rtrim( $cut, ' ,.;:-' ) . "\u{2026}";
	}

	/**
	 * Visible text of a job body or excerpt, blocks separated by a space.
	 *
	 * @param string $raw Stored markup.
	 * @return string
	 */
	private static function plain( $raw ) {
		$html   = JobPostingSchema::description_html( (string) $raw );
		$spaced = preg_replace( '#<(?:/(?:p|li|h[1-6])|br)\b[^>]*>#i', ' $0', $html );

		return JobEligibility::visible_text( null === $spaced ? $html : $spaced );
	}
}
