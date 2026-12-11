<?php
/**
 * Stats inside wp-admin (Top 30 #25, M140, owner go 20 Oct 2026): a Dashboard widget (today and 7 days: visitors,
 * pageviews, bots, bounce rate, the top 5 pages), "Views today" in the admin bar, and a "Views (30 days)" column
 * in the Posts list. The numbers come from the same /api/plugin/stats read the Analytics screen uses (one set of
 * numbers everywhere), cached 10 minutes per window; nothing is shown while the site is not connected; an outage
 * says "unavailable", never zero. Administrators only (manage_options).
 */

defined( 'ABSPATH' ) || exit;

/**
 * Connected, by the stored state only (no remote call from a list screen). A site token alone is not enough: it is
 * created at activation and survives a Disconnect, so the widget, the admin bar and the Posts column used to send it,
 * with the paths of the listed posts, before Connect and after Disconnect.
 */
function devdalyt_wpadmin_ready() {
	if ( ! current_user_can( 'manage_options' ) || '' === (string) get_option( 'devdcorev1_site_token', '' ) ) {
		return false;
	}
	return class_exists( 'DEVDALYT_Analytics' ) ? DEVDALYT_Analytics::is_connected_cached() : false;
}

/**
 * One cached read per (days, top, paths) for 10 minutes. null = unavailable (failed, not cached, so the next
 * page load retries); the UI must say so instead of showing zeros.
 *
 * @param int      $days  Window in days.
 * @param int      $top   Top pages to include (0 = none).
 * @param string[] $paths Reporting paths for the Posts column (empty = none).
 * @return array<string,mixed>|null
 */
function devdalyt_wpadmin_stats( $days, $top = 0, $paths = array() ) {
	$days   = max( 1, min( 365, (int) $days ) );
	$top    = max( 0, min( 20, (int) $top ) );
	$paths  = array_values( array_unique( array_filter( array_map( 'strval', (array) $paths ) ) ) );
	$suffix = $days . '_' . $top . '_' . md5( wp_json_encode( $paths ) );
	$hit    = get_transient( 'devdalyt_wpstats_' . $suffix );
	if ( is_array( $hit ) ) {
		return $hit;
	}
	$data = ( new DEVDALYT_API() )->get_wp_stats( $days, $top, $paths );
	if ( ! is_array( $data ) ) {
		return null;
	}
	set_transient( 'devdalyt_wpstats_' . $suffix, $data, 10 * MINUTE_IN_SECONDS );
	return $data;
}

/** The reporting path of a post: path plus query (plain permalinks keep ?p=), what the tracker stores. */
function devdalyt_wpadmin_post_path( $post_id ) {
	$url = get_permalink( $post_id );
	if ( ! $url ) {
		return '';
	}
	$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
	$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
	if ( '' === $path ) {
		$path = '/';
	}
	return '' !== $query ? $path . '?' . $query : $path;
}

function devdalyt_wpadmin_fmt( $n ) {
	return null === $n ? '&ndash;' : number_format_i18n( (float) $n );
}

/* ------------------------------ Dashboard widget ------------------------------ */

add_action( 'wp_dashboard_setup', 'devdalyt_wpadmin_register_widget' );
function devdalyt_wpadmin_register_widget() {
	if ( ! devdalyt_wpadmin_ready() ) {
		return;
	}
	wp_add_dashboard_widget( 'devdalyt_dashboard', __( 'DevDome Analytics', 'devdome-analytics' ), 'devdalyt_wpadmin_render_widget' );
}

add_action( 'admin_enqueue_scripts', 'devdalyt_wpadmin_widget_assets' );
function devdalyt_wpadmin_widget_assets( $hook ) {
	if ( 'index.php' !== $hook || ! devdalyt_wpadmin_ready() ) {
		return;
	}
	wp_register_style( 'devdalyt-wpadmin', false, array(), DEVDALYT_VERSION );
	wp_enqueue_style( 'devdalyt-wpadmin' );
	wp_add_inline_style( 'devdalyt-wpadmin', implode( "\n", array(
		'.devdalyt-dw{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin:4px 0 12px}',
		'.devdalyt-dw-tile{background:#f6f7f7;border-radius:8px;padding:10px 12px}',
		'.devdalyt-dw-tile b{display:block;font-size:20px;line-height:1.2;color:#1d2327}',
		'.devdalyt-dw-tile span{display:block;font-size:12px;color:#646970;margin-top:2px}',
		'.devdalyt-dw-h{font-weight:600;margin:10px 0 4px;color:#1d2327}',
		'.devdalyt-dw-pages{margin:0}.devdalyt-dw-pages li{display:flex;justify-content:space-between;gap:12px;padding:4px 0;border-bottom:1px solid #f0f0f1}',
		'.devdalyt-dw-pages li span:first-child{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}',
		'.devdalyt-dw-foot{margin:12px 0 0;display:flex;justify-content:space-between;align-items:center;font-size:12px;color:#646970}',
		'@media (max-width:782px){.devdalyt-dw{grid-template-columns:repeat(2,1fr)}}',
	) ) );
}

function devdalyt_wpadmin_tiles( $data, $label ) {
	?>
	<div class="devdalyt-dw-h"><?php echo esc_html( $label ); ?></div>
	<?php if ( ! is_array( $data ) ) : ?>
		<p><?php esc_html_e( 'Unavailable right now. The numbers come back on the next load.', 'devdome-analytics' ); ?></p>
		<?php return;
	endif; ?>
	<div class="devdalyt-dw">
		<div class="devdalyt-dw-tile"><b><?php echo wp_kses_post( devdalyt_wpadmin_fmt( isset( $data['visitors'] ) ? $data['visitors'] : null ) ); ?></b><span><?php esc_html_e( 'Visitors', 'devdome-analytics' ); ?></span></div>
		<div class="devdalyt-dw-tile"><b><?php echo wp_kses_post( devdalyt_wpadmin_fmt( isset( $data['pageviews'] ) ? $data['pageviews'] : null ) ); ?></b><span><?php esc_html_e( 'Pageviews', 'devdome-analytics' ); ?></span></div>
		<div class="devdalyt-dw-tile"><b><?php echo wp_kses_post( devdalyt_wpadmin_fmt( isset( $data['bots'] ) ? $data['bots'] : null ) ); ?></b><span><?php esc_html_e( 'Bot Hits', 'devdome-analytics' ); ?></span></div>
		<div class="devdalyt-dw-tile"><b><?php echo isset( $data['bounce_rate'] ) && is_numeric( $data['bounce_rate'] ) ? esc_html( number_format_i18n( (float) $data['bounce_rate'], 1 ) . '%' ) : '&ndash;'; ?></b><span><?php esc_html_e( 'Bounce Rate', 'devdome-analytics' ); ?></span></div>
	</div>
	<?php
}

function devdalyt_wpadmin_render_widget() {
	$today = devdalyt_wpadmin_stats( 1 );
	$week  = devdalyt_wpadmin_stats( 7, 5 );
	devdalyt_wpadmin_tiles( $today, __( 'Today', 'devdome-analytics' ) );
	devdalyt_wpadmin_tiles( $week, __( 'Last 7 Days', 'devdome-analytics' ) );
	if ( is_array( $week ) && ! empty( $week['top_pages'] ) && is_array( $week['top_pages'] ) ) {
		echo '<div class="devdalyt-dw-h">' . esc_html__( 'Top Pages, 7 Days', 'devdome-analytics' ) . '</div><ul class="devdalyt-dw-pages">';
		foreach ( array_slice( $week['top_pages'], 0, 5 ) as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['path'] ) ) {
				continue;
			}
			$path = (string) $row['path'];
			$href = home_url( $path );
			echo '<li><span><a href="' . esc_url( $href ) . '">' . esc_html( $path ) . '</a></span><span>' . esc_html( number_format_i18n( (float) ( isset( $row['pageviews'] ) ? $row['pageviews'] : 0 ) ) ) . '</span></li>';
		}
		echo '</ul>';
	}
	$live = is_array( $today ) && isset( $today['live'] ) && is_numeric( $today['live'] ) ? (int) $today['live'] : null;
	echo '<div class="devdalyt-dw-foot"><span>';
	if ( null !== $live ) {
		/* translators: %s: number of people on the site right now. */
		echo esc_html( sprintf( _n( '%s person on the site right now.', '%s people on the site right now.', $live, 'devdome-analytics' ), number_format_i18n( $live ) ) );
	}
	echo '</span><a href="' . esc_url( admin_url( 'admin.php?page=devdome-analytics' ) ) . '">' . esc_html__( 'Open Analytics', 'devdome-analytics' ) . '</a></div>';
}

/* ------------------------------ Admin bar ------------------------------ */

add_action( 'admin_bar_menu', 'devdalyt_wpadmin_admin_bar', 100 );
function devdalyt_wpadmin_admin_bar( $bar ) {
	if ( ! devdalyt_wpadmin_ready() || ! is_object( $bar ) || ! method_exists( $bar, 'add_node' ) ) {
		return;
	}
	$today = devdalyt_wpadmin_stats( 1 );
	if ( ! is_array( $today ) || ! isset( $today['pageviews'] ) || ! is_numeric( $today['pageviews'] ) ) {
		return; // unavailable: no node, never a zero
	}
	$bar->add_node( array(
		'id'    => 'devdalyt-views',
		/* translators: %s: human pageviews today. */
		'title' => esc_html( sprintf( __( 'Views today: %s', 'devdome-analytics' ), number_format_i18n( (float) $today['pageviews'] ) ) ),
		'href'  => admin_url( 'admin.php?page=devdome-analytics' ),
		'meta'  => array( 'title' => __( 'Human pageviews today, by DevDome Analytics', 'devdome-analytics' ) ),
	) );
}

/* ------------------------------ Posts list column ------------------------------ */

add_filter( 'manage_post_posts_columns', 'devdalyt_wpadmin_column' );
function devdalyt_wpadmin_column( $columns ) {
	if ( devdalyt_wpadmin_ready() ) {
		$columns['devdalyt_views'] = __( 'Views (30 Days)', 'devdome-analytics' );
	}
	return $columns;
}

/** One stats read for every post on the current list page, on the first cell; the rest read the map. */
function devdalyt_wpadmin_column_map() {
	static $map = null;
	if ( null !== $map ) {
		return $map;
	}
	$map   = array();
	$paths = array();
	$posts = isset( $GLOBALS['wp_query'] ) && is_object( $GLOBALS['wp_query'] ) && ! empty( $GLOBALS['wp_query']->posts ) ? $GLOBALS['wp_query']->posts : array();
	foreach ( (array) $posts as $p ) {
		if ( is_object( $p ) && isset( $p->ID ) && 'publish' === get_post_status( $p ) ) {
			$path = devdalyt_wpadmin_post_path( $p->ID );
			if ( '' !== $path ) {
				$paths[ (int) $p->ID ] = $path;
			}
		}
	}
	if ( ! $paths ) {
		return $map;
	}
	$data = devdalyt_wpadmin_stats( 30, 0, array_values( $paths ) );
	if ( ! is_array( $data ) ) {
		$map = false; // unavailable for this page
		return $map;
	}
	$views = isset( $data['paths'] ) && is_array( $data['paths'] ) ? $data['paths'] : array();
	foreach ( $paths as $id => $path ) {
		$key = untrailingslashit( $path );
		$hit = isset( $views[ $path ] ) ? $views[ $path ] : ( isset( $views[ $key ] ) ? $views[ $key ] : ( isset( $views[ $key . '/' ] ) ? $views[ $key . '/' ] : null ) );
		$map[ $id ] = is_array( $hit ) && isset( $hit['pageviews'] ) ? (int) $hit['pageviews'] : 0;
	}
	return $map;
}

add_action( 'manage_post_posts_custom_column', 'devdalyt_wpadmin_column_cell', 10, 2 );
function devdalyt_wpadmin_column_cell( $column, $post_id ) {
	if ( 'devdalyt_views' !== $column ) {
		return;
	}
	if ( 'publish' !== get_post_status( $post_id ) ) {
		echo '<span aria-hidden="true">&ndash;</span>';
		return;
	}
	$map = devdalyt_wpadmin_column_map();
	if ( false === $map ) {
		echo '<span title="' . esc_attr__( 'Unavailable right now', 'devdome-analytics' ) . '">?</span>';
		return;
	}
	echo esc_html( number_format_i18n( isset( $map[ (int) $post_id ] ) ? $map[ (int) $post_id ] : 0 ) );
}
