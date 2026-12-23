<?php
/**
 * Plugin Name: Help Desk Branding
 * Description: Branded sign in page and login flow for the IT Help Desk capstone project.
 * Version: 1.9.0
 * Author: Nana Konadu Adu Boampong
 * License: GPL2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Address of the registration screen.
 */
function hd_register_url() {
	return add_query_arg( 'action', 'hd_register', wp_login_url() );
}

/**
 * Find the page that holds the SupportCandy portal.
 */
function hd_support_url() {
	$pages = get_posts(
		array(
			'post_type'   => 'page',
			'post_status' => 'publish',
			'numberposts' => -1,
		)
	);
	foreach ( $pages as $page ) {
		if ( has_shortcode( $page->post_content, 'supportcandy' ) ) {
			return get_permalink( $page );
		}
	}
	return home_url( '/' );
}

/**
 * True when the login screen is showing the normal sign in form.
 */
function hd_is_signin_screen() {
	$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : 'login';
	return in_array( $action, array( 'login', '' ), true );
}

/* Styles and font for the login page. */
add_action(
	'login_enqueue_scripts',
	function () {
		wp_enqueue_style( 'hd-plex', 'https://fonts.googleapis.com/css2?family=IBM+Plex+Sans:wght@400;500;600;700&display=swap', array(), null );
		wp_enqueue_style( 'hd-login', plugins_url( 'assets/login.css', __FILE__ ), array( 'login' ), '1.3.0' );
	}
);

/* Logo links to the help desk and shows the site name. */
add_filter(
	'login_headerurl',
	function () {
		return home_url( '/' );
	}
);
add_filter(
	'login_headertext',
	function () {
		return get_bloginfo( 'name' );
	}
);

/* Heading and subtitle at the top of the card. */
add_filter(
	'login_message',
	function ( $message ) {
		if ( ! hd_is_signin_screen() ) {
			return $message;
		}
		$intro = '<div class="hd-intro"><h2>Sign in</h2><p>Use your company network account.</p></div>';
		return $intro . $message;
	}
);

/* Security note inside the card. */
add_action(
	'login_form',
	function () {
		echo '<div class="hd-note">'
			. '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#1F5FAD" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="11" width="16" height="10" rx="2"></rect><path d="M8 11V7a4 4 0 0 1 8 0v4"></path></svg>'
			. '<span>Secure sign in with your company domain account.</span>'
			. '</div>';
	}
);

/* Help line under the card, and move the heading inside the card. */
add_action(
	'login_footer',
	function () {
		if ( hd_is_signin_screen() ) {
			echo '<p class="hd-help">Need an account? <a href="' . esc_url( hd_register_url() ) . '">Request one here</a><br>Forgot your password? Contact the IT office at ext. 4357.</p>';
		} else {
			echo '<p class="hd-help">Already have an account? <a href="' . esc_url( wp_login_url() ) . '">Sign in</a></p>';
		}
		echo '<script>(function(){var i=document.querySelector(".hd-intro"),f=document.getElementById("loginform");if(i&&f){f.insertBefore(i,f.firstChild);}})();</script>';
	}
);

/* Hide the language picker. */
add_filter( 'login_display_language_dropdown', '__return_false' );

/* Send employees and technicians to the help desk after sign in. */
add_filter(
	'login_redirect',
	function ( $redirect_to, $requested, $user ) {
		if ( ! ( $user instanceof WP_User ) ) {
			return $redirect_to;
		}
		if ( user_can( $user, 'manage_options' ) ) {
			return $redirect_to;
		}
		return hd_support_url();
	},
	10,
	3
);

/* Visitors who are not signed in go to the branded login page. */
add_action(
	'template_redirect',
	function () {
		if ( is_user_logged_in() || ! is_singular() ) {
			return;
		}
		$post = get_queried_object();
		if ( $post instanceof WP_Post && ( has_shortcode( $post->post_content, 'supportcandy' ) || has_shortcode( $post->post_content, 'hd_profile' ) ) ) {
			wp_safe_redirect( wp_login_url( get_permalink( $post ) ) );
			exit;
		}
	}
);

/* Only administrators see the WordPress toolbar. */
add_filter(
	'show_admin_bar',
	function ( $show ) {
		return current_user_can( 'manage_options' ) ? $show : false;
	}
);

/**
 * True on the page that holds the SupportCandy portal.
 */
function hd_is_portal() {
	if ( ! is_singular() ) {
		return false;
	}
	$post = get_queried_object();
	return $post instanceof WP_Post && ( has_shortcode( $post->post_content, 'supportcandy' ) || has_shortcode( $post->post_content, 'hd_profile' ) );
}

/**
 * True when the user is a SupportCandy agent (technician).
 */
function hd_is_agent( $user_id ) {
	static $cache = array();
	$user_id = (int) $user_id;
	if ( isset( $cache[ $user_id ] ) ) {
		return $cache[ $user_id ];
	}
	$is = user_can( $user_id, 'wpsc_agent' ) || 'technician' === get_user_meta( $user_id, 'hd_approved_role', true );
	if ( ! $is ) {
		global $wpdb;
		$table = $wpdb->prefix . 'psmsc_agents';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
			$old   = $wpdb->suppress_errors( true );
			$found = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE `user` = %d", $user_id ) );
			$wpdb->suppress_errors( $old );
			$is = (int) $found > 0;
		}
	}
	$cache[ $user_id ] = $is;
	return $is;
}

/**
 * Role name shown to people: Administrator, Technician or Employee.
 */
function hd_role_label( $user_id ) {
	if ( user_can( $user_id, 'manage_options' ) ) {
		return 'Administrator';
	}
	return hd_is_agent( $user_id ) ? 'Technician' : 'Employee';
}

/**
 * Initials for the avatar circle.
 */
function hd_initials( $name ) {
	$parts = preg_split( '/\s+/', trim( $name ) );
	return strtoupper( substr( $parts[0], 0, 1 ) . ( count( $parts ) > 1 ? substr( end( $parts ), 0, 1 ) : '' ) );
}

/**
 * Address of the profile page.
 */
function hd_profile_url() {
	$id = (int) get_option( 'hd_profile_page' );
	if ( $id && 'publish' === get_post_status( $id ) ) {
		return get_permalink( $id );
	}
	return hd_support_url();
}

/* Create the profile page once, the first time an administrator opens the dashboard. */
add_action(
	'admin_init',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$id = (int) get_option( 'hd_profile_page' );
		if ( $id && get_post_status( $id ) ) {
			return;
		}
		$id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'My Profile',
				'post_name'    => 'my-profile',
				'post_content' => '<!-- wp:shortcode -->[hd_profile]<!-- /wp:shortcode -->',
			)
		);
		if ( $id && ! is_wp_error( $id ) ) {
			update_option( 'hd_profile_page', $id );
		}
	}
);

/* Mark the portal page so its styles apply only there. */
add_filter(
	'body_class',
	function ( $classes ) {
		if ( hd_is_portal() ) {
			$classes[] = 'hd-portal';
			if ( is_user_logged_in() ) {
				$classes[] = 'hd-role-' . strtolower( hd_role_label( get_current_user_id() ) );
			}
		}
		return $classes;
	}
);

/* Styles and font for the portal page. */
add_action(
	'wp_enqueue_scripts',
	function () {
		if ( ! hd_is_portal() ) {
			return;
		}
		wp_enqueue_style( 'hd-plex', 'https://fonts.googleapis.com/css2?family=IBM+Plex+Sans:wght@400;500;600;700&display=swap', array(), null );
		wp_enqueue_style( 'hd-portal', plugins_url( 'assets/portal.css', __FILE__ ), array(), '1.4.0' );
	},
	100
);

/**
 * True when an email address cannot receive mail: an internal .local address or empty.
 */
function hd_is_placeholder_email( $email ) {
	$email = strtolower( trim( (string) $email ) );
	return '' === $email || ! is_email( $email ) || '.local' === substr( $email, -6 );
}

/**
 * Keep SupportCandy's customer record in step with the profile email, so ticket emails follow it.
 */
function hd_sync_customer_email( $user_id, $email ) {
	if ( ! class_exists( 'WPSC_Customer' ) ) {
		return;
	}
	try {
		$customer = WPSC_Customer::get_by_user_id( (int) $user_id );
		if ( $customer && $customer->id && strtolower( (string) $customer->email ) !== strtolower( $email ) ) {
			$customer->email = $email;
			$customer->save();
		}
	} catch ( \Throwable $e ) {
		error_log( 'Help Desk Branding: could not update SupportCandy customer email: ' . $e->getMessage() );
	}
}

/* Top bar with the logo, the signed in user and a sign out link. */
add_action(
	'wp_body_open',
	function () {
		if ( ! hd_is_portal() || ! is_user_logged_in() ) {
			return;
		}
		$user       = wp_get_current_user();
		$name       = $user->display_name ? $user->display_name : $user->user_login;
		$initials   = hd_initials( $name );
		$on_profile = has_shortcode( get_queried_object()->post_content, 'hd_profile' );
		?>
		<div class="hd-bar">
			<div class="hd-bar-inner">
				<a class="hd-brand" href="<?php echo esc_url( hd_support_url() ); ?>">
					<span class="hd-logo" aria-hidden="true">
						<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#FFFFFF" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 0 1 18 0v5a2 2 0 0 1-2 2h-2v-6h4"></path><path d="M3 12v5a2 2 0 0 0 2 2h2v-6H3"></path></svg>
					</span>
					<?php echo esc_html( get_bloginfo( 'name' ) ); ?>
				</a>
				<nav class="hd-nav" aria-label="Main">
					<a href="<?php echo esc_url( hd_support_url() ); ?>" class="<?php echo $on_profile ? '' : 'is-active'; ?>"<?php echo $on_profile ? '' : ' aria-current="page"'; ?>>Help Desk</a>
					<a href="<?php echo esc_url( hd_profile_url() ); ?>" class="<?php echo $on_profile ? 'is-active' : ''; ?>"<?php echo $on_profile ? ' aria-current="page"' : ''; ?>>My Profile</a>
					<?php
					if ( current_user_can( 'hd_manage_requests' ) ) :
						$hd_pending = hd_pending_request_count();
						?>
						<a href="<?php echo esc_url( hd_requests_url() ); ?>">Account Requests<?php echo $hd_pending ? ' (' . (int) $hd_pending . ')' : ''; ?></a>
					<?php endif; ?>
				</nav>
				<div class="hd-user">
					<a class="hd-user-link" href="<?php echo esc_url( hd_profile_url() ); ?>">
						<span class="hd-avatar" aria-hidden="true"><?php echo esc_html( $initials ); ?></span>
						<span class="hd-name"><?php echo esc_html( $name ); ?></span>
					</a>
					<a class="hd-signout" href="<?php echo esc_url( wp_logout_url() ); ?>">Sign out</a>
				</div>
			</div>
		</div>
		<?php if ( hd_is_placeholder_email( $user->user_email ) && ! $on_profile ) : ?>
			<div role="alert" style="background:#FFF4CE;border-bottom:1px solid #E8C55A;color:#4A3B00;padding:12px 16px;text-align:center;font-size:15px;">
				<strong>Add your email address</strong> so you receive ticket updates and replies.
				<a href="<?php echo esc_url( hd_profile_url() ); ?>" style="font-weight:600;margin-left:6px;">Update it in My Profile</a>
			</div>
		<?php endif; ?>
		<?php
	}
);

/* ---------- Registration ---------- */

/**
 * Account approval details for a user.
 * Returns array( status, requested role ). Status is '' for accounts created by IT.
 */
function hd_get_request( $user_id ) {
	$status = get_user_meta( $user_id, 'hd_account_status', true );
	$role   = get_user_meta( $user_id, 'hd_requested_role', true );
	if ( ! $status && 'pending' === get_user_meta( $user_id, 'hd_request_status', true ) ) {
		$status = 'pending';
		$role   = 'technician';
	}
	return array( (string) $status, $role ? (string) $role : 'employee' );
}

add_action( 'login_form_hd_register', 'hd_handle_register' );

/**
 * Account requests are stored as private records, not as WordPress users.
 * IT creates the account in Active Directory, then the person signs in with it.
 */
add_action(
	'init',
	function () {
		register_post_type(
			'hd_acct_request',
			array(
				'label'           => 'Account Requests',
				'public'          => false,
				'show_ui'         => false,
				'rewrite'         => false,
				'query_var'       => false,
				'supports'        => array( 'title' ),
				'capability_type' => 'post',
			)
		);
	}
);

/**
 * True when a pending request already uses this username or email.
 */
function hd_request_exists( $field, $value, $statuses = array( 'pending' ) ) {
	$found = get_posts(
		array(
			'post_type'   => 'hd_acct_request',
			'post_status' => 'private',
			'numberposts' => 1,
			'fields'      => 'ids',
			'meta_query'  => array(
				'relation' => 'AND',
				array(
					'key'   => 'hd_req_' . $field,
					'value' => $value,
				),
				array(
					'key'     => 'hd_req_status',
					'value'   => (array) $statuses,
					'compare' => 'IN',
				),
			),
		)
	);
	return ! empty( $found );
}

/**
 * ID of the newest request where a field matches, limited to some statuses. 0 if none.
 */
function hd_find_request( $field, $value, $statuses = array( 'created' ) ) {
	$found = get_posts(
		array(
			'post_type'   => 'hd_acct_request',
			'post_status' => 'private',
			'numberposts' => 1,
			'fields'      => 'ids',
			'orderby'     => 'date',
			'order'       => 'DESC',
			'meta_query'  => array(
				'relation' => 'AND',
				array(
					'key'   => 'hd_req_' . $field,
					'value' => $value,
				),
				array(
					'key'     => 'hd_req_status',
					'value'   => (array) $statuses,
					'compare' => 'IN',
				),
			),
		)
	);
	return $found ? (int) $found[0] : 0;
}

/* Approved people can sign in with the email address from their request. */
add_filter(
	'hdad_login_from_email',
	function ( $login, $email ) {
		$req = hd_find_request( 'user_email', strtolower( $email ) );
		if ( $req ) {
			$ad = (string) get_post_meta( $req, 'hd_req_ad_username', true );
			return $ad ? $ad : (string) get_post_meta( $req, 'hd_req_user_login', true );
		}
		return $login;
	},
	10,
	2
);

/* New help desk users get the email address from their request, so notifications reach them. */
add_filter(
	'hdad_user_email',
	function ( $mail, $login ) {
		$req = hd_find_request( 'ad_username', strtolower( $login ) );
		if ( $req ) {
			$email = (string) get_post_meta( $req, 'hd_req_user_email', true );
			if ( is_email( $email ) && ! email_exists( $email ) ) {
				return $email;
			}
		}
		return $mail;
	},
	10,
	2
);

/**
 * Show and process the account request form at wp-login.php?action=hd_register.
 */
function hd_handle_register() {
	if ( is_user_logged_in() ) {
		wp_safe_redirect( hd_support_url() );
		exit;
	}

	$errors = new WP_Error();
	$values = array(
		'first_name' => '',
		'last_name'  => '',
		'user_login' => '',
		'user_email' => '',
		'department' => '',
		'job_title'  => '',
		'role'       => 'employee',
	);
	$done   = false;

	if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
		foreach ( array_keys( $values ) as $key ) {
			$values[ $key ] = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		}
		$values['user_login'] = strtolower( trim( $values['user_login'] ) );
		$values['user_email'] = strtolower( sanitize_email( $values['user_email'] ) );
		$nonce                = isset( $_POST['hd_reg_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['hd_reg_nonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'hd_register' ) ) {
			$errors->add( 'nonce', 'Your session expired. Please try again.' );
		}
		if ( ! empty( $_POST['hd_website'] ) ) {
			$errors->add( 'spam', 'The request could not be sent. Please try again.' );
		}
		if ( '' === $values['first_name'] || '' === $values['last_name'] ) {
			$errors->add( 'name', 'Please enter your first and last name.' );
		}
		// Active Directory usernames are at most 20 characters.
		if ( ! preg_match( '/^[a-z0-9][a-z0-9._-]{1,19}$/', $values['user_login'] ) ) {
			$errors->add( 'user_login', 'Please choose a username of 2 to 20 characters, using letters, numbers, dots or dashes, for example jane.doe.' );
		} elseif ( username_exists( $values['user_login'] ) || hd_request_exists( 'user_login', $values['user_login'], array( 'pending', 'created' ) ) ) {
			$errors->add( 'user_login', 'That username is already taken or already requested.' );
		}
		if ( ! is_email( $values['user_email'] ) ) {
			$errors->add( 'user_email', 'Please enter a valid email address.' );
		} elseif ( email_exists( $values['user_email'] ) || hd_request_exists( 'user_email', $values['user_email'], array( 'created' ) ) ) {
			$errors->add( 'user_email', 'An account already uses that email address. If you cannot sign in, contact the IT office at ext. 4357.' );
		} elseif ( hd_request_exists( 'user_email', $values['user_email'] ) ) {
			$errors->add( 'user_email', 'A request with that email address is already waiting for IT.' );
		}
		if ( '' === $values['department'] ) {
			$errors->add( 'department', 'Please enter your department.' );
		}
		if ( ! in_array( $values['role'], array( 'employee', 'technician' ), true ) ) {
			$errors->add( 'role', 'Please choose Employee or Technician.' );
		}

		if ( ! $errors->has_errors() ) {
			$request_id = wp_insert_post(
				array(
					'post_type'   => 'hd_acct_request',
					'post_status' => 'private',
					'post_title'  => $values['first_name'] . ' ' . $values['last_name'],
				),
				true
			);
			if ( is_wp_error( $request_id ) ) {
				$errors->add( 'create', 'The request could not be saved. Please contact the IT office at ext. 4357.' );
			} else {
				foreach ( $values as $key => $value ) {
					update_post_meta( $request_id, 'hd_req_' . $key, $value );
				}
				update_post_meta( $request_id, 'hd_req_status', 'pending' );
				wp_mail(
					$values['user_email'],
					'We received your account request',
					'Hello ' . $values['first_name'] . ",\n\n"
						. "Thank you for requesting a QuadTech Help Desk account. The IT office will review your request and email you your sign in details once your company account is created.\n\n"
						. "If you did not make this request, contact the IT office at ext. 4357.\n\n"
						. "QuadTech Help Desk"
				);
				wp_mail(
					hd_approver_emails(),
					'New account request: ' . ucfirst( $values['role'] ),
					$values['first_name'] . ' ' . $values['last_name'] . ' (' . $values['user_login'] . ', ' . $values['department'] . ') has requested ' . $values['role'] . ' access. Review it under Account Requests in the help desk.'
				);
				$done = true;
			}
		}
	}

	if ( $done ) {
		login_header( 'Request sent', '<p class="message">Thank you. Your request has been sent to IT. Once your company account is created, the IT office will give you your sign in details, and you can sign in here with your network username and password.</p>' );
		echo '<p class="hd-done"><a class="hd-button" href="' . esc_url( wp_login_url() ) . '">Back to sign in</a></p>';
		login_footer();
		exit;
	}

	login_header( 'Request an account', '', $errors );
	?>
	<form id="hd-registerform" method="post" action="<?php echo esc_url( hd_register_url() ); ?>" novalidate>
		<div class="hd-intro">
			<h2>Request an account</h2>
			<p>IT will create your company network account. You do not choose a password here.</p>
		</div>
		<div class="hd-row">
			<p>
				<label for="hd_first">First name</label>
				<input type="text" name="first_name" id="hd_first" class="input" value="<?php echo esc_attr( $values['first_name'] ); ?>" autocomplete="given-name" required>
			</p>
			<p>
				<label for="hd_last">Last name</label>
				<input type="text" name="last_name" id="hd_last" class="input" value="<?php echo esc_attr( $values['last_name'] ); ?>" autocomplete="family-name" required>
			</p>
		</div>
		<p>
			<label for="hd_user">Preferred username</label>
			<input type="text" name="user_login" id="hd_user" class="input" value="<?php echo esc_attr( $values['user_login'] ); ?>" placeholder="jane.doe" autocomplete="username" autocapitalize="off" aria-describedby="hd_user_hint" required>
			<span class="hd-hint" id="hd_user_hint">Usually firstname.lastname. IT may adjust it.</span>
		</p>
		<p>
			<label for="hd_email">Email for notifications</label>
			<input type="email" name="user_email" id="hd_email" class="input" value="<?php echo esc_attr( $values['user_email'] ); ?>" placeholder="name@example.com" autocomplete="email" required>
		</p>
		<div class="hd-row">
			<p>
				<label for="hd_dept">Department</label>
				<input type="text" name="department" id="hd_dept" class="input" value="<?php echo esc_attr( $values['department'] ); ?>" required>
			</p>
			<p>
				<label for="hd_title">Job title</label>
				<input type="text" name="job_title" id="hd_title" class="input" value="<?php echo esc_attr( $values['job_title'] ); ?>">
			</p>
		</div>
		<fieldset class="hd-roles">
			<legend>Access needed</legend>
			<label class="hd-role">
				<input type="radio" name="role" value="employee" <?php checked( $values['role'], 'employee' ); ?>>
				<span><strong>Employee</strong><small>Submit and track my own IT tickets</small></span>
			</label>
			<label class="hd-role">
				<input type="radio" name="role" value="technician" <?php checked( $values['role'], 'technician' ); ?>>
				<span><strong>Technician</strong><small>Manage and resolve tickets for the company</small></span>
			</label>
		</fieldset>
		<p class="hd-hp" aria-hidden="true">
			<label for="hd_website">Website</label>
			<input type="text" name="hd_website" id="hd_website" tabindex="-1" autocomplete="off">
		</p>
		<?php wp_nonce_field( 'hd_register', 'hd_reg_nonce' ); ?>
		<p class="submit">
			<input type="submit" id="wp-submit" class="button button-primary button-large" value="Send request">
		</p>
	</form>
	<?php
	login_footer( 'hd_first' );
	exit;
}

/* ---------- Account Requests page for IT (Users, Account Requests) ---------- */

function hd_pending_request_count() {
	$ids = get_posts(
		array(
			'post_type'   => 'hd_acct_request',
			'post_status' => 'private',
			'numberposts' => -1,
			'fields'      => 'ids',
			'meta_key'    => 'hd_req_status',
			'meta_value'  => 'pending',
		)
	);
	return count( $ids );
}

/* Administrators can always handle account requests. Approvers get the same right from the HelpDeskApprovers AD group. */
add_action(
	'init',
	function () {
		$admin = get_role( 'administrator' );
		if ( $admin && ! $admin->has_cap( 'hd_manage_requests' ) ) {
			$admin->add_cap( 'hd_manage_requests' );
		}
	}
);

function hd_requests_url( $args = array() ) {
	return add_query_arg( $args, admin_url( 'admin.php?page=hd-account-requests' ) );
}

add_action(
	'admin_menu',
	function () {
		$count = hd_pending_request_count();
		$badge = $count ? ' <span class="awaiting-mod">' . (int) $count . '</span>' : '';
		add_menu_page( 'Account Requests', 'Account Requests' . $badge, 'hd_manage_requests', 'hd-account-requests', 'hd_render_requests_page', 'dashicons-id-alt', 71 );
	}
);

function hd_render_requests_page() {
	if ( ! current_user_can( 'hd_manage_requests' ) ) {
		wp_die( 'You are not allowed to view this page.' );
	}
	$view    = isset( $_GET['view'] ) && 'all' === $_GET['view'] ? 'all' : 'pending';
	$args    = array(
		'post_type'   => 'hd_acct_request',
		'post_status' => 'private',
		'numberposts' => 200,
		'orderby'     => 'date',
		'order'       => 'DESC',
	);
	if ( 'pending' === $view ) {
		$args['meta_key']   = 'hd_req_status';
		$args['meta_value'] = 'pending';
	}
	$requests = get_posts( $args );
	$base     = hd_requests_url();
	?>
	<div class="wrap">
		<h1>Account Requests</h1>
		<p>Any member of the HelpDeskApprovers group can handle these requests. For each approved person:</p>
		<ol>
			<li>Click <strong>Generate</strong> and <strong>Copy</strong> on their request.</li>
			<li>In Active Directory Users and Computers, create them in <strong>QuadTech, Users</strong> with that password, and untick <em>User must change password at next logon</em>.</li>
			<li>Open their <strong>Properties, General tab</strong>, and enter the <strong>Email</strong> shown in the request in the <strong>E-mail</strong> field, so ticket notifications reach them.</li>
			<li>Add them to the <strong>AD group</strong> shown in the request.</li>
			<li>Back here, click <strong>Mark created in AD</strong>. Technicians become SupportCandy agents automatically at their first sign in.</li>
		</ol>
		<?php if ( isset( $_GET['hd_done'] ) ) : ?>
			<?php
			$hd_msgs = array(
				'created'      => 'Marked as created in Active Directory.',
				'emailed'      => 'Marked as created in Active Directory, and the sign in details were emailed to the requester.',
				'email_failed' => 'Marked as created, but the email could not be sent. Check FluentSMTP, then give the person their details directly.',
				'declined'     => 'Request declined, and the requester was notified by email.',
			);
			$hd_key  = sanitize_key( wp_unslash( $_GET['hd_done'] ) );
			?>
			<div class="notice <?php echo 'email_failed' === $hd_key ? 'notice-error' : 'notice-success'; ?> is-dismissible"><p><?php echo esc_html( isset( $hd_msgs[ $hd_key ] ) ? $hd_msgs[ $hd_key ] : 'Done.' ); ?></p></div>
		<?php endif; ?>
		<ul class="subsubsub">
			<li><a href="<?php echo esc_url( $base ); ?>" class="<?php echo 'pending' === $view ? 'current' : ''; ?>">Pending (<?php echo (int) hd_pending_request_count(); ?>)</a> |</li>
			<li><a href="<?php echo esc_url( add_query_arg( 'view', 'all', $base ) ); ?>" class="<?php echo 'all' === $view ? 'current' : ''; ?>">All</a></li>
		</ul>
		<table class="widefat striped" style="margin-top:12px">
			<thead>
				<tr>
					<th>Requested</th><th>Name</th><th>Username</th><th>Email</th><th>Department</th><th>Job title</th><th>Access, AD group</th><th>Status</th><th>Action</th>
				</tr>
			</thead>
			<tbody>
			<?php if ( ! $requests ) : ?>
				<tr><td colspan="9">No requests to show.</td></tr>
			<?php endif; ?>
			<?php
			foreach ( $requests as $req ) :
				$m      = function ( $key ) use ( $req ) {
					return (string) get_post_meta( $req->ID, 'hd_req_' . $key, true );
				};
				$role   = $m( 'role' );
				$group  = 'technician' === $role ? 'HelpDeskTechnicians' : 'HelpDeskEmployees';
				$status = $m( 'status' );
				$act    = admin_url( 'admin-post.php?action=hd_acct_request&req=' . (int) $req->ID );
				?>
				<tr>
					<td><?php echo esc_html( get_the_date( 'M j, Y g:i a', $req ) ); ?></td>
					<td><strong><?php echo esc_html( $req->post_title ); ?></strong></td>
					<td><code><?php echo esc_html( $m( 'user_login' ) ); ?></code></td>
					<td><?php echo esc_html( $m( 'user_email' ) ); ?></td>
					<td><?php echo esc_html( $m( 'department' ) ); ?></td>
					<td><?php echo esc_html( $m( 'job_title' ) ); ?></td>
					<td><?php echo esc_html( ucfirst( $role ) ); ?>, <code><?php echo esc_html( $group ); ?></code></td>
					<td>
						<?php
						if ( 'pending' === $status ) {
							echo '<strong>Pending</strong>';
						} elseif ( 'created' === $status ) {
							echo 'Created as <code>' . esc_html( $m( 'ad_username' ) ? $m( 'ad_username' ) : $m( 'user_login' ) ) . '</code> by ' . esc_html( $m( 'handled_by' ) ) . '<br><small>' . esc_html( $m( 'handled_date' ) ) . ( $m( 'emailed' ) ? ', details emailed' : '' ) . '</small>';
						} else {
							echo 'Declined by ' . esc_html( $m( 'handled_by' ) ) . '<br><small>' . esc_html( $m( 'handled_date' ) ) . '</small>';
						}
						?>
					</td>
					<td>
						<?php if ( 'pending' === $status ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:8px">
								<input type="hidden" name="action" value="hd_acct_created">
								<input type="hidden" name="req" value="<?php echo (int) $req->ID; ?>">
								<?php wp_nonce_field( 'hd_acct_created_' . $req->ID, 'hd_nonce' ); ?>
								<label style="display:block;font-size:12px">AD username created
									<input type="text" name="ad_username" value="<?php echo esc_attr( $m( 'user_login' ) ); ?>" class="regular-text" style="width:100%" required>
								</label>
								<label style="display:block;font-size:12px;margin-top:4px">Temporary password
									<input type="text" name="temp_pass" value="" autocomplete="off" spellcheck="false" class="hd-temp-pass" style="width:100%;font-family:monospace">
								</label>
								<div style="margin-top:4px">
									<button type="button" class="button button-small hd-gen">Generate</button>
									<button type="button" class="button button-small hd-copy">Copy</button>
								</div>
								<small style="display:block;color:#50575e;margin-top:4px">Generate a password, copy it, and use it when you create the user in AD.</small>
								<label style="display:block;font-size:12px;margin-top:4px">
									<input type="checkbox" name="send_email" value="1" checked> Email sign in details to requester
								</label>
								<button type="submit" class="button button-primary" style="margin-top:6px">Mark created in AD</button>
							</form>
							<a class="button" style="color:#B3261E" href="<?php echo esc_url( wp_nonce_url( $act . '&do=declined', 'hd_acct_request_' . $req->ID ) ); ?>">Decline</a>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<script>
	(function () {
		// Letters and numbers that are easy to read: no I, O, l, 0 or 1.
		var upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ', lower = 'abcdefghijkmnpqrstuvwxyz', digits = '23456789', symbols = '!@#$%*?';
		function pick(set) {
			var a = new Uint32Array(1);
			window.crypto.getRandomValues(a);
			return set.charAt(a[0] % set.length);
		}
		function generate() {
			var all = upper + lower + digits + symbols;
			var chars = [pick(upper), pick(lower), pick(digits), pick(symbols)];
			while (chars.length < 14) { chars.push(pick(all)); }
			for (var i = chars.length - 1; i > 0; i--) {
				var a = new Uint32Array(1);
				window.crypto.getRandomValues(a);
				var j = a[0] % (i + 1), t = chars[i];
				chars[i] = chars[j];
				chars[j] = t;
			}
			return chars.join('');
		}
		document.querySelectorAll('.hd-gen').forEach(function (btn) {
			btn.addEventListener('click', function () {
				btn.closest('form').querySelector('.hd-temp-pass').value = generate();
			});
		});
		document.querySelectorAll('.hd-copy').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var box = btn.closest('form').querySelector('.hd-temp-pass');
				if (!box.value) { return; }
				box.select();
				var done = function () { btn.textContent = 'Copied'; setTimeout(function () { btn.textContent = 'Copy'; }, 1500); };
				if (navigator.clipboard && window.isSecureContext) {
					navigator.clipboard.writeText(box.value).then(done);
				} else if (document.execCommand('copy')) {
					done();
				}
			});
		});
	})();
	</script>
	<?php
}

add_action(
	'admin_post_hd_acct_request',
	function () {
		$req = isset( $_GET['req'] ) ? absint( $_GET['req'] ) : 0;
		$do  = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		if ( ! current_user_can( 'hd_manage_requests' ) || ! $req || 'hd_acct_request' !== get_post_type( $req ) || 'declined' !== $do ) {
			wp_die( 'You are not allowed to do this.' );
		}
		check_admin_referer( 'hd_acct_request_' . $req );
		update_post_meta( $req, 'hd_req_status', $do );
		$to = (string) get_post_meta( $req, 'hd_req_user_email', true );
		if ( is_email( $to ) ) {
			wp_mail(
				$to,
				'Your account request was not approved',
				'Hello ' . get_post_meta( $req, 'hd_req_first_name', true ) . ",\n\n"
					. "We have reviewed your request for a QuadTech Help Desk account, and unfortunately it was not approved. No account has been created for you.\n\n"
					. "If you think this is a mistake, please contact the IT office at ext. 4357.\n\n"
					. "QuadTech Help Desk"
			);
		}
		update_post_meta( $req, 'hd_req_handled_by', wp_get_current_user()->user_login );
		update_post_meta( $req, 'hd_req_handled_date', current_time( 'mysql' ) );
		wp_safe_redirect( hd_requests_url( array( 'hd_done' => $do ) ) );
		exit;
	}
);

/* Mark a request as created in Active Directory and, if asked, email the sign in details. The password is never saved. */
add_action(
	'admin_post_hd_acct_created',
	function () {
		$req = isset( $_POST['req'] ) ? absint( $_POST['req'] ) : 0;
		if ( ! current_user_can( 'hd_manage_requests' ) || ! $req || 'hd_acct_request' !== get_post_type( $req ) ) {
			wp_die( 'You are not allowed to do this.' );
		}
		check_admin_referer( 'hd_acct_created_' . $req, 'hd_nonce' );

		$ad_user = isset( $_POST['ad_username'] ) ? strtolower( sanitize_text_field( wp_unslash( $_POST['ad_username'] ) ) ) : '';
		$temp    = isset( $_POST['temp_pass'] ) ? trim( (string) wp_unslash( $_POST['temp_pass'] ) ) : '';
		$send    = ! empty( $_POST['send_email'] );
		if ( ! preg_match( '/^[a-z0-9][a-z0-9._-]{1,19}$/', $ad_user ) ) {
			wp_die( 'Please enter the AD username exactly as created, for example jane.doe. <a href="javascript:history.back()">Go back</a>' );
		}
		if ( $send && '' === $temp ) {
			wp_die( 'Please enter the temporary password, or untick the email option. <a href="javascript:history.back()">Go back</a>' );
		}

		update_post_meta( $req, 'hd_req_status', 'created' );
		update_post_meta( $req, 'hd_req_ad_username', $ad_user );
		update_post_meta( $req, 'hd_req_handled_by', wp_get_current_user()->user_login );
		update_post_meta( $req, 'hd_req_handled_date', current_time( 'mysql' ) );

		$result = 'created';
		$to     = (string) get_post_meta( $req, 'hd_req_user_email', true );
		if ( $send && is_email( $to ) ) {
			$first = (string) get_post_meta( $req, 'hd_req_first_name', true );
			$body  = 'Hello ' . $first . ",\n\n"
				. "Your account request has been approved, and your QuadTech company account is ready. You can now sign in to the IT Help Desk.\n\n"
				. 'Sign in page: ' . wp_login_url() . "\n"
				. 'Username: ' . $ad_user . ' (or your email address, ' . $to . ")\n"
				. 'Temporary password: ' . $temp . "\n\n"
				. "Keep this password private and delete this email after your first sign in. Never share your password with anyone, including IT staff.\n\n"
				. "Need help? Contact the IT office at ext. 4357.\n\n"
				. "QuadTech Help Desk";
			if ( wp_mail( $to, 'Your account request has been approved', $body ) ) {
				update_post_meta( $req, 'hd_req_emailed', 1 );
				$result = 'emailed';
			} else {
				$result = 'email_failed';
			}
		}
		wp_safe_redirect( hd_requests_url( array( 'hd_done' => $result ) ) );
		exit;
	}
);

/* Reminder on the dashboard when requests are waiting. */
add_action(
	'admin_notices',
	function () {
		if ( ! current_user_can( 'hd_manage_requests' ) || ( isset( $_GET['page'] ) && 'hd-account-requests' === $_GET['page'] ) ) {
			return;
		}
		$count = hd_pending_request_count();
		if ( $count ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $count . ( 1 === $count ? ' account request is' : ' account requests are' ) . ' waiting for IT.' ) . ' <a href="' . esc_url( hd_requests_url() ) . '">Review account requests</a>.</p></div>';
		}
	}
);

/* People whose account request is still waiting for IT get a clear message instead of "incorrect password". */
add_filter(
	'authenticate',
	function ( $user, $username ) {
		if ( ! is_wp_error( $user ) ) {
			return $user;
		}
		$codes = $user->get_error_codes();
		if ( array_intersect( $codes, array( 'empty_username', 'empty_password', 'hdad_locked', 'hdad_unavailable' ) ) ) {
			return $user;
		}
		$login = strtolower( trim( (string) $username ) );
		$login = preg_replace( '/^quadtech\\\\/', '', $login );
		$login = preg_replace( '/@quadtech\.local$/', '', $login );
		if ( '' === $login ) {
			return $user;
		}
		$field = is_email( $login ) ? 'user_email' : 'user_login';
		if ( hd_request_exists( $field, $login ) ) {
			return new WP_Error( 'hd_request_pending', '<strong>Account not ready yet:</strong> your account request is still waiting for IT. You will receive an email with your sign in details when your account is ready. Questions? Contact the IT office at ext. 4357.' );
		}
		return $user;
	},
	50,
	2
);

/* Pending or declined accounts cannot sign in. */
add_filter(
	'authenticate',
	function ( $user ) {
		if ( ! ( $user instanceof WP_User ) ) {
			return $user;
		}
		list( $status ) = hd_get_request( $user->ID );
		if ( 'pending' === $status ) {
			return new WP_Error( 'hd_pending', 'Your account is waiting for IT approval. You will be able to sign in once it is approved.' );
		}
		if ( 'declined' === $status ) {
			return new WP_Error( 'hd_declined', 'Your account request was not approved. Please contact the IT office.' );
		}
		return $user;
	},
	100
);

/* ---------- Account approval (administrators) ---------- */

/* Account status column on the Users page. */
add_filter(
	'manage_users_columns',
	function ( $columns ) {
		$columns['hd_request'] = 'Account status';
		return $columns;
	}
);

add_filter(
	'manage_users_custom_column',
	function ( $output, $column, $user_id ) {
		if ( 'hd_request' !== $column ) {
			return $output;
		}
		list( $status, $role ) = hd_get_request( $user_id );
		$label                 = ucfirst( $role );
		if ( 'pending' === $status ) {
			$base     = admin_url( 'admin-post.php?action=hd_request&user=' . (int) $user_id );
			$employee = wp_nonce_url( $base . '&do=employee', 'hd_request_' . $user_id );
			$tech     = wp_nonce_url( $base . '&do=technician', 'hd_request_' . $user_id );
			$decline  = wp_nonce_url( $base . '&do=decline', 'hd_request_' . $user_id );
			return '<strong>Pending</strong>, requested ' . esc_html( $label )
				. '<br><a href="' . esc_url( $employee ) . '">Approve as employee</a>'
				. ' | <a href="' . esc_url( $tech ) . '">Approve as technician</a>'
				. ' | <a href="' . esc_url( $decline ) . '" style="color:#B3261E">Decline</a>';
		}
		if ( 'approved' === $status ) {
			return 'Approved, ' . esc_html( ucfirst( (string) get_user_meta( $user_id, 'hd_approved_role', true ) ) );
		}
		if ( 'declined' === $status ) {
			return 'Declined';
		}
		return 'Active';
	},
	10,
	3
);

/* Approve or decline a request. */
add_action(
	'admin_post_hd_request',
	function () {
		$user_id = isset( $_GET['user'] ) ? absint( $_GET['user'] ) : 0;
		$do      = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		if ( ! current_user_can( 'promote_users' ) || ! $user_id ) {
			wp_die( 'You are not allowed to do this.' );
		}
		check_admin_referer( 'hd_request_' . $user_id );
		delete_user_meta( $user_id, 'hd_request_status' );

		if ( 'employee' === $do || 'technician' === $do ) {
			update_user_meta( $user_id, 'hd_account_status', 'approved' );
			update_user_meta( $user_id, 'hd_approved_role', $do );
			if ( 'technician' === $do ) {
				wp_safe_redirect( admin_url( 'admin.php?page=wpsc-support-agents&section=agents&hd_approved=' . $user_id ) );
				exit;
			}
			wp_safe_redirect( admin_url( 'users.php?hd_done=employee' ) );
			exit;
		}
		update_user_meta( $user_id, 'hd_account_status', 'declined' );
		wp_safe_redirect( admin_url( 'users.php?hd_done=declined' ) );
		exit;
	}
);

/* Reminders for administrators. */
add_action(
	'admin_notices',
	function () {
		if ( ! current_user_can( 'promote_users' ) ) {
			return;
		}
		if ( isset( $_GET['hd_approved'] ) ) {
			$user = get_userdata( absint( $_GET['hd_approved'] ) );
			if ( $user ) {
				echo '<div class="notice notice-success"><p><strong>Approved as technician.</strong> To finish, click <strong>Add new</strong> on this page, choose <strong>' . esc_html( $user->display_name ) . '</strong>, and give them the <strong>Agent</strong> role.</p></div>';
			}
		}
		if ( isset( $_GET['hd_done'] ) ) {
			$done = sanitize_key( wp_unslash( $_GET['hd_done'] ) );
			if ( 'employee' === $done ) {
				echo '<div class="notice notice-success"><p>Approved as employee. They can now sign in.</p></div>';
			} elseif ( 'declined' === $done ) {
				echo '<div class="notice notice-info"><p>The request was declined. The person cannot sign in.</p></div>';
			}
		}
		$pending = get_users(
			array(
				'meta_key'   => 'hd_account_status',
				'meta_value' => 'pending',
				'fields'     => 'ID',
			)
		);
		if ( $pending ) {
			$count = count( $pending );
			echo '<div class="notice notice-warning"><p>' . esc_html( $count . ( 1 === $count ? ' account request is' : ' account requests are' ) . ' waiting for approval.' ) . ' <a href="' . esc_url( admin_url( 'users.php' ) ) . '">Review on the Users page</a>.</p></div>';
		}
	}
);

/* ---------- Profile page ---------- */

/* Save profile changes before the page is shown. */
add_action(
	'template_redirect',
	function () {
		if ( ! is_user_logged_in() || ! hd_is_portal() || empty( $_POST['hd_profile_action'] ) ) {
			return;
		}
		$user   = wp_get_current_user();
		$action = sanitize_key( wp_unslash( $_POST['hd_profile_action'] ) );
		$nonce  = isset( $_POST['hd_profile_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['hd_profile_nonce'] ) ) : '';
		$back   = remove_query_arg( 'hd_msg', hd_profile_url() );
		$error  = '';

		if ( ! wp_verify_nonce( $nonce, 'hd_profile_' . $action ) ) {
			$error = 'Your session expired. Please try again.';
		} elseif ( 'details' === $action ) {
			$first = isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '';
			$last  = isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '';
			$email = isset( $_POST['user_email'] ) ? strtolower( sanitize_email( wp_unslash( $_POST['user_email'] ) ) ) : '';
			$owner = email_exists( $email );
			if ( '' === $first || '' === $last ) {
				$error = 'Please enter your first and last name.';
			} elseif ( ! is_email( $email ) ) {
				$error = 'Please enter a valid email address.';
			} elseif ( hd_is_placeholder_email( $email ) ) {
				$error = 'Please use an email address that can receive mail, not a .local address.';
			} elseif ( $owner && (int) $owner !== (int) $user->ID ) {
				$error = 'Another account already uses that email address.';
			} else {
				$result = wp_update_user(
					array(
						'ID'           => $user->ID,
						'first_name'   => $first,
						'last_name'    => $last,
						'display_name' => $first . ' ' . $last,
						'user_email'   => $email,
					)
				);
				if ( is_wp_error( $result ) ) {
					$error = $result->get_error_message();
				} else {
					hd_sync_customer_email( $user->ID, $email );
				}
			}
		} elseif ( 'password' === $action && get_user_meta( $user->ID, 'hdad_ad_user', true ) ) {
			$error = 'Your password is managed by your company network account. Please contact the IT office at ext. 4357.';
		} elseif ( 'password' === $action ) {
			$current = isset( $_POST['current_pass'] ) ? (string) wp_unslash( $_POST['current_pass'] ) : '';
			$new     = isset( $_POST['new_pass'] ) ? (string) wp_unslash( $_POST['new_pass'] ) : '';
			$confirm = isset( $_POST['confirm_pass'] ) ? (string) wp_unslash( $_POST['confirm_pass'] ) : '';
			if ( ! wp_check_password( $current, $user->user_pass, $user->ID ) ) {
				$error = 'Your current password is not correct.';
			} elseif ( strlen( $new ) < 10 || ! preg_match( '/[A-Za-z]/', $new ) || ! preg_match( '/\d/', $new ) ) {
				$error = 'Your new password needs at least 10 characters, including letters and numbers.';
			} elseif ( $new !== $confirm ) {
				$error = 'The two new passwords do not match.';
			} else {
				wp_update_user(
					array(
						'ID'        => $user->ID,
						'user_pass' => $new,
					)
				);
			}
		} else {
			$error = 'Unknown request.';
		}

		if ( $error ) {
			set_transient( 'hd_profile_error_' . $user->ID, $error, 120 );
			wp_safe_redirect( add_query_arg( 'hd_msg', 'error', $back ) );
		} else {
			wp_safe_redirect( add_query_arg( 'hd_msg', $action, $back ) );
		}
		exit;
	},
	5
);

/* The [hd_profile] shortcode. */
add_shortcode(
	'hd_profile',
	function () {
		if ( ! is_user_logged_in() ) {
			return '';
		}
		$user  = wp_get_current_user();
		$name  = $user->display_name ? $user->display_name : $user->user_login;
		$role  = hd_role_label( $user->ID );
		$msg   = isset( $_GET['hd_msg'] ) ? sanitize_key( wp_unslash( $_GET['hd_msg'] ) ) : '';
		$error = '';
		if ( 'error' === $msg ) {
			$error = (string) get_transient( 'hd_profile_error_' . $user->ID );
			delete_transient( 'hd_profile_error_' . $user->ID );
		}
		$since = date_i18n( get_option( 'date_format' ), strtotime( $user->user_registered ) );

		ob_start();
		?>
		<div class="hd-profile">
			<div class="hd-card hd-profile-head">
				<span class="hd-avatar hd-avatar-lg" aria-hidden="true"><?php echo esc_html( hd_initials( $name ) ); ?></span>
				<div class="hd-profile-id">
					<h1><?php echo esc_html( $name ); ?></h1>
					<p><?php echo esc_html( $user->user_email ); ?></p>
				</div>
				<span class="hd-badge hd-badge-<?php echo esc_attr( strtolower( $role ) ); ?>"><?php echo esc_html( $role ); ?></span>
			</div>

			<?php if ( hd_is_placeholder_email( $user->user_email ) && 'details' !== $msg ) : ?>
				<div class="hd-notice hd-notice-error" role="alert">Your email address can't receive mail. Enter your real email under Personal information below so you get ticket updates.</div>
			<?php endif; ?>

			<?php if ( 'details' === $msg ) : ?>
				<div class="hd-notice hd-notice-ok" role="status">Your details were saved.</div>
			<?php elseif ( 'password' === $msg ) : ?>
				<div class="hd-notice hd-notice-ok" role="status">Your password was changed.</div>
			<?php elseif ( $error ) : ?>
				<div class="hd-notice hd-notice-error" role="alert"><?php echo esc_html( $error ); ?></div>
			<?php endif; ?>

			<div class="hd-profile-grid">
				<section class="hd-card" aria-labelledby="hd-acc-title">
					<h2 id="hd-acc-title">Account details</h2>
					<dl class="hd-dl">
						<div><dt>Username</dt><dd><?php echo esc_html( $user->user_login ); ?></dd></div>
						<div><dt>Role</dt><dd><?php echo esc_html( $role ); ?></dd></div>
						<div><dt>Member since</dt><dd><?php echo esc_html( $since ); ?></dd></div>
						<div><dt>Account status</dt><dd><span class="hd-dot" aria-hidden="true"></span>Active</dd></div>
					</dl>
					<p class="hd-muted">Need a different role? Contact the IT office.</p>
				</section>

				<section class="hd-card" aria-labelledby="hd-info-title">
					<h2 id="hd-info-title">Personal information</h2>
					<form method="post" class="hd-form">
						<div class="hd-form-row">
							<p>
								<label for="hd_p_first">First name</label>
								<input type="text" id="hd_p_first" name="first_name" value="<?php echo esc_attr( $user->first_name ); ?>" autocomplete="given-name" required>
							</p>
							<p>
								<label for="hd_p_last">Last name</label>
								<input type="text" id="hd_p_last" name="last_name" value="<?php echo esc_attr( $user->last_name ); ?>" autocomplete="family-name" required>
							</p>
						</div>
						<p>
							<label for="hd_p_email">Email for notifications</label>
							<input type="email" id="hd_p_email" name="user_email" value="<?php echo esc_attr( $user->user_email ); ?>" autocomplete="email" required>
						</p>
						<input type="hidden" name="hd_profile_action" value="details">
						<?php wp_nonce_field( 'hd_profile_details', 'hd_profile_nonce' ); ?>
						<button type="submit" class="hd-btn">Save changes</button>
					</form>
				</section>

				<?php if ( get_user_meta( $user->ID, 'hdad_ad_user', true ) ) : ?>
				<section class="hd-card" aria-labelledby="hd-pass-title">
					<h2 id="hd-pass-title">Password</h2>
					<p class="hd-muted">You sign in with your company network account. To change your password, press Ctrl + Alt + Delete on a company computer and choose Change a password, or contact the IT office at ext. 4357.</p>
				</section>
				<?php else : ?>
				<section class="hd-card" aria-labelledby="hd-pass-title">
					<h2 id="hd-pass-title">Change password</h2>
					<form method="post" class="hd-form">
						<p>
							<label for="hd_p_current">Current password</label>
							<input type="password" id="hd_p_current" name="current_pass" autocomplete="current-password" required>
						</p>
						<p>
							<label for="hd_p_new">New password</label>
							<input type="password" id="hd_p_new" name="new_pass" autocomplete="new-password" aria-describedby="hd_p_new_hint" required>
							<span class="hd-field-hint" id="hd_p_new_hint">At least 10 characters, with letters and numbers.</span>
						</p>
						<p>
							<label for="hd_p_confirm">Confirm new password</label>
							<input type="password" id="hd_p_confirm" name="confirm_pass" autocomplete="new-password" required>
						</p>
						<input type="hidden" name="hd_profile_action" value="password">
						<?php wp_nonce_field( 'hd_profile_password', 'hd_profile_nonce' ); ?>
						<button type="submit" class="hd-btn">Update password</button>
					</form>
				</section>
				<?php endif; ?>
			</div>

			<div class="hd-profile-foot">
				<a class="hd-btn hd-btn-secondary" href="<?php echo esc_url( hd_support_url() ); ?>">Back to Help Desk</a>
				<a class="hd-link-danger" href="<?php echo esc_url( wp_logout_url() ); ?>">Sign out</a>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}
);

/* When anyone's email changes, including in wp-admin, update their SupportCandy customer record too. */
add_action(
	'profile_update',
	function ( $user_id, $old_user ) {
		$user = get_userdata( $user_id );
		if ( $user && $old_user && strtolower( $old_user->user_email ) !== strtolower( $user->user_email ) ) {
			hd_sync_customer_email( $user_id, $user->user_email );
		}
	},
	20,
	2
);

/* Return to the login page after signing out. */
add_action(
	'wp_logout',
	function () {
		wp_safe_redirect( wp_login_url() );
		exit;
	}
);

/**
 * Everyone who can handle account requests: the site admin email plus every
 * user holding hd_manage_requests (approvers get it at each AD sign in).
 * Placeholder addresses such as @quadtech.local are skipped.
 */
function hd_approver_emails() {
	$emails = array();
	$admin  = get_option( 'admin_email' );
	if ( is_email( $admin ) ) {
		$emails[] = strtolower( $admin );
	}
	foreach ( get_users( array( 'fields' => array( 'user_email' ), 'number' => 200 ) ) as $u ) {
		$user = get_user_by( 'email', $u->user_email );
		if ( ! $user || ! $user->has_cap( 'hd_manage_requests' ) ) {
			continue;
		}
		$mail = strtolower( $user->user_email );
		if ( is_email( $mail ) && ! hd_is_placeholder_email( $mail ) ) {
			$emails[] = $mail;
		}
	}
	return array_values( array_unique( $emails ) );
}
