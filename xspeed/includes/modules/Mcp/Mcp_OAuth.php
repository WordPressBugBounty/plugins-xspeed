<?php
/**
 * MCP OAuth 2.1 authorization server -- the "paste a URL only" connect path.
 *
 * The pairing token (Mcp_Pairing) covers clients that accept a pasted Bearer
 * token; this class covers spec-compliant MCP clients (e.g. the claude.ai
 * remote-connector flow) that take only the server URL and run the OAuth 2.1
 * authorization-code + PKCE flow themselves. See the security contract and
 * the end-to-end flow notes below.
 *
 * Flow: unauthenticated MCP call -> 401 + WWW-Authenticate (Mcp_Server) ->
 * client fetches /.well-known/oauth-protected-resource/xspeed/mcp +
 * /.well-known/oauth-authorization-server/xspeed/mcp -> dynamic registration
 * (RFC 7591) -> /authorize (admin consent + PKCE) -> /token (code + verifier
 * -> access + refresh) -> MCP calls with `Authorization: Bearer <access>`
 * validated by validate_token(). Both canonical identifiers -- issuer and
 * resource -- are the MCP endpoint URL, which is what puts the documents
 * under that path rather than at the contested site root (#266). The root
 * URLs are still answered, with the legacy host-only issuer, on sites where
 * no other plugin has claimed them -- see legacy_issuer().
 *
 * Security contract:
 *   - PKCE S256 REQUIRED (OAuth 2.1 public clients); codes are single-use,
 *     60 s TTL, bound to client_id + redirect_uri + challenge.
 *   - /authorize gates on manage_options -- only an admin can grant access,
 *     matching the pairing token's admin-only mint (anon -> wp-login first).
 *   - Access/refresh tokens stored only as SHA-256 hashes; raw value exists
 *     solely in the /token response. Constant-time comparison.
 *   - Tokens carry the read/write scope model; a read-only grant refuses
 *     every write tool, exactly like a read-only pairing token.
 *   - Off until an admin approves consent; a fresh install exposes discovery
 *     metadata but issues nothing.
 *
 * State lives in the `xspeed_mcp_oauth` option (clients, codes, tokens,
 * refresh -- keyed by id or sha256 of the secret); expired codes/tokens are
 * pruned lazily on every read.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\Mcp;

defined( 'ABSPATH' ) || exit;

final class Mcp_OAuth {

	/** Option key holding all OAuth server state. */
	public const OPTION = 'xspeed_mcp_oauth';

	/** Authorization-code lifetime (seconds). Deliberately short. */
	private const CODE_TTL = 60;

	/** Access-token lifetime (seconds) -- 1 hour, refreshable. */
	private const ACCESS_TTL = 3600;

	/** Refresh-token lifetime (seconds) -- 30 days. */
	private const REFRESH_TTL = 2592000;

	/**
	 * Rotated refresh tokens remembered per grant family. A token presented
	 * after it was rotated is either a client retrying a refresh whose
	 * answer it never got, or a copy; without a record of it the two looked
	 * the same, as an unknown token. (#912)
	 */
	private const SPENT_PER_FAMILY = 8;

	/** How long after a rotation a lost answer may be retried, in seconds. */
	private const RETRY_WINDOW = 86400;

	/** Retries allowed for one rotated refresh token. */
	private const RETRY_MAX = 5;

	/** Seconds to wait for another request's OAuth write to finish. */
	private const LOCK_WAIT = 5;

	/**
	 * Scopes the discovery metadata lists. `mcp` is the umbrella scope MCP
	 * clients request (read+write). `configure` is left out: a client that
	 * requests every listed scope would otherwise ask for credential writes
	 * without meaning to.
	 */
	private const ADVERTISED_SCOPES = array( 'mcp', 'read', 'write' );

	/**
	 * Scopes an /authorize request may name. `configure` is an additional, opt-in
	 * scope that a client must request by name to write credential and secret fields.
	 * `mcp` and `write` never imply it, so credential writes stay off on an ordinary connection.
	 */
	private const ACCEPTED_SCOPES = array( 'mcp', 'read', 'write', 'configure' );

	/**
	 * Version of the consent policy the approval form was rendered under.
	 * Part of the form's nonce action, so a form rendered under an earlier
	 * policy, with different wording on the screen, cannot approve a grant.
	 * Bump it whenever what the screen discloses changes.
	 */
	private const CONSENT_POLICY_VERSION = 3;

	/**
	 * Resource bounds for dynamic client registration (RFC 7591).
	 *
	 * The register endpoint is public by design — that is what makes an MCP
	 * client able to connect without an admin minting credentials first. What
	 * was missing is a resource policy: every request appended a client to one
	 * persistent option with no count, size, expiry or rate bound, so repeated
	 * anonymous requests grew `xspeed_mcp_oauth` without limit. Every later
	 * registration and OAuth operation then loaded and reserialized a larger
	 * option, burning storage, memory and CPU until availability degraded.
	 *
	 * Codes, access tokens and refresh tokens were already pruned on expiry;
	 * `clients` was the one collection retained forever.
	 */
	private const MAX_CLIENTS = 100;

	/** Redirect URIs accepted per registration. */
	private const MAX_REDIRECT_URIS = 5;

	/** Longest accepted redirect URI, in bytes. */
	private const MAX_REDIRECT_URI_LEN = 2048;

	/** Longest accepted client_name, in bytes. */
	private const MAX_CLIENT_NAME_LEN = 200;

	/**
	 * How long an UNUSED client survives. A client that never completes a
	 * flow is almost always an abandoned or hostile registration, so it is
	 * collected after this window. A client with a live code, access token or
	 * refresh token is never collected on age — see prune_clients().
	 */
	private const UNUSED_CLIENT_TTL = 86400;

	/** Registrations allowed per IP inside RATE_WINDOW. */
	private const RATE_MAX = 10;

	/** Window for the registration rate limit, in seconds. Fixed, not sliding. */
	private const RATE_WINDOW = 3600;

	/**
	 * Fixed number of rate-limit counters.
	 *
	 * One transient per IP would let a distributed flood grow the options
	 * TABLE without bound — the same CWE-770 shape this class exists to fix,
	 * moved from the option value to the row count. Hashing the IP into a
	 * fixed bucket space caps that at a constant, whatever the traffic.
	 * (QA F2 on #254)
	 */
	private const RATE_BUCKETS = 64;

	/**
	 * True while a caller is between state() and its own save().
	 *
	 * state() persists a self-heal prune on read-only paths, but a caller that
	 * is about to save() anyway would then write twice — and the second write
	 * would be against a $state it had already mutated. Callers that mutate
	 * set this so the read-side write stands down. (QA F1 on #254)
	 */
	private static $writing = false;

	/** Nesting depth of locked(), so a write inside a write takes no second lock. */
	private static $lock_depth = 0;

	// -- URLs ------------------------------------------------------------

	/**
	 * The OAuth issuer identifier -- the MCP endpoint URL, identical to
	 * resource().
	 *
	 * RFC 8414 §2 allows an issuer to carry a path, and §3.1 then moves its
	 * metadata to /.well-known/oauth-authorization-server/xspeed/mcp, a URL
	 * only this plugin answers. A bare-host issuer put the document at the
	 * site root, which every other MCP-serving plugin on the same site also
	 * wants, and WordPress hands that URL to whichever rewrite rule happens
	 * to sit first in the table.
	 *
	 * Nothing stored carries the issuer -- access and refresh tokens are
	 * opaque random strings, client records hold redirect_uris/name/created
	 * -- so changing it invalidates no grant. A client that re-discovers
	 * simply registers again and asks the admin for consent once more.
	 * (#266)
	 */
	public static function issuer(): string {
		return self::resource();
	}

	/**
	 * The host-only issuer earlier builds used, still served at the bare
	 * /.well-known/oauth-* URLs when no other plugin has claimed them.
	 *
	 * RFC 8414 §3.3 makes a client reject a document whose `issuer` is not
	 * the value it inserted into the URL it fetched, and a client that
	 * fetched the ROOT document inserted nothing -- it derived that URL from
	 * `https://site`. Stamping the path issuer there would be the same RFC
	 * violation this change set out to remove, pointed the other way. So the
	 * two locations carry two identities, each self-consistent, and a client
	 * ends up on whichever one it asked for. (#266)
	 */
	public static function legacy_issuer(): string {
		return untrailingslashit( home_url( '/' ) );
	}

	/** The protected resource identifier -- the MCP endpoint URL. */
	public static function resource(): string {
		return Mcp_Pairing::site_endpoint();
	}

	/**
	 * The browser-facing authorize page. Served OUTSIDE the REST API (via a
	 * rewrite rule) so standard cookie auth works after the wp-login
	 * round-trip — a REST route would see the cookie without a nonce and
	 * treat the admin as logged-out, looping back to login.
	 */
	public static function authorize_url(): string {
		return Mcp_Pairing::absolute( home_url( '/xspeed/authorize' ) );
	}

	public static function token_url(): string {
		return Mcp_Pairing::absolute( rest_url( 'xspeed/v1/mcp/oauth/token' ) );
	}

	public static function register_url(): string {
		return Mcp_Pairing::absolute( rest_url( 'xspeed/v1/mcp/oauth/register' ) );
	}

	// -- Discovery documents (RFC 8414 / RFC 9728) -----------------------

	/**
	 * RFC 9728 protected-resource metadata -- tells the client which
	 * authorization server(s) protect the MCP endpoint (this site).
	 *
	 * @param string|null $issuer The authorization server to name. Defaults
	 *                            to the canonical path issuer; the root
	 *                            /.well-known/ location passes the legacy
	 *                            host-only one, so that the AS document a
	 *                            client goes on to fetch is the one served
	 *                            at the URL that issuer derives.
	 * @return array<string,mixed>
	 */
	public static function protected_resource_metadata( ?string $issuer = null ): array {
		return array(
			'resource'                => self::resource(),
			'authorization_servers'   => array( $issuer ?? self::issuer() ),
			'scopes_supported'        => self::ADVERTISED_SCOPES,
			'bearer_methods_supported' => array( 'header' ),
		);
	}

	/**
	 * RFC 8414 authorization-server metadata -- the endpoint map + the
	 * capabilities we actually implement (auth-code grant, PKCE S256,
	 * dynamic registration, refresh tokens).
	 *
	 * @param string|null $issuer Which identity this copy of the document
	 *                            speaks for; see protected_resource_metadata().
	 *                            Every endpoint URL below is identical either
	 *                            way, which is why a client that switches
	 *                            identities keeps its cached endpoints.
	 * @return array<string,mixed>
	 */
	public static function authorization_server_metadata( ?string $issuer = null ): array {
		return array(
			'issuer'                                => $issuer ?? self::issuer(),
			'authorization_endpoint'                => self::authorize_url(),
			'token_endpoint'                        => self::token_url(),
			'registration_endpoint'                 => self::register_url(),
			'scopes_supported'                      => self::ADVERTISED_SCOPES,
			'response_types_supported'              => array( 'code' ),
			'grant_types_supported'                 => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'      => array( 'S256' ),
			'token_endpoint_auth_methods_supported' => array( 'none' ),
		);
	}

	// -- Dynamic client registration (RFC 7591) --------------------------

	/**
	 * Register a public client. We accept the client's redirect_uris and
	 * mint a client_id (no secret -- public clients rely on PKCE). Minimal
	 * metadata is echoed back per RFC 7591.
	 *
	 * @param array<string,mixed> $body Parsed JSON registration request.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function register_client( array $body ) {
		// CHECK the rate limit before any work — an over-limit caller must not
		// be able to make us read, mutate or reserialize the option at all.
		// The COUNT happens later, only once the payload has proven valid, so
		// a legitimate but buggy client sending malformed bodies is not locked
		// out for an hour over registrations that never stored anything.
		// (QA F3 on #254)
		if ( ! self::rate_limit_ok( false ) ) {
			return new \WP_Error(
				'too_many_requests',
				__( 'Too many client registrations. Try again later.', 'xspeed' ),
				array( 'status' => 429 )
			);
		}

		$raw = isset( $body['redirect_uris'] ) && is_array( $body['redirect_uris'] )
			? array_map( 'strval', $body['redirect_uris'] )
			: array();

		// Cap the count before validating, so a huge array costs a count()
		// rather than a full validation pass.
		if ( count( $raw ) > self::MAX_REDIRECT_URIS ) {
			return new \WP_Error(
				'invalid_redirect_uri',
				sprintf(
					/* translators: %d: maximum number of redirect URIs. */
					__( 'At most %d redirect_uris are allowed.', 'xspeed' ),
					self::MAX_REDIRECT_URIS
				),
				array( 'status' => 400 )
			);
		}

		$redirect_uris = array_values( array_filter( $raw, array( self::class, 'is_valid_redirect_uri' ) ) );

		if ( empty( $redirect_uris ) ) {
			return new \WP_Error(
				'invalid_redirect_uri',
				__( 'At least one valid redirect_uri is required.', 'xspeed' ),
				array( 'status' => 400 )
			);
		}

		$name = isset( $body['client_name'] ) ? sanitize_text_field( (string) $body['client_name'] ) : 'MCP Client';
		if ( strlen( $name ) > self::MAX_CLIENT_NAME_LEN ) {
			// mb_strcut, NOT substr: the bound is in BYTES (that is what the
			// storage limit is about), but cutting at byte 200 lands inside a
			// multi-byte character for any CJK or emoji name — 200 is not a
			// multiple of 3 — and the result is invalid UTF-8. MySQL then
			// refuses the whole option write, so the registration was silently
			// dropped while the endpoint still answered 201 with a client_id
			// that had never been stored. mb_strcut keeps the byte budget and
			// never splits a character. (QA on #254)
			$name = function_exists( 'mb_strcut' )
				? mb_strcut( $name, 0, self::MAX_CLIENT_NAME_LEN, 'UTF-8' )
				: substr( $name, 0, self::MAX_CLIENT_NAME_LEN );
		}

		// The payload is valid, so this request counts against the window.
		// Deliberately AFTER validation (F3) but BEFORE the option read below,
		// so an over-limit caller still cannot make us touch the option.
		self::rate_limit_ok( true );

		$client_id = 'xsc_' . bin2hex( random_bytes( 16 ) );

		return self::locked(
			static function () use ( $client_id, $redirect_uris, $name ) {
				return self::store_client( $client_id, $redirect_uris, $name );
			}
		);
	}

	/**
	 * Store a validated registration. Runs under locked().
	 *
	 * @param string   $client_id     New client id.
	 * @param string[] $redirect_uris Validated redirect URIs.
	 * @param string   $name          Client name.
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function store_client( string $client_id, array $redirect_uris, string $name ) {
		// state() has already pruned unused/expired clients on load.
		$state = self::state_for_write();

		// Hard cap. Pruning above already dropped unused and expired
		// registrations, so hitting this means MAX_CLIENTS clients are
		// genuinely in use — refuse rather than evict a live one, which would
		// break a working integration to satisfy an anonymous caller.
		if ( count( $state['clients'] ) >= self::MAX_CLIENTS ) {
			return new \WP_Error(
				'too_many_clients',
				__( 'Client registration limit reached.', 'xspeed' ),
				array( 'status' => 429 )
			);
		}

		$state['clients'][ $client_id ] = array(
			'redirect_uris' => $redirect_uris,
			'name'          => $name,
			'created'       => time(),
		);

		// A freshly-minted client_id always changes the option, so a false here
		// is a genuine write failure and never the "value unchanged" case. Fail
		// loudly: handing back a 201 and a client_id that was never stored
		// leaves the caller holding a credential that can never authorize, and
		// the only symptom is a confusing "Unknown client_id" much later.
		if ( ! self::save( $state ) ) {
			return new \WP_Error(
				'registration_failed',
				__( 'The client registration could not be stored.', 'xspeed' ),
				array( 'status' => 500 )
			);
		}

		return array(
			'client_id'                => $client_id,
			'client_id_issued_at'      => time(),
			'redirect_uris'            => $redirect_uris,
			'client_name'              => $name,
			'token_endpoint_auth_method' => 'none',
			'grant_types'              => array( 'authorization_code', 'refresh_token' ),
			'response_types'           => array( 'code' ),
		);
	}

	// -- Authorization endpoint ------------------------------------------

	/**
	 * Validate an /authorize request's parameters WITHOUT issuing anything.
	 * Returns a sanitized param bag on success, or WP_Error on a protocol
	 * violation the client must fix. The caller (route handler) decides how
	 * to surface it (redirect vs error page) based on whether redirect_uri
	 * is trustworthy.
	 *
	 * @param array<string,string> $params Query params.
	 * @return array<string,string>|\WP_Error
	 */
	public static function validate_authorize_request( array $params ) {
		$client_id     = isset( $params['client_id'] ) ? (string) $params['client_id'] : '';
		$redirect_uri  = isset( $params['redirect_uri'] ) ? (string) $params['redirect_uri'] : '';
		$response_type = isset( $params['response_type'] ) ? (string) $params['response_type'] : '';
		$challenge     = isset( $params['code_challenge'] ) ? (string) $params['code_challenge'] : '';
		$method        = isset( $params['code_challenge_method'] ) ? (string) $params['code_challenge_method'] : '';
		$scope         = isset( $params['scope'] ) ? (string) $params['scope'] : 'mcp';
		$state         = isset( $params['state'] ) ? (string) $params['state'] : '';

		$client = self::client( $client_id );
		if ( null === $client ) {
			return new \WP_Error( 'invalid_client', __( 'Unknown client_id.', 'xspeed' ), array( 'status' => 400 ) );
		}
		if ( ! in_array( $redirect_uri, $client['redirect_uris'], true ) ) {
			// redirect_uri mismatch must NOT redirect (open-redirect guard).
			return new \WP_Error( 'invalid_redirect_uri', __( 'redirect_uri does not match a registered value.', 'xspeed' ), array( 'status' => 400 ) );
		}
		if ( 'code' !== $response_type ) {
			return new \WP_Error( 'unsupported_response_type', __( 'Only response_type=code is supported.', 'xspeed' ), array( 'status' => 400, 'redirectable' => true ) );
		}
		// OAuth 2.1: PKCE S256 is mandatory for public clients.
		if ( 'S256' !== $method || '' === $challenge ) {
			return new \WP_Error( 'invalid_request', __( 'PKCE with code_challenge_method=S256 is required.', 'xspeed' ), array( 'status' => 400, 'redirectable' => true ) );
		}

		return array(
			'client_id'     => $client_id,
			'client_name'   => $client['name'],
			'redirect_uri'  => $redirect_uri,
			'code_challenge' => $challenge,
			'scope'         => self::normalize_scope( $scope ),
			'state'         => $state,
		);
	}

	/**
	 * The nonce action for the consent form of one validated request.
	 *
	 * Binds the form to the consent policy version and to a digest of what
	 * the admin was shown: client, redirect_uri, PKCE challenge, normalized
	 * scope and state, plus whether destructive commands wait for approval,
	 * which the Write line states. The consent screen and the POST that
	 * answers it both call this with the output of validate_authorize_request(),
	 * so a form rendered for another request, under an earlier policy, or
	 * while approval was set the other way, does not verify.
	 *
	 * @param array<string,string> $req Output of validate_authorize_request().
	 */
	public static function consent_nonce_action( array $req ): string {
		$shown = array();
		foreach ( array( 'client_id', 'redirect_uri', 'code_challenge', 'scope', 'state' ) as $key ) {
			$shown[ $key ] = isset( $req[ $key ] ) ? (string) $req[ $key ] : '';
		}
		$shown['approval'] = Mcp_Approvals::required() ? '1' : '0';

		$canonical = '';
		foreach ( $shown as $key => $value ) {
			// Length-prefixed, so no value can borrow a separator from the next.
			$canonical .= $key . ':' . strlen( $value ) . ':' . $value . ';';
		}
		return 'xspeed_oauth_consent_v' . self::CONSENT_POLICY_VERSION . '_' . hash( 'sha256', $canonical );
	}

	/**
	 * Issue an authorization code after the admin approves consent. Binds
	 * the code to the client, redirect_uri, PKCE challenge, granted scope,
	 * and the approving user. Single-use, 60 s TTL.
	 *
	 * Call only after the consent form's nonce verified against
	 * consent_nonce_action() for this request: the code records that the
	 * Configure line was shown, and that is true only for a form rendered
	 * under the current policy for exactly this request.
	 *
	 * @param array<string,string> $req  Output of validate_authorize_request().
	 * @param int                  $user_id Approving admin user id.
	 * @return string|\WP_Error The authorization code, or a WP_Error when it
	 *                          could not be stored (lock busy, write refused).
	 */
	public static function issue_code( array $req, int $user_id ) {
		$code   = bin2hex( random_bytes( 32 ) );
		$stored = self::locked(
			static function () use ( $code, $req, $user_id ) {
				$state                   = self::state_for_write();
				$state['codes'][ $code ] = array(
					'client_id'       => $req['client_id'],
					'redirect_uri'    => $req['redirect_uri'],
					'challenge'       => $req['code_challenge'],
					'scope'           => $req['scope'],
					'configure_shown' => self::shows_configure( $req['scope'] ),
					'user_id'         => $user_id,
					'expires'         => time() + self::CODE_TTL,
				);
				// A new code always changes the option, so false here is a refused write.
				if ( ! self::save( $state ) ) {
					return self::oauth_error( 'temporarily_unavailable', 'The authorization code could not be saved. Try again.' );
				}
				return null;
			}
		);
		// A code that was never stored fails its exchange with "Unknown
		// authorization code", so the client must not be sent one.
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		return $code;
	}

	// -- Token endpoint --------------------------------------------------

	/**
	 * Exchange an authorization code (+ PKCE verifier) for tokens, or a
	 * refresh token for a fresh access token. Returns the RFC 6749 token
	 * response or a WP_Error whose data carries the OAuth error code.
	 *
	 * @param array<string,string> $body POST body params.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function exchange_token( array $body ) {
		$grant = isset( $body['grant_type'] ) ? (string) $body['grant_type'] : '';

		if ( 'authorization_code' === $grant ) {
			return self::locked(
				static function () use ( $body ) {
					return self::grant_authorization_code( $body );
				}
			);
		}
		if ( 'refresh_token' === $grant ) {
			return self::locked(
				static function () use ( $body ) {
					return self::grant_refresh_token( $body );
				}
			);
		}
		return self::oauth_error( 'unsupported_grant_type', 'Unsupported grant_type.' );
	}

	/**
	 * authorization_code grant: verify the code + PKCE, mint tokens.
	 *
	 * @param array<string,string> $body POST body.
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function grant_authorization_code( array $body ) {
		$code          = isset( $body['code'] ) ? (string) $body['code'] : '';
		$client_id     = isset( $body['client_id'] ) ? (string) $body['client_id'] : '';
		$redirect_uri  = isset( $body['redirect_uri'] ) ? (string) $body['redirect_uri'] : '';
		$verifier      = isset( $body['code_verifier'] ) ? (string) $body['code_verifier'] : '';

		$state = self::state_for_write();
		if ( '' === $code || ! isset( $state['codes'][ $code ] ) ) {
			return self::oauth_error( 'invalid_grant', 'Unknown or expired authorization code.' );
		}
		$entry = $state['codes'][ $code ];

		// Single-use: removed whether or not verification passes.
		unset( $state['codes'][ $code ] );

		$error = null;
		if ( $entry['expires'] < time() ) {
			$error = self::oauth_error( 'invalid_grant', 'Authorization code expired.' );
		} elseif ( ! hash_equals( (string) $entry['client_id'], $client_id ) ) {
			$error = self::oauth_error( 'invalid_grant', 'client_id mismatch.' );
		} elseif ( ! hash_equals( (string) $entry['redirect_uri'], $redirect_uri ) ) {
			$error = self::oauth_error( 'invalid_grant', 'redirect_uri mismatch.' );
		} elseif ( '' === $verifier || ! hash_equals( (string) $entry['challenge'], self::s256( $verifier ) ) ) {
			// PKCE S256: BASE64URL(SHA256(verifier)) must equal the stored challenge.
			$error = self::oauth_error( 'invalid_grant', 'PKCE verification failed.' );
		}
		if ( null !== $error ) {
			self::save( $state );
			return $error;
		}

		// Each consent starts a new family of tokens. (#912)
		$shown    = ! empty( $entry['configure_shown'] );
		$response = self::mint_tokens( $state, (string) $entry['client_id'], self::effective_scope( (string) $entry['scope'], $shown ), (int) $entry['user_id'], self::new_family(), $shown );
		self::save( $state );
		return $response;
	}

	/**
	 * refresh_token grant: rotate the refresh token and issue a new pair.
	 *
	 * The presented refresh token and its access token are withdrawn, and
	 * the refresh token is remembered as spent in its grant family. A spent
	 * token presented again is one of two things (#912):
	 *
	 *   - A retry. The client never received the pair that replaced it, so
	 *     that pair has never been used: its refresh token is still live and
	 *     no MCP call has been made with its access token. The unused pair is
	 *     withdrawn and a new one issued. Only for the same client_id, within
	 *     RETRY_WINDOW of the rotation, RETRY_MAX times.
	 *   - A copy. Anything else. Every token in the family is revoked, so
	 *     whoever holds the live pair has to connect again (RFC 9700 4.14.2).
	 *
	 * Runs under locked(): two refreshes of one token at the same moment
	 * would otherwise both find it live and both get a pair.
	 *
	 * @param array<string,string> $body POST body.
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function grant_refresh_token( array $body ) {
		$refresh   = isset( $body['refresh_token'] ) ? (string) $body['refresh_token'] : '';
		$client_id = isset( $body['client_id'] ) ? (string) $body['client_id'] : '';
		if ( '' === $refresh ) {
			return self::oauth_error( 'invalid_grant', 'Unknown refresh token.' );
		}

		$state = self::state_for_write();
		$rhash = self::hash( $refresh );

		if ( isset( $state['refresh'][ $rhash ] ) ) {
			$entry = $state['refresh'][ $rhash ];
			if ( '' !== $client_id && ! hash_equals( (string) $entry['client_id'], $client_id ) ) {
				return self::oauth_error( 'invalid_grant', 'client_id mismatch.' );
			}
			// A grant made before families existed starts one here.
			$family = isset( $entry['family'] ) && is_string( $entry['family'] ) && '' !== $entry['family'] ? $entry['family'] : self::new_family();

			unset( $state['refresh'][ $rhash ] );
			if ( isset( $entry['access_hash'] ) ) {
				unset( $state['tokens'][ $entry['access_hash'] ] );
			}
			$shown    = ! empty( $entry['configure_shown'] );
			$response = self::mint_tokens( $state, (string) $entry['client_id'], self::effective_scope( (string) $entry['scope'], $shown ), (int) $entry['user_id'], $family, $shown );

			$spent   = $state['spent'][ $family ] ?? array();
			$spent[] = array(
				'hash'      => $rhash,
				'client_id' => (string) $entry['client_id'],
				'at'        => time(),
				'next'      => self::hash( $response['refresh_token'] ),
				'retries'   => 0,
			);
			$state['spent'][ $family ] = array_slice( $spent, -self::SPENT_PER_FAMILY );
			self::save( $state );
			return $response;
		}

		$found = self::find_spent( $state, $rhash );
		if ( null === $found ) {
			return self::oauth_error( 'invalid_grant', 'Unknown refresh token.' );
		}
		list( $family, $index ) = $found;
		$record                 = $state['spent'][ $family ][ $index ];
		$next                   = (string) $record['next'];

		$is_retry = '' !== $client_id
			&& hash_equals( (string) $record['client_id'], $client_id )
			&& time() - (int) $record['at'] <= self::RETRY_WINDOW
			&& (int) $record['retries'] < self::RETRY_MAX
			&& isset( $state['refresh'][ $next ] )
			&& empty( $state['refresh'][ $next ]['used'] );

		if ( ! $is_retry ) {
			self::revoke_family( $state, $family );
			self::save( $state );
			return self::oauth_error( 'invalid_grant', 'That refresh token was already used.' );
		}

		// Withdraw the pair the client never received, and issue another.
		$replaced = $state['refresh'][ $next ];
		unset( $state['refresh'][ $next ] );
		if ( isset( $replaced['access_hash'] ) ) {
			unset( $state['tokens'][ $replaced['access_hash'] ] );
		}
		$shown    = ! empty( $replaced['configure_shown'] );
		$response = self::mint_tokens( $state, (string) $replaced['client_id'], self::effective_scope( (string) $replaced['scope'], $shown ), (int) $replaced['user_id'], $family, $shown );

		$state['spent'][ $family ][ $index ]['next']    = self::hash( $response['refresh_token'] );
		$state['spent'][ $family ][ $index ]['retries'] = (int) $record['retries'] + 1;
		self::save( $state );
		return $response;
	}

	/**
	 * Add an access + refresh token pair to $state, stored hashed, and return
	 * the RFC 6749 token response with the raw values. The caller saves
	 * $state, so a rotation and its new pair land in one write. (#912)
	 *
	 * @param array<string,mixed> $state State to add the pair to.
	 * @param string              $scope Already narrowed by effective_scope().
	 * @return array<string,mixed>
	 */
	private static function mint_tokens( array &$state, string $client_id, string $scope, int $user_id, string $family, bool $configure_shown ): array {
		$access  = bin2hex( random_bytes( 32 ) );
		$refresh = bin2hex( random_bytes( 32 ) );
		$ahash   = self::hash( $access );
		$rhash   = self::hash( $refresh );

		$state['tokens'][ $ahash ]  = array(
			'client_id'       => $client_id,
			'scope'           => $scope,
			'configure_shown' => $configure_shown,
			'user_id'         => $user_id,
			'expires'         => time() + self::ACCESS_TTL,
			'refresh'         => $rhash,
			'family'          => $family,
		);
		$state['refresh'][ $rhash ] = array(
			'access_hash'     => $ahash,
			'client_id'       => $client_id,
			'scope'           => $scope,
			'configure_shown' => $configure_shown,
			'user_id'         => $user_id,
			'expires'         => time() + self::REFRESH_TTL,
			'family'          => $family,
		);

		return array(
			'access_token'  => $access,
			'token_type'    => 'Bearer',
			'expires_in'    => self::ACCESS_TTL,
			'refresh_token' => $refresh,
			'scope'         => $scope,
		);
	}

	/** A new grant family id. */
	private static function new_family(): string {
		return bin2hex( random_bytes( 8 ) );
	}

	/**
	 * Where a spent refresh token is recorded.
	 *
	 * @param array<string,mixed> $state State.
	 * @param string              $rhash Refresh-token hash.
	 * @return array{0:string,1:int}|null Family and index, or null.
	 */
	private static function find_spent( array $state, string $rhash ): ?array {
		foreach ( $state['spent'] as $family => $records ) {
			foreach ( $records as $index => $record ) {
				if ( isset( $record['hash'] ) && hash_equals( (string) $record['hash'], $rhash ) ) {
					return array( (string) $family, (int) $index );
				}
			}
		}
		return null;
	}

	/**
	 * Revoke every access and refresh token in a grant family. Its spent
	 * records stay, so a later replay is still recognised.
	 *
	 * @param array<string,mixed> $state  State to change.
	 * @param string              $family Grant family.
	 */
	private static function revoke_family( array &$state, string $family ): void {
		foreach ( array( 'tokens', 'refresh' ) as $bucket ) {
			foreach ( $state[ $bucket ] as $key => $entry ) {
				if ( isset( $entry['family'] ) && $family === $entry['family'] ) {
					unset( $state[ $bucket ][ $key ] );
				}
			}
		}
	}

	/**
	 * Run $fn with the OAuth state locked, so a read-modify-write cannot be
	 * overwritten by another request's write made from an older read. The
	 * refresh grant needs this most: a rotation lost to a concurrent write
	 * brings the rotated refresh token back. (#912)
	 *
	 * Uses MySQL GET_LOCK, named per site table prefix. Where the database
	 * has no GET_LOCK (SQLite) the write runs unlocked, as it did before.
	 *
	 * @param callable $fn Work to do. Its return value is returned.
	 * @return mixed|\WP_Error The return of $fn, or a WP_Error when the lock is busy.
	 */
	private static function locked( callable $fn ) {
		if ( self::$lock_depth > 0 ) {
			return $fn();
		}
		global $wpdb;
		$name = null;
		if ( is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) && method_exists( $wpdb, 'prepare' ) ) {
			$name = substr( ( isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '' ) . self::OPTION, 0, 64 );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock has no WordPress API, and must not be cached.
			$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::LOCK_WAIT ) );
			if ( null === $got ) {
				$name = null;
			} elseif ( '1' !== (string) $got ) {
				return new \WP_Error(
					'temporarily_unavailable',
					'The authorization server is busy. Try again.',
					array(
						'status'            => 503,
						'error'             => 'temporarily_unavailable',
						'error_description' => 'The authorization server is busy. Try again.',
					)
				);
			}
		}

		++self::$lock_depth;
		try {
			return $fn();
		} finally {
			--self::$lock_depth;
			if ( null !== $name ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- releases the lock taken above.
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			}
		}
	}

	// -- Access-token validation (called by Mcp_Server) ------------------

	/**
	 * Validate a bearer access token presented to the MCP endpoint.
	 * Returns the token's grant record (scope, user_id, client_id) when
	 * valid + unexpired, or null. Constant-time via hashed lookup.
	 *
	 * @param string $token Raw access token from the Authorization header.
	 * @return array{client_id:string,scope:string,user_id:int}|null
	 */
	public static function validate_token( string $token ): ?array {
		if ( '' === $token ) {
			return null;
		}
		$state = self::state();
		$hash  = self::hash( $token );
		if ( ! isset( $state['tokens'][ $hash ] ) ) {
			return null;
		}
		$entry = $state['tokens'][ $hash ];
		if ( (int) $entry['expires'] < time() ) {
			return null;
		}

		// The first call with a pair marks it used. A rotated refresh token
		// presented again is then a copy, not a retry. (#912)
		$rhash = isset( $entry['refresh'] ) ? (string) $entry['refresh'] : '';
		if ( '' !== $rhash && isset( $state['refresh'][ $rhash ] ) && empty( $state['refresh'][ $rhash ]['used'] ) ) {
			$marked = self::locked(
				static function () use ( $rhash ) {
					$fresh = self::state_for_write();
					if ( isset( $fresh['refresh'][ $rhash ] ) && empty( $fresh['refresh'][ $rhash ]['used'] ) ) {
						$fresh['refresh'][ $rhash ]['used'] = true;
						return self::save( $fresh );
					}
					return true;
				}
			);
			// Left unmarked, the pair still counts as never used, and a copied
			// refresh token would later pass as a retry instead of revoking
			// the family. Refuse the call; the client can simply try again.
			if ( true !== $marked ) {
				return null;
			}
		}

		return array(
			'client_id' => (string) $entry['client_id'],
			'scope'     => self::effective_scope( (string) $entry['scope'], ! empty( $entry['configure_shown'] ) ),
			'user_id'   => (int) $entry['user_id'],
		);
	}

	/**
	 * The scope a stored grant actually carries.
	 *
	 * A stored grant may hold `configure` that the admin never saw on the approval screen.
	 * Those entries are not rewritten or revoked. Their scope is narrowed here, on every read.
	 * `configure` is dropped when the approval screen did not show the Configure line, or when
	 * the grant is read-only (neither `mcp` nor `write`), since there is nothing for it to widen.
	 * A grant left with nothing is `read`. A scope named twice is listed once.
	 */
	public static function effective_scope( string $scope, bool $configure_shown ): string {
		$parts = array_unique( preg_split( '/\s+/', trim( $scope ), -1, PREG_SPLIT_NO_EMPTY ) ?: array() );
		if ( ! $configure_shown || self::scope_is_read_only( $scope ) ) {
			$parts = array_diff( $parts, array( 'configure' ) );
		}
		return empty( $parts ) ? 'read' : implode( ' ', $parts );
	}

	/**
	 * Whether a granted scope string is read-only. `mcp` is the umbrella
	 * scope that grants read+write (matching a default pairing token), so
	 * only a grant that carries NEITHER `write` NOR `mcp` -- i.e. `read`
	 * alone -- is read-only.
	 */
	public static function scope_is_read_only( string $scope ): bool {
		$parts = preg_split( '/\s+/', trim( $scope ) ) ?: array();
		return ! in_array( 'write', $parts, true ) && ! in_array( 'mcp', $parts, true );
	}

	/**
	 * Whether a granted scope string may write credential/secret fields. Unlike
	 * read/write, `configure` is never implied by the `mcp` umbrella — the
	 * client must ask for it by name — so an ordinary read-write connection
	 * cannot rewrite API tokens or passwords. (#116)
	 */
	public static function scope_allows_configure( string $scope ): bool {
		$parts = preg_split( '/\s+/', trim( $scope ) ) ?: array();
		return in_array( 'configure', $parts, true );
	}

	/**
	 * What a grant scope allows, one line per permission, for the approval screen.
	 *
	 * The admin approves exactly these lines, so each one names everything its scope
	 * unlocks in Mcp_Tools::invoke(). Write reaches `write` and `destructive`
	 * commands through run_command, so its line says how destructive ones are held back,
	 * which depends on Mcp_Approvals::required() at consent time. The grant does not keep
	 * that setting, so consent_nonce_action() binds the form to it. Configure unlocks secret fields,
	 * fields marked `'configure' => true` (the object cache connection) and commands
	 * marked `configure` (licence keys). A read-only grant gets no Configure line,
	 * since it cannot write anything. Bump CONSENT_POLICY_VERSION when a line changes.
	 *
	 * @return string[]
	 */
	public static function scope_labels( string $scope ): array {
		if ( self::scope_is_read_only( $scope ) ) {
			return array( __( 'Read: see cache status, settings and reports.', 'xspeed' ) );
		}
		$labels = array(
			Mcp_Approvals::required()
				? __( 'Read and change: purge caches, change settings and run xSpeed commands. On this site, destructive commands, such as a database cleanup or switching plugins on or off, currently wait for a person to approve them.', 'xspeed' )
				: __( 'Read and change: purge caches, change settings and run xSpeed commands, including destructive ones such as a database cleanup or switching plugins on or off. This site currently asks no one to approve them.', 'xspeed' ),
		);
		if ( self::shows_configure( $scope ) ) {
			$labels[] = __( 'Configure: also change API keys and passwords, the object cache connection (server, login, database, key prefix, encryption and certificate checks), and activate licence keys.', 'xspeed' );
		}
		return $labels;
	}

	/**
	 * Whether the approval screen shows the Configure line for a scope: the
	 * scope names `configure` and is not read-only. issue_code() records the
	 * same answer, so the screen and the stored grant cannot disagree.
	 */
	private static function shows_configure( string $scope ): bool {
		return self::scope_allows_configure( $scope ) && ! self::scope_is_read_only( $scope );
	}

	/** Revoke every OAuth token + client (used by disconnect). */
	public static function revoke_all(): void {
		delete_option( self::OPTION );
	}

	// -- State + helpers -------------------------------------------------

	/**
	 * Load state with defaults, pruning expired codes/tokens/refresh
	 * entries on the way out so the option can't grow unbounded.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function state(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$state = array(
			'clients' => isset( $stored['clients'] ) && is_array( $stored['clients'] ) ? $stored['clients'] : array(),
			'codes'   => isset( $stored['codes'] ) && is_array( $stored['codes'] ) ? $stored['codes'] : array(),
			'tokens'  => isset( $stored['tokens'] ) && is_array( $stored['tokens'] ) ? $stored['tokens'] : array(),
			'refresh' => isset( $stored['refresh'] ) && is_array( $stored['refresh'] ) ? $stored['refresh'] : array(),
			'spent'   => isset( $stored['spent'] ) && is_array( $stored['spent'] ) ? $stored['spent'] : array(),
		);

		$now = time();
		foreach ( $state['codes'] as $k => $v ) {
			if ( ! isset( $v['expires'] ) || $v['expires'] < $now ) {
				unset( $state['codes'][ $k ] );
			}
		}
		foreach ( $state['tokens'] as $k => $v ) {
			if ( ! isset( $v['expires'] ) || $v['expires'] < $now ) {
				unset( $state['tokens'][ $k ] );
			}
		}
		foreach ( $state['refresh'] as $k => $v ) {
			if ( isset( $v['expires'] ) && $v['expires'] < $now ) {
				unset( $state['refresh'][ $k ] );
			}
		}
		// A spent record outlives the token it names by the refresh lifetime
		// at most, which is as long as that token could have been presented.
		foreach ( $state['spent'] as $family => $records ) {
			$records = is_array( $records ) ? $records : array();
			foreach ( $records as $i => $record ) {
				if ( ! is_array( $record ) || ! isset( $record['at'] ) || (int) $record['at'] + self::REFRESH_TTL < $now ) {
					unset( $records[ $i ] );
				}
			}
			if ( array() === $records ) {
				unset( $state['spent'][ $family ] );
			} else {
				$state['spent'][ $family ] = array_values( $records );
			}
		}

		// Clients were the one collection this method never pruned, which is
		// what let an anonymous caller grow the option without bound. Prune
		// them here too, AFTER the grant buckets above, so "in use" is
		// decided against live grants only.
		$before           = count( $state['clients'] );
		$state['clients'] = self::prune_clients( $state );

		// Persist when pruning ACTUALLY removed something. Pruning in memory
		// alone left a bloated option on disk until the next write happened to
		// land — so a site whose flood had stopped kept carrying the weight
		// indefinitely, which is not the self-heal this was described as.
		// (QA F1 on #254)
		//
		// Guarded on a real reduction, so the common case — nothing to prune —
		// stays a pure read and adds no write to an OAuth request. $writing
		// stops a caller that is about to save() anyway from writing twice.
		if ( ! self::$writing && count( $state['clients'] ) < $before ) {
			// Under the lock, from a fresh read, so this cannot write back a
			// refresh token another request has just rotated. (#912)
			self::locked(
				static function () {
					self::save( self::state_for_write() );
					return null;
				}
			);
		}

		return $state;
	}

	/**
	 * Load state for a caller that intends to mutate and save() it.
	 *
	 * Identical to state(), except it suppresses the read-side self-heal
	 * write — the caller's own save() persists the same prune moments later,
	 * so doing it here would write twice per request. (QA F1 on #254)
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function state_for_write(): array {
		self::$writing = true;
		try {
			return self::state();
		} finally {
			self::$writing = false;
		}
	}

	/** Persist state (autoload off -- this is a hot-write, request-scoped option). */
	private static function save( array $state ): bool {
		// Report the outcome rather than discarding it. update_option() returns
		// false when the DB refuses the write — e.g. a value MySQL rejects as
		// invalid — and swallowing that let register_client() answer 201 with a
		// client_id it had never stored. A caller that mints a credential must
		// be able to tell a real write from a silent no-op. (QA on #254)
		//
		// Note update_option() also returns false when the value is UNCHANGED,
		// so this is "did not write", not "failed" — only callers that just
		// added something to $state may treat false as an error.
		return (bool) update_option( self::OPTION, $state, false );
	}

	/**
	 * Look up a registered client.
	 *
	 * @param string $client_id Client id.
	 * @return array{redirect_uris:string[],name:string,created:int}|null
	 */
	private static function client( string $client_id ): ?array {
		if ( '' === $client_id ) {
			return null;
		}
		$clients = self::state()['clients'];
		if ( ! isset( $clients[ $client_id ] ) || ! is_array( $clients[ $client_id ] ) ) {
			return null;
		}
		$c = $clients[ $client_id ];
		return array(
			'redirect_uris' => isset( $c['redirect_uris'] ) && is_array( $c['redirect_uris'] ) ? array_map( 'strval', $c['redirect_uris'] ) : array(),
			'name'          => isset( $c['name'] ) ? (string) $c['name'] : 'MCP Client',
			'created'       => isset( $c['created'] ) ? (int) $c['created'] : 0,
		);
	}

	/** SHA-256 hash used to store tokens at rest. */
	private static function hash( string $value ): string {
		return hash( 'sha256', $value );
	}

	/** BASE64URL(SHA256(verifier)) -- the PKCE S256 transformation. */
	private static function s256( string $verifier ): string {
		return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
	}

	/**
	 * Constrain a requested scope to what we accept: `mcp`, `read`, `write`
	 * and `configure`; anything else is dropped. No scope at all means `mcp`,
	 * the read & write umbrella, without `configure`. A client that named
	 * only unsupported scopes (`mcp:read`, `openid`) gets `read`, the least
	 * we grant, never more than it may have meant. `configure` is kept only
	 * beside `mcp` or `write`: on its own or with `read` it has nothing to
	 * widen, so `configure` and `read configure` both become `read`. Only
	 * `read` without `mcp` or `write` is read-only. A scope named twice is
	 * kept once.
	 */
	private static function normalize_scope( string $requested ): string {
		$asked = preg_split( '/\s+/', trim( $requested ), -1, PREG_SPLIT_NO_EMPTY ) ?: array();
		if ( empty( $asked ) ) {
			return 'mcp';
		}
		$parts = array_values( array_unique( array_intersect( $asked, self::ACCEPTED_SCOPES ) ) );
		if ( ! in_array( 'mcp', $parts, true ) && ! in_array( 'write', $parts, true ) ) {
			$parts = array_values( array_diff( $parts, array( 'configure' ) ) );
		}
		return empty( $parts ) ? 'read' : implode( ' ', $parts );
	}

	/** Whether a redirect_uri is structurally acceptable (http(s) or a custom scheme). */
	private static function is_valid_redirect_uri( string $uri ): bool {
		// Stored and later matched exactly as sent, so it is checked exactly
		// as sent: a padded URI is refused, not trimmed for the check only.
		if ( '' === $uri || trim( $uri ) !== $uri ) {
			return false;
		}
		// Bound the length: without this a single registration could carry
		// multi-megabyte URIs straight into the stored option.
		if ( strlen( $uri ) > self::MAX_REDIRECT_URI_LEN ) {
			return false;
		}
		// Allow standard web redirect URIs and native-client custom schemes.
		return (bool) preg_match( '#^[a-zA-Z][a-zA-Z0-9+.\-]*://#', $uri );
	}

	/**
	 * Drop registered clients that are neither in use nor recent.
	 *
	 * "In use" means the client still owns a live authorization code, access
	 * token or refresh token — state() has already pruned the expired ones, so
	 * whatever remains is genuinely live. Those are kept whatever their age; a
	 * connected client must never be collected out from under a working
	 * integration.
	 *
	 * Everything else is a registration that never completed a flow. Those are
	 * kept for UNUSED_CLIENT_TTL so a slow but legitimate authorization can
	 * finish, then collected.
	 *
	 * @param array<string,array<string,mixed>> $state Loaded state.
	 * @return array<string,mixed> The surviving clients.
	 */
	private static function prune_clients( array $state ): array {
		$clients = isset( $state['clients'] ) && is_array( $state['clients'] ) ? $state['clients'] : array();
		if ( empty( $clients ) ) {
			return array();
		}

		// Which client ids still hold live grants?
		$in_use = array();
		foreach ( array( 'codes', 'tokens', 'refresh' ) as $bucket ) {
			if ( empty( $state[ $bucket ] ) || ! is_array( $state[ $bucket ] ) ) {
				continue;
			}
			foreach ( $state[ $bucket ] as $entry ) {
				if ( is_array( $entry ) && ! empty( $entry['client_id'] ) ) {
					$in_use[ (string) $entry['client_id'] ] = true;
				}
			}
		}

		$cutoff = time() - self::UNUSED_CLIENT_TTL;
		foreach ( $clients as $id => $client ) {
			if ( isset( $in_use[ (string) $id ] ) ) {
				continue;
			}
			$created = ( is_array( $client ) && isset( $client['created'] ) ) ? (int) $client['created'] : 0;
			if ( $created < $cutoff ) {
				unset( $clients[ $id ] );
			}
		}

		return $clients;
	}

	/**
	 * Per-IP sliding-window rate limit for dynamic client registration.
	 *
	 * Deliberately mirrors Mcp_Rate_Limiter's approach (transient counter
	 * keyed on a hashed IP) rather than adding a dependency: that class gates
	 * failed *authentication*, while this gates *creation* of state, and the
	 * two must be tunable apart.
	 *
	 * Fails OPEN when the IP is unavailable — a proxy that hides REMOTE_ADDR
	 * must not lock every client out of registering.
	 */
	private static function rate_limit_ok( bool $count = true ): bool {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( '' === $ip ) {
			return true;
		}

		/**
		 * Filter the dynamic-client-registration rate limit.
		 *
		 * @param int $max Registrations allowed per IP inside the window.
		 */
		$max = (int) apply_filters( 'xspeed_mcp_register_rate_limit', self::RATE_MAX );
		if ( $max <= 0 ) {
			return true;
		}

		// Bucket the IP into a FIXED key space instead of one transient per
		// IP. Per-IP keys meant a distributed flood grew the options TABLE
		// without bound — the same CWE-770 shape as the bug this class fixes,
		// just moved from the option value to the row count. RATE_BUCKETS
		// caps it at a constant: 64 counters, whatever the traffic.
		// (QA F2 on #254)
		//
		// Collisions make the limit stricter for the colliding IPs, never
		// looser, so the bound still holds. With 64 buckets a handful of
		// unrelated clients may share a counter; that is the deliberate trade
		// for a storage ceiling, and RATE_MAX is generous enough to absorb it.
		$bucket = hexdec( substr( md5( $ip ), 0, 4 ) ) % self::RATE_BUCKETS;
		$key    = 'xspeed_mcp_reg_' . $bucket;

		$entry = get_transient( $key );
		$now   = time();

		// Window START is stored with the counter, so the window is genuinely
		// FIXED rather than extending on every hit. set_transient()'s TTL was
		// previously reset on each accepted request, which quietly turned
		// "10 per hour" into "10, then locked until an hour after your LAST
		// attempt". (QA F4 on #254)
		if ( ! is_array( $entry ) || ! isset( $entry['start'], $entry['count'] ) || ( $now - (int) $entry['start'] ) >= self::RATE_WINDOW ) {
			$entry = array(
				'start' => $now,
				'count' => 0,
			);
		}

		if ( (int) $entry['count'] >= $max ) {
			return false;
		}

		// CHECK-only mode writes nothing. The caller re-invokes with $count
		// true once the payload has proven valid, so a malformed request
		// costs the caller nothing — it never consumed a slot and never
		// touched the database. (QA F3 on #254)
		if ( ! $count ) {
			return true;
		}

		++$entry['count'];

		// TTL covers only the REMAINDER of the current window, so the entry
		// expires when the window does instead of being pushed forward.
		$remaining = self::RATE_WINDOW - ( $now - (int) $entry['start'] );
		set_transient( $key, $entry, max( 1, $remaining ) );

		return true;
	}

	/**
	 * Build a WP_Error whose data carries an OAuth 2.0 `error` code so the
	 * token route can render the RFC 6749 error body.
	 *
	 * @param string $code    OAuth error code (invalid_grant, ...).
	 * @param string $message Human-readable description.
	 * @return \WP_Error
	 */
	private static function oauth_error( string $code, string $message ): \WP_Error {
		return new \WP_Error(
			$code,
			$message,
			array(
				'status'            => 400,
				'error'             => $code,
				'error_description' => $message,
			)
		);
	}
}
