<?php
/**
 * Safe-mode risk classification.
 *
 * @package Albert
 * @subpackage SafeMode
 * @since      1.5.0
 */

namespace Albert\SafeMode;

defined( 'ABSPATH' ) || exit;

use WP_Ability;

/**
 * A second axis for the gate, because `annotations.destructive` is not enough.
 *
 * The annotation catches deletes but misses what actually compromises a
 * WordPress site: changing an administrator's email or role (account takeover),
 * creating an administrator, or writing a foundational option like `siteurl`.
 * Several of those ride on abilities annotated `destructive: false`: any
 * third-party ability that reuses the "update"/"create" annotation preset for
 * something that grants privileges.
 *
 * Three layers, because a name list alone cannot see abilities it has never heard
 * of, nor tell one call to an ability from another:
 *
 * 1. **A name list** for Albert's own high-risk abilities, extensible by add-ons
 *    that know their own surface.
 * 2. **Input-pattern rules** that hold *any* call — third-party included — whose
 *    resolved input grants an administrator-capability role or writes a
 *    high-risk option. This is the axis that survives a plugin registering
 *    `foo/update-option` tomorrow.
 * 3. **WooCommerce's customer note** ({@see self::emails_customer()}), which is
 *    only a risk with one flag set, so a name on the list would hold too much.
 *
 * The hard resource guard ({@see ConnectionGuard}) is the backstop for Albert's
 * own gate-controlling options; this decides what a person gets to *approve*.
 *
 * @since 1.5.0
 */
class RiskPolicy {

	/**
	 * Albert's own abilities held regardless of their annotation.
	 *
	 * @since 1.5.0
	 * @var list<string>
	 */
	private const HELD_ABILITIES = [
		'albert/update-user',
		'albert/create-user',
		'albert/delete-user',
		// Public the moment it is saved, and it speaks for the site.
		'albert/reply-to-comment',
		// Approving publishes a visitor's text on the site.
		'albert/moderate-comment',
		// Undoable through a new revision, but it replaces live content in one call.
		'albert/restore-revision',
		// Core's settings writer (7.3). Held by name: its settings sit under `data`,
		// which the option-key scan does not read.
		'core/settings-update',
	];

	/**
	 * Option names whose value being written is high-risk.
	 *
	 * @since 1.5.0
	 * @var list<string>
	 */
	private const HIGH_RISK_OPTIONS = [
		'siteurl',
		'home',
		'admin_email',
		'default_role',
		'users_can_register',
		'template',
		'stylesheet',
		// Switches plugins on or off wholesale, so it can disable Albert, a
		// security plugin, or everything at once.
		'active_plugins',
		// Silently deindexes the site. Nothing on any screen shouts about it and
		// the damage surfaces weeks later as lost traffic.
		'blog_public',
		// Changes every URL on the site at once, breaking inbound links.
		'permalink_structure',
		// Schedules any hook to run later, with any arguments.
		'cron',
		'active_sitewide_plugins',
		// Point uploads at another directory or host.
		'upload_path',
		'upload_url_path',
		// A pending change of the admin email, confirmed by mail to the new address.
		'new_admin_email',
		// Fallback salts, used when wp-config.php does not define them: whoever
		// sets them can forge login cookies and nonces.
		'auth_key',
		'auth_salt',
		'secure_auth_key',
		'secure_auth_salt',
		'logged_in_key',
		'logged_in_salt',
		'nonce_key',
		'nonce_salt',
	];

	/**
	 * Input keys an option-writing ability tends to name its target option with.
	 *
	 * Deliberately excludes bare `name` and `key`. They are ordinary English
	 * words, so `albert/create-term { name: "home" }` (a category called home)
	 * matched a high-risk option name and got held for approval. Creating a
	 * category is not an option write, and a gate that stops it teaches people
	 * to stop reading the queue. The cost is a third-party ability that names
	 * its parameter `name`, which is a fair trade against holding ordinary
	 * content work.
	 *
	 * @since 1.5.0
	 * @var list<string>
	 */
	private const OPTION_KEYS = [ 'option', 'option_name', 'setting' ];

	/**
	 * Compares option names as the database does.
	 *
	 * @since 1.5.0
	 * @var OptionNames
	 */
	private OptionNames $names;

	/**
	 * Wire the policy.
	 *
	 * @param OptionNames|null $names Name matcher; defaults to a fresh one.
	 * @since 1.5.0
	 */
	public function __construct( ?OptionNames $names = null ) {
		$this->names = $names ?? new OptionNames();
	}

	/**
	 * Whether this call must be held regardless of its annotation.
	 *
	 * @param WP_Ability           $ability The ability about to execute.
	 * @param array<string, mixed> $input   Its resolved input.
	 *
	 * @return bool
	 * @since 1.5.0
	 * @since 1.7.0 Also holds a WooCommerce order note that emails the customer.
	 */
	public function must_hold( WP_Ability $ability, array $input ): bool {
		return self::is_high_risk_ability( $ability->get_name() )
			|| ( ! self::is_readonly( $ability ) && $this->grants_admin_role( $input ) )
			|| $this->writes_high_risk_option( $input )
			|| self::emails_customer( $ability->get_name(), $input );
	}

	/**
	 * Whether this call adds a WooCommerce order note that is emailed to the customer.
	 *
	 * WooCommerce sends it at once and it cannot be unsent, yet the ability is
	 * annotated `destructive: false`. Cast as WooCommerce casts it: on WordPress
	 * 7.1 the string "false" still sends the email. WordPress 7.2 turns it into
	 * false first, so there the hold is wider than needed, on the safe side.
	 *
	 * @param string               $ability_name The ability id.
	 * @param array<string, mixed> $input        Its captured input.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	public static function emails_customer( string $ability_name, array $input ): bool {
		return $ability_name === 'woocommerce/order-add-note' && (bool) ( $input['customer_note'] ?? false );
	}

	/**
	 * The protected option this call's input names, if any.
	 *
	 * Those are refused rather than held ({@see ConnectionGuard}), so a call
	 * naming one is never put in front of a person to approve. Matched as the
	 * database matches names, and an ability declaring itself `readonly` is
	 * left alone: reading a protected option changes nothing.
	 *
	 * @param WP_Ability           $ability The ability about to execute.
	 * @param array<string, mixed> $input   Its input.
	 *
	 * @return string|null
	 * @since 1.5.0
	 */
	public function protected_option( WP_Ability $ability, array $input ): ?string {
		if ( self::is_readonly( $ability ) ) {
			return null;
		}

		return $this->named_option( $input, ConnectionGuard::protected_names() );
	}

	/**
	 * Whether an ability is on the high-risk name list.
	 *
	 * @param string $ability_name The ability id.
	 *
	 * @return bool
	 * @since 1.6.0
	 */
	public static function is_high_risk_ability( string $ability_name ): bool {
		/**
		 * Filters the abilities safe mode always holds, regardless of annotation.
		 *
		 * Add-ons append the ids of their own high-risk abilities.
		 *
		 * @since 1.5.0
		 *
		 * @param list<string> $abilities Ability ids.
		 */
		$held = apply_filters( 'albert/safe_mode/high_risk_abilities', self::HELD_ABILITIES );

		return is_array( $held ) && in_array( $ability_name, $held, true );
	}

	/**
	 * Whether an ability declares itself read-only.
	 *
	 * A read-only ability's `role` filters what it finds rather than assigning
	 * one, so `find-users { role: "administrator" }` is a search, not a grant.
	 *
	 * @param WP_Ability $ability The ability about to execute.
	 *
	 * @return bool
	 * @since 1.7.0
	 */
	private static function is_readonly( WP_Ability $ability ): bool {
		$annotations = $ability->get_meta_item( 'annotations', [] );

		return is_array( $annotations ) && ( $annotations['readonly'] ?? false ) === true;
	}

	/**
	 * Whether the input assigns a role that can manage the site.
	 *
	 * Reads the conventional `role` / `roles` keys and resolves each slug to a
	 * WordPress role, holding when any grants `manage_options`. That is the
	 * privilege-escalation vector the annotation axis misses.
	 *
	 * @param array<string, mixed> $input Resolved input.
	 *
	 * @return bool
	 * @since 1.5.0
	 */
	private function grants_admin_role( array $input ): bool {
		$candidates = [];

		if ( isset( $input['role'] ) && is_string( $input['role'] ) ) {
			$candidates[] = $input['role'];
		}

		if ( isset( $input['roles'] ) && is_array( $input['roles'] ) ) {
			foreach ( $input['roles'] as $role ) {
				if ( is_string( $role ) ) {
					$candidates[] = $role;
				}
			}
		}

		foreach ( $candidates as $slug ) {
			$role = get_role( $slug );

			if ( $role !== null && $role->has_cap( 'manage_options' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the input names a high-risk option to write.
	 *
	 * Checks the values of the option-naming keys an option-writing ability
	 * typically uses, so a third-party `foo/update-option` targeting `siteurl` is
	 * held without Albert knowing that ability exists.
	 *
	 * @param array<string, mixed> $input Resolved input.
	 *
	 * @return bool
	 * @since 1.5.0
	 */
	private function writes_high_risk_option( array $input ): bool {
		/**
		 * Filters the option names safe mode treats as high-risk to write.
		 *
		 * @since 1.5.0
		 *
		 * @param list<string> $options Option names.
		 */
		$high_risk = apply_filters( 'albert/safe_mode/high_risk_options', self::high_risk_options() );

		if ( ! is_array( $high_risk ) ) {
			return false;
		}

		return $this->named_option( $input, $high_risk ) !== null;
	}

	/**
	 * The high-risk options, with the prefixed ones resolved for this site.
	 *
	 * `{prefix}user_roles` holds every role's capabilities: writing it gives any
	 * role administrator rights.
	 *
	 * @return list<string>
	 * @since 1.5.1
	 */
	private static function high_risk_options(): array {
		global $wpdb;

		$options = self::HIGH_RISK_OPTIONS;
		if ( isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->prefix ) ) {
			$options[] = $wpdb->prefix . 'user_roles';
		}

		return $options;
	}

	/**
	 * The listed option one of the option-naming keys reaches, if any.
	 *
	 * Compared by the database, so `SİTEURL` or `sïteurl` is `siteurl`. When the
	 * database cannot answer, the value itself is returned: holding or refusing
	 * a call is the safe side.
	 *
	 * @param array<string, mixed> $input   Resolved input.
	 * @param array<mixed>         $options Option names.
	 *
	 * @return string|null
	 * @since 1.5.0
	 */
	private function named_option( array $input, array $options ): ?string {
		$options = array_values( array_filter( $options, 'is_string' ) );

		foreach ( self::OPTION_KEYS as $key ) {
			if ( ! isset( $input[ $key ] ) || ! is_string( $input[ $key ] ) ) {
				continue;
			}

			// WordPress trims an option name before it reaches the database.
			$name = trim( $input[ $key ] );

			try {
				$match = $this->names->find( $name, $options );
			} catch ( \RuntimeException $e ) {
				return $name;
			}

			if ( $match !== null ) {
				return $match;
			}
		}

		return null;
	}
}
