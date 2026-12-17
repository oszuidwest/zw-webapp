<?php
/**
 * Push notification handling for the ZuidWest Webapp plugin.
 *
 * @package ZuidWestWebapp
 */

defined( 'ABSPATH' ) || exit;

add_action( 'init', 'zw_webapp_register_push_meta' );
add_action( 'wp_entity_fields_api_init', 'zw_webapp_register_push_field' );
add_filter( 'get_entity_view_config_posttype_post', 'zw_webapp_add_push_to_summary' );
add_filter( 'rest_pre_insert_post', 'zw_webapp_ignore_unchanged_push', 10, 2 );
// Runs after the post, its terms and its meta are stored, also for REST (block editor) saves.
add_action( 'wp_after_insert_post', 'zw_webapp_schedule_push_notification', 10, 2 );
add_action( 'send_push_notification', 'zw_webapp_call_api' );

/**
 * Registers the push switch of posts: only editors who may edit other
 * people's posts can set it.
 *
 * @return void
 */
function zw_webapp_register_push_meta(): void {
	register_post_meta(
		'post',
		'push_post',
		array(
			'type'          => 'boolean',
			'single'        => true,
			'default'       => false,
			'show_in_rest'  => true,
			'auth_callback' => static fn (): bool => current_user_can( 'edit_others_posts' ),
		)
	);
}

/**
 * Registers the Pushbericht field for the Summary panel, for editors who may set it.
 *
 * @return void
 */
function zw_webapp_register_push_field(): void {
	if ( ! current_user_can( 'edit_others_posts' ) ) {
		return;
	}

	wp_register_entity_fields(
		'zw-webapp',
		'postType',
		'post',
		array(
			array(
				'id'       => 'meta.push_post',
				'type'     => 'boolean',
				'label'    => 'Pushbericht',
				'Edit'     => 'toggleGroup',
				'elements' => array(
					array(
						'value' => true,
						'label' => 'Ja',
					),
					array(
						'value' => false,
						'label' => 'Nee',
					),
				),
			),
		)
	);
}

/**
 * Adds the Pushbericht field to the Summary panel (1 is the config version).
 *
 * @param WP_View_Config_Data $data The view configuration of posts.
 * @return WP_View_Config_Data The configuration with the field.
 */
function zw_webapp_add_push_to_summary( WP_View_Config_Data $data ): WP_View_Config_Data {
	// The editor drops the row for users without the field, see zw_webapp_register_push_field().
	return $data->merge( array( 'form' => array( 'fields' => array( 'meta.push_post' ) ) ), 1 );
}

/**
 * Drops an unchanged push switch from a save by a user who may not set it.
 * The block editor sends all of a post's meta when any of it changes, and core
 * refuses a value the user may not edit unless it equals the one stored row,
 * so a post without a row would fail to save.
 *
 * @param stdClass        $post    The post prepared for the database.
 * @param WP_REST_Request $request The request; its meta is changed in place.
 * @return stdClass The post, unchanged.
 */
function zw_webapp_ignore_unchanged_push( $post, WP_REST_Request $request ) {
	$meta   = $request->get_param( 'meta' );
	$stored = (bool) get_post_meta( (int) ( $post->ID ?? 0 ), 'push_post', true );
	if ( isset( $meta['push_post'] ) && $stored === (bool) $meta['push_post'] && ! current_user_can( 'edit_others_posts' ) ) {
		unset( $meta['push_post'] );
		$request->set_param( 'meta', $meta );
	}

	return $post;
}

/**
 * Whether a post should be pushed: its push switch, unless the
 * zw_webapp_send_notification filter says otherwise.
 *
 * @param int $post_id Post ID.
 * @return bool True to push.
 */
function zw_webapp_wants_push( int $post_id ): bool {
	return (bool) apply_filters( 'zw_webapp_send_notification', (bool) get_post_meta( $post_id, 'push_post', true ), $post_id );
}

/**
 * Schedules a single push-notification cron event when a post is published.
 *
 * @param int     $post_id Post ID.
 * @param WP_Post $post    Post object.
 * @return void
 */
function zw_webapp_schedule_push_notification( int $post_id, WP_Post $post ): void {
	if ( 'post' !== $post->post_type ) {
		return;
	}

	if ( defined( 'WP_CLI' ) && WP_CLI && ! wp_doing_cron() ) {
		zw_webapp_set_debug_message( $post_id, 'Not pushed - Refusing to push on cli-triggered actions' );
		return;
	}

	if ( ! zw_webapp_wants_push( $post_id ) ) {
		zw_webapp_set_debug_message( $post_id, 'Not pushed - Push switched off, or filter zw_webapp_send_notification returned false' );
		return;
	}

	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		zw_webapp_set_debug_message( $post_id, 'Not pushed - Doing autosave' );
		return;
	}
	if ( 'publish' !== get_post_status( $post_id ) || 'trash' === $post->post_status ) {
		zw_webapp_set_debug_message( $post_id, 'Not pushed - Post not published or is in trash' );
		return;
	}
	if ( get_post_meta( $post_id, 'push_sent', true ) ) {
		zw_webapp_set_debug_message( $post_id, 'Not pushed - Push already sent' );
		return;
	}
	if ( ! zw_webapp_is_configured() ) {
		zw_webapp_set_debug_message( $post_id, 'Not pushed - Progressier ID or authorization token not set' );
		return;
	}

	// Stored on the post, so a later save still sees it while cron is sending the push.
	if ( ! add_post_meta( $post_id, '_zw_webapp_push_queued', time(), true ) ) {
		// Ten minutes after it was queued or started sending, the push is assumed lost and a save queues it again.
		// Passing the value we read makes the takeover fail if cron or another save changed it since.
		$queued_at = get_post_meta( $post_id, '_zw_webapp_push_queued', true );
		if ( ! $queued_at || time() - (int) $queued_at < 10 * MINUTE_IN_SECONDS
			|| ! update_post_meta( $post_id, '_zw_webapp_push_queued', time(), $queued_at ) ) {
			zw_webapp_set_debug_message( $post_id, 'Not pushed - Push notification already scheduled for this post' );
			return;
		}
	}

	// Held back for a minute, so the push can still be switched off or the post unpublished.
	// Scheduling also returns false when the same event is already scheduled; keep the marker then.
	if ( ! wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'send_push_notification', array( $post_id ) )
		&& ! wp_next_scheduled( 'send_push_notification', array( $post_id ) ) ) {
		delete_post_meta( $post_id, '_zw_webapp_push_queued' );
		zw_webapp_set_debug_message( $post_id, 'Not pushed - Scheduling the push failed' );
		return;
	}

	zw_webapp_set_debug_message( $post_id, 'Push notification scheduled' );
}

/**
 * Returns whether the settings needed to send a push are filled in.
 *
 * @return bool True when the Progressier ID and the authorization token are set.
 */
function zw_webapp_is_configured(): bool {
	$settings = get_option( 'zw_webapp_settings' );
	return ! empty( $settings['progressier_id'] ) && ! empty( $settings['auth_token'] );
}

/**
 * Returns the URL of the post's featured image, falling back to full size when needed.
 *
 * @param int $post_id Post ID.
 * @return string|null Image URL, or null when no thumbnail is set.
 */
function zw_webapp_get_featured_image_url( int $post_id ): ?string {
	$thumbnail_id = get_post_thumbnail_id( $post_id );
	if ( ! $thumbnail_id ) {
		return null;
	}

	$image_url = wp_get_attachment_image_url( $thumbnail_id, 'large' );
	if ( ! $image_url ) {
		$image_url = wp_get_attachment_image_url( $thumbnail_id, 'full' );
	}

	return $image_url;
}

/**
 * Sends the push notification request to the Progressier API.
 *
 * @param int $post_id Post ID.
 * @return void
 */
function zw_webapp_call_api( int $post_id ): void {
	// An earlier event in this cron run may have cached the post and its meta, so read both fresh.
	wp_cache_delete( $post_id, 'posts' );
	wp_cache_delete( $post_id, 'post_meta' );

	// A second event for this post (queued while the first was sending) stops here once the first has sent.
	if ( get_post_meta( $post_id, 'push_sent', true ) ) {
		return;
	}

	// The post can be unpublished or deleted after scheduling, or its push switched off.
	$published = 'publish' === get_post_status( $post_id );
	if ( ! $published || ! zw_webapp_wants_push( $post_id ) ) {
		// Lets a later save queue the push again.
		delete_post_meta( $post_id, '_zw_webapp_push_queued' );
		$reason = $published ? 'Push switched off, or filter zw_webapp_send_notification returned false when sending' : 'Post no longer published';
		zw_webapp_set_debug_message( $post_id, 'Not pushed - ' . $reason );
		return;
	}

	// The settings can be removed after scheduling.
	if ( ! zw_webapp_is_configured() ) {
		delete_post_meta( $post_id, '_zw_webapp_push_queued' );
		zw_webapp_set_debug_message( $post_id, 'Not pushed - Progressier ID or authorization token not set when sending' );
		return;
	}

	// Restarts the marker's ten minutes, so a save during this send doesn't queue it again.
	update_post_meta( $post_id, '_zw_webapp_push_queued', time() );

	$title = apply_filters( 'zw_webapp_title', 'Nieuws', $post_id );

	$image_url = zw_webapp_get_featured_image_url( $post_id );

	// Append the UTM source parameter to the URL.
	$base_url = get_permalink( $post_id );
	$utm_url  = add_query_arg( 'utm_source', 'push', $base_url );

	$body_content = array(
		'recipients' => array( 'users' => 'all' ),
		'url'        => $utm_url,
		'title'      => $title,
		'body'       => html_entity_decode( get_post( $post_id )->post_title ),
	);

	if ( $image_url ) {
		$body_content['image'] = $image_url;
	}

	$response = wp_remote_post(
		'https://progressier.app/' . get_option( 'zw_webapp_settings' )['progressier_id'] . '/send',
		array(
			'headers' => array(
				'Authorization' => 'Bearer ' . get_option( 'zw_webapp_settings' )['auth_token'],
				'Content-Type'  => 'application/json',
			),
			'body'    => wp_json_encode( $body_content ),
			// A timeout can come after Progressier accepted the push, and a later save then sends it again.
			'timeout' => 30,
		)
	);

	if ( is_wp_error( $response ) ) {
		delete_post_meta( $post_id, '_zw_webapp_push_queued' );
		zw_webapp_set_debug_message( $post_id, 'Error sending push: ' . $response->get_error_message() );
		return;
	}

	$response_code = wp_remote_retrieve_response_code( $response );
	$response_body = wp_remote_retrieve_body( $response );

	if ( 200 !== $response_code ) {
		delete_post_meta( $post_id, '_zw_webapp_push_queued' );
		zw_webapp_set_debug_message( $post_id, 'Error sending push: ' . $response_code . ' - ' . $response_body );
		return;
	}

	update_post_meta( $post_id, 'push_sent', true );
	zw_webapp_invalidate_push_count_cache();
	zw_webapp_set_debug_message( $post_id, 'Push sent successfully' );
}

/**
 * Records a debug message for the options page when push debug is enabled.
 *
 * @param int    $post_id Post ID.
 * @param string $message Debug message.
 * @return void
 */
function zw_webapp_set_debug_message( int $post_id, string $message ): void {
	$options = get_option( 'zw_webapp_settings' );
	if ( ! isset( $options['show_push_debug'] ) || ! $options['show_push_debug'] ) {
		return;
	}

	add_post_meta( $post_id, 'zw_webapp_debug_msg', wp_slash( current_time( 'mysql' ) . ' ' . $message ) );
}

/**
 * Returns push counts per day for the last seven days, cached for an hour.
 *
 * @return array<string, int> Map of date (Y-m-d) => count.
 */
function zw_webapp_get_daily_push_count(): array {
	global $wpdb;
	$cache_key        = 'zw_webapp_daily_push_count';
	$daily_push_count = wp_cache_get( $cache_key );

	if ( false === $daily_push_count ) {
		// Use a single direct SQL query instead of 7 separate WP_Query calls.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregated dashboard widget query, cached via wp_cache_set just below.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT
                    DATE(p.post_date) as push_date,
                    COUNT(*) as count
                FROM
                    ' . $wpdb->posts . ' p
                    JOIN ' . $wpdb->postmeta . ' pm ON p.ID = pm.post_id
                WHERE
                    pm.meta_key = %s
                    AND pm.meta_value = %s
                    AND p.post_type = %s
                    AND p.post_status = %s
                    AND p.post_date >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
                GROUP BY
                    DATE(p.post_date)
                ORDER BY
                    push_date DESC',
				'push_sent',
				'1',
				'post',
				'publish'
			)
		);

		// Initialise counts for all 7 days (today + 6 previous days).
		$daily_push_count = array();
		for ( $i = 0; $i <= 6; $i++ ) {
			$date                      = gmdate( 'Y-m-d', strtotime( '-' . $i . ' days' ) );
			$daily_push_count[ $date ] = 0;
		}

		// Fill in actual counts from query results.
		if ( $results ) {
			foreach ( $results as $row ) {
				$daily_push_count[ $row->push_date ] = (int) $row->count;
			}
		}

		// Sort by date (newest first).
		krsort( $daily_push_count );

		// Cache for one hour.
		wp_cache_set( $cache_key, $daily_push_count, '', HOUR_IN_SECONDS );
	}

	return $daily_push_count;
}

/**
 * Invalidates the daily-push-count cache so the dashboard reflects fresh data.
 *
 * @return void
 */
function zw_webapp_invalidate_push_count_cache(): void {
	$cache_key = 'zw_webapp_daily_push_count';
	wp_cache_delete( $cache_key );
}
