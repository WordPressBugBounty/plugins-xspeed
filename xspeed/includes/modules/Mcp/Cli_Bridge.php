<?php
/**
 * CLI bridge — run any registered xSpeed WP-CLI command from a web
 * (MCP) request, giving MCP 100% parity with the CLI surface through a
 * single tool instead of ~50 hand-written ones.
 *
 * Every module declares its commands via Module::cli_commands()
 * ({ name, callback, shortdesc, synopsis }). Those callbacks were
 * written for WP-CLI: they emit output with \WP_CLI::log/success/error/
 * warning and return void. In an MCP request WP_CLI isn't defined, so we
 * can't just call a callback and read a return value.
 *
 * This bridge:
 *   1. Builds a name → command map from every available module.
 *   2. Installs a lightweight \WP_CLI shim (only when the real WP_CLI is
 *      absent) that BUFFERS log/success/warning and THROWS on error
 *      instead of printing/halting.
 *   3. Invokes the matching callback with parsed (args, assoc), captures
 *      the buffered lines, and returns them as structured output.
 *
 * Because dispatch goes through the same cli_commands() callbacks the
 * CLI uses, MCP coverage can never drift from the CLI — a new command is
 * instantly reachable from both.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Mcp;

use XSpeed\Module_Registry;

defined( 'ABSPATH' ) || exit;

final class Cli_Bridge {

	/**
	 * Map of full command name (e.g. "xspeed cloudflare purge") to its
	 * descriptor. Built once per request from every available module.
	 *
	 * @return array<string, array{callback:callable, shortdesc:string, synopsis:array, module:string}>
	 */
	public static function commands(): array {
		static $map = null;
		if ( null !== $map ) {
			return $map;
		}
		$map = array();
		foreach ( Module_Registry::available() as $module ) {
			foreach ( (array) $module->cli_commands() as $cmd ) {
				$name     = isset( $cmd['name'] ) ? (string) $cmd['name'] : '';
				$callback = $cmd['callback'] ?? null;
				if ( '' === $name || ! is_callable( $callback ) ) {
					continue;
				}
				$map[ $name ] = array(
					'callback'  => $callback,
					'shortdesc' => isset( $cmd['shortdesc'] ) ? (string) $cmd['shortdesc'] : '',
					// Optional AI-facing description. `shortdesc` is CLI help
					// text, written for someone who has ALREADY decided to run
					// the command — "Show GZIP status (server type, active,
					// mode)". A model reading tools/list has not decided yet
					// and needs the opposite: when to reach for this, and what
					// question it answers. Same string cannot serve both, and
					// rewriting shortdesc would degrade `--help`. (#184)
					'ai_hint'   => isset( $cmd['ai_hint'] ) ? (string) $cmd['ai_hint'] : '',
					'synopsis'  => isset( $cmd['synopsis'] ) && is_array( $cmd['synopsis'] ) ? $cmd['synopsis'] : array(),
					// What running it can do: one level for the whole command,
					// or a map of action => level. Read by Mcp_Tools; see
					// Mcp_Tools::RISK_LEVELS.
					'risk'      => $cmd['risk'] ?? null,
					// Whether an MCP call needs the `configure` grant, because
					// the command takes a credential (Mcp_Tools::configure_command()).
					'configure' => ! empty( $cmd['configure'] ),
					// Optional callable( string $action, array $positional,
					// array $options ): bool. True means the call carries a
					// one-time grant that approves it, so Mcp_Tools skips the
					// wp-admin approval or the configure scope. The command
					// must still claim the grant when it runs.
					'grant_approves' => isset( $cmd['grant_approves'] ) && is_callable( $cmd['grant_approves'] ) ? $cmd['grant_approves'] : null,
					// Optional callable( string $action, array $positional,
					// array $options ): string[]. On multisite, what the person
					// an MCP call acts for must be allowed to do (Mcp_Principal).
					// Mcp_Tools refuses the call before it runs without them,
					// and an approval request records them for its approver.
					'capabilities'   => isset( $cmd['capabilities'] ) && is_callable( $cmd['capabilities'] ) ? $cmd['capabilities'] : null,
					'module'    => $module->slug(),
				);
			}
		}
		ksort( $map );
		return $map;
	}

	/**
	 * A catalog of the available commands for discovery (the run_command
	 * tool advertises these so the AI knows what it can call).
	 *
	 * @return array<int, array{command:string, description:string, module:string, options:string[]}>
	 */
	public static function catalog(): array {
		$out = array();
		foreach ( self::commands() as $name => $spec ) {
			$options = array();
			foreach ( $spec['synopsis'] as $arg ) {
				if ( isset( $arg['name'] ) ) {
					$type      = $arg['type'] ?? 'assoc';
					$options[] = ( 'positional' === $type ? '<' . $arg['name'] . '>' : '--' . $arg['name'] );
				}
			}
			$out[] = array(
				'command'     => $name,
				'description' => $spec['shortdesc'],
				'module'      => $spec['module'],
				'options'     => $options,
			);
		}
		return $out;
	}

	/**
	 * Run a command by name.
	 *
	 * @param string $command Full command name, with or without the
	 *                        leading "xspeed " (e.g. "cloudflare purge"
	 *                        or "xspeed cloudflare purge").
	 * @param array  $args    Positional args.
	 * @param array  $assoc   Named options / flags (e.g. ['url' => '…']).
	 * @return array{command:string, ok:bool, output:string, lines:string[], error?:string}|\WP_Error
	 */
	public static function run( string $command, array $args = array(), array $assoc = array() ) {
		$input    = self::normalize( $command );
		$commands = self::commands();

		// A registered command name may be a prefix (e.g. "xspeed db") with
		// the subcommand passed as a positional arg ("scan"). Resolve to the
		// LONGEST registered name that prefixes the input, and fold any
		// trailing words into the leading positional args.
		list( $name, $extra ) = self::resolve( $input, $commands );

		// A command line can carry a credential (`licences set-key --key=…`),
		// and a refusal or a command's own output can echo the line or one
		// word of it back. Nothing the caller sent as a secret leaves here (#975).
		$secrets = Mcp_Activity_Log::secret_values(
			array(
				'command' => $command,
				'args'    => $args,
				'options' => $assoc,
			)
		);

		if ( '' === $name ) {
			return new \WP_Error(
				'xspeed_mcp_unknown_command',
				sprintf(
					/* translators: %s: command name. */
					__( 'Unknown command: %s. Call list_commands to see what is available.', 'xspeed' ),
					Mcp_Activity_Log::redact_text( (string) Mcp_Activity_Log::scrub_values( $input, $secrets ) )
				),
				array( 'status' => 404 )
			);
		}

		// Trailing words from the command string come before explicit args.
		$args = array_merge( $extra, array_values( $args ) );

		$assoc = self::normalize_flags( $commands[ $name ]['synopsis'], $assoc );
		if ( $assoc instanceof \WP_Error ) {
			return $assoc;
		}

		$refusal = self::capability_refusal( $commands[ $name ], $args, $assoc );
		if ( null !== $refusal ) {
			return $refusal;
		}

		$buffer = new Cli_Output_Buffer();
		Cli_Shim::bind( $buffer );

		$ok    = true;
		$error = '';
		try {
			call_user_func( $commands[ $name ]['callback'], $args, $assoc );
		} catch ( Cli_Error_Signal $e ) {
			// \WP_CLI::error() was called — a controlled failure, not a fatal.
			$ok    = false;
			$error = $e->getMessage();
		} catch ( \Throwable $e ) {
			$ok    = false;
			$error = $e->getMessage();
		} finally {
			Cli_Shim::unbind();
		}

		// The site's own stored secrets too, whatever printed them. (#1065)
		$secrets = Mcp_Activity_Log::with_stored_secrets( $secrets );

		$result = array(
			'command' => $name,
			'ok'      => $ok,
			'output'  => Mcp_Activity_Log::scrub_values( $buffer->text(), $secrets ),
			'lines'   => Mcp_Activity_Log::scrub_values( $buffer->lines(), $secrets ),
		);
		if ( '' !== $error ) {
			// "Unknown action: --key=…" style refusals echo a word of the line.
			$result['error'] = Mcp_Activity_Log::redact_text_in_message( (string) Mcp_Activity_Log::scrub_values( $error, $secrets ) );
		}
		return $result;
	}

	/**
	 * A flag value as a bool, or null when it is neither on nor off.
	 *
	 * WP-CLI hands a command `true` for a bare `--flag`. An MCP call sends
	 * JSON, so a client can send the string "false", and most commands read
	 * their flags with `! empty()`, which takes "false" as on. An approved
	 * `migrate apply` with `deactivate-source: "false"` switched the source
	 * plugin off.
	 *
	 * An empty string is neither: WP-CLI reads `--dry-run=` as a dry run,
	 * so taking "" as off would turn an unclear `dry-run` into a real run.
	 *
	 * @param mixed $value Flag value as received.
	 */
	public static function flag_value( $value ): ?bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( 1 === $value || 0 === $value ) {
			return 1 === $value;
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = strtolower( trim( $value ) );
		if ( in_array( $value, array( '1', 'true', 'yes', 'on' ), true ) ) {
			return true;
		}
		if ( in_array( $value, array( '0', 'false', 'no', 'off' ), true ) ) {
			return false;
		}
		return null;
	}

	/**
	 * $assoc with each flag the synopsis declares turned into a bool, or a
	 * refusal for the first flag whose value is neither on nor off. A value
	 * such as "maybe" is refused rather than guessed, because the person who
	 * approved the call read it as something.
	 *
	 * The underscore spelling of a flag is covered too: commands accept it
	 * (`deactivate_source`, `with_deps`) for callers that send JSON keys.
	 * A call that sends both spellings with different values is refused:
	 * some commands read one spelling first and some the other, and the
	 * approver may have read only one of them.
	 *
	 * @param array               $synopsis The command's synopsis.
	 * @param array<string,mixed> $assoc    Named options.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function normalize_flags( array $synopsis, array $assoc ) {
		foreach ( $synopsis as $arg ) {
			if ( ! is_array( $arg ) || 'flag' !== ( $arg['type'] ?? '' ) || ! isset( $arg['name'] ) ) {
				continue;
			}
			$name = (string) $arg['name'];
			$seen = null;
			foreach ( array_unique( array( $name, str_replace( '-', '_', $name ) ) ) as $key ) {
				if ( ! array_key_exists( $key, $assoc ) ) {
					continue;
				}
				$flag = self::flag_value( $assoc[ $key ] );
				if ( null === $flag ) {
					return new \WP_Error(
						'xspeed_mcp_invalid_flag',
						sprintf(
							/* translators: %s: option name. */
							__( 'The "%s" option takes true or false.', 'xspeed' ),
							$key
						),
						array( 'status' => 400 )
					);
				}
				if ( null !== $seen && $seen !== $flag ) {
					return new \WP_Error(
						'xspeed_mcp_invalid_flag',
						sprintf(
							/* translators: 1: option name with a hyphen. 2: the same option with an underscore. */
							__( '"%1$s" and "%2$s" are the same option and this call gives them different values. Send one of them.', 'xspeed' ),
							$name,
							$key
						),
						array( 'status' => 400 )
					);
				}
				$seen          = $flag;
				$assoc[ $key ] = $flag;
			}
		}
		return $assoc;
	}

	/**
	 * The refusal for an MCP call whose principal lacks what the command's
	 * `capabilities` declaration asks for, or null.
	 *
	 * Mcp_Tools::invoke() checks the declaration for run_command and the
	 * generated tools, but a hand-written tool such as flush_object_cache
	 * reaches its command only through here, so without this check its
	 * declaration was never read (#1057).
	 *
	 * @param array<string,mixed> $spec  The command's entry in commands().
	 * @param array<int,mixed>    $args  Positionals, action first.
	 * @param array<string,mixed> $assoc Named options.
	 */
	private static function capability_refusal( array $spec, array $args, array $assoc ): ?\WP_Error {
		if ( ! Mcp_Tools::in_dispatch() || ! is_callable( $spec['capabilities'] ?? null ) ) {
			return null;
		}
		$action = strtolower( trim( (string) ( $args[0] ?? '' ) ) );
		try {
			$caps = call_user_func( $spec['capabilities'], $action, array_values( array_map( 'strval', array_slice( $args, 1 ) ) ), $assoc );
		} catch ( \Throwable $e ) {
			$caps = array( 'manage_network_plugins' );
		}
		$caps = array_values( array_unique( array_map( 'strval', is_array( $caps ) ? $caps : array() ) ) );
		if ( array() === $caps ) {
			return null;
		}
		return Mcp_Principal::can( $caps, self::grant_accepted( $spec, $action, $args, $assoc ) ) ? null : Mcp_Principal::refusal( $caps );
	}

	/**
	 * Whether the call's grant counts its owner as a principal: only when the
	 * command checks grants (`grant_approves`) and that check accepts this
	 * one. Any non-empty `grant` used to count, so a made-up value lent the
	 * grant owner's capabilities to this first check. (#1081)
	 *
	 * @param array<string,mixed> $spec   The command's entry in commands().
	 * @param string              $action The action.
	 * @param array<int,mixed>    $args   Positionals, action first.
	 * @param array<string,mixed> $assoc  Named options.
	 */
	private static function grant_accepted( array $spec, string $action, array $args, array $assoc ): bool {
		if ( ! isset( $assoc['grant'] ) || ! is_string( $assoc['grant'] ) || '' === $assoc['grant'] || ! is_callable( $spec['grant_approves'] ?? null ) ) {
			return false;
		}
		try {
			return true === call_user_func( $spec['grant_approves'], $action, array_values( array_map( 'strval', array_slice( $args, 1 ) ) ), $assoc );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Resolve any (command, args) pair to the canonical command name plus
	 * its leading action, using the SAME resolution `run()` performs.
	 *
	 * Callers reach one action by many spellings — `("db", ["clean"])`,
	 * `("database clean")`, `("xspeed  db", ["clean", "--types=x"])` — and a
	 * guard that compares raw strings only stops the spelling it was written
	 * against. Anything deciding whether a call is destructive must classify
	 * it here, not parse the caller's input itself.
	 *
	 * @param string   $command Raw command string, any accepted spelling.
	 * @param string[] $args    Positional args, if any.
	 * @return array{name:string,action:string} name is '' when unresolved.
	 */
	public static function classify( string $command, array $args = array() ): array {
		$input = self::normalize( $command );
		if ( '' === $input ) {
			return array(
				'name'   => '',
				'action' => '',
			);
		}

		list( $name, $extra ) = self::resolve( $input, self::commands() );

		/*
		 * Fall back to a structural split when the registry cannot resolve the
		 * input — an unbooted module, a command that is not registered on this
		 * install, or a bare unit-test context all leave commands() empty.
		 *
		 * Callers that ask "is this destructive?" must never be told "no"
		 * merely because the registry was unavailable: that turns a missing
		 * module into a disarmed confirmation. Splitting "xspeed db clean"
		 * into name "xspeed db" + action "clean" costs nothing when the
		 * command does not exist (run() rejects it as unknown a moment later)
		 * and keeps the guard closed when it does.
		 */
		if ( '' === $name ) {
			$parts = explode( ' ', $input );
			$name  = implode( ' ', array_slice( $parts, 0, 2 ) );
			$extra = array_slice( $parts, 2 );
		}

		// Trailing words from the command string come before explicit args —
		// identical to run(), so the action seen here is the action that runs.
		$merged = array_merge( $extra, array_values( $args ) );
		$action = '';
		foreach ( $merged as $candidate ) {
			if ( is_scalar( $candidate ) && '' !== trim( (string) $candidate ) ) {
				$action = strtolower( trim( (string) $candidate ) );
				break;
			}
		}

		return array(
			'name'   => $name,
			'action' => $action,
		);
	}

	/**
	 * The registered command a call reaches and the positional args it gets,
	 * resolved exactly as run() resolves them.
	 *
	 * @param string $command Raw command string, any accepted spelling.
	 * @param array  $args    Positional args.
	 * @return array{name:string,args:array} name is '' when unresolved.
	 */
	public static function split( string $command, array $args = array() ): array {
		list( $name, $extra ) = self::resolve( self::normalize( $command ), self::commands() );
		return array(
			'name' => $name,
			'args' => array_merge( $extra, array_values( $args ) ),
		);
	}

	/**
	 * Normalize a command name: trim, collapse whitespace, and ensure the
	 * "xspeed " namespace prefix so callers can pass either form.
	 */
	private static function normalize( string $command ): string {
		$command = trim( preg_replace( '/\s+/', ' ', $command ) ?? '' );
		if ( '' === $command ) {
			return '';
		}
		if ( 0 !== strpos( $command, 'xspeed ' ) && 'xspeed' !== $command ) {
			$command = 'xspeed ' . $command;
		}
		return $command;
	}

	/**
	 * Resolve a normalized input string to the longest registered command
	 * name that prefixes it, returning [name, trailing-words-as-args].
	 * Trailing words become leading positional args (e.g. "xspeed db scan"
	 * → name "xspeed db", args ["scan"]).
	 *
	 * @param string $input    Normalized command string.
	 * @param array  $commands Command map.
	 * @return array{0:string,1:string[]} [name (''=unresolved), extra args]
	 */
	private static function resolve( string $input, array $commands ): array {
		// Exact match wins immediately.
		if ( isset( $commands[ $input ] ) ) {
			return array( $input, array() );
		}
		$parts = explode( ' ', $input );
		// Try progressively shorter prefixes; longest match first.
		for ( $i = count( $parts ); $i >= 1; $i-- ) {
			$candidate = implode( ' ', array_slice( $parts, 0, $i ) );
			if ( isset( $commands[ $candidate ] ) ) {
				return array( $candidate, array_slice( $parts, $i ) );
			}
		}
		return array( '', array() );
	}
}
