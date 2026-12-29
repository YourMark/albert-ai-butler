<?php
/**
 * Per-app connect instructions.
 *
 * @package Albert
 * @subpackage Admin\Connections
 * @since      1.4.0
 */

namespace Albert\Admin\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * The curated list of apps Albert tells you how to connect, as data.
 *
 * One place, deliberately: the Connections screen, the connect dialog and a
 * future docs page all draw from it, and a list that lives inside a render
 * method can only ever appear once. Everything a surface needs is on the
 * entry: numbered steps with their one action inline (a link, a download, a
 * command to copy), requirement notes, manual setup, and for "Other apps" the
 * per-app snippets.
 *
 * Every app is listed whatever the site's location. An app that needs a public
 * site is marked as such on a local one and says why, rather than vanishing:
 * detection is a guess ({@see SiteLocation}), and a guide that disappears is
 * more confusing than one that explains itself.
 *
 * Short and accurate beats long and stale. A wrong instruction costs more than
 * a missing one, so an app only earns a one-click action when it publishes
 * one, and app-side button labels are kept to the few that are documented.
 *
 * @phpstan-type AlbertGuideAction array{type: string, label: string, value: string, meta: string, missing: string}
 * @phpstan-type AlbertGuideStep array{text: string, action: AlbertGuideAction|null}
 * @phpstan-type AlbertGuideNote array{text: string, command: string, after: bool}
 * @phpstan-type AlbertGuideSnippet array{id: string, label: string, hint: string, snippet: string, quiet: bool}
 * @phpstan-type AlbertGuideManual array{steps: array<int, string>, path: string, snippet: string, snippet_label: string}
 * @phpstan-type AlbertClientGuide array{
 *     id: string,
 *     label: string,
 *     icon: string,
 *     needs_public: bool,
 *     intro: string,
 *     steps: array<int, AlbertGuideStep>,
 *     notes: array<int, AlbertGuideNote>,
 *     manual: AlbertGuideManual|null,
 *     more: array<int, AlbertGuideSnippet>,
 *     unavailable: string,
 *     instead: array{id: string, label: string}|null,
 *     blocked: string
 * }
 *
 * @since 1.4.0
 */
class ClientSetupGuides {

	/**
	 * The mcp-remote version the Node.js bridge snippet pins.
	 *
	 * @since 1.7.0
	 * @var string
	 */
	public const MCP_REMOTE_VERSION = '0.15.1';

	/**
	 * Every app's guide for this site, in the order the connect flow lists them.
	 *
	 * On a local site the apps that need a public site come last, flagged
	 * `needs_public` with an `unavailable` reason.
	 *
	 * @param string $endpoint The live MCP endpoint URL for this site.
	 * @param string $location {@see SiteLocation::PUBLIC} or {@see SiteLocation::LOCAL}.
	 *
	 * @return array<int, AlbertClientGuide> Every guide, in display order.
	 * @since 1.5.0
	 */
	public static function for_location( string $endpoint, string $location ): array {
		$host    = (string) wp_parse_url( $endpoint, PHP_URL_HOST );
		$context = [
			'endpoint' => $endpoint,
			'local'    => $location === SiteLocation::LOCAL,
			'http'     => wp_parse_url( $endpoint, PHP_URL_SCHEME ) === 'http',
		];

		// OAuth sends the token request only over https, or plain http to
		// this computer by name (localhost and loopback addresses). The MCP
		// SDK most apps build on refuses anything else.
		$context['insecure'] = $context['http'] && ! in_array( strtolower( trim( $host, '[]' ) ), [ 'localhost', '127.0.0.1', '::1' ], true );

		if ( $context['local'] ) {
			return [
				self::claude_desktop( $context ),
				self::chatgpt_desktop( $context ),
				self::claude_code( $context ),
				self::codex( $context ),
				self::cursor( $context ),
				self::vs_code( $context ),
				self::other_apps( $context ),
				self::claude( $context ),
				self::chatgpt( $context ),
			];
		}

		return [
			self::claude( $context ),
			self::chatgpt( $context ),
			self::cursor( $context ),
			self::vs_code( $context ),
			self::claude_code( $context ),
			self::codex( $context ),
			self::other_apps( $context ),
		];
	}

	/**
	 * One app's guide for this site.
	 *
	 * @param string $id       The guide id.
	 * @param string $endpoint The live MCP endpoint URL.
	 * @param string $location {@see SiteLocation::PUBLIC} or {@see SiteLocation::LOCAL}.
	 *
	 * @return AlbertClientGuide|null Null for an unknown id.
	 * @since 1.5.0
	 */
	public static function get( string $id, string $endpoint, string $location ): ?array {
		foreach ( self::for_location( $endpoint, $location ) as $guide ) {
			if ( $guide['id'] === $id ) {
				return $guide;
			}
		}

		return null;
	}

	/**
	 * Claude: claude.ai, and the desktop and phone apps' connectors.
	 *
	 * @param array{endpoint: string, local: bool, http: bool, insecure: bool} $context The site.
	 *
	 * @return AlbertClientGuide The guide entry.
	 * @since 1.4.0
	 */
	private static function claude( array $context ): array {
		$endpoint = $context['endpoint'];

		// The install link Anthropic publishes opens "Add custom connector" with
		// the name and address filled in, and still asks the person to confirm.
		// Named after the site rather than Albert, so several sites stay apart
		// in the list.
		$deeplink = 'https://claude.ai/customize/connectors?modal=add-custom-connector'
			. '&connectorName=' . rawurlencode( self::site_title() )
			. '&connectorUrl=' . rawurlencode( $endpoint );

		$notes = [];
		if ( $context['http'] ) {
			$notes[] = self::note( __( 'Claude needs this site on an https address.', 'albert-ai-butler' ) );
		}

		// Anthropic's cloud reaches custom connectors on port 443 only.
		$port = wp_parse_url( $endpoint, PHP_URL_PORT );
		if ( ! $context['http'] && is_int( $port ) && $port !== 443 ) {
			$notes[] = self::note( __( 'Claude only connects on the standard https port, so it cannot reach this address with its own port number.', 'albert-ai-butler' ) );
		}
		$notes[] = self::note( __( 'Once added, it works in Claude on the web, in Claude Desktop and in the phone apps.', 'albert-ai-butler' ), '', true );
		$notes[] = self::note( __( 'A free Claude account can add one custom connector. On a Team or Enterprise plan, an owner adds it under Organization settings, then Connectors, and each person chooses Connect next to it.', 'albert-ai-butler' ), '', true );

		return self::guide(
			[
				'id'           => 'claude',
				'label'        => $context['local'] ? __( 'Claude on the web and phone', 'albert-ai-butler' ) : __( 'Claude', 'albert-ai-butler' ),
				'icon'         => 'claude',
				'needs_public' => $context['local'],
				'steps'        => [
					self::step( __( 'Click Add to Claude.', 'albert-ai-butler' ), self::link( __( 'Add to Claude', 'albert-ai-butler' ), $deeplink ) ),
					self::step( __( 'Claude opens Add custom connector with the name and address filled in: choose Continue, then Add.', 'albert-ai-butler' ) ),
					self::approve_step(),
				],
				'notes'        => $notes,
				'manual'       => self::manual(
					[
						__( 'In Claude, open Customize, then Connectors.', 'albert-ai-butler' ),
						__( 'Choose Add, then "Add custom connector".', 'albert-ai-butler' ),
						__( 'Give it a name, paste the address below as the MCP server URL and choose Continue, then Add.', 'albert-ai-butler' ),
					],
					$endpoint,
					__( 'MCP server URL', 'albert-ai-butler' )
				),
				'unavailable'  => __( 'Claude on the web and phone connects from Anthropic’s servers, which cannot reach a site on your computer.', 'albert-ai-butler' ),
				'instead'      => [
					'id'    => 'claude-desktop',
					'label' => __( 'Claude Desktop', 'albert-ai-butler' ),
				],
			]
		);
	}

	/**
	 * Claude Desktop on a local site: an install file instead of a connector.
	 *
	 * Its connectors run on Anthropic's servers, which cannot reach the site;
	 * the file runs a bridge on this computer instead. See
	 * {@see ClaudeDesktopBundle}. On a public site the Claude guide covers
	 * the desktop app too, so this one is only offered locally.
	 *
	 * @param array{endpoint: string, local: bool, http: bool, insecure: bool} $context The site.
	 *
	 * @return AlbertClientGuide The guide entry.
	 * @since 1.5.0
	 */
	private static function claude_desktop( array $context ): array {
		$download = [
			'type'    => 'download',
			'label'   => __( 'Download the extension', 'albert-ai-butler' ),
			'value'   => ClaudeDesktopBundle::url(),
			'meta'    => ClaudeDesktopBundle::filename(),
			'missing' => '',
		];

		return self::guide(
			[
				'id'      => 'claude-desktop',
				'label'   => __( 'Claude Desktop', 'albert-ai-butler' ),
				'icon'    => 'claude',
				'steps'   => [
					self::step( __( 'Download Albert’s Claude Desktop extension, made for this site.', 'albert-ai-butler' ), $download ),
					self::step( __( 'Open the file. Claude Desktop shows the extension: choose Install.', 'albert-ai-butler' ) ),
					self::step( __( 'The first time Claude uses Albert, your browser opens this site: sign in as someone listed under Who may connect, and choose Authorize.', 'albert-ai-butler' ) ),
				],
				'notes'   => array_merge(
					ClaudeDesktopBundle::is_available() ? [] : [ self::note( __( 'This server is missing PHP’s Zip extension, so it cannot build the file. Use Claude Code, Cursor or another app on this computer instead.', 'albert-ai-butler' ) ) ],
					// Cowork and Code sessions run the extension in Claude's sandbox,
					// which cannot reach a site on this computer: seen as "Couldn't
					// start for Cowork and Code sessions" in Claude's log.
					[ self::note( __( 'It works in your Claude Desktop chats. Cowork and Code sessions run in a separate sandbox that can’t reach a site on your computer, so Claude may say the extension couldn’t start there.', 'albert-ai-butler' ), '', true ) ]
				),
				'blocked' => $context['insecure'] ? __( 'Claude Desktop needs this site on a secure https address, or on localhost. Turn on https for the site in the tool that runs it (for example Secure in Herd, or SSL in Local), then come back for the extension.', 'albert-ai-butler' ) : '',
			]
		);
	}

	/**
	 * Claude Code.
	 *
	 * @param array{endpoint: string, local: bool, http: bool, insecure: bool} $context The site.
	 *
	 * @return AlbertClientGuide The guide entry.
	 * @since 1.4.0
	 */
	private static function claude_code( array $context ): array {
		$command = sprintf( 'claude mcp add --transport http --scope user albert %s', self::shell_arg( $context['endpoint'] ) );

		$notes = self::http_note( $context );
		if ( $context['local'] && ! $context['http'] ) {
			$notes[] = self::note(
				__( 'If Claude Code says it can’t verify the site’s certificate, start it with this command instead:', 'albert-ai-butler' ),
				sprintf( 'NODE_EXTRA_CA_CERTS=%s claude', self::shell_arg( self::local_root_certificate() ) ),
				true
			);
		}

		return self::guide(
			[
				'id'    => 'claude-code',
				'label' => __( 'Claude Code', 'albert-ai-butler' ),
				'icon'  => 'claude-code',
				'steps' => [
					self::step( __( 'Run this command in your terminal.', 'albert-ai-butler' ), self::copy( __( 'Copy', 'albert-ai-butler' ), $command ) ),
					/* translators: %s: the /mcp slash command. */
					self::step( sprintf( __( 'In Claude Code, type %s, pick albert and choose Authenticate.', 'albert-ai-butler' ), '/mcp' ) ),
					self::approve_step(),
				],
				'notes' => $notes,
			]
		);
	}

	/**
	 * Codex: OpenAI's coding agent, in the ChatGPT desktop app, its CLI and
	 * the IDE extension.
	 *
	 * The three share one setup, so the terminal commands cover all of them.
	 *
	 * @param array{endpoint: string, local: bool, http: bool, insecure: bool} $context The site.
	 *
	 * @return AlbertClientGuide The guide entry.
	 * @since 1.5.0
	 */
	private static function codex( array $context ): array {
		return self::guide(
			[
				'id'    => 'codex',
				'label' => 'Codex',
				'icon'  => 'codex',
				'steps' => [
					self::step( __( 'Run this command in your terminal.', 'albert-ai-butler' ), self::copy( __( 'Copy', 'albert-ai-butler' ), sprintf( 'codex mcp add albert --url %s', self::shell_arg( $context['endpoint'] ) ) ) ),
					self::step( __( 'Then run this one to sign in.', 'albert-ai-butler' ), self::copy( __( 'Copy', 'albert-ai-butler' ), 'codex mcp login albert' ) ),
					self::approve_step(),
				],
				'notes' => array_merge(
					self::http_note( $context ),
					[ self::note( __( 'ChatGPT Desktop, the Codex command line and the IDE extension share this setup, so this connects all three.', 'albert-ai-butler' ), '', true ) ]
				),
			]
		);
	}

	/**
	 * Cursor.
	 *
	 * @param array{endpoint: string, local: bool, http: bool, insecure: bool} $context The site.
	 *
	 * @return AlbertClientGuide The guide entry.
	 * @since 1.4.0
	 */
	private static function cursor( array $context ): array {
		$server_config = [
			'url' => $context['endpoint'],
		];

		// Cursor publishes this scheme for one-click installs; the config is the
		// server object, base64-encoded. Encoding here is Cursor's wire format,
		// not obfuscation.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$deeplink = 'cursor://anysphere.cursor-deeplink/mcp/install?name=albert&config=' . rawurlencode( base64_encode( (string) wp_json_encode( $server_config ) ) );

		return self::guide(
			[
				'id'     => 'cursor',
				'label'  => __( 'Cursor', 'albert-ai-butler' ),
				'icon'   => 'cursor',
				'steps'  => [
					self::step( __( 'Click Add to Cursor.', 'albert-ai-butler' ), self::link( __( 'Add to Cursor', 'albert-ai-butler' ), $deeplink, __( 'Nothing happened? Cursor may not be installed. Get it from cursor.com, or follow “Set it up by hand” below.', 'albert-ai-butler' ) ) ),
					self::step( __( 'Cursor asks to install the server: choose Install.', 'albert-ai-butler' ) ),
					self::approve_step(),
				],
				'notes'  => self::http_note( $context ),
				'manual' => self::manual(
					[
						__( 'Open the file named below, which applies to every project.', 'albert-ai-butler' ),
						__( 'Add the block below. If the file already has an "mcpServers" section, add the "albert" entry inside it.', 'albert-ai-butler' ),
						__( 'Reopen Cursor, then approve the sign-in it offers.', 'albert-ai-butler' ),
					],
					self::json_snippet( [ 'mcpServers' => [ 'albert' => $server_config ] ] ),
					'mcp.json',
					'~/.cursor/mcp.json'
				),
			]
		);
	}

	/**
	 * Visual Studio Code with GitHub Copilot.
	 *
	 * @param array{endpoint: string, local: bool, http: bool, insecure: bool} $context The site.
	 *
	 * @return AlbertClientGuide The guide entry.
	 * @since 1.4.0
	 */
	private static function vs_code( array $context ): array {
		$server_config = [
			'type' => 'http',
			'url'  => $context['endpoint'],
		];

		// VS Code's documented install URI: the query string is the server
		// object with its name, URL-encoded.
		$deeplink = 'vscode:mcp/install?' . rawurlencode( (string) wp_json_encode( array_merge( [ 'name' => 'albert' ], $server_config ) ) );

		return self::guide(
			[
				'id'     => 'vscode',
				// Named for Copilot, which is what people look for; VS Code is where it runs.
				'label'  => __( 'GitHub Copilot in VS Code', 'albert-ai-butler' ),
				'icon'   => 'vscode',
				'steps'  => [
					self::step( __( 'Click Add to VS Code.', 'albert-ai-butler' ), self::link( __( 'Add to VS Code', 'albert-ai-butler' ), $deeplink, __( 'Nothing happened? VS Code may not be installed. Get it from code.visualstudio.com, or follow “Set it up by hand” below.', 'albert-ai-butler' ) ) ),
					self::step( __( 'VS Code asks to install the server: choose Install.', 'albert-ai-butler' ) ),
					self::approve_step(),
				],
				'notes'  => array_merge( self::http_note( $context ), [ self::note( __( 'On a Copilot Business or Enterprise plan, your organisation has to allow MCP servers in Copilot first.', 'albert-ai-butler' ), '', true ) ] ),
				'manual' => self::manual(
					[
						__( 'Create the file named below in your project folder.', 'albert-ai-butler' ),
						__( 'Add the block below, then use the Start action VS Code shows above the entry.', 'albert-ai-butler' ),
					],
					self::json_snippet( [ 'servers' => [ 'albert' => $server_config ] ] ),
					'mcp.json',
					'.vscode/mcp.json'
				),
			]
		);
	}

	/**
	 * The ChatGPT desktop app on a local site: an MCP server in its settings.
	 *
	 * Those connect from this computer; a plugin added on the web connects from
	 * OpenAI's servers. The setting is Codex's own (`~/.codex/config.toml`), but
	 * the guide goes by the name people know. Labels as in ChatGPT for macOS
	 * 26.1209, checked 2026-12-16.
	 *
	 * @param array{endpoint: string, local: bool, http: bool, insecure: bool} $context The site.
	 *
	 * @return AlbertClientGuide The guide entry.
	 * @since 1.7.0
	 */
	private static function chatgpt_desktop( array $context ): array {
		return self::guide(
			[
				'id'    => 'chatgpt-desktop',
				'label' => __( 'ChatGPT Desktop', 'albert-ai-butler' ),
				'icon'  => 'chatgpt',
				'steps' => [
					self::step( __( 'In the ChatGPT app on this computer, open Settings, then Plugins. Choose Add, then Add MCP server.', 'albert-ai-butler' ) ),
					self::step( __( 'Give it a name, choose Streamable HTTP as the type and paste this address as the URL.', 'albert-ai-butler' ), self::copy( __( 'Copy', 'albert-ai-butler' ), $context['endpoint'] ) ),
					self::step( __( 'Choose Save, and Restart if ChatGPT offers it. Then choose Authenticate next to the name you gave it.', 'albert-ai-butler' ) ),
					self::approve_step(),
				],
				'notes' => array_merge(
					self::http_note( $context ),
					[
						self::note( __( 'It works in ChatGPT conversations that run on this computer, including Codex. Conversations that run in the cloud, like those on the web and your phone, can’t reach a local site.', 'albert-ai-butler' ), '', true ),
						self::note( __( 'No Plugins in Settings? Open MCP servers there and choose Add server. Don’t use Add custom MCP server in the plugin directory: that one connects from OpenAI’s servers.', 'albert-ai-butler' ), '', true ),
						self::note( __( 'ChatGPT and Codex share this setup. If you already connected Codex on this computer, ChatGPT has Albert too.', 'albert-ai-butler' ), '', true ),
					]
				),
			]
		);
	}

	/**
	 * ChatGPT: a custom MCP server, added per site on the web.
	 *
	 * No install link: OpenAI publishes none. A listed plugin would need one
	 * fixed server for every site, which means a hosted gateway Albert does
	 * not run. Labels as in OpenAI's help, checked 2026-11-28.
	 *
	 * @param array{endpoint: string, local: bool, http: bool, insecure: bool} $context The site.
	 *
	 * @return AlbertClientGuide The guide entry.
	 * @since 1.4.0
	 */
	private static function chatgpt( array $context ): array {
		$notes = [];
		if ( $context['http'] ) {
			$notes[] = self::note( __( 'ChatGPT needs this site on an https address.', 'albert-ai-butler' ) );
		}
		$notes[] = self::note( __( 'Business, Enterprise and Edu workspaces can add one if an admin allows it. On Pro it can only read. OpenAI’s help does not list Free or Plus.', 'albert-ai-butler' ), '', true );
		$notes[] = self::note( __( 'Once added, ChatGPT asks you to confirm each change before Albert makes it.', 'albert-ai-butler' ), '', true );
		$notes[] = self::note( __( 'Can’t add one on your plan? Try ChatGPT Desktop, the app on your computer: open Settings, then Plugins, choose Add, then Add MCP server, and paste the same address as a Streamable HTTP server. It then works in conversations that run on that computer.', 'albert-ai-butler' ), '', true );

		return self::guide(
			[
				'id'           => 'chatgpt',
				'label'        => $context['local'] ? __( 'ChatGPT on the web and phone', 'albert-ai-butler' ) : __( 'ChatGPT', 'albert-ai-butler' ),
				'icon'         => 'chatgpt',
				'needs_public' => $context['local'],
				'steps'        => [
					self::step( __( 'In ChatGPT on the web, open Plugins, select the plus button and choose Add custom MCP server.', 'albert-ai-butler' ) ),
					self::step( __( 'Give it a name, paste this address as the server URL and choose OAuth to sign in.', 'albert-ai-butler' ), self::copy( __( 'Copy', 'albert-ai-butler' ), $context['endpoint'] ) ),
					self::step( __( 'Tick “I understand and want to continue”, then choose Create as a plugin.', 'albert-ai-butler' ) ),
					self::approve_step(),
				],
				'notes'        => $notes,
				'unavailable'  => __( 'ChatGPT on the web and phone connects from OpenAI’s servers, which cannot reach a site on your computer.', 'albert-ai-butler' ),
				'instead'      => [
					'id'    => 'chatgpt-desktop',
					'label' => __( 'ChatGPT Desktop', 'albert-ai-butler' ),
				],
			]
		);
	}

	/**
	 * Every other app: the URL first, then the common ones by name, then the
	 * Node.js bridge for apps that can only start a program.
	 *
	 * @param array{endpoint: string, local: bool, http: bool, insecure: bool} $context The site.
	 *
	 * @return AlbertClientGuide The guide entry.
	 * @since 1.5.0
	 */
	private static function other_apps( array $context ): array {
		$endpoint = $context['endpoint'];

		return self::guide(
			[
				'id'    => 'other',
				'label' => __( 'Other apps', 'albert-ai-butler' ),
				'icon'  => 'other',
				'steps' => [
					self::step( __( 'Copy the MCP URL.', 'albert-ai-butler' ), self::copy( __( 'Copy', 'albert-ai-butler' ), $endpoint ) ),
					self::step( __( 'Paste it where your app adds an MCP server. If it asks how to sign in, choose OAuth.', 'albert-ai-butler' ) ),
					self::approve_step(),
				],
				'notes' => self::http_note( $context ),
				'more'  => [
					self::snippet(
						'windsurf',
						'Windsurf',
						/* translators: %s: the Windsurf config file path. */
						sprintf( __( 'Add to %s', 'albert-ai-butler' ), '~/.codeium/windsurf/mcp_config.json' ),
						self::json_snippet( [ 'mcpServers' => [ 'albert' => [ 'serverUrl' => $endpoint ] ] ] )
					),
					self::snippet(
						'gemini',
						'Gemini CLI',
						/* translators: %s: the Gemini CLI sign-in command. */
						sprintf( __( 'Run in your terminal, then type %s in Gemini CLI to sign in.', 'albert-ai-butler' ), '/mcp auth albert' ),
						sprintf( 'gemini mcp add --transport http albert %s', self::shell_arg( $endpoint ) )
					),
					self::snippet(
						'opencode',
						'opencode',
						__( 'Add to opencode.json, then run opencode mcp auth albert to sign in.', 'albert-ai-butler' ),
						self::json_snippet(
							[
								'mcp' => [
									'albert' => [
										'type' => 'remote',
										'url'  => $endpoint,
									],
								],
							]
						)
					),
					self::snippet(
						'zed',
						'Zed',
						__( 'Add to Zed’s settings.json. Zed asks you to sign in the first time.', 'albert-ai-butler' ),
						self::json_snippet( [ 'context_servers' => [ 'albert' => [ 'url' => $endpoint ] ] ] )
					),
					self::snippet(
						'cline',
						'Cline',
						__( 'In Cline, open MCP Servers, then Remote Servers, and paste this address.', 'albert-ai-butler' ),
						$endpoint
					),
					self::snippet(
						'microsoft-copilot',
						'Microsoft 365 Copilot',
						$context['local']
							? __( 'Connects from Microsoft’s cloud, so it needs this site on the internet. An administrator adds it in Copilot Studio as an MCP connector with OAuth.', 'albert-ai-butler' )
							: __( 'An administrator adds it in Copilot Studio as an MCP connector with OAuth, using this address.', 'albert-ai-butler' ),
						$endpoint
					),
					self::bridge( $context ),
				],
			]
		);
	}

	/**
	 * The Node.js bridge, for apps that can only start a local program.
	 *
	 * Pinned, so a new release of the bridge cannot change what runs on the
	 * user's computer without Albert shipping it.
	 *
	 * @param array{endpoint: string, local: bool, http: bool, insecure: bool} $context The site.
	 *
	 * @return AlbertGuideSnippet The snippet.
	 * @since 1.5.0
	 */
	private static function bridge( array $context ): array {
		$server = [
			'command' => 'npx',
			'args'    => [ '-y', 'mcp-remote@' . self::MCP_REMOTE_VERSION, $context['endpoint'] ],
		];

		// A local https site's certificate is one Node does not trust by default.
		// Without a known path the config stays valid and the hint says what to add.
		$hint = $context['insecure'] ? __( 'Needs this site on a secure https address, or on localhost.', 'albert-ai-butler' ) : '';
		if ( $context['local'] && ! $context['http'] ) {
			if ( LocalCertificate::path() !== null ) {
				$server['env'] = [ 'NODE_EXTRA_CA_CERTS' => (string) LocalCertificate::path() ];
			} else {
				$hint = __( 'If the app can’t verify this site’s certificate, add an env entry NODE_EXTRA_CA_CERTS with the path to your local root certificate.', 'albert-ai-butler' );
			}
		}

		return self::snippet(
			'bridge',
			__( 'For apps that can’t connect to a URL. Needs Node.js 22 or newer.', 'albert-ai-butler' ),
			$hint,
			self::json_snippet( [ 'mcpServers' => [ 'albert' => $server ] ] ),
			true
		);
	}

	/**
	 * A value for a pasted terminal command, quoted only when the shell would
	 * read it differently: a plain-permalink `?rest_route=` URL or a path
	 * with spaces.
	 *
	 * @param string $value The value.
	 *
	 * @return string
	 * @since 1.5.0
	 */
	private static function shell_arg( string $value ): string {
		if ( preg_match( '#^[A-Za-z0-9_./:@%+=,~-]+$#', $value ) === 1 ) {
			return $value;
		}

		return "'" . str_replace( "'", "'\\''", $value ) . "'";
	}

	/**
	 * The local root certificate's path, or a placeholder the person fills in.
	 *
	 * @return string
	 * @since 1.5.0
	 */
	private static function local_root_certificate(): string {
		return LocalCertificate::path() ?? __( '<path to your local root certificate>', 'albert-ai-butler' );
	}

	/**
	 * The last step every app shares: approving on this site.
	 *
	 * @return AlbertGuideStep The step.
	 * @since 1.5.0
	 */
	private static function approve_step(): array {
		return self::step( __( 'Your browser opens this site: sign in as someone listed under Who may connect, and choose Authorize.', 'albert-ai-butler' ) );
	}

	/**
	 * The note for apps that may refuse a plain http address other than localhost.
	 *
	 * @param array{endpoint: string, local: bool, http: bool, insecure: bool} $context The site.
	 *
	 * @return array<int, AlbertGuideNote> One note, or none on https.
	 * @since 1.5.0
	 */
	private static function http_note( array $context ): array {
		return $context['insecure'] ? [ self::note( __( 'This app may need a secure https address for your site.', 'albert-ai-butler' ) ) ] : [];
	}

	/**
	 * A guide with every key present, so each surface reads one shape.
	 *
	 * @param array<string, mixed> $fields The fields that differ from the defaults.
	 *
	 * @return AlbertClientGuide The guide entry.
	 * @since 1.5.0
	 */
	private static function guide( array $fields ): array {
		/**
		 * Every key is set by the defaults.
		 *
		 * @var AlbertClientGuide $guide
		 */
		$guide = array_merge(
			[
				'id'           => '',
				'label'        => '',
				'icon'         => '',
				'needs_public' => false,
				'intro'        => '',
				'steps'        => [],
				'notes'        => [],
				'manual'       => null,
				'more'         => [],
				'unavailable'  => '',
				'instead'      => null,
				'blocked'      => '',
			],
			$fields
		);

		return $guide;
	}

	/**
	 * A numbered step.
	 *
	 * @param string                 $text   What to do.
	 * @param AlbertGuideAction|null $action The step's one action, if it has one.
	 *
	 * @return AlbertGuideStep The step.
	 * @since 1.5.0
	 */
	private static function step( string $text, ?array $action = null ): array {
		return [
			'text'   => $text,
			'action' => $action,
		];
	}

	/**
	 * A link that opens an app.
	 *
	 * A link in an app's own scheme does nothing at all when the app is not
	 * installed, so it carries what to say if nothing happens.
	 *
	 * @param string $label   The button label.
	 * @param string $url     The URL, often an app's own scheme.
	 * @param string $missing What to say when the app does not open, or ''.
	 *
	 * @return AlbertGuideAction The action.
	 * @since 1.5.0
	 */
	private static function link( string $label, string $url, string $missing = '' ): array {
		return [
			'type'    => 'link',
			'label'   => $label,
			'value'   => $url,
			'meta'    => '',
			'missing' => $missing,
		];
	}

	/**
	 * Something to copy: a command or an address.
	 *
	 * @param string $label The button label.
	 * @param string $text  What is copied.
	 *
	 * @return AlbertGuideAction The action.
	 * @since 1.5.0
	 */
	private static function copy( string $label, string $text ): array {
		return [
			'type'    => 'copy',
			'label'   => $label,
			'value'   => $text,
			'meta'    => '',
			'missing' => '',
		];
	}

	/**
	 * A requirement note, with an optional command to copy.
	 *
	 * A requirement that decides whether the steps can work at all (https,
	 * Copilot) goes above them; a plan limit or a fix for a problem that may
	 * come up goes below, so it does not stand between the person and step 1.
	 *
	 * @param string $text    The note.
	 * @param string $command A command to copy, or ''.
	 * @param bool   $after   Whether it goes below the steps.
	 *
	 * @return AlbertGuideNote The note.
	 * @since 1.5.0
	 */
	private static function note( string $text, string $command = '', bool $after = false ): array {
		return [
			'text'    => $text,
			'command' => $command,
			'after'   => $after,
		];
	}

	/**
	 * Manual setup, collapsed under "Set it up by hand".
	 *
	 * @param array<int, string> $steps         The steps.
	 * @param string             $snippet       What to paste.
	 * @param string             $snippet_label What the snippet is.
	 * @param string             $path          The file it goes in, or ''.
	 *
	 * @return AlbertGuideManual The manual setup.
	 * @since 1.5.0
	 */
	private static function manual( array $steps, string $snippet, string $snippet_label, string $path = '' ): array {
		return [
			'steps'         => $steps,
			'path'          => $path,
			'snippet'       => $snippet,
			'snippet_label' => $snippet_label,
		];
	}

	/**
	 * One app's snippet under Other apps.
	 *
	 * @param string $id      A stable id.
	 * @param string $label   The app's name.
	 * @param string $hint    Where it goes.
	 * @param string $snippet What to copy.
	 * @param bool   $quiet   Whether to render it as the last, quietest option.
	 *
	 * @return AlbertGuideSnippet The snippet.
	 * @since 1.5.0
	 */
	private static function snippet( string $id, string $label, string $hint, string $snippet, bool $quiet = false ): array {
		return [
			'id'      => $id,
			'label'   => $label,
			'hint'    => $hint,
			'snippet' => $snippet,
			'quiet'   => $quiet,
		];
	}

	/**
	 * The site title as plain text, for an app that shows it as a name.
	 *
	 * Entities decoded so "Tom &amp; Jerry" is not encoded a second time.
	 *
	 * @return string
	 * @since 1.5.0
	 */
	private static function site_title(): string {
		$title = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );

		return $title !== '' ? $title : 'Albert';
	}

	/**
	 * Pretty-print a configuration fragment for a copy button.
	 *
	 * @param array<string, mixed> $config The configuration structure.
	 *
	 * @return string Indented JSON, or an empty string if encoding fails.
	 * @since 1.4.0
	 */
	private static function json_snippet( array $config ): string {
		$json = wp_json_encode( $config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

		return $json === false ? '' : $json;
	}
}
