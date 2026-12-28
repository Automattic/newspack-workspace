<?php
/** Shared by the scope tests: act as a real managed credential with the given scope. */
if ( ! defined( 'REST_REQUEST' ) ) { define( 'REST_REQUEST', true ); }
// Handlers under test send JSON from admin-ajax; core warns about that inside REST.
add_filter( 'doing_it_wrong_trigger_error', '__return_false' );
function aa_use_scope( $user_id, array $scope ) {
	$api        = new Agent_Access_API();
	$credential = $api->get_existing_password( $user_id );
	if ( ! $credential ) { $credential = $api->create_password( $user_id ); }
	if ( is_wp_error( $credential ) ) { throw new RuntimeException( 'Credential fixture failed' ); }
	Agent_Access_Scope::save( $user_id, $credential['uuid'], $scope );
	Agent_Access_Rate_Limiter::save( $user_id, $credential['uuid'], 'unlimited' );
	wp_set_current_user( $user_id );
	$GLOBALS['wp_rest_application_password_uuid'] = $credential['uuid'];
}
