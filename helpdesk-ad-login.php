<?php
/**
 * Plugin Name: Help Desk AD Login
 * Description: Signs QuadTech staff in to the help desk with their Active Directory account. The HelpDeskEmployees and HelpDeskTechnicians groups decide each person's role, and HelpDeskApprovers can handle account requests. Local administrator accounts keep their WordPress password.
 * Version: 1.4.0
 * Requires PHP: 7.4
 * Author: Nana Konadu Adu Boampong
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Settings come from the container environment (docker-compose.override.yml),
 * so no password is stored in this file or in the database.
 */
function hdad_setting( $name, $default = '' ) {
	$value = getenv( $name );
	return ( false === $value || '' === $value ) ? $default : $value;
}

/* Two help desk roles. Both can only read; SupportCandy controls what each can do in the help desk. */
function hdad_ensure_roles() {
	if ( ! get_role( 'hd_employee' ) ) {
		add_role( 'hd_employee', 'Help Desk Employee', array( 'read' => true ) );
	}
	if ( ! get_role( 'hd_technician' ) ) {
		add_role( 'hd_technician', 'Help Desk Technician', array( 'read' => true ) );
	}
}
add_action( 'init', 'hdad_ensure_roles' );

/* Replace the normal WordPress password check with this plugin's check. */
remove_filter( 'authenticate', 'wp_authenticate_username_password', 20 );
remove_filter( 'authenticate', 'wp_authenticate_email_password', 20 );
add_filter( 'authenticate', 'hdad_authenticate', 20, 3 );

function hdad_error( $code = 'hdad_invalid' ) {
	$messages = array(
		'hdad_invalid'     => 'The username or password is incorrect.',
		'hdad_locked'      => 'This account is locked after too many wrong passwords. Try again in 15 minutes, or contact the IT office at ext. 4357.',
		'hdad_change'      => 'You must set a new password on a company computer before signing in to the help desk.',
		'hdad_not_allowed' => 'Your account does not have help desk access. Please contact the IT office at ext. 4357.',
		'hdad_unavailable' => 'Sign in is unavailable right now. Please contact the IT office at ext. 4357.',
	);
	return new WP_Error( $code, '<strong>Error:</strong> ' . $messages[ $code ] );
}

/* Accounts that keep a local WordPress password, so the site can be managed when DC01 is off. */
function hdad_local_admin( $username ) {
	$allowed = array_filter( array_map( 'trim', explode( ',', strtolower( hdad_setting( 'HD_LOCAL_ADMINS', 'admin' ) ) ) ) );
	$user    = get_user_by( 'login', $username );
	if ( ! $user && is_email( $username ) ) {
		$user = get_user_by( 'email', $username );
	}
	return ( $user && in_array( strtolower( $user->user_login ), $allowed, true ) ) ? $user : null;
}

function hdad_attr( $entry, $name ) {
	return isset( $entry[ $name ][0] ) ? (string) $entry[ $name ][0] : '';
}

function hdad_authenticate( $user, $username, $password ) {
	if ( $user instanceof WP_User || is_wp_error( $user ) ) {
		return $user;
	}

	$username = trim( (string) $username );
	$password = (string) $password;

	// An empty password would be accepted by LDAP as an anonymous sign in, so stop here.
	// Use the same error codes as WordPress, so the sign in page stays clean when it first loads.
	if ( '' === $username || '' === $password ) {
		$empty = new WP_Error();
		if ( '' === $username ) {
			$empty->add( 'empty_username', '<strong>Error:</strong> Please enter your username.' );
		}
		if ( '' === $password ) {
			$empty->add( 'empty_password', '<strong>Error:</strong> Please enter your password.' );
		}
		return $empty;
	}

	// 1. Local administrators: normal WordPress password.
	$local = hdad_local_admin( $username );
	if ( $local ) {
		return wp_authenticate_username_password( null, $local->user_login, $password );
	}

	// 2. Everyone else: Active Directory. Accepts john.employee, QUADTECH\john.employee or john.employee@quadtech.local.
	$domain  = strtolower( hdad_setting( 'HD_LDAP_DOMAIN', 'quadtech.local' ) );
	$netbios = strtolower( hdad_setting( 'HD_LDAP_NETBIOS', 'quadtech' ) );
	$login   = strtolower( $username );
	$login   = preg_replace( '/^' . preg_quote( $netbios, '/' ) . '\\\\/', '', $login );
	$login   = preg_replace( '/@' . preg_quote( $domain, '/' ) . '$/', '', $login );

	// Signing in with an email address: find the matching directory username.
	$by_email = '';
	if ( is_email( $login ) ) {
		$mapped = (string) apply_filters( 'hdad_login_from_email', '', $login );
		if ( '' === $mapped ) {
			$wp_user = get_user_by( 'email', $login );
			if ( $wp_user && hdad_is_ad_user( $wp_user->ID ) ) {
				$mapped = $wp_user->user_login;
			}
		}
		if ( '' !== $mapped ) {
			$login = strtolower( $mapped );
		} else {
			$by_email = $login; // Last try: the mail or userPrincipalName attribute in AD.
		}
	}
	if ( '' === $by_email && ! preg_match( '/^[a-z0-9._-]{1,64}$/', $login ) ) {
		return hdad_error();
	}

	$bind_dn   = hdad_setting( 'HD_LDAP_BIND_DN' );
	$bind_pass = hdad_setting( 'HD_LDAP_BIND_PASS' );
	if ( ! function_exists( 'ldap_connect' ) || '' === $bind_dn || '' === $bind_pass ) {
		error_log( 'Help Desk AD Login: LDAP extension or settings missing.' );
		return hdad_error( 'hdad_unavailable' );
	}

	$conn = ldap_connect( 'ldap://' . hdad_setting( 'HD_LDAP_HOST' ) . ':' . (int) hdad_setting( 'HD_LDAP_PORT', '389' ) );
	if ( ! $conn ) {
		return hdad_error( 'hdad_unavailable' );
	}
	ldap_set_option( $conn, LDAP_OPT_PROTOCOL_VERSION, 3 );
	ldap_set_option( $conn, LDAP_OPT_REFERRALS, 0 );
	ldap_set_option( $conn, LDAP_OPT_NETWORK_TIMEOUT, 5 );

	// Sign in as the service account to look the user up.
	if ( ! @ldap_bind( $conn, $bind_dn, $bind_pass ) ) {
		error_log( 'Help Desk AD Login: service account sign in failed: ' . ldap_error( $conn ) );
		return hdad_error( 'hdad_unavailable' );
	}

	if ( '' !== $by_email ) {
		$safe   = ldap_escape( $by_email, '', LDAP_ESCAPE_FILTER );
		$filter = sprintf( '(&(objectCategory=person)(objectClass=user)(|(mail=%s)(userPrincipalName=%s)))', $safe, $safe );
	} else {
		$filter = sprintf( '(&(objectCategory=person)(objectClass=user)(sAMAccountName=%s))', ldap_escape( $login, '', LDAP_ESCAPE_FILTER ) );
	}
	$search  = @ldap_search( $conn, hdad_setting( 'HD_LDAP_BASE_DN' ), $filter, array( 'samaccountname', 'memberof', 'givenname', 'sn', 'displayname', 'mail' ) );
	$entries = $search ? ldap_get_entries( $conn, $search ) : false;
	if ( ! $entries || 1 !== (int) $entries['count'] ) {
		ldap_unbind( $conn );
		return hdad_error();
	}
	$entry = $entries[0];

	// Check the password by signing in to DC01 as the user. Wrong passwords count toward the AD lockout.
	if ( ! @ldap_bind( $conn, $entry['dn'], $password ) ) {
		$detail = '';
		ldap_get_option( $conn, LDAP_OPT_DIAGNOSTIC_MESSAGE, $detail );
		ldap_unbind( $conn );
		if ( false !== strpos( (string) $detail, 'data 775' ) ) {
			return hdad_error( 'hdad_locked' );
		}
		if ( false !== strpos( (string) $detail, 'data 773' ) ) {
			return hdad_error( 'hdad_change' );
		}
		return hdad_error();
	}
	ldap_unbind( $conn );

	// Role from group membership, checked at every sign in.
	$groups = array();
	if ( ! empty( $entry['memberof'] ) ) {
		for ( $i = 0; $i < (int) $entry['memberof']['count']; $i++ ) {
			$groups[] = strtolower( $entry['memberof'][ $i ] );
		}
	}
	$tech_group     = strtolower( hdad_setting( 'HD_LDAP_TECH_GROUP' ) );
	$emp_group      = strtolower( hdad_setting( 'HD_LDAP_EMPLOYEE_GROUP' ) );
	$approver_group = strtolower( hdad_setting( 'HD_LDAP_APPROVER_GROUP' ) );
	$is_approver    = '' !== $approver_group && in_array( $approver_group, $groups, true );
	if ( '' !== $tech_group && in_array( $tech_group, $groups, true ) ) {
		$role = 'hd_technician';
	} elseif ( ( '' !== $emp_group && in_array( $emp_group, $groups, true ) ) || $is_approver ) {
		$role = 'hd_employee';
	} else {
		return hdad_error( 'hdad_not_allowed' );
	}

	// Create or update the matching WordPress user. It gets a random password that is never used.
	$login = strtolower( hdad_attr( $entry, 'samaccountname' ) ) ?: $login;
	$data  = array(
		'user_login'   => $login,
		'first_name'   => hdad_attr( $entry, 'givenname' ),
		'last_name'    => hdad_attr( $entry, 'sn' ),
		'display_name' => hdad_attr( $entry, 'displayname' ) ?: $login,
		'role'         => $role,
	);

	$existing = get_user_by( 'login', $login );
	if ( $existing ) {
		if ( user_can( $existing, 'manage_options' ) ) {
			return hdad_error( 'hdad_not_allowed' ); // Never turn a WordPress administrator into a directory user.
		}
		$data['ID'] = $existing->ID;
		$result     = wp_update_user( $data );
	} else {
		$mail               = (string) apply_filters( 'hdad_user_email', hdad_attr( $entry, 'mail' ), $login );
		$data['user_pass']  = wp_generate_password( 32, true, true );
		$data['user_email'] = ( $mail && ! email_exists( $mail ) ) ? $mail : $login . '@' . $domain;
		$result             = wp_insert_user( $data );
	}

	if ( is_wp_error( $result ) ) {
		error_log( 'Help Desk AD Login: could not save user ' . $login . ': ' . $result->get_error_message() );
		return hdad_error( 'hdad_unavailable' );
	}

	update_user_meta( (int) $result, 'hdad_ad_user', 1 );
	$signed_in = get_user_by( 'id', (int) $result );

	// Replace a placeholder @domain address with a real one (request email or AD E-mail field), at every sign in.
	hdad_fix_email( $signed_in, hdad_attr( $entry, 'mail' ), $domain );

	// Account request approvers come from the HelpDeskApprovers group, checked at every sign in.
	if ( $is_approver ) {
		$signed_in->add_cap( 'hd_manage_requests' );
	} else {
		$signed_in->remove_cap( 'hd_manage_requests' );
	}

	// HelpDeskTechnicians members become SupportCandy agents automatically.
	hdad_sync_agent( $signed_in, 'hd_technician' === $role );

	return $signed_in;
}

/**
 * Notifications go to the profile email, so it must be a real mailbox.
 * If the profile still has a placeholder like jane.doe@quadtech.local, use the email from the
 * person's account request, or else the E-mail field in AD, and update SupportCandy's customer record too.
 */
function hdad_fix_email( WP_User $user, $ad_mail, $domain ) {
	$current = strtolower( (string) $user->user_email );
	$suffix  = '@' . strtolower( $domain );
	if ( '' !== $current && substr( $current, -strlen( $suffix ) ) !== $suffix ) {
		return; // Already a real address; never overwrite what the person set.
	}
	$wanted = strtolower( trim( (string) apply_filters( 'hdad_user_email', (string) $ad_mail, $user->user_login ) ) );
	if ( ! is_email( $wanted ) || $wanted === $current || substr( $wanted, -strlen( $suffix ) ) === $suffix ) {
		return;
	}
	$owner = email_exists( $wanted );
	if ( $owner && (int) $owner !== (int) $user->ID ) {
		error_log( 'Help Desk AD Login: ' . $wanted . ' already belongs to another account, not changing ' . $user->user_login );
		return;
	}
	$result = wp_update_user(
		array(
			'ID'         => $user->ID,
			'user_email' => $wanted,
		)
	);
	if ( is_wp_error( $result ) ) {
		error_log( 'Help Desk AD Login: could not update email for ' . $user->user_login . ': ' . $result->get_error_message() );
		return;
	}
	$user->user_email = $wanted;

	if ( class_exists( 'WPSC_Customer' ) ) {
		try {
			$customer = WPSC_Customer::get_by_user_id( $user->ID );
			if ( $customer && $customer->id && strtolower( (string) $customer->email ) !== $wanted ) {
				$customer->email = $wanted;
				$customer->save();
			}
		} catch ( \Throwable $e ) {
			error_log( 'Help Desk AD Login: could not update SupportCandy customer email for ' . $user->user_login . ': ' . $e->getMessage() );
		}
	}
}

/**
 * Make a technician a SupportCandy agent, the same way SupportCandy's own "Add new" agent button does.
 * If someone leaves the technician group, only agents that this plugin added are deactivated;
 * agents added by hand in SupportCandy are never changed.
 */
function hdad_sync_agent( WP_User $user, $is_technician ) {
	if ( ! class_exists( 'WPSC_Agent' ) || ! class_exists( 'WPSC_Customer' ) ) {
		return; // SupportCandy is not active.
	}
	try {
		$agent = WPSC_Agent::get_by_user_id( $user->ID );

		if ( ! $is_technician ) {
			if ( $agent && $agent->id && $agent->is_active && get_user_meta( $user->ID, 'hdad_auto_agent', true ) ) {
				$agent->is_active = 0;
				$agent->save();
				$user->remove_cap( 'wpsc_agent' );
				delete_user_meta( $user->ID, 'hdad_auto_agent' );
			}
			return;
		}

		if ( $agent && $agent->id && $agent->is_active ) {
			return; // Already an agent.
		}

		// Find the "Agent" role (not "Administrator").
		$roles   = get_option( 'wpsc-agent-roles', array() );
		$role_id = 0;
		foreach ( (array) $roles as $id => $details ) {
			$label = is_array( $details ) && isset( $details['label'] ) ? $details['label'] : '';
			if ( 'agent' === strtolower( trim( (string) $label ) ) ) {
				$role_id = (int) $id;
				break;
			}
		}
		if ( ! $role_id && isset( $roles[2] ) ) {
			$role_id = 2;
		}
		if ( ! $role_id ) {
			error_log( 'Help Desk AD Login: no SupportCandy Agent role found.' );
			return;
		}

		// Every agent needs a matching SupportCandy customer record.
		$customer = WPSC_Customer::get_by_user_id( $user->ID );
		if ( ! $customer || ! $customer->id ) {
			$customer = WPSC_Customer::insert(
				array(
					'user'  => $user->ID,
					'name'  => $user->display_name,
					'email' => $user->user_email,
				)
			);
		}
		if ( ! is_object( $customer ) || ! $customer->id ) {
			error_log( 'Help Desk AD Login: could not find or create a SupportCandy customer for ' . $user->user_login );
			return;
		}

		if ( $agent && $agent->id ) {
			// Reactivate an existing, inactive agent.
			$agent->is_active = 1;
			$agent->role      = $role_id;
			$agent->customer  = $customer->id;
			$agent->save();
			$user->add_cap( 'wpsc_agent' );
		} else {
			$agent = WPSC_Agent::insert(
				array(
					'user'      => $user->ID,
					'customer'  => $customer->id,
					'role'      => $role_id,
					'name'      => $user->display_name,
					'is_active' => 1,
				)
			);
			if ( ! is_object( $agent ) || ! $agent->id ) {
				error_log( 'Help Desk AD Login: could not create SupportCandy agent for ' . $user->user_login );
				return;
			}
			if ( $agent->has_cap( 'backend-access' ) ) {
				$user->add_cap( 'wpsc_agent' );
			}
			// Copy the company working hours, as SupportCandy does for new agents.
			if ( class_exists( 'WPSC_Working_Hour' ) ) {
				$company_whs = WPSC_Working_Hour::get();
				for ( $i = 1; $i <= 7; $i++ ) {
					if ( isset( $company_whs[ $i ] ) ) {
						WPSC_Working_Hour::insert(
							array(
								'agent'      => $agent->id,
								'day'        => $i,
								'start_time' => $company_whs[ $i ]->start_time,
								'end_time'   => $company_whs[ $i ]->end_time,
							)
						);
					}
				}
			}
		}

		$agent->reset_workload();
		$agent->reset_unresolved_count();
		update_user_meta( $user->ID, 'hdad_auto_agent', 1 );
		do_action( 'after_set_add_agent', $agent );

	} catch ( \Throwable $e ) {
		// Never block a sign in because of the agent step.
		error_log( 'Help Desk AD Login: agent setup failed for ' . $user->user_login . ': ' . $e->getMessage() );
	}
}

/* Directory users change their password in Active Directory, not in WordPress. */
function hdad_is_ad_user( $user_id ) {
	return (bool) get_user_meta( (int) $user_id, 'hdad_ad_user', true );
}

add_filter(
	'allow_password_reset',
	function ( $allow, $user_id ) {
		return hdad_is_ad_user( $user_id ) ? false : $allow;
	},
	10,
	2
);

add_filter(
	'show_password_fields',
	function ( $show, $profile_user ) {
		return ( $profile_user instanceof WP_User && hdad_is_ad_user( $profile_user->ID ) ) ? false : $show;
	},
	10,
	2
);
