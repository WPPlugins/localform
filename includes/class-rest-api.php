<?php
namespace LocalForm;

class Rest_Api {

	public static function init(): void {
		add_action( 'rest_api_init', [ self::class, 'register_routes' ] );
	}

	public static function register_routes(): void {
		$permission_callback = function () {
			return current_user_can( 'manage_options' );
		};

		register_rest_route(
			'localform/v1',
			'/forms/(?P<id>\d+)/schema',
			[
				'methods'             => 'GET',
				'callback'            => [ self::class, 'get_schema' ],
				'permission_callback' => $permission_callback,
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
				'permission_callback' => $permission_callback,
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
