<?php
/**
 * Fires once the page body opens.
 *
 * @since 5.2.0
 */
do_action( 'wp_body_open' );

function get_option_value( $option ) {
	/**
	 * Filters the value of an existing option before it is retrieved.
	 *
	 * @since 1.5.0
	 * @since 4.4.0 The `$option` parameter was added.
	 *
	 * @param mixed $pre_option The value to return instead.
	 */
	$pre = apply_filters( "pre_option_{$option}", false, $option );

	/** This filter is documented in wp-includes/option.php */
	$value = apply_filters( 'option_' . $option, $pre );

	return $value;
}

/**
 * Filters the login header title.
 *
 * @since 2.1.0
 * @deprecated 5.2.0 Use {@see 'login_headertext'} instead.
 */
$title = apply_filters_deprecated( 'login_headertitle', array( $title ), '5.2.0', 'login_headertext', 'Use the text filter.' );

/**
 * Fires on activation in a network.
 *
 * @since MU (3.0.0)
 */
do_action_ref_array( 'wpmu_new_blog', array( $blog_id ) );

function old_thing() {
	_deprecated_function( __FUNCTION__, '5.5.0', 'new_thing()' );
	/**
	 * Fires for each post type.
	 *
	 * @since 3.7.0
	 */
	do_action( "save_post_{$post->post_type}", $post_id );
}

class Old_Class {
	public function old_method() {
		_deprecated_function( __METHOD__, '4.9.0' );
		$args = array(
			/**
			 * Filters the widget title.
			 *
			 * @since 2.6.0
			 */
			'title' => apply_filters( 'widget_title', $title ),
		);
		do_action_deprecated( 'old_action', array(), '6.0.0' );
	}
}

// Plumbing: a name that is only a variable is not a hook.
function apply_filters_deprecated_fake( $hook_name, $args ) {
	return apply_filters_ref_array( $hook_name, $args );
}

add_filter( 'not_a_hook_call', '__return_true' );
$cb = function () {
	/**
	 * A filter in a closure.
	 *
	 * @since 6.1.0
	 */
	return apply_filters( 'in_closure', 1 );
};
