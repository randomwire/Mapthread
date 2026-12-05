<?php
/**
 * Mapthread Elevation API Handler
 *
 * Fetches elevation data from Open-Elevation API for GPX files lacking elevation.
 *
 * @package Mapthread
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Mapthread_Elevation_API
 *
 * Handles elevation data fetching via Open-Elevation API with smart sampling and caching.
 */
class Mapthread_Elevation_API {
	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	/**
	 * Register REST API routes.
	 */
	public function register_routes() {
		register_rest_route(
			'mapthread/v1',
			'/elevation',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'get_elevation' ],
				'permission_callback' => function ( $request ) {
					$attachment_id = $request->get_param( 'attachment_id' );
					$attachment    = get_post( $attachment_id );
					if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
						return false;
					}
					// No parent — allow if attachment status is inherit (standard for uploads).
					if ( ! $attachment->post_parent ) {
						return 'inherit' === $attachment->post_status;
					}
					$parent = get_post( $attachment->post_parent );
					if ( ! $parent ) {
						return false;
					}
					// Published parent — anyone can request elevation data.
					if ( 'publish' === $parent->post_status ) {
						return true;
					}
					// Draft/pending/private — only users who can edit the parent post.
					return current_user_can( 'edit_post', $parent->ID );
				},
				'args'                => [
					'attachment_id' => [
						'required' => true,
						'type'     => 'integer',
					],
				],
			]
		);
	}

	/**
	 * Get elevation data for coordinates.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error Response object or error.
	 */
	public function get_elevation( $request ) {
		$attachment_id = absint( $request->get_param( 'attachment_id' ) );
		$file          = get_attached_file( $attachment_id );
		if ( ! $file || 'gpx' !== strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ) || ! is_readable( $file ) ) {
			return new WP_Error( 'invalid_attachment', 'Invalid attachment ID', [ 'status' => 404 ] );
		}

		// The route always comes from the GPX file itself, never from the request, so a visitor
		// can't store made-up elevations for a track.
		$coords = $this->read_gpx_coordinates( $file );
		if ( is_wp_error( $coords ) ) {
			return $coords;
		}

		// Check post meta cache first (permanent). A cache that doesn't match the file's points
		// (the file was replaced, or the cache was written by an older version from coordinates
		// sent by the browser) is rebuilt.
		$cached = get_post_meta( $attachment_id, '_mapthread_elevations', true );
		if ( ! empty( $cached ) && is_array( $cached ) && count( $cached ) === count( $coords ) ) {
			return rest_ensure_response(
				[
					'success'    => true,
					'elevations' => $cached,
					'source'     => 'cache',
				]
			);
		}

		// After a failed lookup, wait before asking Open-Elevation again for this file.
		$retry_key = 'mapthread_elevation_retry_' . $attachment_id;
		if ( get_transient( $retry_key ) ) {
			return rest_ensure_response(
				[
					'success' => false,
					'error'   => 'Elevation lookup failed recently; try again later',
				]
			);
		}

		// Sample coordinates (every 10th point for large tracks).
		$sampled = $this->sample_coordinates( $coords );

		// Fetch from Open-Elevation API.
		$elevations = $this->fetch_from_open_elevation( $sampled['coords'] );

		if ( is_wp_error( $elevations ) ) {
			set_transient( $retry_key, 1, 15 * MINUTE_IN_SECONDS );
			return rest_ensure_response(
				[
					'success' => false,
					'error'   => $elevations->get_error_message(),
				]
			);
		}

		// Interpolate back to full resolution.
		$full_elevations = $this->interpolate_elevations(
			$elevations,
			$sampled['indices'],
			count( $coords )
		);

		// Cache permanently in post meta.
		update_post_meta( $attachment_id, '_mapthread_elevations', $full_elevations );

		return rest_ensure_response(
			[
				'success'    => true,
				'elevations' => $full_elevations,
				'source'     => 'api',
			]
		);
	}

	/**
	 * Read a GPX file's points the same way the front end does (parseGPXTrack in
	 * mapthread-frontend.js): every trkpt in document order, or every rtept when there are no
	 * track points, skipping points without a numeric lat/lon. The elevations returned line up
	 * index for index with the track the browser draws.
	 *
	 * @param string $file Path to the GPX file.
	 * @return array|WP_Error Array of [lat, lng] coordinates.
	 */
	private function read_gpx_coordinates( $file ) {
		$xml = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local upload.
		if ( false === $xml || '' === $xml ) {
			return new WP_Error( 'invalid_gpx', 'Could not read GPX file', [ 'status' => 422 ] );
		}

		$doc      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $doc->loadXML( $xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded ) {
			return new WP_Error( 'invalid_gpx', 'Could not parse GPX file', [ 'status' => 422 ] );
		}

		$points = $doc->getElementsByTagNameNS( '*', 'trkpt' );
		if ( 0 === $points->length ) {
			$points = $doc->getElementsByTagNameNS( '*', 'rtept' );
		}

		$coords = [];
		foreach ( $points as $point ) {
			$lat = $this->parse_float( $point->getAttribute( 'lat' ) );
			$lon = $this->parse_float( $point->getAttribute( 'lon' ) );
			if ( null !== $lat && null !== $lon ) {
				$coords[] = [ $lat, $lon ];
			}
		}

		if ( ! $coords ) {
			return new WP_Error( 'invalid_gpx', 'GPX file has no track points', [ 'status' => 422 ] );
		}
		return $coords;
	}

	/**
	 * Like JavaScript's parseFloat(): the number at the start of the string, or null.
	 *
	 * @param string $value Attribute value.
	 * @return float|null
	 */
	private function parse_float( $value ) {
		if ( preg_match( '/^\s*[-+]?(?:\d+\.?\d*|\.\d+)(?:[eE][-+]?\d+)?/', $value, $m ) ) {
			return (float) $m[0];
		}
		return null;
	}

	/**
	 * Sample coordinates to reduce API calls.
	 *
	 * @param array $coords Array of [lat, lng] coordinates.
	 * @return array Array with 'coords' and 'indices' keys.
	 */
	private function sample_coordinates( $coords ) {
		$count = count( $coords );
		if ( $count <= 50 ) {
			// Small track, use all points.
			return [
				'coords'  => $coords,
				'indices' => range( 0, $count - 1 ),
			];
		}

		// Sample every Nth point.
		$sample_rate     = max( 10, floor( $count / 50 ) );
		$sampled_coords  = [];
		$indices         = [];

		for ( $i = 0; $i < $count; $i += $sample_rate ) {
			$sampled_coords[] = $coords[ $i ];
			$indices[]        = $i;
		}

		// Always include last point.
		if ( end( $indices ) !== $count - 1 ) {
			$sampled_coords[] = end( $coords );
			$indices[]        = $count - 1;
		}

		return [
			'coords'  => $sampled_coords,
			'indices' => $indices,
		];
	}

	/**
	 * Fetch elevation data from Open-Elevation API.
	 *
	 * @param array $coords Array of [lat, lng] coordinates.
	 * @return array|WP_Error Array of elevations or error.
	 */
	private function fetch_from_open_elevation( $coords ) {
		// Format: [{"latitude": 41.161758, "longitude": -8.583933}, ...].
		$locations = array_map(
			function ( $coord ) {
				return [
					'latitude'  => $coord[0],
					'longitude' => $coord[1],
				];
			},
			$coords
		);

		$response = wp_remote_post(
			'https://api.open-elevation.com/api/v1/lookup',
			[
				'body'    => wp_json_encode( [ 'locations' => $locations ] ),
				'headers' => [ 'Content-Type' => 'application/json' ],
				'timeout' => 30,
			]
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status_code ) {
			return new WP_Error(
				'api_error',
				sprintf( 'Open-Elevation API returned status %d', $status_code )
			);
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! isset( $body['results'] ) ) {
			return new WP_Error( 'invalid_response', 'Invalid API response format' );
		}

		// Extract elevations.
		return array_map(
			function ( $result ) {
				return isset( $result['elevation'] ) ? (float) $result['elevation'] : null;
			},
			$body['results']
		);
	}

	/**
	 * Interpolate elevations for all points from sampled data.
	 *
	 * @param array $sampled_elevations Elevations for sampled points.
	 * @param array $sampled_indices Indices of sampled points.
	 * @param int   $total_count Total number of points.
	 * @return array Full array of interpolated elevations.
	 */
	private function interpolate_elevations( $sampled_elevations, $sampled_indices, $total_count ) {
		$result = array_fill( 0, $total_count, null );

		// Fill in sampled points.
		foreach ( $sampled_indices as $i => $index ) {
			$result[ $index ] = $sampled_elevations[ $i ];
		}

		// Linear interpolation between sampled points.
		for ( $i = 0; $i < count( $sampled_indices ) - 1; $i++ ) {
			$start_idx = $sampled_indices[ $i ];
			$end_idx   = $sampled_indices[ $i + 1 ];
			$start_ele = $sampled_elevations[ $i ];
			$end_ele   = $sampled_elevations[ $i + 1 ];

			if ( null === $start_ele || null === $end_ele ) {
				continue;
			}

			$span = $end_idx - $start_idx;
			for ( $j = $start_idx + 1; $j < $end_idx; $j++ ) {
				$t            = ( $j - $start_idx ) / $span;
				$result[ $j ] = $start_ele + $t * ( $end_ele - $start_ele );
			}
		}

		return $result;
	}
}
