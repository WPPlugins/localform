<?php
namespace LocalForm;

class Rest_Api {

	public static function init(): void {
		add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
	}

	public static function register_routes(): void {
		// A form's structure is configuration; its responses are the data
		// people entered. The two are read by different jobs on a site, so
		// they are gated by the two capabilities rather than by one.
		$can_manage = function () {
			return current_user_can( Capabilities::MANAGE );
		};

		$can_view_responses = function () {
			return current_user_can( Capabilities::VIEW_RESPONSES );
		};

		register_rest_route(
			'localform/v1',
			'/forms/(?P<id>\d+)/schema',
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'get_schema' ],
				'permission_callback' => $can_manage,
				'args'                => [
					'id' => [
						'validate_callback' => function ( $value ) {
							return is_numeric( $value );
						},
					],
				],
			]
		);

		register_rest_route(
			'localform/v1',
			'/forms/schemas',
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'get_schemas' ],
				'permission_callback' => $can_manage,
				'args'                => [
					'limit'  => [
						'default'           => 100,
						'validate_callback' => function ( $value ) {
							return is_numeric( $value );
						},
					],
					'offset' => [
						'default'           => 0,
						'validate_callback' => function ( $value ) {
							return is_numeric( $value );
						},
					],
				],
			]
		);

		register_rest_route(
			'localform/v1',
			'/forms/(?P<id>\d+)/submissions',
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'get_submissions' ],
				'permission_callback' => $can_view_responses,
				'args'                => [
					'id'        => [
						'validate_callback' => function ( $value ) {
							return is_numeric( $value );
						},
					],
					'page'      => [
						'default'           => 1,
						'sanitize_callback' => 'absint',
					],
					'per_page'  => [
						'default'           => 50,
						'sanitize_callback' => 'absint',
					],
					'date_from' => [
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'date_to'   => [
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
					'search'    => [
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);
	}

	/**
	 * Upper bound on `per_page`, so one request cannot ask for a form's whole
	 * history at once. Pagination headers say how many pages to walk.
	 */
	private const MAX_PER_PAGE = 200;

	/**
	 * A page of a form's responses, as JSON.
	 *
	 * The scripted counterpart to the Responses screen's Export button: the
	 * same date and search filters, one page at a time, with the totals in
	 * `X-WP-Total` and `X-WP-TotalPages` the way core's own collections
	 * report them.
	 */
	public static function get_submissions( \WP_REST_Request $request ) {
		$form = Form::get( (int) $request['id'] );

		if ( ! $form ) {
			return new \WP_Error( 'localform_not_found', __( 'Form not found.', 'localform' ), [ 'status' => 404 ] );
		}

		$filters = [
			'date_from' => Submission::sanitize_filter_date( (string) $request['date_from'] ),
			'date_to'   => Submission::sanitize_filter_date( (string) $request['date_to'] ),
			'search'    => trim( (string) $request['search'] ),
		];

		// A date the query would ignore is a caller asking for a range and
		// getting the whole form back, so it is refused rather than dropped.
		foreach ( [ 'date_from', 'date_to' ] as $key ) {
			if ( '' !== (string) $request[ $key ] && '' === $filters[ $key ] ) {
				return new \WP_Error(
					'localform_invalid_date',
					/* translators: %s: query parameter name. */
					sprintf( __( '%s must be a date in YYYY-MM-DD form.', 'localform' ), $key ),
					[ 'status' => 400 ]
				);
			}
		}

		$per_page = min( self::MAX_PER_PAGE, max( 1, (int) $request['per_page'] ) );
		$page     = max( 1, (int) $request['page'] );

		$total = Submission::count_by_form( (int) $form->id, $filters );

		$submissions = Submission::get_by_form(
			(int) $form->id,
			$filters + [
				'limit'  => $per_page,
				'offset' => ( $page - 1 ) * $per_page,
			]
		);

		$data_fields = Export::data_fields( $form );

		$items = [];
		foreach ( $submissions as $submission ) {
			$answers = [];
			foreach ( $data_fields as $field ) {
				$answers[ $field['name'] ] = $submission->data[ $field['name'] ] ?? '';
			}

			$items[] = [
				'id'         => (int) $submission->id,
				'form_id'    => (int) $submission->form_id,
				'created_at' => mysql2date( 'c', $submission->created_at ),
				'answers'    => $answers,
			];
		}

		$response = rest_ensure_response( $items );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( $total / $per_page ) );

		return $response;
	}

	public static function get_schema( \WP_REST_Request $request ) {
		$form = Form::get( (int) $request['id'] );

		if ( ! $form ) {
			return new \WP_Error( 'localform_not_found', __( 'Form not found.', 'localform' ), [ 'status' => 404 ] );
		}

		return rest_ensure_response( self::to_schema( $form ) );
	}

	public static function get_schemas( \WP_REST_Request $request ) {
		$forms = Form::all(
			[
				'limit'  => (int) $request['limit'],
				'offset' => (int) $request['offset'],
			]
		);

		return rest_ensure_response( array_map( [ self::class, 'to_schema' ], $forms ) );
	}

	private static function to_schema( object $form ): array {
		return [
			'id'          => (int) $form->id,
			'title'       => $form->title,
			'description' => $form->description,
			'fields'      => $form->fields,
		];
	}
}
