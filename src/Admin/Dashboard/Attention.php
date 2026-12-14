<?php
/**
 * Dashboard attention items
 *
 * @package Albert
 * @subpackage Admin
 * @since      1.4.0
 */

namespace Albert\Admin\Dashboard;

defined( 'ABSPATH' ) || exit;

use Albert\Admin\NotificationCenter;
use Albert\Context\SkillIndex;
use Albert\Core\AbilitiesState;
use Albert\Core\AbilityReview;
use Albert\Core\Deprecation;
use Albert\Core\Deprecations;
use Albert\MCP\Server as McpServer;
use Albert\MCP\Skills\SkillRegistry;
use Albert\OAuth\Endpoints\ClientRegistration;

/**
 * What on this site needs the owner to do something.
 *
 * **The rule that keeps this card worth reading: it reports standing state,
 * never events.** The activity table beside it is the timeline, and anything
 * that merely happened belongs there. An item here is a condition that is still
 * true right now, or an automatic action that will happen unless somebody
 * intervenes. An ability whose *last* run failed is a condition; the same
 * failure scrolling past in the log is an event, and restating it here would
 * make the two halves of the screen echo each other.
 *
 * Two consequences follow, and both are deliberate:
 *
 * - **An item disappears when the thing it describes is fixed**, without anyone
 *   dismissing it. Fix the uploads folder and the failure clears itself.
 * - **A setting the owner deliberately chose is not an item.** Context being
 *   switched off is a choice, not a fault, and a dashboard that nags about
 *   choices teaches people to stop reading it.
 *
 * A warning may be dismissed, for the whole site and only in the state it is
 * in now: see {@see Dismissed}. When that state changes, it comes back.
 *
 * Every check is cheap: options that are already autoloaded, one bulk log query
 * shared across every ability, and the connection list the screen loads anyway.
 *
 * @since 1.4.0
 */
class Attention {

	/**
	 * The per-user meta that held dismissals before 1.7.0.
	 *
	 * @since 1.4.0
	 * @deprecated 1.7.0 Dismissals are stored for the site, see {@see Dismissed::OPTION}.
	 * @var string
	 */
	public const DISMISSED_META = 'albert_dismissed_attention';

	/**
	 * The ajax action that dismisses a warning, which doubles as its nonce name.
	 *
	 * @since 1.4.0
	 * @deprecated 1.7.0 Use {@see NotificationCenter::DISMISS_ACTION}.
	 * @var string
	 */
	public const DISMISS_ACTION = NotificationCenter::DISMISS_ACTION;

	/**
	 * Id of the warning about deprecated abilities.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const DEPRECATED_ID = 'deprecated-abilities';

	/**
	 * Everything that needs the owner's attention, most urgent first.
	 *
	 * @since 1.4.0
	 *
	 * @param int $user_id User the items are for, passed to the filter. 0 for the current user.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function items( int $user_id = 0 ): array {
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();

		$items = array_merge(
			$this->plain_permalinks(),
			$this->abilities_to_review(),
			$this->deprecated_abilities(),
			$this->unreachable_skills(),
			$this->broken_endpoint_override(),
			$this->client_limit_reached()
		);

		/**
		 * Filters the Dashboard's attention items.
		 *
		 * An add-on appends its own findings here. Keep to the rule the built-in
		 * checks follow: a standing condition or a pending automatic action,
		 * never a restatement of something in the activity log, and never a
		 * setting the owner chose on purpose.
		 *
		 * Each item is `[ id, tone, title, detail, action, dismissible, date, blocks_connections, fingerprint ]`
		 * where `tone` is danger|warning|info and `action` is
		 * `[ 'label' => string, 'url' => string ]` or null. Word the label as a
		 * verb and the thing, with no article and no count, such as "Review new
		 * abilities": the count belongs in the title. An action may add
		 * `'attributes' => [ 'data-…' => string ]` for a script to hook (1.5.0).
		 *
		 * The tone decides the kind and where it shows (1.7.0, {@see Placement}).
		 * There are two kinds, shown in the "Needs your attention" card and the
		 * notification center. Any tone but `danger`, `info` and none included,
		 * is a warning.
		 *
		 * - `danger` is a problem, with no cross: it goes when it is fixed. Set
		 *   `blocks_connections` on one that means assistants can't connect:
		 *   it is listed first in the card and the panel, and the status card
		 *   shows its title.
		 * - `warning` needs a decision. With `dismissible` true it has a cross.
		 *   Dismissing is for the whole site and holds until the item's state
		 *   changes: pass `fingerprint` (a string) to say what that state is,
		 *   else a hash of title and detail is used. Or pass a list of strings,
		 *   such as the ids it covers, for a site-wide condition: the warning
		 *   then returns only when an id enters the list ({@see Dismissed}).
		 *
		 * `date` is an optional Unix timestamp: when the condition began (1.7.0).
		 * Without one, an item is dated when Albert first saw it ({@see FirstSeen}).
		 * That date is kept for the site, so add the same items for every
		 * administrator: an item one of them does not get is forgotten on their
		 * page load and dated anew when it shows again.
		 * `tone_label` is still accepted but no longer shown (1.7.0).
		 *
		 * @since 1.4.0
		 * @since 1.7.0 Optional `date`, `blocks_connections` and `fingerprint`
		 *              keys; an `info` item is shown as a warning.
		 *
		 * @param array<int, array<string, mixed>> $items   The items so far.
		 * @param int                              $user_id User the card is rendered for.
		 */
		$items = apply_filters( 'albert/dashboard/attention', $items, $user_id );

		if ( ! is_array( $items ) ) {
			return [];
		}

		$items = array_values(
			array_filter(
				$items,
				static fn( $item ): bool => is_array( $item ) && isset( $item['id'], $item['title'] )
			)
		);

		$items = FirstSeen::stamp( $items );

		$dismissible = array_filter( $items, [ Placement::class, 'is_dismissible' ] );
		Dismissed::adopt_legacy( $dismissible );
		Dismissed::narrow( $dismissible );

		$items = array_values(
			array_filter(
				$items,
				static fn( array $item ): bool => ! ( Placement::is_dismissible( $item ) && Dismissed::is_dismissed( $item ) )
			)
		);

		// Problems first, warnings after, each in arrival order (usort is stable).
		usort(
			$items,
			static fn( array $a, array $b ): int => ( ( $a['tone'] ?? '' ) === 'danger' ? 0 : 1 ) <=> ( ( $b['tone'] ?? '' ) === 'danger' ? 0 : 1 )
		);

		return $items;
	}

	/**
	 * Skills that apply here but that no assistant can actually fetch.
	 *
	 * Switching off `albert/get-skill` does not just disable one ability: it
	 * suppresses the whole skills index, so every skill the site ships stops
	 * reaching every assistant. That is a bigger consequence than the toggle
	 * suggests, and the Abilities screen shows the switch without showing what
	 * it costs.
	 *
	 * Said here as well as on the Skills screen on purpose. Skills is where
	 * somebody goes to ask whether their skills are working; the Dashboard is
	 * where they find out without having gone looking. Can be dismissed, because
	 * switching it off can be deliberate.
	 *
	 * @since 1.4.0
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function unreachable_skills(): array {
		$available = SkillRegistry::available();

		if ( $available === [] || AbilitiesState::is_enabled( SkillIndex::FETCH_ABILITY ) ) {
			return [];
		}

		return [
			[
				'id'          => 'skills-unreachable',
				// Which skills are stuck: a dismissed item comes back when that set changes.
				'fingerprint' => md5( implode( ',', array_keys( $available ) ) ),
				'tone'        => 'warning',
				'title'       => sprintf(
					/* translators: %d: how many skills apply to this site */
					_n(
						'%d skill applies to this site but no assistant can read it',
						'%d skills apply to this site but no assistant can read them',
						count( $available ),
						'albert-ai-butler'
					),
					count( $available )
				),
				'detail'      => __( 'Fetching a skill needs the Get skill ability, which is switched off.', 'albert-ai-butler' ),
				'action'      => [
					'label' => __( 'Switch on Get skill ability', 'albert-ai-butler' ),
					// Straight to the ability, not the list. The screen reads an
					// `ability` query arg and opens that detail panel.
					'url'   => add_query_arg(
						'ability',
						rawurlencode( SkillIndex::FETCH_ABILITY ),
						admin_url( 'admin.php?page=albert-abilities' )
					),
				],
				'dismissible' => true,
			],
		];
	}

	/**
	 * Abilities added since the toggles were saved that nobody has reviewed.
	 *
	 * A standing condition: they stay switched off until the owner decides, and
	 * the item goes when the last one is reviewed. Dismissing it hides only the
	 * notice: the abilities stay on the review list, so the Abilities screen
	 * still offers them. The fingerprint is the latest arrival ever, so only
	 * another arrival brings the notice back, not reviewing the newest one.
	 *
	 * @since 1.7.0
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function abilities_to_review(): array {
		$pending = AbilityReview::registered();
		$count   = count( $pending );

		if ( $count === 0 ) {
			return [];
		}

		// Since the oldest arrival: that one has waited longest. A 0 is an
		// entry with no recorded time, which says nothing about when.
		$since = min( $pending );

		return [
			[
				'id'          => 'abilities-to-review',
				'tone'        => 'warning',
				'title'       => sprintf(
					/* translators: %s: number of new abilities */
					_n(
						'%s new ability is switched off until you review it',
						'%s new abilities are switched off until you review them',
						$count,
						'albert-ai-butler'
					),
					number_format_i18n( $count )
				),
				'detail'      => __( 'An update or another plugin added them after you saved your abilities, so assistants can\'t use them yet. Switch each one on or off, or mark it as reviewed to keep it off.', 'albert-ai-butler' ),
				'action'      => [
					'label' => _n( 'Review new ability', 'Review new abilities', $count, 'albert-ai-butler' ),
					'url'   => AbilityReview::url(),
				],
				'dismissible' => true,
				'fingerprint' => (string) AbilityReview::latest_arrival(),
				'date'        => $since > 0 ? $since : null,
			],
		];
	}

	/**
	 * Switched-on deprecated abilities on this site, as one warning.
	 *
	 * Like the abilities to review, it summarises and the Abilities screen's
	 * Deprecated filter is where each one is decided; the fly-in there says
	 * what applies to each. Judged for the whole site, as dismissals are, so
	 * administrators with different rights do not undo each other's. The
	 * fingerprint is the set it covers, an ability marked once its replacement
	 * is ready: dismissed, it returns when one enters that set, as when
	 * WordPress 7.2 brings a replacement. One switched off keeps it away.
	 *
	 * @since 1.7.0
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function deprecated_abilities(): array {
		// On a network a per-user deprecation differs between administrators, so it is left out, as Switch leaves it out.
		$deprecations = array_filter(
			Deprecations::active( true ),
			static fn( Deprecation $deprecation, string $id ): bool => AbilitiesState::is_enabled( $id ) && ! ( $deprecation->per_user && is_multisite() ),
			ARRAY_FILTER_USE_BOTH
		);
		$count        = count( $deprecations );

		if ( $count === 0 ) {
			return [];
		}

		$members = [];
		foreach ( $deprecations as $id => $deprecation ) {
			$members[] = $deprecation->state( true ) === Deprecation::USE ? $id . ':ready' : $id;
		}

		return [
			[
				'id'          => self::DEPRECATED_ID,
				'tone'        => 'warning',
				'title'       => sprintf(
					/* translators: %s: number of abilities */
					_n( '%s ability is deprecated', '%s abilities are deprecated', $count, 'albert-ai-butler' ),
					number_format_i18n( $count )
				),
				'detail'      => self::deprecated_detail( $deprecations ),
				'action'      => [
					// The count is in the title; the label names the thing.
					'label' => _n( 'Review deprecated ability', 'Review deprecated abilities', $count, 'albert-ai-butler' ),
					'url'   => add_query_arg( AbilityReview::FILTER_ARG, 'deprecated', admin_url( 'admin.php?page=albert-abilities' ) ),
				],
				'dismissible' => true,
				'fingerprint' => $members,
			],
		];
	}

	/**
	 * What the deprecation warning says: that they go, and where their replacements are when that holds for all.
	 *
	 * Each ability's own case is in its fly-in.
	 *
	 * @param array<string, Deprecation> $deprecations The switched-on deprecated abilities, by id.
	 *
	 * @return string
	 * @since 1.7.0
	 */
	private static function deprecated_detail( array $deprecations ): string {
		$count   = count( $deprecations );
		$states  = array_values( array_unique( array_map( static fn( Deprecation $deprecation ): string => $deprecation->state( true ), $deprecations ) ) );
		$removal = _n( 'It keeps working, and will be removed in a future release.', 'They keep working, and will be removed in a future release.', $count, 'albert-ai-butler' );

		if ( array_diff( $states, [ Deprecation::USE, Deprecation::SWITCH_ON ] ) === [] ) {
			return $removal . ' ' . _n( 'WordPress has a replacement for it.', 'WordPress has replacements for them.', $count, 'albert-ai-butler' );
		}

		$versions = array_unique( array_map( static fn( Deprecation $deprecation ): string => (string) $deprecation->wordpress, $deprecations ) );
		if ( $states === [ Deprecation::UPCOMING ] && count( $versions ) === 1 ) {
			/* translators: %s: WordPress version, such as 7.2 */
			return $removal . ' ' . sprintf( _n( 'WordPress %s will have a replacement for it.', 'WordPress %s will have replacements for them.', $count, 'albert-ai-butler' ), reset( $versions ) );
		}

		return $removal;
	}

	/**
	 * Plain permalinks, which no assistant can connect through.
	 *
	 * An exception to "a deliberate setting is not an item": the owner chose
	 * Plain, but not the consequence. With no rewrite rules only query strings
	 * reach WordPress, and the OAuth issuer must be a path (RFC 8414 forbids a
	 * query), so every connection fails. No cross, as for every problem.
	 *
	 * @since 1.4.2
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function plain_permalinks(): array {
		if ( (string) get_option( 'permalink_structure' ) !== '' ) {
			return [];
		}

		return [
			[
				'id'                 => 'permalinks-plain',
				'tone'               => 'danger',
				'title'              => __( 'Assistants can\'t connect while permalinks are set to Plain', 'albert-ai-butler' ),
				'detail'             => __( 'Albert\'s sign-in addresses need a permalink structure. Choose any other setting, such as Post name.', 'albert-ai-butler' ),
				'action'             => [
					'label' => __( 'Change permalinks', 'albert-ai-butler' ),
					'url'   => admin_url( 'options-permalink.php' ),
				],
				'dismissible'        => false,
				'blocks_connections' => true,
			],
		];
	}

	/**
	 * An endpoint override that was rejected.
	 *
	 * The filter returned an address `wp_http_validate_url()` refused, so the
	 * endpoint quietly fell back to this site's own address. Assistants still
	 * connect through that address, so this is not urgent; but a setup that
	 * relies on the override (a tunnel, a proxy) breaks, and the address the
	 * owner copies is not the one they configured. The item names the value
	 * and the reason, because the only fix is in code.
	 *
	 * Can be dismissed, and the fingerprint is the value, so changing the filter
	 * to another unusable address brings the item back.
	 *
	 * @since 1.4.0
	 * @since 1.7.0 A warning that names the value and the reason.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function broken_endpoint_override(): array {
		$state = McpServer::get_external_url_state();

		if ( $state['state'] !== 'invalid' ) {
			return [];
		}

		return [
			[
				'id'          => 'endpoint-override-invalid',
				'fingerprint' => md5( $state['value'] ),
				'tone'        => 'warning',
				'title'       => __( 'Assistants get this site\'s own address, not the one set in code', 'albert-ai-butler' ),
				'detail'      => sprintf(
					/* translators: 1: the address the filter returned, 2: why Albert can't use it, e.g. "it uses port 3000", 3: the allowed ports, e.g. "80, 443, 8080". */
					__( 'The albert/mcp/external_url filter returns %1$s, which Albert can\'t use: %2$s. Albert needs a public http or https address on one of these ports: %3$s. Until the filter is fixed, assistants that can only reach that address, through a tunnel for example, can\'t connect.', 'albert-ai-butler' ),
					$state['value'],
					self::external_url_problem( $state['value'] ),
					implode( ', ', self::allowed_ports( $state['value'] ) )
				),
				'action'      => [
					'label' => __( 'See address on Connections', 'albert-ai-butler' ),
					'url'   => admin_url( 'admin.php?page=albert-connections' ),
				],
				'dismissible' => true,
			],
		];
	}

	/**
	 * Why `wp_http_validate_url()` refuses an address, in words an owner can act on.
	 *
	 * Follows that function's checks in its order, as it says only whether,
	 * never why. A refusal none of them explains, such as a character core
	 * strips or a lookup that failed only then, gets a neutral reason rather
	 * than a wrong one.
	 *
	 * @since 1.7.0
	 *
	 * @param string $url The rejected address.
	 *
	 * @return string
	 */
	public static function external_url_problem( string $url ): string {
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			return __( 'it doesn\'t start with http:// or https://', 'albert-ai-butler' );
		}

		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) ) {
			// PHP refuses an address with a port out of range or not a number.
			$authority = (string) preg_replace( '#^https?://([^/?\#]*).*$#is', '$1', $url );
			$authority = substr( (string) strrchr( '@' . $authority, '@' ), 1 );

			if ( preg_match( '#:([^:\]]*)$#', $authority, $port ) && ! self::is_port_number( $port[1] ) ) {
				return __( 'its port is not a valid port number', 'albert-ai-butler' );
			}

			return __( 'it is not a complete web address', 'albert-ai-butler' );
		}

		$host = (string) ( $parts['host'] ?? '' );

		if ( $host === '' ) {
			return __( 'it has no host name', 'albert-ai-butler' );
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return __( 'it contains a user name or password', 'albert-ai-butler' );
		}

		if ( str_starts_with( $host, '[' ) ) {
			return __( 'it is an IPv6 address', 'albert-ai-butler' );
		}

		if ( strpbrk( $host, ':#?[]' ) !== false ) {
			return __( 'its host name contains a character a host name can\'t have', 'albert-ai-butler' );
		}

		$home      = wp_parse_url( (string) get_option( 'home' ) );
		$same_host = is_array( $home ) && strtolower( (string) ( $home['host'] ?? '' ) ) === strtolower( $host );

		if ( ! $same_host ) {
			$name = trim( $host, '.' );
			$ip   = filter_var( $name, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ? $name : gethostbyname( $name );

			if ( $ip === $name && ! filter_var( $name, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
				return __( 'this server can\'t look up its host name', 'albert-ai-butler' );
			}

			// Core's own range check, on the address alone.
			if ( wp_http_validate_url( 'http://' . $ip . '/' ) === false ) {
				return __( 'its host name points to a private or local network address', 'albert-ai-butler' );
			}
		}

		$port = (int) ( $parts['port'] ?? 0 );

		if ( $port !== 0 && ! in_array( $port, self::allowed_ports( $url ), true )
			&& ! ( $same_host && (int) ( $home['port'] ?? 0 ) === $port ) ) {
			/* translators: %d: the port number in the address. */
			return sprintf( __( 'it uses port %d', 'albert-ai-butler' ), $port );
		}

		return __( 'WordPress does not accept it as a safe web address', 'albert-ai-butler' );
	}

	/**
	 * The ports WordPress accepts for an address, after `http_allowed_safe_ports`.
	 *
	 * @since 1.7.0
	 *
	 * @param string $url The address.
	 *
	 * @return array<int, int>
	 */
	private static function allowed_ports( string $url ): array {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );

		/** This filter is documented in wp-includes/http.php */
		$ports = apply_filters( 'http_allowed_safe_ports', [ 80, 443, 8080 ], $host, $url );

		return is_array( $ports ) ? array_values( array_filter( $ports, 'is_int' ) ) : [];
	}

	/**
	 * Whether the text is a port PHP accepts: a number from 0 to 65535.
	 *
	 * @since 1.7.0
	 *
	 * @param string $port The text after the colon.
	 *
	 * @return bool
	 */
	private static function is_port_number( string $port ): bool {
		return ctype_digit( $port ) && (int) $port <= 65535;
	}

	/**
	 * New assistants are refused because the registration cap is reached.
	 *
	 * Registration fails before any screen is shown, so the person connecting
	 * sees only their app's error and the owner sees nothing at all.
	 *
	 * @since 1.5.0
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function client_limit_reached(): array {
		if ( ! ClientRegistration::limit_reached() ) {
			return [];
		}

		return [
			[
				'id'                 => 'client-limit-reached',
				'tone'               => 'danger',
				'title'              => __( 'New assistants can\'t connect: the connection limit is reached', 'albert-ai-butler' ),
				'detail'             => sprintf(
					/* translators: %d: the maximum number of registered apps. */
					__( 'This site allows %d connected apps, and every place is in use. Disconnect assistants you no longer use.', 'albert-ai-butler' ),
					ClientRegistration::max_clients()
				),
				'action'             => [
					'label' => __( 'Open Connections screen', 'albert-ai-butler' ),
					'url'   => admin_url( 'admin.php?page=albert-connections' ),
				],
				'dismissible'        => false,
				'blocks_connections' => true,
			],
		];
	}

	/**
	 * Whether an item may be dismissed.
	 *
	 * @since 1.4.0
	 * @deprecated 1.7.0 Use {@see Placement::is_dismissible()}.
	 *
	 * @param array<string, mixed> $item Attention item.
	 *
	 * @return bool
	 */
	public static function is_dismissible( array $item ): bool {
		_deprecated_function( __METHOD__, '1.7.0', Placement::class . '::is_dismissible' );

		return Placement::is_dismissible( $item );
	}

	/**
	 * Dismiss the current item with this id.
	 *
	 * Since 1.7.0 a dismissal is for the whole site and only for a warning, in
	 * the state it is in now, so `$user_id` only picks whose items to look in.
	 *
	 * @since 1.4.0
	 * @deprecated 1.7.0 Use {@see Dismissed::dismiss()}.
	 *
	 * @param string $id      Item id.
	 * @param int    $user_id User id.
	 *
	 * @return void
	 */
	public static function dismiss( string $id, int $user_id ): void {
		_deprecated_function( __METHOD__, '1.7.0', Dismissed::class . '::dismiss' );

		if ( $id === '' || $user_id <= 0 ) {
			return;
		}

		foreach ( ( new self() )->items( $user_id ) as $item ) {
			if ( (string) $item['id'] === $id && Placement::is_dismissible( $item ) ) {
				Dismissed::dismiss( $item );
				NotificationCenter::flush();

				return;
			}
		}
	}
}
