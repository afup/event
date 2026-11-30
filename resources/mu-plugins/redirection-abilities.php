<?php
/**
 * Exposes the Redirection plugin to the Abilities API (and thus to MCP) by wrapping its REST API.
 */

add_action( 'wp_abilities_api_categories_init', function () {
	if ( ! defined( 'REDIRECTION_VERSION' ) ) {
		return;
	}

	wp_register_ability_category( 'redirection', [
		'label'       => 'Redirection',
		'description' => 'Manage URL redirects and monitor 404 errors with the Redirection plugin.',
	] );
} );

add_action( 'wp_abilities_api_init', function () {
	// Redirection only loads its capabilities class on admin, CLI and REST requests.
	if ( ! class_exists( 'Redirection_Capabilities' ) ) {
		return;
	}

	$can = function ( $cap ) {
		return function () use ( $cap ) {
			return Redirection_Capabilities::has_access( $cap );
		};
	};

	$redirect_fields = [
		'source'  => [ 'type' => 'string', 'description' => 'Source path to match, relative to the domain root (e.g. /old-slug/). A regular expression when regex is true.' ],
		'target'  => [ 'type' => 'string', 'description' => 'Target URL or path (e.g. /new-slug/).' ],
		'code'    => [ 'type' => 'integer', 'enum' => [ 301, 302, 307, 308 ], 'description' => 'HTTP redirect code.' ],
		'regex'   => [ 'type' => 'boolean', 'description' => 'Treat source as a regular expression.' ],
		'title'   => [ 'type' => 'string', 'description' => 'Optional note describing the redirect.' ],
		'enabled' => [ 'type' => 'boolean', 'description' => 'Whether the redirect is active.' ],
	];

	$pagination = [
		'page'     => [ 'type' => 'integer', 'minimum' => 0, 'default' => 0, 'description' => 'Zero-based page number.' ],
		'per_page' => [ 'type' => 'integer', 'minimum' => 5, 'maximum' => 200, 'default' => 50 ],
	];

	$public = function ( array $annotations ) {
		return [
			'annotations'  => $annotations,
			'show_in_rest' => true,
			'mcp'          => [ 'public' => true ],
		];
	};

	wp_register_ability( 'afup-redirection/list-redirects', [
		'label'               => 'List redirects',
		'description'         => 'Lists redirects managed by the Redirection plugin, optionally filtered by source, target or status.',
		'category'            => 'redirection',
		'input_schema'        => [
			'type'                 => 'object',
			'default'              => [],
			'properties'           => $pagination + [
				'source'  => [ 'type' => 'string', 'description' => 'Substring of the source URL.' ],
				'target'  => [ 'type' => 'string', 'description' => 'Substring of the target URL.' ],
				'status'  => [ 'type' => 'string', 'enum' => [ 'enabled', 'disabled' ] ],
				'orderby' => [ 'type' => 'string', 'enum' => [ 'source', 'last_count', 'last_access', 'position', 'id' ], 'default' => 'id' ],
			],
			'additionalProperties' => false,
		],
		'execute_callback'    => function ( $input = [] ) {
			$input  = (array) $input;
			$filter = array_filter( [
				'url'    => $input['source'] ?? null,
				'target' => $input['target'] ?? null,
				'status' => $input['status'] ?? null,
			] );

			return afup_redirection_rest( 'GET', '/redirect', [
				'page'      => $input['page'] ?? 0,
				'per_page'  => $input['per_page'] ?? 50,
				'orderby'   => $input['orderby'] ?? 'id',
				'direction' => 'desc',
				'filterBy'  => $filter,
			] );
		},
		'permission_callback' => $can( Redirection_Capabilities::CAP_REDIRECT_MANAGE ),
		'meta'                => $public( [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ] ),
	] );

	wp_register_ability( 'afup-redirection/create-redirect', [
		'label'               => 'Create redirect',
		'description'         => 'Creates a redirect from a source path to a target URL.',
		'category'            => 'redirection',
		'input_schema'        => [
			'type'                 => 'object',
			'properties'           => $redirect_fields + [
				'group_id' => [ 'type' => 'integer', 'description' => 'Redirection group. Defaults to the first group.' ],
			],
			'required'             => [ 'source', 'target' ],
			'additionalProperties' => false,
		],
		'execute_callback'    => function ( $input ) {
			$group_id = $input['group_id'] ?? null;
			if ( $group_id === null ) {
				$groups = afup_redirection_rest( 'GET', '/group', [ 'orderby' => 'id', 'direction' => 'asc', 'per_page' => 5 ] );
				if ( is_wp_error( $groups ) || empty( $groups['items'] ) ) {
					return new WP_Error( 'redirection_no_group', 'No Redirection group available.' );
				}
				$group_id = $groups['items'][0]['id'];
			}

			$result = afup_redirection_rest( 'POST', '/redirect', afup_redirection_payload( $input + [ 'group_id' => $group_id ] ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			return afup_redirection_find( $input['source'] );
		},
		'permission_callback' => $can( Redirection_Capabilities::CAP_REDIRECT_ADD ),
		'meta'                => $public( [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ] ),
	] );

	wp_register_ability( 'afup-redirection/update-redirect', [
		'label'               => 'Update redirect',
		'description'         => 'Updates an existing redirect. Only the provided fields are changed.',
		'category'            => 'redirection',
		'input_schema'        => [
			'type'                 => 'object',
			'properties'           => [ 'id' => [ 'type' => 'integer' ] ] + $redirect_fields + [
				'group_id' => [ 'type' => 'integer' ],
			],
			'required'             => [ 'id' ],
			'additionalProperties' => false,
		],
		'execute_callback'    => function ( $input ) {
			$current = afup_redirection_rest( 'GET', '/redirect', [ 'filterBy' => [ 'id' => $input['id'] ] ] );
			if ( is_wp_error( $current ) ) {
				return $current;
			}
			if ( empty( $current['items'] ) ) {
				return new WP_Error( 'redirection_not_found', 'Redirect not found.' );
			}

			$item   = $current['items'][0];
			$merged = $input + [
				'source'   => $item['url'],
				'target'   => $item['action_data']['url'] ?? '',
				'code'     => $item['action_code'],
				'regex'    => $item['regex'],
				'title'    => $item['title'],
				'enabled'  => $item['enabled'],
				'group_id' => $item['group_id'],
			];

			$result = afup_redirection_rest( 'POST', '/redirect/' . (int) $input['id'], afup_redirection_payload( $merged ) );
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			if ( isset( $input['enabled'] ) && $input['enabled'] !== $item['enabled'] ) {
				$action = $input['enabled'] ? 'enable' : 'disable';
				$toggle = afup_redirection_rest( 'POST', '/bulk/redirect/' . $action, [ 'items' => [ (int) $input['id'] ] ] );
				if ( is_wp_error( $toggle ) ) {
					return $toggle;
				}
				$result['item']['enabled'] = $input['enabled'];
			}

			return $result['item'];
		},
		'permission_callback' => $can( Redirection_Capabilities::CAP_REDIRECT_ADD ),
		'meta'                => $public( [ 'readonly' => false, 'destructive' => false, 'idempotent' => true ] ),
	] );

	wp_register_ability( 'afup-redirection/delete-redirects', [
		'label'               => 'Delete redirects',
		'description'         => 'Permanently deletes redirects by ID.',
		'category'            => 'redirection',
		'input_schema'        => [
			'type'                 => 'object',
			'properties'           => [
				'ids' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ], 'minItems' => 1 ],
			],
			'required'             => [ 'ids' ],
			'additionalProperties' => false,
		],
		'execute_callback'    => function ( $input ) {
			$result = afup_redirection_rest( 'POST', '/bulk/redirect/delete', [ 'items' => array_map( 'intval', $input['ids'] ) ] );

			return is_wp_error( $result ) ? $result : [ 'deleted' => array_map( 'intval', $input['ids'] ) ];
		},
		'permission_callback' => $can( Redirection_Capabilities::CAP_REDIRECT_DELETE ),
		'meta'                => $public( [ 'readonly' => false, 'destructive' => true, 'idempotent' => true ] ),
	] );

	wp_register_ability( 'afup-redirection/list-groups', [
		'label'               => 'List redirect groups',
		'description'         => 'Lists Redirection groups, used to organise redirects.',
		'category'            => 'redirection',
		'input_schema'        => [
			'type'                 => 'object',
			'default'              => [],
			'properties'           => $pagination,
			'additionalProperties' => false,
		],
		'execute_callback'    => function ( $input = [] ) {
			$input = (array) $input;

			return afup_redirection_rest( 'GET', '/group', [
				'page'     => $input['page'] ?? 0,
				'per_page' => $input['per_page'] ?? 50,
			] );
		},
		'permission_callback' => $can( Redirection_Capabilities::CAP_GROUP_MANAGE ),
		'meta'                => $public( [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ] ),
	] );

	wp_register_ability( 'afup-redirection/list-404s', [
		'label'               => 'List 404 errors',
		'description'         => 'Lists URLs that returned a 404, grouped by URL with hit counts (most frequent first) or as raw log entries.',
		'category'            => 'redirection',
		'input_schema'        => [
			'type'                 => 'object',
			'default'              => [],
			'properties'           => $pagination + [
				'grouped' => [ 'type' => 'boolean', 'default' => true, 'description' => 'Group by URL with a hit count.' ],
				'url'     => [ 'type' => 'string', 'description' => 'Substring of the requested URL.' ],
			],
			'additionalProperties' => false,
		],
		'execute_callback'    => function ( $input = [] ) {
			$input  = (array) $input;
			$params = [
				'page'      => $input['page'] ?? 0,
				'per_page'  => $input['per_page'] ?? 50,
				'direction' => 'desc',
				'filterBy'  => array_filter( [ 'url' => $input['url'] ?? null ] ),
			];
			if ( $input['grouped'] ?? true ) {
				$params['groupBy'] = 'url';
			}

			return afup_redirection_rest( 'GET', '/404', $params );
		},
		'permission_callback' => $can( Redirection_Capabilities::CAP_404_MANAGE ),
		'meta'                => $public( [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ] ),
	] );
} );

function afup_redirection_rest( $method, $route, array $params = [] ) {
	$request = new WP_REST_Request( $method, '/redirection/v1' . $route );
	if ( $method === 'GET' ) {
		$request->set_query_params( $params );
	} else {
		$request->set_body_params( $params );
	}

	$response = rest_do_request( $request );

	return $response->is_error() ? $response->as_error() : $response->get_data();
}

function afup_redirection_payload( array $input ) {
	return [
		'url'         => $input['source'],
		'action_type' => 'url',
		'action_code' => $input['code'] ?? 301,
		'action_data' => [ 'url' => $input['target'] ],
		'match_type'  => 'url',
		'regex'       => empty( $input['regex'] ) ? 0 : 1,
		'title'       => $input['title'] ?? '',
		'group_id'    => $input['group_id'],
		'status'      => ( $input['enabled'] ?? true ) ? 'enabled' : 'disabled',
	];
}

function afup_redirection_find( $source ) {
	$result = afup_redirection_rest( 'GET', '/redirect', [ 'filterBy' => [ 'url' => $source ], 'per_page' => 5 ] );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	foreach ( $result['items'] as $item ) {
		if ( $item['url'] === $source ) {
			return $item;
		}
	}

	return new WP_Error( 'redirection_not_found', 'Redirect created but not found.' );
}
