<?php
/**
 * Options Page Abilities
 *
 * @package Hoverboard
 */

/**
 * Look up an ACF options page by its menu slug.
 *
 * @param string $slug Options page menu slug.
 * @return array|WP_Error The options page, or an error listing the slugs.
 */
function hb_ai_get_options_page( $slug ) {
	$page = acf_get_options_page( $slug );

	if ( $page ) {
		return $page;
	}

	return new WP_Error(
		'hb_ai_unknown_options_page',
		sprintf(
			/* translators: 1: options page slug, 2: comma-separated list of slugs. */
			__( 'No options page "%1$s". Available: %2$s', 'hb' ),
			$slug,
			implode( ', ', array_keys( hb_ai_list_options_pages() ) )
		)
	);
}

/**
 * Options pages the current user may edit, keyed by menu slug.
 *
 * @return array Map of menu slug to page title.
 */
function hb_ai_list_options_pages() {
	$pages = array();

	foreach ( (array) acf_get_options_pages() as $slug => $page ) {
		if ( current_user_can( $page['capability'] ) ) {
			$pages[ $slug ] = $page['page_title'];
		}
	}

	return $pages;
}

/**
 * Whether the current user may edit the given options page, by the page's own capability.
 *
 * @param array $input Ability input.
 * @return bool Whether the current user may edit this options page.
 */
function hb_ai_can_edit_options_page( array $input ) {
	$page = acf_get_options_page( isset( $input['page'] ) ? (string) $input['page'] : '' );

	// An unknown or omitted page falls through so the ability can answer with the page list.
	return $page ? current_user_can( $page['capability'] ) : current_user_can( 'edit_posts' );
}

/**
 * List an options page's fields with their current values, or list the pages.
 *
 * @param array $input Ability input.
 * @return array|WP_Error Field list or page list, or an error.
 */
function hb_ai_get_options_fields( array $input ) {
	if ( empty( $input['page'] ) ) {
		return array( 'pages' => hb_ai_list_options_pages() );
	}

	$page = hb_ai_get_options_page( (string) $input['page'] );

	if ( is_wp_error( $page ) ) {
		return $page;
	}

	return array(
		'page'   => $page['menu_slug'],
		'fields' => hb_ai_read_fields(
			hb_ai_get_screen_fields( array( 'options_page' => $page['menu_slug'] ) ),
			$page['post_id']
		),
	);
}

/**
 * Write ACF field values on an options page.
 *
 * @param array $input Ability input.
 * @return array|WP_Error What was written and what it replaced, or an error.
 */
function hb_ai_update_options_fields( array $input ) {
	$page = hb_ai_get_options_page( isset( $input['page'] ) ? (string) $input['page'] : '' );

	if ( is_wp_error( $page ) ) {
		return $page;
	}

	$prepared = hb_ai_prepare_field_values(
		hb_ai_get_screen_fields( array( 'options_page' => $page['menu_slug'] ) ),
		$input
	);

	if ( is_wp_error( $prepared ) ) {
		return $prepared;
	}

	$previous = array();

	foreach ( $prepared as $key => $item ) {
		$previous[ $item[2] ] = hb_ai_acf_to_names( $item[0], get_field( $key, $page['post_id'], false ) );
		update_field( $key, $item[1], $page['post_id'] );
	}

	// ACF's own hook, fired as its options screen fires it on save, so site code hooked there runs.
	do_action( 'acf/options_page/save', $page['post_id'], $page['menu_slug'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores

	return array(
		'page'     => $page['menu_slug'],
		'updated'  => array_keys( $previous ),
		'previous' => $previous,
	);
}

/**
 * Register the options page abilities.
 *
 * @return void
 */
function hb_register_ai_options_abilities() {
	if ( ! function_exists( 'acf_get_options_pages' ) ) {
		return;
	}

	wp_register_ability(
		'hb/get-options-fields',
		array(
			'label'               => __( 'Get options page fields', 'hb' ),
			'description'         => __( 'List the ACF fields on a site-wide options page (such as Global Options) with their current values, structure and the value format each expects. Omit page to list the options pages. Values come back in the same shape update-options-fields accepts.', 'hb' ),
			'category'            => 'hb-content',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'page' => array(
						'type'        => 'string',
						'description' => __( 'Menu slug of the options page. Omit to list the pages.', 'hb' ),
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'pages'  => array(
						'type'        => 'object',
						'description' => __( 'Map of options page slug to title, when page was omitted.', 'hb' ),
					),
					'page'   => array( 'type' => 'string' ),
					'fields' => array(
						'type'        => 'array',
						'description' => __( 'Fields described as get-fields describes them.', 'hb' ),
					),
				),
			),
			'execute_callback'    => 'hb_ai_get_options_fields',
			'permission_callback' => 'hb_ai_can_edit_options_page',
			'meta'                => array_merge(
				hb_ai_ability_meta(),
				array(
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				)
			),
		)
	);

	wp_register_ability(
		'hb/update-options-fields',
		array(
			'label'               => __( 'Update options page fields', 'hb' ),
			'description'         => __( 'Set ACF field values on a site-wide options page (such as Global Options). Same value shapes as update-fields: a repeater takes the full list of rows and replaces the existing ones, so send back every row to keep. Call get-options-fields first. ACF validation runs first and nothing is saved if any value fails. Options keep no revisions: the previous values are returned instead.', 'hb' ),
			'category'            => 'hb-content',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'page'   => array(
						'type'        => 'string',
						'description' => __( 'Menu slug of the options page.', 'hb' ),
					),
					'fields' => array(
						'type'        => 'object',
						'description' => __( 'Map of ACF field name to its new value. Omitted fields are left unchanged.', 'hb' ),
					),
				),
				'required'   => array( 'page', 'fields' ),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'page'     => array( 'type' => 'string' ),
					'updated'  => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'previous' => array(
						'type'        => 'object',
						'description' => __( 'Map of field name to the value it replaced, in the same shape.', 'hb' ),
					),
				),
			),
			'execute_callback'    => 'hb_ai_update_options_fields',
			'permission_callback' => 'hb_ai_can_edit_options_page',
			'meta'                => hb_ai_ability_meta(),
		)
	);
}
add_action( 'wp_abilities_api_init', 'hb_register_ai_options_abilities' );
