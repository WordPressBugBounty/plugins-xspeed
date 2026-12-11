<?php
/**
 * Object Cache module — status, settings, wp-config snippet, flush.
 *
 * Tier: Free per FEATURES.md "Object Cache" §1-11 (LiteSpeed parity).
 *
 * We don't ship our own object-cache.php drop-in in this Free release
 * (see Object_Cache class docblock for rationale). The settings here
 * are surfaced via the wp-config snippet; advanced consumers (Pro,
 * external drop-ins like Redis Object Cache) can read them too.
 *
 * @package XSpeed
 */

declare(strict_types=1);

namespace XSpeed\Modules\ObjectCache;

defined( 'ABSPATH' ) || exit;

use XSpeed\Module;
use XSpeed\Object_Cache;
use XSpeed\Object_Cache_Probe;
use XSpeed\Object_Cache_Extensions;
use XSpeed\Object_Cache_Takeover;
use XSpeed\Redis_Config_Import;
use XSpeed\Settings_Manager;

final class ObjectCacheModule extends Module {

	public const SLUG    = 'object-cache';
	public const TIER    = self::TIER_FREE;
	public const VERSION = '1.2.0';
	public const MANAGED_SETTINGS = false;

	/*
	 * The hook and query names boot() listens on, copied from the classes
	 * that own them. Reading Object_Cache_Takeover::WARM_HOOK there loaded
	 * that class, and the extension and probe classes, on every request
	 * only to name a hook: about 3 ms of a front-end page (#1136).
	 * ObjectCacheBootTest keeps each copy equal to its owner's.
	 */
	public const EXTENSION_EXPIRY_HOOK = 'xspeed_oc_extension_expiry';
	public const SWITCH_WARM_HOOK      = 'xspeed_oc_switch_warm';
	public const PROBE_QUERY           = 'xspeed_oc_probe';
	public const RECLAIM_HOOK          = 'xspeed_oc_reclaim';
	public const DRAIN_HOOK            = 'xspeed_oc_generation_drain';

	/**
	 * Enable and switch results that changed nothing, as REST error code and
	 * status. A permission refusal is a 403; every other one is a conflict
	 * with the setup that only the admin (or host) can resolve.
	 *
	 * @var array<string,array{0:string,1:int}>
	 */
	private const ENABLE_REFUSALS = array(
		'unsupported_config' => array( 'xspeed_object_cache_config_unsupported', 409 ),
		'must_use'           => array( 'xspeed_object_cache_must_use', 409 ),
		'feature_on'         => array( 'xspeed_object_cache_feature_on', 409 ),
		'platform'           => array( 'xspeed_object_cache_platform', 409 ),
		'owner_active'       => array( 'xspeed_object_cache_owner_active', 409 ),
		'mu_plugin'          => array( 'xspeed_object_cache_mu_plugin', 409 ),
		'needs_takeover'     => array( 'xspeed_object_cache_needs_takeover', 409 ),
		'nothing_to_switch'  => array( 'xspeed_object_cache_nothing_to_switch', 409 ),
		'not_allowed'        => array( 'xspeed_object_cache_not_allowed', 403 ),
	);

	public function ui_metadata(): array {
		return array(
			'label'        => __( 'Object Cache', 'xspeed' ),
			'icon'         => 'Server',
			'description'  => __( 'Stores database query results in Redis or Memcached so pages build faster.', 'xspeed' ),
			'group'        => 'cache',
			'custom_panel' => 'ObjectCachePanel',
		);
	}

	/**
	 * @inheritDoc
	 *
	 * Nothing exempt. Object caching sits beside a page cache and competes for
	 * nothing, and the drop-in is only re-synced when ours is already installed
	 * (see boot()), so the flag installs nothing on its own — all true, and all
	 * a weak reason to leave a switch on that nobody asked for.
	 */
	public function conflict_safe_exempt(): array {
		return array();
	}

	public function settings_schema(): array {
		return array(
			'backend' => array(
				'type'          => 'enum',
				// Connection fields decide which backend WordPress trusts, so an
				// MCP write must hold `configure` to change them — not only the
				// secret password. A write-only token could otherwise repoint the
				// cache at an attacker's server. (#920)
				'configure'     => true,
				'default'       => 'redis',
				'options'       => array( 'redis', 'memcached' ),
				'option_labels' => array(
					'redis'     => 'Redis',
					'memcached' => 'Memcached',
				),
				'label'         => __( 'Cache server', 'xspeed' ),
				'description'   => __( 'The cache server your host provides. Ask your host if you are not sure.', 'xspeed' ),
			),
			'redis_host' => array(
				'type'           => 'string',
				'configure'      => true, // Repoints the backend. (#920)
				'default'        => '127.0.0.1',
				// WP_REDIS_PATH is Redis Object Cache's name for a unix socket,
				// and it only means one when WP_REDIS_SCHEME says `unix` -- the
				// same pair that plugin reads. It ranks above WP_REDIS_HOST
				// because that plugin ignores the host once the scheme is unix,
				// and hosts that write the pair often leave a stale host
				// beside it. (#566)
				'constants'      => array( 'XSPEED_OC_HOST', 'WP_REDIS_PATH', 'WP_REDIS_HOST' ),
				'constants_when' => array(
					'WP_REDIS_PATH' => array(
						'constant'         => 'WP_REDIS_SCHEME',
						'is'               => 'unix',
						'case_insensitive' => true,
					),
				),
				'label'          => __( 'Redis host', 'xspeed' ),
				'description'    => __( 'Address of the Redis server, or the path to its socket file if your host gave you one (for example /run/redis/redis.sock). Use 127.0.0.1 when Redis runs on the same server as your site.', 'xspeed' ),
				'dependsOn'      => array( 'field' => 'backend', 'value' => 'redis' ),
			),
			'redis_port' => array(
				'type'        => 'int',
				'configure'   => true, // Repoints the backend. (#920)
				'default'     => 6379,
				'min'         => 1,
				'max'         => 65535,
				'constants'   => array( 'XSPEED_OC_PORT', 'WP_REDIS_PORT' ),
				'label'       => __( 'Redis port', 'xspeed' ),
				'description' => __( 'The default Redis port is 6379. Not used when the host is a socket path.', 'xspeed' ),
				'advanced'    => true,
				'dependsOn'   => array( 'field' => 'backend', 'value' => 'redis' ),
			),
			'redis_user' => array(
				'type'                => 'string',
				'configure'           => true, // Identity on the backend. (#920)
				'default'             => '',
				// WP_REDIS_PASSWORD trails the dedicated names because in its
				// array form -- how xCloud and Cloudways hand out ACL
				// credentials -- it carries the username too. It is pair-only:
				// as a plain string it is a password, never a username.
				// WP_REDIS_USERNAME is Redis Object Cache's name for the same
				// thing, and that plugin lets it win over the array form. (#566)
				'constants'           => array( 'XSPEED_OC_USER', 'WP_REDIS_USERNAME', 'WP_REDIS_USER', 'WP_REDIS_PASSWORD' ),
				'constants_pair_only' => array( 'WP_REDIS_PASSWORD' ),
				'constant_pair'       => 'user',
				'label'               => __( 'Redis username', 'xspeed' ),
				'description'         => __( 'Only needed if your host gave you a Redis username along with the password. Leave blank otherwise.', 'xspeed' ),
				'dependsOn'           => array( 'field' => 'backend', 'value' => 'redis' ),
			),
			'redis_password' => array(
				'type'          => 'secret',
				'default'       => '',
				'constants'     => array( 'XSPEED_OC_PASSWORD', 'WP_REDIS_PASSWORD' ),
				'constant_pair' => 'password',
				'label'         => __( 'Redis password', 'xspeed' ),
				'description'   => __( 'Leave blank if your Redis server has no password.', 'xspeed' ),
				'dependsOn'     => array( 'field' => 'backend', 'value' => 'redis' ),
			),
			'redis_database' => array(
				'type'        => 'int',
				// On a shared Redis, the database number alone can point the site
				// at another site's keys. (#920)
				'configure'   => true,
				'default'     => 0,
				'min'         => 0,
				'max'         => 15,
				'constants'   => array( 'XSPEED_OC_DATABASE', 'WP_REDIS_DATABASE' ),
				'label'       => __( 'Redis database', 'xspeed' ),
				'description' => __( 'Database number, 0 to 15. If several sites share one Redis server, give each site its own number.', 'xspeed' ),
				'advanced'    => true,
				'dependsOn'   => array( 'field' => 'backend', 'value' => 'redis' ),
			),
			// TLS (#685). WP_REDIS_SCHEME and WP_REDIS_SSL_CONTEXT are Redis
			// Object Cache's names; each `constant_reader` turns the define
			// into this field's value, and the drop-in calls the same reader.
			'redis_scheme' => array(
				'type'            => 'enum',
				'configure'       => true, // Decides whether the password crosses the network in the clear. (#920)
				'default'         => 'tcp',
				'options'         => array( 'tcp', 'tls' ),
				'option_labels'   => array(
					'tcp' => 'No encryption',
					'tls' => 'TLS',
				),
				'constants'       => array( 'XSPEED_OC_SCHEME', 'WP_REDIS_SCHEME' ),
				'constant_reader' => array( '\\XSpeed\\Redis_Topology', 'read_scheme' ),
				'label'           => __( 'Encryption', 'xspeed' ),
				'description'     => __( 'Choose TLS when your Redis provider requires encrypted connections (most managed Redis services do, often on a port other than 6379). A host written as tls://… or rediss://… also turns TLS on.', 'xspeed' ),
				'dependsOn'       => array( 'field' => 'backend', 'value' => 'redis' ),
			),
			'redis_tls_verify' => array(
				'type'            => 'bool',
				'configure'       => true, // Turning it off accepts any server that answers. (#920)
				'default'         => true,
				'constants'       => array( 'XSPEED_OC_TLS_VERIFY', 'WP_REDIS_SSL_CONTEXT' ),
				'constant_reader' => array( '\\XSpeed\\Redis_Topology', 'read_tls_verify' ),
				'label'           => __( 'Verify the server certificate', 'xspeed' ),
				'description'     => __( 'Check that the certificate is valid and names the Redis host. Turn off only for a server with a self-signed certificate on a network you trust.', 'xspeed' ),
				'advanced'        => true,
				'dependsOn'       => array(
					'all' => array(
						array( 'field' => 'backend', 'value' => 'redis' ),
						array( 'field' => 'redis_scheme', 'value' => 'tls' ),
					),
				),
			),
			'redis_tls_ca' => array(
				'type'            => 'string',
				'configure'       => true,
				'default'         => '',
				'constants'       => array( 'XSPEED_OC_TLS_CA', 'WP_REDIS_SSL_CONTEXT' ),
				'constant_reader' => array( '\\XSpeed\\Redis_Topology', 'read_tls_ca' ),
				'label'           => __( 'CA certificate file', 'xspeed' ),
				'description'     => __( 'Path on this server to the CA certificate your Redis provider gave you. Leave blank to use the server\'s own list of trusted authorities.', 'xspeed' ),
				'advanced'        => true,
				'dependsOn'       => array(
					'all' => array(
						array( 'field' => 'backend', 'value' => 'redis' ),
						array( 'field' => 'redis_scheme', 'value' => 'tls' ),
					),
				),
			),
			'redis_tls_cert' => array(
				'type'            => 'string',
				'configure'       => true,
				'default'         => '',
				'constants'       => array( 'XSPEED_OC_TLS_CERT', 'WP_REDIS_SSL_CONTEXT' ),
				'constant_reader' => array( '\\XSpeed\\Redis_Topology', 'read_tls_cert' ),
				'label'           => __( 'Client certificate file', 'xspeed' ),
				'description'     => __( 'Only when your Redis server asks clients for a certificate: the path to this site\'s certificate (PEM).', 'xspeed' ),
				'advanced'        => true,
				'dependsOn'       => array(
					'all' => array(
						array( 'field' => 'backend', 'value' => 'redis' ),
						array( 'field' => 'redis_scheme', 'value' => 'tls' ),
					),
				),
			),
			'redis_tls_key' => array(
				'type'            => 'string',
				'configure'       => true,
				'default'         => '',
				'constants'       => array( 'XSPEED_OC_TLS_KEY', 'WP_REDIS_SSL_CONTEXT' ),
				'constant_reader' => array( '\\XSpeed\\Redis_Topology', 'read_tls_key' ),
				'label'           => __( 'Client key file', 'xspeed' ),
				'description'     => __( 'Path to the private key for the client certificate. Leave blank when the certificate file holds the key.', 'xspeed' ),
				'advanced'        => true,
				'dependsOn'       => array(
					'all' => array(
						array( 'field' => 'backend', 'value' => 'redis' ),
						array( 'field' => 'redis_scheme', 'value' => 'tls' ),
					),
				),
			),
			// Replication, Sentinel and Cluster (#938). Defining
			// WP_REDIS_CLUSTER, WP_REDIS_SENTINEL or WP_REDIS_SERVERS is how a
			// Redis Object Cache site names its setup.
			'redis_topology' => array(
				'type'            => 'enum',
				'configure'       => true, // Repoints the backend. (#920)
				'default'         => 'standalone',
				'options'         => array( 'standalone', 'replication', 'sentinel', 'cluster' ),
				'option_labels'   => array(
					'standalone'  => 'One server',
					'replication' => 'Primary with replicas',
					'sentinel'    => 'Sentinel',
					'cluster'     => 'Cluster',
				),
				'constants'       => array( 'XSPEED_OC_TOPOLOGY', 'WP_REDIS_CLUSTER', 'WP_REDIS_SENTINEL', 'WP_REDIS_SERVERS' ),
				'constant_reader' => array( '\\XSpeed\\Redis_Topology', 'read_topology' ),
				'label'           => __( 'Redis setup', 'xspeed' ),
				'description'     => __( 'One server for most sites. Primary with replicas reads from a replica and writes to the primary. Sentinel asks the sentinels which server is the primary. Cluster keeps all of this site\'s keys on one cluster node.', 'xspeed' ),
				'advanced'        => true,
				'dependsOn'       => array( 'field' => 'backend', 'value' => 'redis' ),
			),
			'redis_servers' => array(
				'type'            => 'string',
				'configure'       => true, // Repoints the backend. (#920)
				'default'         => '',
				'constants'       => array( 'XSPEED_OC_SERVERS', 'WP_REDIS_CLUSTER', 'WP_REDIS_SERVERS' ),
				'constant_reader' => array( '\\XSpeed\\Redis_Topology', 'read_servers' ),
				'label'           => __( 'Servers', 'xspeed' ),
				'description'     => __( 'host:port, separated by commas. Primary with replicas: the replicas (the Redis host above is the primary). Sentinel: the sentinels (port 26379 when none is given). Cluster: two or three cluster nodes to ask.', 'xspeed' ),
				'dependsOn'       => array(
					'all' => array(
						array( 'field' => 'backend', 'value' => 'redis' ),
						array(
							'any' => array(
								array( 'field' => 'redis_topology', 'value' => 'replication' ),
								array( 'field' => 'redis_topology', 'value' => 'sentinel' ),
								array( 'field' => 'redis_topology', 'value' => 'cluster' ),
							),
						),
					),
				),
			),
			'redis_sentinel_service' => array(
				'type'            => 'string',
				'configure'       => true, // Repoints the backend. (#920)
				'default'         => 'mymaster',
				'constants'       => array( 'XSPEED_OC_SENTINEL', 'WP_REDIS_SENTINEL' ),
				'constant_reader' => array( '\\XSpeed\\Redis_Topology', 'read_service' ),
				'label'           => __( 'Sentinel service name', 'xspeed' ),
				'description'     => __( 'The name the sentinels monitor the primary under. mymaster unless your host named it.', 'xspeed' ),
				'dependsOn'       => array(
					'all' => array(
						array( 'field' => 'backend', 'value' => 'redis' ),
						array( 'field' => 'redis_topology', 'value' => 'sentinel' ),
					),
				),
			),
			'redis_client' => array(
				'type'            => 'enum',
				'default'         => 'auto',
				'options'         => array( 'auto', 'phpredis', 'relay', 'builtin' ),
				'option_labels'   => array(
					'auto'     => 'Automatic',
					'phpredis' => 'phpredis extension',
					'relay'    => 'Relay extension',
					'builtin'  => 'xSpeed built-in client',
				),
				'constants'       => array( 'XSPEED_OC_CLIENT', 'WP_REDIS_CLIENT' ),
				'constant_reader' => array( '\\XSpeed\\Redis_Topology', 'read_client' ),
				'label'           => __( 'Redis client', 'xspeed' ),
				'description'     => __( 'Automatic uses the phpredis extension when PHP has it and xSpeed\'s built-in client otherwise. Relay is used only when chosen here and its extension is loaded.', 'xspeed' ),
				'advanced'        => true,
				'dependsOn'       => array( 'field' => 'backend', 'value' => 'redis' ),
			),
			'memcached_host' => array(
				'type'        => 'string',
				'configure'   => true, // Repoints the backend. (#920)
				'default'     => '127.0.0.1',
				// Memcached names its OWN constants. Sharing XSPEED_OC_HOST/PORT
				// with Redis meant enabling Redis rewrote the Memcached host and
				// port with Redis's, and locked them -- switching backend later
				// then failed with no way to fix it on screen. (#398)
				'constants'   => array( 'XSPEED_OC_MC_HOST', 'XSPEED_OC_HOST' ),
				// XSPEED_OC_HOST/PORT are the pre-split names, kept so an install
				// configured before the split keeps its host on upgrade. Gated on
				// the backend actually being Memcached, or a Redis site would read
				// the Redis port here. Fades out on the next save. (#398)
				'constants_when' => array(
					'XSPEED_OC_HOST' => array( 'constant' => 'XSPEED_OC_BACKEND', 'is' => 'memcached' ),
				),

				// Memcached has no constant convention the way Redis has
				// WP_REDIS_*; $memcached_servers IS the convention (W3TC, the
				// Memcached Object Cache drop-in), and hosts write it. The
				// drop-in already honoured it while the panel did not. (#398)
				'global_source' => array(
					'var'    => 'memcached_servers',
					'reader' => array( '\\XSpeed\\Object_Cache', 'first_memcached_server' ),
					'slot'   => 0,
				),
				'label'       => __( 'Memcached host', 'xspeed' ),
				'description' => __( 'Address of the Memcached server. Use 127.0.0.1 when it runs on the same server as your site.', 'xspeed' ),
				'dependsOn'   => array( 'field' => 'backend', 'value' => 'memcached' ),
			),
			'memcached_port' => array(
				'type'          => 'int',
				'configure'     => true, // Repoints the backend. (#920)
				'default'       => 11211,
				'min'           => 1,
				'max'           => 65535,
				'constants'     => array( 'XSPEED_OC_MC_PORT', 'XSPEED_OC_PORT' ),
				// XSPEED_OC_HOST/PORT are the pre-split names, kept so an install
				// configured before the split keeps its host on upgrade. Gated on
				// the backend actually being Memcached, or a Redis site would read
				// the Redis port here. Fades out on the next save. (#398)
				'constants_when' => array(
					'XSPEED_OC_PORT' => array( 'constant' => 'XSPEED_OC_BACKEND', 'is' => 'memcached' ),
				),

				'global_source' => array(
					'var'    => 'memcached_servers',
					'reader' => array( '\\XSpeed\\Object_Cache', 'first_memcached_server' ),
					'slot'   => 1,
				),
				'label'       => __( 'Memcached port', 'xspeed' ),
				'description' => __( 'The default Memcached port is 11211.', 'xspeed' ),
				'advanced'    => true,
				'dependsOn'   => array( 'field' => 'backend', 'value' => 'memcached' ),
			),
			'key_prefix' => array(
				'type'        => 'string',
				// Kept exactly as typed or defined: every read, write and flush
				// must build keys from the same bytes the drop-in uses. (#1029)
				'raw'         => true,
				// The namespace/salt; on a shared server, changing it alone can
				// read or collide with another site's keys. (#920)
				'configure'   => true,
				'default'     => '',
				// ONE field for both backends on purpose: the drop-in has one
				// salt and applies it identically either way (full_key()), so
				// splitting it would be two controls over one value.
				//
				// Both names are honoured whichever backend is selected.
				// WP_REDIS_PREFIX reads oddly on a Memcached site, but a site
				// that has defined it has said what namespace it wants, and
				// ignoring that to keep the label tidy would be the panel
				// disagreeing with the drop-in -- the exact bug this closes.
				// The field's own description carries the explanation. (#398)
				//
				// WP_CACHE_KEY_SALT is deliberately NOT declared here (#430):
				// it is WordPress's own cache-uniqueness salt, present and
				// random on nearly every install, not a namespace declaration.
				// Listing it pinned this field on that random value and locked
				// editing -- while the override path already refused to treat
				// it as a foreign authority, so "Manage here" could never
				// unlock the field. With no salt of our own the field stays
				// blank and editable; the drop-in still honours a defined
				// WP_CACHE_KEY_SALT as its last-resort salt at runtime.
				'constants'   => array( 'XSPEED_OC_SALT', 'WP_REDIS_PREFIX' ),
				'label'       => __( 'Cache key prefix', 'xspeed' ),
				'description' => __( 'Leave blank and xSpeed picks a unique prefix for this site. Some managed Redis hosts, such as xCloud, give you a key to paste here, or nothing gets saved.', 'xspeed' ),
				// Not advanced: on ACL hosts it is required, and the write-denied
				// notice (Object_Cache::write_denied_message) sends users here.
			),
			'connection_timeout' => array(
				'type'        => 'int',
				'default'     => 1,
				'min'         => 0,
				'max'         => 60,
				'constants'   => array( 'XSPEED_OC_TIMEOUT', 'WP_REDIS_TIMEOUT' ),
				'label'       => __( 'Connection timeout (seconds)', 'xspeed' ),
				'unit'        => 'seconds',
				'description' => __( 'How long to wait for the cache server. Keep it at 1 or 2 seconds so a broken cache server never holds up a page.', 'xspeed' ),
				'advanced'    => true,
			),
			'read_timeout' => array(
				'type'        => 'int',
				'default'     => 1,
				'min'         => 1,
				'max'         => 60,
				'constants'   => array( 'XSPEED_OC_READ_TIMEOUT', 'WP_REDIS_READ_TIMEOUT' ),
				'label'       => __( 'Read timeout (seconds)', 'xspeed' ),
				'unit'        => 'seconds',
				'description' => __( 'How long to wait for Redis to answer a command once connected. A Redis server that accepts connections but has stopped answering holds each page up for this long, once; later pages skip it until it answers again.', 'xspeed' ),
				'advanced'    => true,
				'dependsOn'   => array( 'field' => 'backend', 'value' => 'redis' ),
			),
			'maxttl' => array(
				'type'        => 'int',
				'default'     => \XSpeed\Object_Cache::DEFAULT_MAXTTL,
				'min'         => 0,
				'max'         => 31536000,
				'constants'   => array( 'XSPEED_OC_MAXTTL', 'WP_REDIS_MAXTTL' ),
				'label'       => __( 'Longest key lifetime (seconds)', 'xspeed' ),
				'unit'        => 'seconds',
				'description' => __( 'A value saved without an expiry, or with a longer one, expires after this long, so values nothing reads again leave the cache server on their own. 1209600 is 14 days. 0, the default, keeps them until the server evicts them.', 'xspeed' ),
				'advanced'    => true,
			),
			'serializer' => array(
				'type'            => 'enum',
				'default'         => 'php',
				'options'         => array( 'php', 'igbinary' ),
				'option_labels'   => array(
					'php'      => 'PHP serialize',
					'igbinary' => 'igbinary',
				),
				'constants'       => array( 'XSPEED_OC_SERIALIZER', 'WP_REDIS_IGBINARY' ),
				'constant_reader' => array( '\\XSpeed\\Redis_Topology', 'read_serializer' ),
				'label'           => __( 'Serializer', 'xspeed' ),
				'description'     => __( 'igbinary stores arrays and objects in a smaller binary format. It needs the igbinary PHP extension; without it values are stored with PHP serialize. Switching needs no flush: values in either format keep being read.', 'xspeed' ),
				'advanced'        => true,
			),
			'persistent' => array(
				'type'        => 'bool',
				'default'     => true,
				'constants'   => array( 'XSPEED_OC_PERSISTENT', 'WP_REDIS_PERSISTENT' ),
				'label'       => __( 'Persistent connections', 'xspeed' ),
				'description' => __( 'Keep the connection open between page loads. Turn off only if your cache server reports too many idle connections.', 'xspeed' ),
				'advanced'    => true,
			),
		);
	}

	/**
	 * 1.1.0: encrypt the plaintext redis_password on upgrade. It became a
	 * `secret`-typed field (encrypted at rest). Idempotent. (#115)
	 *
	 * 1.2.0: add read_timeout to a row saved before the field existed. The
	 * row gets 1 second, the value the drop-in already uses on such a site:
	 * its wp-config block has no XSPEED_OC_READ_TIMEOUT until the next save
	 * or enable writes one, so any other number here would show a setting
	 * that is not the one in effect. A value already in the row is kept.
	 * (#934)
	 *
	 * 1.3.0: add the TLS and topology fields at their defaults. (#938)
	 *
	 * 1.4.0: add maxttl and serializer at their defaults. (#935)
	 */
	public function migrations(): array {
		return array(
			'1.1.0' => static function ( array $opts ): array {
				if ( isset( $opts['redis_password'] ) && is_string( $opts['redis_password'] ) && '' !== $opts['redis_password'] ) {
					$opts['redis_password'] = \XSpeed\Settings_Manager::encrypt_for_storage( $opts['redis_password'] );
				}
				return $opts;
			},
			'1.2.0' => static function ( array $opts ): array {
				return $opts + array( 'read_timeout' => 1 );
			},
			// TLS and topology fields (#685, #938) at the values the drop-in
			// already runs with on such a row: one server, no TLS.
			'1.3.0' => static function ( array $opts ): array {
				return $opts + array(
					'redis_scheme'           => 'tcp',
					'redis_tls_verify'       => true,
					'redis_tls_ca'           => '',
					'redis_tls_cert'         => '',
					'redis_tls_key'          => '',
					'redis_topology'         => 'standalone',
					'redis_servers'          => '',
					'redis_sentinel_service' => 'mymaster',
					'redis_client'           => 'auto',
				);
			},
			// Memory settings (#935) at their defaults, which the drop-in
			// runs with on a row that has none.
			'1.4.0' => static function ( array $opts ): array {
				return $opts + array(
					'maxttl'     => \XSpeed\Object_Cache::DEFAULT_MAXTTL,
					'serializer' => 'php',
				);
			},
		);
	}

	/** Counts fast retries before switching to daily recovery attempts. */
	private const SYNC_ATTEMPTS_OPTION = 'xspeed_oc_sync_attempts';

	/**
	 * Verdict of the write probe run after the last save. Read by the status
	 * card so a backend that silently refuses writes cannot keep reporting a
	 * healthy cache. (#398)
	 */
	private const WRITE_PROBE_OPTION = 'xspeed_oc_write_probe';

	/**
	 * The recorded write failure, if it is still true right now.
	 *
	 * The probe is written on save, so anything that fixes the backend WITHOUT
	 * a save -- `objcache revert` rescuing a bad key prefix is the case that
	 * matters -- left the warning standing over a cache that had recovered. Any
	 * reader would then cry wolf until the next save. Re-checking before
	 * reporting keeps one stored probe honest for both readers, and clears it
	 * so the recheck happens once rather than on every status call. (#398)
	 *
	 * @return array{ok:bool,message:string,at:int}|null Null when writes are fine.
	 */
	private static function live_write_failure(): ?array {
		$probe = get_option( self::WRITE_PROBE_OPTION, array() );
		if ( ! is_array( $probe ) || ! array_key_exists( 'ok', $probe ) || ! empty( $probe['ok'] ) ) {
			return null;
		}
		if ( ! Object_Cache::is_our_dropin_present() ) {
			delete_option( self::WRITE_PROBE_OPTION );
			return null;
		}

		/*
		 * Throttle the recheck. This reader sits on rest_detect(), which the
		 * panel polls, and on every `objcache status` -- and the recheck is a
		 * real TCP connect plus a SET/GET/DEL round trip. On a backend that is
		 * DOWN rather than merely refusing writes the probe never clears, so
		 * without this every poll blocks for the full timeout and the object
		 * cache screen feels hung at exactly the moment someone is trying to
		 * fix it. A stale-by-a-minute warning is the cheaper error. (#398)
		 */
		$checked = (int) ( $probe['rechecked_at'] ?? 0 );
		if ( $checked > 0 && ( time() - $checked ) < MINUTE_IN_SECONDS ) {
			return array(
				'ok'      => false,
				'message' => (string) ( $probe['message'] ?? '' ),
				'at'      => (int) ( $probe['at'] ?? 0 ),
			);
		}

		/*
		 * Recheck against the STORED row, not the resolved settings. Within the
		 * request that saved the value, our block has been rewritten but PHP
		 * has already defined those constants and cannot redefine them -- so
		 * the resolved read still returns the PRE-save value. Rechecking that
		 * tests a configuration the site is no longer being asked to use, and a
		 * healthy answer would clear a probe that is genuinely true, putting
		 * the silent-dead-cache bug straight back. The row is what the next
		 * request's block is built from, so it is what the probe describes.
		 * (#398)
		 */
		$opts                       = \XSpeed\Settings_Manager::stored_with_defaults( self::SLUG );
		$opts['connection_timeout'] = min( 2, max( 1, (int) ( $opts['connection_timeout'] ?? 1 ) ) );
		$now                        = Object_Cache::test_connection( $opts );
		if ( ! empty( $now['ok'] ) ) {
			delete_option( self::WRITE_PROBE_OPTION );
			return null;
		}

		$still = array(
			'ok'           => false,
			'message'      => (string) ( $now['message'] ?? ( $probe['message'] ?? '' ) ),
			'at'           => (int) ( $probe['at'] ?? 0 ),
			'rechecked_at' => time(),
		);
		update_option( self::WRITE_PROBE_OPTION, $still, false );

		unset( $still['rechecked_at'] );
		return $still;
	}

	/** Fast attempts for one plugin version and template. */
	private const MAX_SYNC_ATTEMPTS = 5;
	private const SYNC_RETRY_INTERVAL = 86400;

	public function boot(): void {
		// A saved override is promoted into our wp-config block, then the field
		// re-locks reading OUR constant. This is what makes "edit once, lock
		// again" honest: the drop-in loads before WordPress and cannot read an
		// option row, so a value that stayed in the database would be a setting
		// the panel showed and the runtime ignored. (#398)
		/*
		 * Mirror every save into our own store, so the drop-in -- which loads
		 * before WordPress and cannot read an option row -- sees what the panel
		 * just wrote. Only OUR block is rewritten: a define the host owns is
		 * left alone by wp_config_block()'s pinned_elsewhere() check, and when
		 * wp-config.php is read-only the write lands in the sidecar instead.
		 *
		 * Without this a save updated the option row while the block kept the
		 * previous value, and the constant outranks the row -- so the panel
		 * reported success and the site went on using the old setting. (#398)
		 */
		/*
		 * Answer the backend gate from the sidecar when no constant defines it.
		 * The legacy Memcached fallback (XSPEED_OC_HOST/PORT) is gated on the
		 * backend being Memcached, and on a read-only-wp-config host that fact
		 * lives in the sidecar -- so without this the panel reported the
		 * default host while the drop-in used the real one. (#398)
		 */
		/*
		 * Answer settings reads from the sidecar. On a host where wp-config.php
		 * is read-only the sidecar IS the configuration, so a panel that read
		 * only the option row would show the stored values while the drop-in
		 * ran on the sidecar's -- the panel/runtime split this change exists to
		 * close. Constants still win; this sits between them and the row. (#398)
		 */
		/*
		 * After a save rewrote our block in this request, answer with what the
		 * block now holds. The constants PHP loaded still carry the values
		 * from before the write, so the save answered with the old port and
		 * an Enable in the same request connected to it. (#1027) Ahead of the
		 * sidecar: when the block was written, the sidecar was removed or
		 * given the same values.
		 */
		// A deleted subsite's row goes with it; its lines in wp-config.php
		// must still read as xSpeed's on the next Disable. (#1130)
		add_action( 'wp_uninitialize_site', array( Object_Cache::class, 'remember_deleted_site_lines' ), 5 );

		Settings_Manager::add_external_source(
			self::SLUG,
			static function ( $value, string $slug, string $key ) {
				if ( null !== $value || self::SLUG !== $slug ) {
					return $value;
				}
				$written = Object_Cache::written_settings();
				return array_key_exists( $key, $written ) ? $written[ $key ] : null;
			},
			5
		);

		Settings_Manager::add_external_source(
			self::SLUG,
			static function ( $value, string $slug, string $key ) {
				if ( null !== $value || self::SLUG !== $slug ) {
					return $value;
				}
				$sidecar = Object_Cache::read_sidecar();
				return array_key_exists( $key, $sidecar ) ? $sidecar[ $key ] : null;
			},
			10
		);

		/*
		 * Seed the Redis fields from WP_REDIS_CONFIG, below every constant and
		 * the sidecar, and only for a field the site has never saved. A site
		 * moving from a plugin that keeps its connection in that array sees
		 * the real server, user, password and database here instead of
		 * 127.0.0.1:6379, and Test connection and Enable use them. The first
		 * save writes them into the row, after which the row is the source.
		 * A config xSpeed cannot run (Cluster, Sentinel, TLS) seeds nothing;
		 * Object_Cache::config_refusal() explains why instead. (#936)
		 */
		Settings_Manager::add_external_source(
			self::SLUG,
			static function ( $value, string $slug, string $key ) {
				if ( null !== $value || self::SLUG !== $slug ) {
					return $value;
				}
				return self::imported_value( $key );
			},
			20
		);

		add_filter(
			'xspeed_constant_gate_value',
			static function ( $value, string $constant ) {
				if ( null !== $value || 'XSPEED_OC_BACKEND' !== $constant ) {
					return $value;
				}
				$sidecar = Object_Cache::read_sidecar();
				return $sidecar['backend'] ?? null;
			},
			10,
			2
		);

		add_action(
			'xspeed_settings_saved',
			static function ( string $slug, array $clean ): void {
				if ( self::SLUG !== $slug ) {
					return;
				}
				// Only when we already own a block or a sidecar. Creating one
				// on a site that never enabled the object cache would write to
				// wp-config.php for a feature that is switched off.
				/*
				 * Mirror whenever the drop-in is installed -- that, not the
				 * presence of a store, is what makes a DB-only value a setting
				 * the panel shows and the runtime ignores. Keying on the store
				 * instead could strand a site whose block write once failed:
				 * with no block and no sidecar the guard would return early
				 * forever and saves would stop being mirrored. (#398)
				 */
				/*
				 * Also whenever our own block is there with the cache off.
				 * Its defines outrank the option row, so a block an older
				 * version left behind pinned the old port: the save answered
				 * with it, and Enable connected to it although Test connection
				 * had passed on the new one. Only our block is rewritten (or,
				 * when wp-config.php is read-only, the sidecar that outranks
				 * it), so nothing new appears in wp-config.php. (#1027)
				 */
				if ( ! Object_Cache::is_our_dropin_present() && ! Object_Cache::wp_config_has_our_block() ) {
					return;
				}
				/*
				 * Moving a live cache to another server or database: this
				 * site's keys there are from an earlier session (moving back
				 * to a server used before is enough), and keys have no TTL,
				 * so the next request would read old options as current.
				 * Enable clears them for the same reason. Before the block is
				 * rewritten, so no request reads them first. (#692)
				 */
				if ( self::$moving_server ) {
					self::$moving_server = false;
					if ( Object_Cache::is_our_dropin_present() ) {
						Object_Cache::purge_namespace( $clean );
					}
				}
				Object_Cache::write_wp_config( $clean );

				/*
				 * Prove the backend still ACCEPTS WRITES with the settings just
				 * saved. On a namespaced/ACL Redis a key prefix outside the
				 * granted namespace is refused with NOPERM, and the drop-in
				 * swallows that -- so the panel reported success, the status
				 * card kept saying "On", and the site paid for a cache that
				 * stored nothing. Only an explicit Test connection revealed it.
				 *
				 * Recorded rather than thrown: the save itself DID land, and
				 * failing it would leave the panel and the row disagreeing. The
				 * status card reads this and says so. (#398)
				 */
				if ( Object_Cache::is_our_dropin_present() ) {
					/*
					 * Clamp the probe's timeout. It runs inside an admin POST,
					 * and connection_timeout is the user's own setting -- a
					 * save that points at a black-holed IP would otherwise
					 * block the request for as long as they typed. The probe is
					 * a check, not the connection the site runs on, so a short
					 * ceiling costs nothing.
					 */
					$probe_opts                       = $clean;
					$probe_opts['connection_timeout'] = min( 2, max( 1, (int) ( $clean['connection_timeout'] ?? 1 ) ) );
					$probe                            = Object_Cache::test_connection( $probe_opts );
					update_option(
						self::WRITE_PROBE_OPTION,
						array(
							'ok'      => ! empty( $probe['ok'] ),
							'message' => (string) ( $probe['message'] ?? '' ),
							'at'      => time(),
						),
						false
					);
				}
			},
			10,
			2
		);

		/*
		 * Ownership of a field changed hands, so our block no longer reflects
		 * what should be in it. On a revert this is the step that actually
		 * frees the field: Settings_Manager::revert() has dropped our stored
		 * value, and rewriting the block from the settings as they NOW resolve
		 * is what removes our define and lets the host's constant win again.
		 *
		 * Without this listener the hook fired into nothing, the define stayed,
		 * and "Use the host value" was a no-op in the panel while the CLI --
		 * which did the same work inline -- worked. (#398)
		 */
		add_action(
			'xspeed_setting_override_changed',
			static function ( string $slug, string $key, bool $on ): void {
				unset( $key );
				if ( self::SLUG !== $slug || ! Object_Cache::is_our_dropin_present() ) {
					return;
				}
				/*
				 * Only on a REVERT, and only when nothing else is mid-flight.
				 *
				 * update() also lifts an override as its last act, having just
				 * promoted the typed value into our block -- a rewrite here
				 * would resolve the host's constant again and erase the define
				 * that save had only just written, silently undoing the edit.
				 * A revert is the one case where erasing our define IS the
				 * point. (#398)
				 */
				if ( $on || \XSpeed\Settings_Manager::is_promoting( self::SLUG ) ) {
					return;
				}
				Object_Cache::write_wp_config( \XSpeed\Settings_Manager::get( self::SLUG ) );
			},
			10,
			3
		);

		add_action(
			'xspeed_settings_promote_to_config',
			static function ( string $slug, array $values ): void {
				if ( self::SLUG !== $slug ) {
					return;
				}
				// The block is CREATED here if absent, unlike the passive
				// rewrites elsewhere. This write is the thing the admin just
				// asked for and was warned about; refusing it because the
				// object cache is not enabled yet would make the save a silent
				// no-op -- the failure mode this whole contract exists to
				// prevent. (#398)
				// Forced: these fields are exactly the ones a foreign define
				// still pins, which is why they were overridden in the first
				// place. Without the force list pinned_elsewhere() would drop
				// them and the save would write nothing.
				Object_Cache::write_wp_config(
					array_merge( \XSpeed\Settings_Manager::get( self::SLUG ), $values ),
					array_keys( $values )
				);
			},
			10,
			2
		);


		add_action( 'admin_notices', array( __CLASS__, 'replaced_dropin_notice' ) );
		add_action( 'network_admin_notices', array( __CLASS__, 'replaced_dropin_notice' ) );

		add_action( 'admin_init', array( __CLASS__, 'sync_dropin' ) );
		add_action( 'wp_loaded', static function (): void {
			if ( wp_doing_cron() ) {
				self::sync_dropin();
				Object_Cache_Extensions::sync();
			}
		} );

		// The drop-in's extension list (#980). Written whenever plugins change,
		// so a deactivated add-on's file stops loading on the next request.
		add_action( 'admin_init', static function (): void {
			Object_Cache_Extensions::sync();
		} );
		add_action( 'activated_plugin', static function (): void {
			Object_Cache_Extensions::sync();
		} );
		add_action( 'deactivated_plugin', static function ( $plugin ): void {
			// The plugin's filter still runs in this request, so leave its files out by name.
			Object_Cache_Extensions::sync( is_string( $plugin ) ? $plugin : '' );
		} );
		add_action( 'upgrader_process_complete', static function (): void {
			// When the upgrader replaced xSpeed or an add-on, the list the
			// copy in memory would write names the files of the version that
			// just left. The next request's admin_init (or cron's wp_loaded)
			// writes it from the version now on disk. (#1082)
			if ( \XSpeed\Upgrade_Guard::replacing_own_code() ) {
				return;
			}
			Object_Cache_Extensions::sync();
		} );
		// An entry's end time passed. The drop-in already skips it; this
		// takes it off the list, which moves the generation.
		add_action( self::EXTENSION_EXPIRY_HOOK, static function (): void {
			Object_Cache_Extensions::sync();
		} );
		add_action( 'admin_init', array( __CLASS__, 'cleanup_namespace' ), 20 );
		add_action( 'admin_init', array( __CLASS__, 'complete_sidecar' ), 20 );

		// A Redis flush only moves the generation counter; these delete the
		// values it retired, and repeat the bump after a drop-in upgrade
		// once requests still running the old file have finished. (#801)
		// After a switch: the background warm-up, and the loopback request
		// that counts one page's Redis commands for the summary. (#936)
		add_action( self::SWITCH_WARM_HOOK, array( Object_Cache_Takeover::class, 'run_warmup' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check only; listen() verifies the signed token.
		if ( isset( $_GET[ self::PROBE_QUERY ] ) ) {
			add_action( 'init', array( Object_Cache_Probe::class, 'listen' ), 0 );
		}
		add_action( self::RECLAIM_HOOK, array( Object_Cache::class, 'run_reclaim_event' ) );
		add_action( self::DRAIN_HOOK, array( Object_Cache::class, 'run_generation_drain' ) );
		add_action( 'admin_init', array( Object_Cache::class, 'run_generation_drain' ), 20 );

		// What the cache is doing: sampled counters, flush log, Site
		// Health, dashboard widget and Query Monitor panel. (#937, #981)
		Insights::boot();
		// Hooked by class name so their files load only when WordPress
		// runs the hook: Site Health and the dashboard are admin screens,
		// and the Query Monitor panel needs Query Monitor. (#1136)
		add_filter( 'site_status_tests', array( Site_Health::class, 'tests' ) );
		add_filter( 'debug_information', array( Site_Health::class, 'debug_information' ) );
		add_action( 'wp_dashboard_setup', array( Dashboard_Widget::class, 'register' ) );
		add_action( 'wp_network_dashboard_setup', array( Dashboard_Widget::class, 'register' ) );
		if ( class_exists( '\QM_Collectors' ) ) {
			Query_Monitor::boot();
		} else {
			add_filter( 'qm/collectors', array( Query_Monitor::class, 'collectors' ), 30 );
			add_filter( 'qm/outputter/html', array( Query_Monitor::class, 'outputters' ), 90 );
		}
	}

	/**
	 * Rewrite a sidecar that lacks a field it should carry.
	 *
	 * A sidecar written before the read timeout was stored in it leaves the
	 * drop-in on its default while the panel shows the saved value. Settings
	 * resolve the fields the sidecar has from the sidecar and the rest from
	 * the option row, so writing them back changes only the missing fields.
	 */
	public static function complete_sidecar(): void {
		if ( ! Object_Cache::sidecar_missing_fields() ) {
			return;
		}
		Object_Cache::write_sidecar( \XSpeed\Settings_Manager::get( self::SLUG ) );
	}

	/** @var array<string,mixed>|null Per-request memo of the seed values. */
	private static ?array $imported = null;

	/**
	 * A WP_REDIS_CONFIG value for a field the site has not saved, or null.
	 *
	 * @param string $key Schema field.
	 * @return mixed
	 */
	private static function imported_value( string $key ) {
		if ( null === self::$imported ) {
			self::$imported = array();
			$import         = Redis_Config_Import::current();
			if ( null !== $import && array() === $import['blockers'] ) {
				self::$imported = $import['settings'];
			}
		}
		if ( ! array_key_exists( $key, self::$imported ) ) {
			return null;
		}
		$stored = get_option( Settings_Manager::OPTION_PREFIX . self::SLUG, array() );
		return is_array( $stored ) && array_key_exists( $key, $stored ) ? null : self::$imported[ $key ];
	}

	/** Forget the seed memo (tests). */
	public static function reset_imported(): void {
		self::$imported = null;
	}

	/**
	 * Another plugin wrote its object-cache.php over ours while our settings
	 * are still in place, which some do without a word when they are turned
	 * on again. Say so on every admin screen; xSpeed's own screens show it in
	 * the Object Cache panel. (#936)
	 */
	public static function replaced_dropin_notice(): void {
		if ( ! current_user_can( 'manage_options' ) || ! Object_Cache::dropin_replaced() ) {
			return;
		}
		$label = (string) ( Object_Cache_Takeover::owner()['label'] ?? '' );
		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %s: plugin name or file name. */
					__( 'xSpeed\'s object-cache.php was replaced by %s, so xSpeed is no longer the object cache on this site.', 'xspeed' ),
					'' !== $label ? $label : 'object-cache.php'
				)
			),
			esc_url( admin_url( 'admin.php?page=xspeed#/cache/object-cache' ) ),
			esc_html__( 'Review the object cache', 'xspeed' )
		);
	}

	/** Refresh our installed copy even when the plugin version stays the same. */
	public static function sync_dropin(): void {
		if ( ! Object_Cache::is_our_dropin_present() ) {
			return;
		}
		// Installs from before the record existed, so a later replacement
		// is noticed there too.
		if ( ! get_option( Object_Cache::INSTALLED_OPTION ) ) {
			update_option( Object_Cache::INSTALLED_OPTION, time(), false );
		}
		$hash = Object_Cache::dropin_hash();
		if ( '' === $hash ) {
			return;
		}
		$target = XSPEED_VERSION . ':' . $hash;
		if ( get_option( 'xspeed_oc_sync_target', '' ) !== $target ) {
			update_option( 'xspeed_oc_sync_target', $target, false );
			self::clear_sync_failure();
		}
		self::recover_copy_sync( $hash );
		$attempts = (int) get_option( self::SYNC_ATTEMPTS_OPTION, 0 );
		if ( $attempts >= self::MAX_SYNC_ATTEMPTS && time() < (int) get_option( 'xspeed_oc_sync_last_attempt', 0 ) + self::SYNC_RETRY_INTERVAL ) {
			return;
		}
		if ( 0 === $attempts && get_option( 'xspeed_oc_dropin_synced', '' ) === XSPEED_VERSION && Object_Cache::dropin_hash( true ) === $hash ) {
			return;
		}

		update_option( 'xspeed_oc_sync_last_attempt', time(), false );
		// The copy and salt backfill can fail independently, so attempt both.
		$generation_deferred = false;
		$installed           = Object_Cache::install_dropin( $generation_deferred );
		$salted              = self::backfill_key_salt();
		if ( $installed && $salted ) {
			update_option( 'xspeed_oc_dropin_synced', XSPEED_VERSION );
			self::clear_sync_failure();
			return;
		}
		// Wait for a safe namespace retirement before spending a copy attempt.
		if ( $generation_deferred ) {
			return;
		}
		update_option(
			'xspeed_oc_sync_last_error',
			! $installed
				? __( 'Could not update object-cache.php. Check file permissions.', 'xspeed' )
				: __( 'Could not update the object cache key prefix configuration. Check file permissions.', 'xspeed' ),
			false
		);
		// Keep exhausted attempts for this template, including content drift.
		update_option( self::SYNC_ATTEMPTS_OPTION, $attempts + 1, false );
	}

	private static function clear_sync_failure(): void {
		delete_option( self::SYNC_ATTEMPTS_OPTION );
		delete_option( 'xspeed_oc_sync_last_attempt' );
		delete_option( 'xspeed_oc_sync_last_error' );
	}

	private static function recover_copy_sync( string $hash ): void {
		// A different site or an operator can repair the network's shared file.
		if ( '' !== $hash
			&& get_option( 'xspeed_oc_sync_last_error', '' ) === __( 'Could not update object-cache.php. Check file permissions.', 'xspeed' )
			&& Object_Cache::dropin_hash( true ) === $hash ) {
			self::clear_sync_failure();
		}
	}

	/** @return array{attempts:int,last_attempt:int,next_retry:int,last_error:string}|null */
	public static function dropin_sync_status(): ?array {
		if ( ! Object_Cache::is_our_dropin_present() ) {
			return null;
		}
		$hash = Object_Cache::dropin_hash();
		if ( '' === $hash || get_option( 'xspeed_oc_sync_target', '' ) !== XSPEED_VERSION . ':' . $hash ) {
			return null;
		}
		self::recover_copy_sync( $hash );
		$attempts = (int) get_option( self::SYNC_ATTEMPTS_OPTION, 0 );
		if ( $attempts <= 0 || ( $attempts < self::MAX_SYNC_ATTEMPTS && '' === (string) get_option( 'xspeed_oc_sync_last_error', '' ) ) ) {
			return null;
		}
		$last = (int) get_option( 'xspeed_oc_sync_last_attempt', 0 );
		return array(
			'attempts'     => $attempts,
			'last_attempt' => $last,
			'next_retry'   => $attempts < self::MAX_SYNC_ATTEMPTS ? 0 : $last + self::SYNC_RETRY_INTERVAL,
			'last_error'   => (string) get_option( 'xspeed_oc_sync_last_error', '' ),
		);
	}

	/**
	 * An explicit operator request starts a fresh fast-attempt budget.
	 *
	 * @return array{ok:bool,reason:string,message:string}
	 */
	public static function retry_dropin(): array {
		if ( ! file_exists( WP_CONTENT_DIR . '/object-cache.php' ) ) {
			return array( 'ok' => false, 'reason' => 'missing', 'message' => __( 'No object-cache.php is installed; enable Object Cache to install it.', 'xspeed' ) );
		}
		if ( ! Object_Cache::is_our_dropin_present() ) {
			return array( 'ok' => false, 'reason' => 'foreign', 'message' => __( "The installed object-cache.php is not xSpeed's, so xSpeed left it alone.", 'xspeed' ) );
		}
		if ( '' !== Object_Cache::dropin_hash() ) {
			self::clear_sync_failure();
			// A matching file can still have a failed key-prefix backfill.
			delete_option( 'xspeed_oc_dropin_synced' );
			self::sync_dropin();
			if ( 0 === (int) get_option( self::SYNC_ATTEMPTS_OPTION, 0 ) ) {
				return array( 'ok' => true, 'reason' => 'ok', 'message' => __( 'Object cache drop-in updated.', 'xspeed' ) );
			}
		}
		return array(
			'ok'      => false,
			'reason'  => 'failed',
			'message' => (string) get_option( 'xspeed_oc_sync_last_error', __( 'The object cache drop-in could not be updated.', 'xspeed' ) ),
		);
	}

	/** Retry cleanup separately from the version-gated drop-in sync. */
	public static function cleanup_namespace(): void {
		if ( 'pending' !== get_option( 'xspeed_oc_namespace_cleanup', '' ) ) {
			return;
		}
		// The earlier build scheduled the sweep with args, which
		// wp_next_scheduled() without args never matches. Unscheduling by hook
		// name is a no-op once they are gone; false means the cron write failed.
		if ( false === wp_unschedule_hook( 'xspeed_oc_sweep' ) ) {
			return;
		}
		$cache = $GLOBALS['wp_object_cache'] ?? null;
		if ( ! Object_Cache::is_our_dropin_present() || ! $cache instanceof \XSpeed_Object_Cache || method_exists( $cache, 'sweep_stale' ) ) {
			return;
		}
		$opts = Settings_Manager::get( self::SLUG );
		if ( 'redis' !== ( $opts['backend'] ?? 'redis' ) ) {
			return;
		}
		if ( Object_Cache::purge_namespace( $opts, true ) >= 0 ) {
			delete_option( 'xspeed_oc_namespace_cleanup' );
			delete_option( 'xspeed_oc_namespace_cleanup_attempts' );
			return;
		}
		$attempts = (int) get_option( 'xspeed_oc_namespace_cleanup_attempts', 0 ) + 1;
		update_option( 'xspeed_oc_namespace_cleanup_attempts', $attempts, false );
		if ( $attempts >= 5 ) {
			update_option( 'xspeed_oc_namespace_cleanup', 'failed', false );
		}
	}

	/**
	 * Backfill a per-site key salt on installs enabled before the salt became
	 * mandatory.
	 *
	 * Enabling with a blank Cache Key Prefix used to write no salt constant at
	 * all, leaving every key namespaced as `:{blog}:{group}:{key}` — identical
	 * on every install. Two sites sharing one Redis/Memcached server then read
	 * each other's `blog-details` / `blog-lookup` entries, and the second site
	 * resolves to (and redirects to) the first.
	 *
	 * Rewriting wp-config re-emits the block with a derived salt.
	 *
	 * Order matters, and NOT the way it first appears. Flushing before the
	 * rewrite looks right — it would drop the old unnamespaced entries rather
	 * than stranding them — but the cache object serving this request was
	 * constructed from the OLD, salt-less config. Asking it to flush is asking
	 * an unsalted object to purge, which on Redis used to mean FLUSHDB and on
	 * Memcached means flush_all(): either one destroys every neighbouring site
	 * sharing the server. That is the exact failure this migration exists to
	 * prevent, so we never flush through the stale object.
	 *
	 * Writing the config first means the NEXT request loads a properly salted
	 * drop-in and simply starts using the new namespace. The old unnamespaced
	 * keys are orphaned rather than deleted; they expire on their own, and they
	 * are unreachable in the meantime because nothing builds those keys any
	 * more.
	 *
	 * @return bool True when the install is namespaced afterwards.
	 */
	private static function backfill_key_salt(): bool {
		$module   = new self();
		$settings = $module->get_settings();
		$written  = defined( 'XSPEED_OC_SALT' ) ? (string) constant( 'XSPEED_OC_SALT' ) : '';

		// Nothing written yet — the original backfill case (an install that
		// enabled the object cache before a salt was emitted at all).
		if ( '' === $written ) {
			return Object_Cache::write_wp_config( $settings );
		}

		// A salt IS written. Re-sync only when the user's typed Cache Key
		// Prefix disagrees with it, which is the ACL-remediation path: on a
		// namespaced host the admin types the host's "Redis Object Cache Key"
		// to stop NOPERM denials, but saving settings does not touch
		// wp-config — only enable() and this backfill do. Without this
		// comparison the drop-in kept reading the old constant while the
		// probe key used the new prefix, so Test connection reported success
		// while real writes were still denied: the same probe-vs-reality
		// divergence issue 2 set out to remove, just on a narrower path.
		//
		// Deliberately compared against the TYPED prefix, not
		// effective_salt(): effective_salt() returns the written constant
		// when the prefix is blank (so a warm cache is never orphaned by a
		// re-derivation), which would make this a no-op comparison.
		$typed = isset( $settings['key_prefix'] ) ? (string) $settings['key_prefix'] : '';
		if ( '' === $typed || $typed === $written ) {
			return true; // Correctly namespaced — leave the warm cache alone.
		}

		return Object_Cache::write_wp_config( $settings );
	}

	public function rest_routes(): array {
		$default = parent::rest_routes();
		return array_merge(
			$default,
			array(
				array(
					'path'     => '/detect',
					'methods'  => 'GET',
					'callback' => array( $this, 'rest_detect' ),
				),
				array(
					'path'     => '/flush',
					'methods'  => 'POST',
					'callback' => array( $this, 'rest_flush' ),
				),
				array(
					'path'     => '/retry-sync',
					'methods'  => 'POST',
					'callback' => array( $this, 'rest_retry_sync' ),
				),
				array(
					'path'     => '/snippet',
					'methods'  => 'GET',
					'callback' => array( $this, 'rest_snippet' ),
				),
				array(
					'path'     => '/test-connection',
					'methods'  => 'POST',
					'callback' => array( $this, 'rest_test_connection' ),
				),
				array(
					'path'     => '/enable',
					'methods'  => 'POST',
					'callback' => array( $this, 'rest_enable' ),
				),
				array(
					'path'     => '/disable',
					'methods'  => 'POST',
					'callback' => array( $this, 'rest_disable' ),
				),
				array(
					'path'     => '/cleanup-previous',
					'methods'  => 'POST',
					'callback' => array( $this, 'rest_cleanup_previous' ),
				),
			)
		);
	}

	/**
	 * The fields that decide which server the cache talks to and how, per
	 * backend. A change to one of these while the cache is on is tested before
	 * it is stored. Timeouts, persistence and the key prefix are left out: they
	 * cannot point the site at a server that is not there.
	 */
	private const CONNECTION_FIELDS = array(
		'redis'     => array( 'backend', 'redis_host', 'redis_port', 'redis_user', 'redis_password', 'redis_database', 'redis_scheme', 'redis_tls_verify', 'redis_tls_ca', 'redis_tls_cert', 'redis_tls_key', 'redis_topology', 'redis_servers', 'redis_sentinel_service', 'redis_client' ),
		'memcached' => array( 'backend', 'memcached_host', 'memcached_port' ),
	);

	/**
	 * The connection fields that pick a different server or database, so
	 * this site's keys there may be left from an earlier session.
	 */
	private const SERVER_FIELDS = array( 'backend', 'redis_host', 'redis_port', 'redis_database', 'redis_scheme', 'redis_topology', 'redis_servers', 'redis_sentinel_service' );

	/**
	 * The fields that decide where a stored password is sent and whether it
	 * crosses the network protected: the server, its socket, database,
	 * scheme, TLS checks and the Cluster or Sentinel nodes. When one of them
	 * changes, the stored password is not carried over to the new values.
	 * `backend` is left out: switching it alone sends the Redis login
	 * nowhere new. (#1065)
	 */
	// Memcached never receives the Redis password, so a Memcached address
	// is not a new destination for it (#1076).
	private const DESTINATION_FIELDS = array( 'redis_host', 'redis_port', 'redis_database', 'redis_scheme', 'redis_tls_verify', 'redis_tls_ca', 'redis_tls_cert', 'redis_tls_key', 'redis_topology', 'redis_servers', 'redis_sentinel_service' );

	/**
	 * Set when a save that passed the connection test moves the live cache
	 * to another server or database; the save listener then clears this
	 * site's keys there before the drop-in starts reading them.
	 *
	 * @var bool
	 */
	private static bool $moving_server = false;

	/**
	 * Refuse connection settings the server does not accept.
	 *
	 * Every writer reaches this before anything is stored: the panel and the
	 * REST routes through Module::rest_update_settings() and the settings
	 * batch, `wp xspeed objcache set`, `wp xspeed settings update` and MCP
	 * through Settings_Manager::save()'s `module` check. So the rule holds
	 * whatever sent the change.
	 *
	 * - A changed Redis username or password is always tested. A browser
	 *   password manager filled the site's WordPress login into these two
	 *   fields, xSpeed wrote them into wp-config.php, and Redis refused the
	 *   login with the admin's password left in plain text. (#700)
	 * - While the object cache is on, a change to any connection field is
	 *   tested too. A save writes the block in wp-config.php at once, so an
	 *   unreachable port quietly left the next request with no persistent
	 *   cache while the save answered 200 with the old port. (#692)
	 *
	 * With the cache off a save is not tested: nothing runs on the values yet,
	 * and Enable tests them before it writes anything.
	 *
	 * @param array<string,mixed> $params The request's settings.
	 */
	public function settings_refusal( array $params ): ?\WP_Error {
		$refusal = parent::settings_refusal( $params );
		if ( null !== $refusal ) {
			return $refusal;
		}

		// The connection lands in wp-config.php, which every site of a
		// network reads, so a sub-site admin may not change it. (#1065)
		if ( array() !== $params && ! self::may_change_network_settings() ) {
			return self::network_settings_refusal();
		}

		$schema = $this->settings_schema();
		// update() drops these for an MCP call without `configure`; drop
		// them here too, or the connection test below runs on a host the
		// save will refuse to store. (#920, #1065)
		if ( class_exists( '\\XSpeed\\Modules\\Mcp\\Mcp_Tools' ) && \XSpeed\Modules\Mcp\Mcp_Tools::in_dispatch() && ! \XSpeed\Modules\Mcp\Mcp_Tools::can_configure() ) {
			foreach ( $schema as $key => $spec ) {
				if ( Settings_Manager::is_configure_field( $key, $spec ) ) {
					unset( $params[ $key ] );
				}
			}
		}

		$current = Settings_Manager::get( self::SLUG );
		// The values a save would store. merge_overrides() already leaves out
		// the masked password the panel echoes and any field a host's define
		// pins, which the save does not write either.
		$next = self::merge_overrides( $current, $params, $schema );
		foreach ( $next as $key => $value ) {
			if ( isset( $schema[ $key ] ) && array_key_exists( $key, $params ) ) {
				$valid        = Settings_Manager::validated_value( $value, $schema[ $key ] );
				$next[ $key ] = null === $valid ? ( $current[ $key ] ?? null ) : $valid;
			}
		}

		// Before the connection test: the test would log in to the new
		// server with the stored password. (#1065)
		$carried = self::carried_secret_refusal( $current, $next, $params, $schema );
		if ( null !== $carried ) {
			return $carried;
		}
		$backend = 'memcached' === (string) ( $next['backend'] ?? 'redis' ) ? 'memcached' : 'redis';
		$changed = self::changed_connection_fields( $current, $next, $backend );
		if ( empty( $changed ) ) {
			return null;
		}

		$credentials = 'redis' === $backend ? array_values( array_intersect( $changed, array( 'redis_user', 'redis_password' ) ) ) : array();
		if ( empty( $credentials ) && ! Object_Cache::is_our_dropin_present() ) {
			return null;
		}

		// A check inside an admin POST, so the timeout is clamped the same
		// way the post-save write probe clamps it.
		$next['connection_timeout'] = min( 2, max( 1, (int) ( $next['connection_timeout'] ?? 1 ) ) );
		$test                       = Object_Cache::test_connection( $next );
		if ( ! empty( $test['ok'] ) ) {
			if ( Object_Cache::is_our_dropin_present() && array() !== array_intersect( $changed, self::SERVER_FIELDS ) ) {
				self::$moving_server = true;
			}
			return null;
		}

		// Only the login changed: keep the code and words clients of #700
		// already read.
		if ( count( $credentials ) === count( $changed ) ) {
			return new \WP_Error(
				'xspeed_object_cache_credentials_rejected',
				sprintf(
					/* translators: %s: the connection test's message. */
					__( 'The Redis username or password was not saved, because the connection test with them failed: %s Your other settings are unchanged.', 'xspeed' ),
					(string) ( $test['message'] ?? '' )
				),
				array(
					'status' => 422,
					'fields' => $credentials,
				)
			);
		}

		return new \WP_Error(
			'xspeed_object_cache_connection_refused',
			sprintf(
				/* translators: 1: comma-separated setting keys, 2: the connection test's message. */
				__( 'Nothing was saved. The object cache is on, and the connection test with the new values (%1$s) failed: %2$s The cache keeps running on its current settings. Fix the values, or turn the object cache off first to save values that cannot be reached yet.', 'xspeed' ),
				implode( ', ', $changed ),
				rtrim( (string) ( $test['message'] ?? '' ), '. ' ) . '.'
			),
			array(
				'status' => 422,
				'fields' => $changed,
				'test'   => array(
					'ok'      => false,
					'backend' => (string) ( $test['backend'] ?? $backend ),
					'message' => (string) ( $test['message'] ?? '' ),
				),
			)
		);
	}

	/**
	 * The connection fields of one backend whose value a save would change.
	 *
	 * Compared after the same coercion a save applies, so "6379" from a CLI
	 * argument and 6379 from a JSON body both echo a stored 6379, and the
	 * panel posting every field back is not a change.
	 *
	 * @param array<string,mixed> $current What is in effect now.
	 * @param array<string,mixed> $next    What a save would store, coerced.
	 * @param string              $backend 'redis' or 'memcached'.
	 * @return string[]
	 */
	private static function changed_connection_fields( array $current, array $next, string $backend ): array {
		$changed = array();
		foreach ( self::CONNECTION_FIELDS[ $backend ] as $key ) {
			if ( array_key_exists( $key, $next ) && $next[ $key ] !== ( $current[ $key ] ?? null ) ) {
				$changed[] = $key;
			}
		}
		return $changed;
	}

	/** Fields that name the shared server, hidden from a site administrator of a network. */
	private const SERVER_DETAIL_FIELDS = array( 'redis_host', 'redis_port', 'redis_user', 'redis_database', 'redis_servers', 'redis_sentinel_service', 'redis_tls_ca', 'redis_tls_cert', 'redis_tls_key', 'memcached_host', 'memcached_port', 'key_prefix' );

	/**
	 * Hide what the user asking should not read. Called by
	 * Settings_Manager::get_public().
	 *
	 * The key prefix is shown as its first 4 characters when it is
	 * WP_CACHE_KEY_SALT, which is the site's secret cache salt. A site
	 * administrator of a network gets no server details: the connection is
	 * the network's, they cannot change it, and the host, port, database and
	 * prefix of a Redis server other sites share are not theirs to read.
	 * (#1130)
	 *
	 * @param array<string,mixed> $settings Settings, secrets already masked.
	 * @return array<string,mixed>
	 */
	/** The form redact_public() shows a secret key prefix in. */
	private static function shortened_prefix( string $prefix ): string {
		return substr( $prefix, 0, 4 ) . '…';
	}

	public function redact_public( array $settings ): array {
		$prefix = isset( $settings['key_prefix'] ) && is_string( $settings['key_prefix'] ) ? $settings['key_prefix'] : '';
		if ( '' !== $prefix && defined( 'WP_CACHE_KEY_SALT' ) && is_scalar( constant( 'WP_CACHE_KEY_SALT' ) ) && (string) constant( 'WP_CACHE_KEY_SALT' ) === $prefix && strlen( $prefix ) > 4 ) {
			$settings['key_prefix'] = self::shortened_prefix( $prefix );
		}
		if ( ! self::may_change_network_settings() ) {
			foreach ( self::SERVER_DETAIL_FIELDS as $field ) {
				if ( array_key_exists( $field, $settings ) ) {
					$settings[ $field ] = '';
				}
			}
		}
		return $settings;
	}

	public function rest_detect( \WP_REST_Request $request ) {
		/*
		 * Carry the write probe alongside detection. `detect()` answers "is a
		 * drop-in installed and which backend" -- it cannot see that the
		 * backend is CONNECTED but refusing writes, which is what a key prefix
		 * outside an ACL namespace does (NOPERM, swallowed by the drop-in). The
		 * probe recorded on save knows; until this it had no reader outside
		 * WP-CLI, so the panel kept saying "Redis ready" over a cache that
		 * stored nothing. (#398)
		 */
		$detect                   = Object_Cache::detect( true );
		$detect['dropin_sync']    = self::dropin_sync_status();
		$detect['switch_summary'] = Object_Cache_Takeover::switch_summary();
		$failure               = self::live_write_failure();
		if ( null !== $failure ) {
			$detect['write_probe'] = $failure;
		}
		$detect['insights'] = self::panel_insights();
		// The panel shows the shared connection read-only to a site
		// administrator of a network, and says Flush clears their site. (#1081)
		$detect['network_locked'] = ! self::may_change_network_settings();
		if ( $detect['network_locked'] ) {
			// The server's file layout and the shared Redis server are the
			// network's, not a site administrator's. (#1130)
			unset( $detect['drop_in_path'] );
			$detect['redis_config'] = null;
			if ( is_array( $detect['topology'] ?? null ) ) {
				$detect['topology'] = array_merge( $detect['topology'], array( 'node' => '', 'replica' => '' ) );
			}
			if ( is_array( $detect['switch_summary'] ?? null ) ) {
				$detect['switch_summary']['source'] = null;
				$detect['switch_summary']['prefix'] = '';
			}
		}
		return rest_ensure_response( $detect );
	}

	/**
	 * The panel's activity card: sampled hit ratio and the flush log. The
	 * trace stays in the CLI and Query Monitor; the panel shows who and when.
	 *
	 * @return array<string,mixed>
	 */
	public static function panel_insights(): array {
		$snap    = Insights::snapshot( 6 );
		$flushes = array();
		foreach ( $snap['flushes'] as $f ) {
			$flushes[] = array(
				't'      => (int) $f['t'],
				'scope'  => (string) $f['scope'],
				'group'  => (string) $f['group'],
				'ok'     => (bool) $f['ok'],
				'vetoed' => (bool) $f['vetoed'],
				'cause'  => (string) $f['cause'],
				'caller' => (string) $f['caller'],
			);
		}
		return array(
			'ratio'                => $snap['summary']['ratio'],
			'samples'              => $snap['summary']['samples'],
			'ms_per_request'       => $snap['summary']['ms_per_request'],
			'calls_per_request'    => $snap['summary']['calls_per_request'],
			'commands_per_request' => $snap['summary']['commands_per_request'],
			'evicted_per_hour'     => $snap['evictions']['per_hour'],
			'flushes'              => $flushes,
		);
	}

	public function rest_retry_sync( \WP_REST_Request $request ) {
		// It rewrites object-cache.php, which every site of a network loads. (#1081)
		if ( ! self::may_change_network_settings() ) {
			return self::network_settings_refusal();
		}
		$result = self::retry_dropin();
		$result['dropin_sync'] = self::dropin_sync_status();
		return rest_ensure_response( $result );
	}

	public function rest_flush( \WP_REST_Request $request ) {
		// A network administrator's Flush empties every site, as before. A
		// site administrator's clears their own site, or is refused when the
		// backend can only flush the whole network. (#1061)
		$network = self::may_change_network_settings();
		$ok      = $network ? Object_Cache::flush() : \XSpeed\Cache::flush_object_cache( false );
		if ( ! $ok && '' !== \XSpeed\Cache::object_flush_refusal() ) {
			return new \WP_Error(
				'xspeed_object_cache_network_admin_required',
				\XSpeed\Cache::object_flush_refusal(),
				array(
					'status'       => 403,
					'capabilities' => array( 'manage_network_options' ),
				)
			);
		}
		if ( $ok && class_exists( '\\XSpeed\\Activity_Log' ) ) {
			\XSpeed\Activity_Log::record(
				'object_cache_flushed',
				'Object cache flushed.',
				\XSpeed\Activity_Log::INFO
			);
		}
		$cache  = $GLOBALS['wp_object_cache'] ?? null;
		$reason = ! $ok && $cache instanceof \XSpeed_Object_Cache && method_exists( $cache, 'flush_failure_reason' )
			? $cache->flush_failure_reason()
			: ( \XSpeed\Cache::object_cache_is_foreign() ? 'foreign_dropin' : 'failed' );
		// The activity card redraws from this, so the flush just made (or
		// vetoed) shows without a reload.
		$reply = $ok ? array( 'ok' => true, 'scope' => is_multisite() && ! $network ? 'site' : 'network' ) : array( 'ok' => false, 'reason' => $reason );
		if ( Object_Cache::is_our_dropin_present() ) {
			$reply['insights'] = self::panel_insights();
		}
		return rest_ensure_response( $reply );
	}

	public function rest_snippet( \WP_REST_Request $request ) {
		return rest_ensure_response(
			array( 'snippet' => Object_Cache::render_config_snippet( $this->get_settings() ) )
		);
	}

	/**
	 * Merge any settings sent in the request body over the saved settings, so
	 * the UI can "Test connection" with unsaved values. Only known keys pass.
	 */
	private function settings_with_overrides( \WP_REST_Request $request ) {
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : array();
		// The connection a switch would use, then the fields typed but not
		// saved yet. (#936) A value WP_REDIS_CONFIG supplies is the host's,
		// like a define: the request cannot point it elsewhere. (#1065)
		$connection = Object_Cache_Takeover::connection( $this->get_settings() );
		$schema     = $this->settings_schema();
		$next       = self::merge_overrides( $connection['settings'], $body, $schema, array_keys( (array) $connection['imported'] ) );
		$refusal    = self::carried_secret_refusal( $connection['settings'], $next, $body, $schema );
		return null === $refusal ? $next : $refusal;
	}

	/**
	 * The refusal for values that would send a stored password to a
	 * different server, or null.
	 *
	 * A masked or missing password means "keep the one you have". That is
	 * safe only while the password goes where it went before: with a new
	 * host, port, socket, database, scheme, TLS setting or node list it
	 * went to a server the request picked, so Test connection and a save
	 * both handed the password to whoever listened there. The admin types
	 * it again instead, or sends an empty one to connect without it. A
	 * password a host's define or WP_REDIS_CONFIG holds cannot be typed
	 * over, so its server cannot be changed from here. (#1065)
	 *
	 * @param array<string,mixed> $baseline The connection in effect now.
	 * @param array<string,mixed> $next     What the request would use.
	 * @param array<string,mixed> $body     What the request sent.
	 * @param array<string,array> $schema   The module schema.
	 */
	public static function carried_secret_refusal( array $baseline, array $next, array $body, array $schema ): ?\WP_Error {
		// Memcached addresses are not in DESTINATION_FIELDS, so a switch to
		// Memcached alone passes (#1076). A Redis address changed in the same
		// save is still a new destination for the password: the early return
		// for Memcached let it through (R12).
		$moved = array();
		foreach ( self::DESTINATION_FIELDS as $key ) {
			if ( ! isset( $schema[ $key ] ) || ! array_key_exists( $key, $next ) ) {
				continue;
			}
			if ( self::comparable( $next[ $key ], $schema[ $key ] ) !== self::comparable( $baseline[ $key ] ?? ( $schema[ $key ]['default'] ?? null ), $schema[ $key ] ) ) {
				$moved[] = $key;
			}
		}
		if ( array() === $moved ) {
			return null;
		}

		$carried = array();
		foreach ( $schema as $key => $spec ) {
			if ( ! Settings_Manager::is_secret_field( $key, $spec ) || '' === (string) ( $next[ $key ] ?? '' ) ) {
				continue;
			}
			$typed = array_key_exists( $key, $body )
				&& ! Settings_Manager::is_masked_secret( (string) $body[ $key ] )
				&& null === Settings_Manager::write_blocking_constant( self::SLUG, $key, $spec );
			if ( ! $typed ) {
				$carried[] = (string) $key;
			}
		}
		if ( array() === $carried ) {
			return null;
		}

		return new \WP_Error(
			'xspeed_object_cache_password_required',
			sprintf(
				/* translators: %s: comma-separated setting keys. */
				__( 'Type the Redis password again. These values point the connection somewhere new (%s), and xSpeed does not send the saved password to a different server. Nothing was tested or saved. On the command line, add --redis_password=<password> to the same set command. If wp-config.php sets the password, change the server there too.', 'xspeed' ),
				implode( ', ', $moved )
			),
			array(
				'status'  => 422,
				'fields'  => $carried,
				'changed' => $moved,
			)
		);
	}

	/**
	 * A value in the form a save would store it, for comparing.
	 *
	 * @param mixed $value Raw or stored value.
	 * @param array $spec  Field spec.
	 */
	private static function comparable( $value, array $spec ): string {
		$valid = Settings_Manager::validated_value( $value, $spec );
		$value = null === $valid ? $value : $valid;
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		return is_scalar( $value ) ? trim( (string) $value ) : (string) wp_json_encode( $value );
	}

	/**
	 * Whether this request may change the object-cache connection.
	 *
	 * The connection lives in wp-config.php and the drop-in, which every site
	 * of a network shares, so on multisite it needs a network administrator:
	 * the rule MCP follows since #1059, here for the dashboard and REST too.
	 * WP-CLI run on the server is the server owner's own hand.
	 */
	public static function may_change_network_settings(): bool {
		if ( ! is_multisite() ) {
			return true;
		}
		if ( class_exists( '\\XSpeed\\Modules\\Mcp\\Mcp_Tools' ) && \XSpeed\Modules\Mcp\Mcp_Tools::in_dispatch() ) {
			return \XSpeed\Modules\Mcp\Mcp_Principal::may_reach_network();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}
		return current_user_can( 'manage_network_options' );
	}

	/** The refusal may_change_network_settings() answers with. */
	public static function network_settings_refusal(): \WP_Error {
		return new \WP_Error(
			'xspeed_object_cache_network_admin_required',
			__( 'On a multisite network the object cache connection is shared by every site, so only a network administrator can change or test it. Nothing was changed.', 'xspeed' ),
			array(
				'status'       => 403,
				'capabilities' => array( 'manage_network_options' ),
			)
		);
	}

	/**
	 * Overlay request-body values onto the stored settings for a one-off "Test
	 * connection" — but NEVER let a masked secret echoed from the panel overwrite
	 * the real stored value. The panel holds `••••CRET`; without this guard,
	 * clicking Test connection authenticates Redis with the mask and a correct
	 * password reports as wrong. A genuinely new (typed) password still applies,
	 * and an explicit empty value still tests the no-auth case. Static + pure so
	 * it's unit-testable without a REST request. (QA B3)
	 *
	 * @param array<string,mixed> $settings Stored, decrypted settings.
	 * @param array<string,mixed> $body     Request overrides.
	 * @param array<string,array> $schema   The module schema (for secret detection).
	 * @param string[]            $pinned   Fields the request may not override.
	 * @return array<string,mixed>
	 */
	public static function merge_overrides( array $settings, array $body, array $schema, array $pinned = array() ): array {
		foreach ( $settings as $key => $value ) {
			if ( ! array_key_exists( $key, $body ) || in_array( $key, $pinned, true ) ) {
				continue;
			}
			if ( isset( $schema[ $key ] )
				&& \XSpeed\Settings_Manager::is_secret_field( $key, $schema[ $key ] )
				&& \XSpeed\Settings_Manager::is_masked_secret( (string) $body[ $key ] ) ) {
				continue;
			}
			// The panel was given the prefix shortened (redact_public()) and
			// posts back what it rendered. Taken as typed, the test ran under
			// that text: on Redis Cluster it worked out another hash slot and
			// tested a node the site does not write to. (#1233)
			if ( 'key_prefix' === $key && is_string( $value ) && strlen( $value ) > 4
				&& is_string( $body[ $key ] ) && self::shortened_prefix( $value ) === $body[ $key ] ) {
				continue;
			}
			// A field pinned by a wp-config.php constant is not overridable. Two
			// reasons, either sufficient: "Test connection" must exercise the
			// config the drop-in actually uses, or it answers a question nobody
			// asked; and an overridable host turns this admin endpoint into a
			// request-forgery probe against arbitrary internal addresses. The
			// panel posts every field it rendered, so the pinned value arrives
			// in the body on a normal Test click too. (#398)
			// write_blocking_constant(), not effective_constant(): a value we
			// wrote ourselves is this module's own storage, so the admin may
			// still type over it. Only somebody else's define is protected.
			if ( isset( $schema[ $key ] )
				&& null !== \XSpeed\Settings_Manager::write_blocking_constant( self::SLUG, $key, $schema[ $key ] ) ) {
				continue;
			}
			$settings[ $key ] = $body[ $key ];
		}
		return $settings;
	}

	public function rest_test_connection( \WP_REST_Request $request ) {
		if ( ! self::may_change_network_settings() ) {
			return self::network_settings_refusal();
		}
		$settings = $this->settings_with_overrides( $request );
		if ( is_wp_error( $settings ) ) {
			return $settings;
		}
		return rest_ensure_response( Object_Cache::test_connection( $settings ) );
	}

	public function rest_enable( \WP_REST_Request $request ) {
		// The drop-in and its connection serve every site of a network, with
		// or without a body. (#1081)
		if ( ! self::may_change_network_settings() ) {
			return self::network_settings_refusal();
		}
		// Persist any settings sent with the enable call first, then act on them.
		$body = $request->get_json_params();
		// `takeover` is an action, not a setting: take it out before the body
		// is saved as the settings row. Sent in the body rather than the query
		// string because on plain permalinks the REST base already carries
		// `?rest_route=`. (#686)
		$takeover = is_array( $body ) && ! empty( $body['takeover'] )
			? rest_sanitize_boolean( $body['takeover'] )
			: rest_sanitize_boolean( $request->get_param( 'takeover' ) );
		if ( is_array( $body ) ) {
			unset( $body['takeover'] );
		}
		// Before the body is saved: saving stores the default host, which
		// would read as "the site picked its own server". (#936)
		$detect  = Object_Cache::detect();
		$refusal = $detect['drop_in_installed'] ? '' : Object_Cache::config_refusal();
		if ( '' !== $refusal ) {
			return self::refusal_error( 'unsupported_config', $refusal, '' );
		}
		// Every refusal is decided before the posted panel is saved: the
		// refusal says nothing changed. A 403 for a user who may not turn the
		// other plugin off used to come after the save, so the posted client
		// and timeouts were stored. (QA round 6 on #995)
		if ( $detect['drop_in_installed'] && empty( $detect['drop_in_is_ours'] ) ) {
			$before = Object_Cache_Takeover::switch_refusal( (bool) $takeover );
			if ( null !== $before ) {
				return self::refusal_error( $before['code'], $before['message'], (string) ( $before['owner']['label'] ?? '' ) );
			}
		}
		$option = \XSpeed\Settings_Manager::OPTION_PREFIX . self::SLUG;
		$stored = get_option( $option, null );
		if ( is_array( $body ) && ! empty( $body ) ) {
			// Enable and "Switch to xSpeed" post the whole panel, so a pair a
			// password manager filled in arrives here too. Same test as a
			// settings save, before anything is stored. (#700)
			$refusal = $this->settings_refusal( $body );
			if ( null !== $refusal ) {
				return $refusal;
			}
			\XSpeed\Settings_Manager::update( self::SLUG, $body );
		}
		$result   = Object_Cache::enable( $this->get_settings(), array( 'takeover' => $takeover ) );
		$response = $this->enable_response( $result );
		// A refusal that could only be found during the run (the file went
		// away, a race on the owner) still leaves the row as it was. So does
		// a connection test that failed before anything was written: the
		// panel said "Nothing was saved" while the refused port was stored,
		// and its footer read "No changes yet". (#1071)
		$untouched = empty( $result['ok'] ) && empty( $result['steps']['drop_in'] ) && empty( $result['steps']['wp_config'] );
		if ( is_wp_error( $response ) || $untouched ) {
			if ( null === $stored ) {
				delete_option( $option );
			} else {
				update_option( $option, $stored );
			}
		}
		return $response;
	}

	/**
	 * The REST error for a refused enable or switch: the same shape for
	 * every refusal, so a client can rely on `data.reason` and `data.owner`.
	 *
	 * @param string $code    Refusal code, a key of ENABLE_REFUSALS.
	 * @param string $message Why, and what to do.
	 * @param string $owner   The plugin that owns object-cache.php, '' for none.
	 */
	private static function refusal_error( string $code, string $message, string $owner ): \WP_Error {
		$map = self::ENABLE_REFUSALS[ $code ] ?? array( 'xspeed_object_cache_' . $code, 409 );
		return new \WP_Error(
			$map[0],
			$message,
			array(
				'status' => $map[1],
				'reason' => $code,
				'owner'  => '' !== $owner ? $owner : null,
			)
		);
	}

	/**
	 * The REST answer for an enable() result.
	 *
	 * @param array $result Object_Cache::enable() result.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function enable_response( array $result ) {
		// A refused switch is a conflict, not a failed attempt: nothing was
		// changed, and a client reading only the status took a 200 for
		// success. Failed attempts (no connection, a rollback) stay 200 with
		// ok false, since they did run. AGENTS.md: refuse means REST 409.
		$code = (string) ( $result['code'] ?? '' );
		if ( empty( $result['ok'] ) && isset( self::ENABLE_REFUSALS[ $code ] ) ) {
			$owner = is_array( $result['owner'] ?? null ) ? $result['owner'] : array();
			return self::refusal_error( $code, (string) $result['message'], (string) ( $owner['label'] ?? '' ) );
		}

		if ( $result['ok'] && class_exists( '\\XSpeed\\Activity_Log' ) ) {
			\XSpeed\Activity_Log::record(
				'object_cache_enabled',
				'Object cache enabled (' . ( $result['test']['backend'] ?? '' ) . ').',
				\XSpeed\Activity_Log::INFO
			);
		}
		return rest_ensure_response( $result );
	}

	public function rest_disable( \WP_REST_Request $request ) {
		if ( ! self::may_change_network_settings() ) {
			return self::network_settings_refusal();
		}
		$result = Object_Cache::disable(
			array( 'restore' => rest_sanitize_boolean( $request->get_param( 'restore' ) ) )
		);
		if ( $result['ok'] && class_exists( '\\XSpeed\\Activity_Log' ) ) {
			\XSpeed\Activity_Log::record(
				'object_cache_disabled',
				'Object cache disabled.',
				\XSpeed\Activity_Log::INFO
			);
		}
		return rest_ensure_response( $result );
	}

	public function rest_cleanup_previous( \WP_REST_Request $request ) {
		// It deletes keys in the Redis database every site uses. (#1081)
		if ( ! self::may_change_network_settings() ) {
			return self::network_settings_refusal();
		}
		$result = Object_Cache_Takeover::cleanup_previous(
			array( 'confirm_unshared' => rest_sanitize_boolean( $request->get_param( 'confirm_unshared' ) ) )
		);
		if ( ! empty( $result['ok'] ) && class_exists( '\\XSpeed\\Activity_Log' ) ) {
			\XSpeed\Activity_Log::record( 'object_cache_cleanup', $result['message'], \XSpeed\Activity_Log::INFO );
		}
		$result['switch_summary'] = Object_Cache_Takeover::switch_summary();
		return rest_ensure_response( $result );
	}

	/**
	 * Taking a pinned connection field back, or handing it to wp-config.php
	 * again, changes the connection every site of a network uses. (#1081)
	 */
	public function rest_set_override( \WP_REST_Request $request ) {
		if ( ! self::may_change_network_settings() ) {
			return self::network_settings_refusal();
		}
		return parent::rest_set_override( $request );
	}

	public function cli_commands(): array {
		return array(
			array(
				'name'      => 'xspeed objcache',
				'risk'      => array( '' => 'read', 'status' => 'read', 'flush-log' => 'read', 'flush' => 'write', 'retry-sync' => 'write', 'snippet' => 'read', 'enable' => 'write', 'disable' => 'write', 'cleanup-previous' => 'destructive', 'test' => 'read', 'get' => 'read', 'set' => 'write', 'override' => 'write', 'revert' => 'write' ),
				// On multisite an MCP call acts for someone allowed to
				// (Mcp_Principal): `enable --takeover` can switch the other
				// object cache plugin off and `disable --restore` back on, and
				// a flush without --site, the drop-in and the connection
				// settings reach every site of the network (#1057).
				'capabilities' => array( self::class, 'cli_capabilities' ),
				'callback'  => array( $this, 'cli_handler' ),
				'shortdesc' => 'Show object cache status, read or write a setting, flush, or print the wp-config snippet.',
				'ai_hint'   => 'Is a persistent object cache (Redis/Memcached) connected and working? Use for slow admin pages, high database load, or "should I add Redis" questions — it reports the backend, connection health, sampled hit rate, Redis memory and eviction policy. `flush-log` lists recent flushes and which plugin or code asked for each. `get`/`set <key> [value]` read and write individual settings; `status` also reports whether each value comes from wp-config.php or the database.',
				'synopsis'  => array(
					array(
						'type'     => 'positional',
						'name'     => 'action',
						'options'  => array( 'status', 'flush-log', 'flush', 'retry-sync', 'snippet', 'enable', 'disable', 'cleanup-previous', 'test', 'get', 'set', 'override', 'revert' ),
						'optional' => true,
					),
					array(
						'type'     => 'positional',
						'name'     => 'key',
						'optional' => true,
					),
					array(
						'type'     => 'positional',
						'name'     => 'value',
						'optional' => true,
					),
					array(
						'type'        => 'flag',
						'name'        => 'takeover',
						'description' => 'With enable: switch from the plugin that owns object-cache.php (backs it up, turns that plugin off, installs xSpeed, undoes everything on failure).',
						'optional'    => true,
					),
					array(
						'type'        => 'flag',
						'name'        => 'site',
						// The Hub keeps `site` for picking the target site.
						'mcp_name'    => 'subsite',
						'description' => 'With flush on multisite: flush only the site that --url names (over MCP: the site whose endpoint was called). Other sites and network-wide data keep their cache.',
						'optional'    => true,
					),
					array(
						'type'        => 'flag',
						'name'        => 'restore',
						'description' => 'With disable: put back the plugin xSpeed switched from.',
						'optional'    => true,
					),
					array(
						'type'        => 'flag',
						'name'        => 'confirm-unshared',
						'description' => 'With cleanup-previous: the previous plugin used no key prefix, and nothing else uses this Redis database, so its keys may be deleted.',
						'optional'    => true,
					),
					array(
						'type'        => 'assoc',
						'name'        => 'redis_password',
						'description' => 'With set: the Redis password for the server being set, sent in the same change, so a move to another server can carry it.',
						'optional'    => true,
					),
				),
			),
		);
	}

	/**
	 * Actions whose effect reaches every site of a network: the drop-in and
	 * the connection settings in wp-config.php (or its sidecar) serve every
	 * site, `cleanup-previous` deletes keys from the Redis database they all
	 * use, and `flush` without --site empties every site's cache.
	 * `retry-sync` rewrites the shared drop-in, and `test` connects to the
	 * shared server with the network's stored login. (#1081)
	 */
	private const NETWORK_ACTIONS = array( 'flush', 'enable', 'disable', 'cleanup-previous', 'set', 'override', 'revert', 'retry-sync', 'test' );

	/**
	 * What an MCP `objcache` call needs on multisite from the person it acts
	 * for. Switching the other plugin (`enable --takeover`, `disable
	 * --restore`) needs its plugin capabilities, and a network-wide action
	 * needs a network administrator; a `flush --site` stays on this site.
	 * Nothing on a single site.
	 *
	 * @param string               $action     The action.
	 * @param array<int, string>   $positional Positionals after it.
	 * @param array<string, mixed> $options    Named options.
	 * @return string[]
	 */
	public static function cli_capabilities( string $action, array $positional = array(), array $options = array() ): array {
		unset( $positional );
		if ( ! is_multisite() ) {
			return array();
		}
		$caps = array();
		if ( ( 'enable' === $action && ! empty( $options['takeover'] ) ) || ( 'disable' === $action && ! empty( $options['restore'] ) ) ) {
			$caps = array( 'activate_plugins', 'manage_network_plugins' );
		}
		$one_site = 'flush' === $action && ! empty( $options['site'] );
		if ( in_array( $action, self::NETWORK_ACTIONS, true ) && ! $one_site ) {
			$caps[] = \XSpeed\Modules\Mcp\Mcp_Principal::NETWORK_CAPABILITY;
		}
		return $caps;
	}

	/**
	 * Inside an MCP call, stop unless its principal may do what the action
	 * needs. Mcp_Tools and Cli_Bridge check first; this is the last check.
	 *
	 * @param string               $action The action.
	 * @param array<string, mixed> $assoc  Named options.
	 */
	private static function require_principal( string $action, array $assoc ): void {
		$caps = self::cli_capabilities( $action, array(), $assoc );
		if ( array() === $caps || ! \XSpeed\Modules\Mcp\Mcp_Tools::in_dispatch() || \XSpeed\Modules\Mcp\Mcp_Principal::can( $caps ) ) {
			return;
		}
		$refusal = 'flush' === $action
			? self::network_flush_refusal()
			: \XSpeed\Modules\Mcp\Mcp_Principal::refusal( $caps );
		\WP_CLI::error( 'capability_required: ' . $refusal->get_error_message() );
	}

	/**
	 * The refusal for a network-wide flush over MCP, naming the one-site flush
	 * the caller can make instead.
	 */
	public static function network_flush_refusal(): \WP_Error {
		return \XSpeed\Modules\Mcp\Mcp_Principal::network_refusal(
			__( 'flushing the object cache without `subsite: true`', 'xspeed' ),
			__( 'Call flush_object_cache with `subsite: true` to flush only the site whose MCP address this call reached (`wp xspeed objcache flush --site` on the command line).', 'xspeed' )
		);
	}

	public function cli_handler( array $args, array $assoc ): void {
		$action = $args[0] ?? 'status';
		self::require_principal( (string) $action, $assoc );
		switch ( $action ) {
			case 'status':
				$sync = self::dropin_sync_status();
				if ( null !== $sync ) {
					\WP_CLI::warning( implode( ' ', array_filter( array(
						__( 'Object cache update failed.', 'xspeed' ),
						$sync['last_error'],
						0 === $sync['next_retry']
							? __( 'Next automatic retry: on the next admin or cron request.', 'xspeed' )
							: sprintf(
								/* translators: %s: UTC retry time. */
								__( 'Next automatic retry: %s UTC (on an admin or cron request).', 'xspeed' ),
								gmdate( 'Y-m-d H:i:s', $sync['next_retry'] )
							),
						__( 'Run `wp xspeed objcache retry-sync` to retry now.', 'xspeed' ),
					) ) ) );
				}
				if ( 'failed' === get_option( 'xspeed_oc_namespace_cleanup', '' ) ) {
					\WP_CLI::warning( __( 'Redis namespace cleanup failed. After fixing Redis access, run `wp option update xspeed_oc_namespace_cleanup pending`.', 'xspeed' ) );
				}
				$reclaim = Object_Cache::reclaim_state();
				if ( 'failed' === $reclaim['status'] ) {
					/* translators: %s: Redis reclaim error. */
					\WP_CLI::warning( sprintf( __( 'Deleting old Redis generations failed: %s. The next flush retries; `wp cron event schedule xspeed_oc_reclaim now && wp cron event run xspeed_oc_reclaim` retries now.', 'xspeed' ), $reclaim['error'] ) );
				}
				$d = Object_Cache::detect();
				$import = Object_Cache_Takeover::config_summary();
				if ( null !== $import && ! $d['drop_in_is_ours'] ) {
					\WP_CLI::log( sprintf( '%s:  carried over: %s; saved value used instead: %s; not carried over: %s', $import['from'], implode( ', ', $import['carried'] ) ?: '-', implode( ', ', $import['saved_wins'] ) ?: '-', implode( ', ', $import['not_carried'] ) ?: '-' ) );
					foreach ( $import['blockers'] as $blocker ) {
						\WP_CLI::warning( $blocker );
					}
					if ( array() === $import['blockers'] ) {
						\WP_CLI::log( sprintf( 'switch connects to: %s, database %d, key prefix %s', $import['server'], $import['database'], $import['key_prefix'] ) );
					}
				}
				\WP_CLI::log( 'drop-in installed: ' . ( $d['drop_in_installed'] ? 'yes' : 'no' ) );
				\WP_CLI::log( 'label:             ' . $d['drop_in_label'] );
				\WP_CLI::log( 'backend:           ' . $d['backend'] );
				\WP_CLI::log( 'ext object cache:  ' . ( $d['wp_cache_active'] ? 'yes' : 'no' ) );
				if ( '' !== $d['disabled_by'] ) {
					/* translators: %s: constant name. */
					\WP_CLI::warning( sprintf( __( '%s is set in wp-config.php, so the object cache does not use Redis or Memcached. Remove it to turn the cache back on.', 'xspeed' ), $d['disabled_by'] ) );
				}
				// The server this process wrote to, and how it got there. (#938)
				$topo = is_array( $d['topology'] ?? null ) ? $d['topology'] : null;
				if ( null !== $topo && ( '' !== $topo['node'] || 'standalone' !== $topo['mode'] ) ) {
					\WP_CLI::log( 'topology:          ' . $topo['mode'] . ( '' !== $topo['node'] ? ', writes to ' . $topo['node'] : '' ) . ( '' !== $topo['replica'] ? ', reads from ' . $topo['replica'] : '' ) . ( $topo['tls'] ? ', TLS' : '' ) );
				}
				if ( '' !== $d['reason'] ) {
					\WP_CLI::log( 'not connected:     ' . $d['reason'] . ( '' !== (string) ( $d['backoff_reason'] ?? '' ) && 'backoff' === $d['reason'] ? ' (after ' . $d['backoff_reason'] . ')' : '' ) . ( $d['backoff_until'] > time() ? ', next try ' . gmdate( 'Y-m-d H:i:s', $d['backoff_until'] ) . ' UTC' : '' ) );
					if ( '' !== (string) ( $d['reason_detail'] ?? '' ) ) {
						\WP_CLI::log( 'why:               ' . $d['reason_detail'] );
					}
				}
				if ( null !== $d['write_refused'] ) {
					\WP_CLI::log( 'last refused write: ' . $d['write_refused']['reason'] . ', ' . gmdate( 'Y-m-d H:i:s', $d['write_refused']['at'] ) . ' UTC' );
				}
				// Extension files, as this process loaded them, then the last
				// one any request could not load. (#980)
				foreach ( $d['extensions'] as $ext ) {
					\WP_CLI::log( sprintf( 'extension:         %s %s%s', $ext['file'], $ext['state'], '' !== $ext['reason'] ? ' (' . $ext['reason'] . ')' : '' ) );
				}
				if ( null !== $d['extension_failure'] ) {
					\WP_CLI::log( sprintf( 'extension problem: %s %s (%s), %s UTC', $d['extension_failure']['file'], $d['extension_failure']['state'], $d['extension_failure']['reason'], gmdate( 'Y-m-d H:i:s', $d['extension_failure']['at'] ) ) );
				}
				if ( null !== $d['replaced'] ) {
					\WP_CLI::warning(
						'replaced' === $d['replaced']['state']
							/* translators: %s: plugin name. */
							? sprintf( __( 'xSpeed\'s object cache was replaced by %s. Run `wp xspeed objcache enable --takeover` to put it back.', 'xspeed' ), $d['replaced']['label'] )
							: __( 'xSpeed\'s object-cache.php was removed. Run `wp xspeed objcache enable` to put it back.', 'xspeed' )
					);
				}
				foreach ( self::insight_lines() as $line ) {
					\WP_CLI::log( $line );
				}
				if ( '' !== $reclaim['status'] ) {
					\WP_CLI::log(
						sprintf(
							'old generations:   %s, %d keys deleted%s%s',
							$reclaim['status'],
							$reclaim['deleted'],
							'' !== $reclaim['error'] ? ' (' . $reclaim['error'] . ')' : '',
							$reclaim['updated'] ? ', ' . gmdate( 'Y-m-d H:i:s', (int) $reclaim['updated'] ) . ' UTC' : ''
						)
					);
				}

				// A backend that connects but refuses WRITES looks identical to
				// a healthy one everywhere else -- that is the whole failure.
				// Not while the drop-in is not connected: the probe fails then
				// too, and "connected but storing nothing" would contradict the
				// not-connected line above. (#1007)
				$probe = '' === $d['reason'] ? self::live_write_failure() : null;
				if ( null !== $probe ) {
					$why = $probe['message'] ?: 'unknown error';
					// A probe that failed on a dropped socket during a refusal
					// would describe a memory refusal as a connection fault.
					if ( null !== $d['write_refused'] && 0 === strpos( $why, 'Connection error:' ) ) {
						$why = 'Redis refused a write (' . $d['write_refused']['reason'] . ')';
					}
					\WP_CLI::warning(
						'writes refused: ' . $why
						. ' — the cache is connected but storing nothing.'
					);
				}

				// Per value, where it came from. On a host-provisioned site the
				// difference between "wp-config.php" and "database" is the whole
				// question when the cache is not behaving. (#398)
				\WP_CLI::log( '' );
				\WP_CLI::log( 'settings:' );
				$settings = \XSpeed\Settings_Manager::get_public( self::SLUG );
				$origins  = \XSpeed\Settings_Manager::origins( self::SLUG );
				$schema   = $this->settings_schema();
				foreach ( $schema as $key => $spec ) {
					$origin = $origins[ $key ] ?? array(
						'source'   => 'default',
						'constant' => null,
					);
					$source = 'constant' === $origin['source']
						? 'wp-config.php: ' . $origin['constant']
						: $origin['source'];
					\WP_CLI::log(
						sprintf(
							'  %-20s %-24s [%s]',
							$key,
							$this->setting_for_display( $key, $settings[ $key ] ?? null ),
							$source
						)
					);
				}
				return;
			case 'override':
			case 'revert':
				$key    = $args[1] ?? '';
				$schema = $this->settings_schema();
				if ( '' === $key || ! array_key_exists( $key, $schema ) ) {
					\WP_CLI::error( 'Unknown setting: ' . ( '' === $key ? '(none given)' : $key ) . '. Run `wp xspeed objcache status` for the list.' );
				}
				$on = 'override' === $action;
				// Over MCP without `configure`, refuse before anything changes
				// so the command does not report a switch that did not happen. (#920)
				$refusal = \XSpeed\Settings_Manager::configure_refusal( self::SLUG, $key );
				if ( null !== $refusal ) {
					\WP_CLI::error( $refusal->get_error_message() );
				}
				if ( $on && null === \XSpeed\Settings_Manager::constant_source( $schema[ $key ] ) ) {
					\WP_CLI::error( sprintf( '"%s" is not defined in wp-config.php, so there is nothing to override.', $key ) );
				}
				/*
				 * Reverting hands a field BACK to the host, so it needs a host
				 * define to hand it back to, and it has to REMOVE our own
				 * define rather than only dropping the override entry -- ours
				 * outranks the host's, so leaving it in place meant the field
				 * kept our value and a later credential rotation was ignored
				 * for good. Both rules live in Settings_Manager::revert() so
				 * this command and the panel's button cannot drift. (#398)
				 */
				$foreign = null;
				if ( $on ) {
					\XSpeed\Settings_Manager::set_override( self::SLUG, $key, true );
				} else {
					$reverted = \XSpeed\Settings_Manager::revert( self::SLUG, $key );
					if ( is_wp_error( $reverted ) ) {
						\WP_CLI::error(
							'xspeed_nothing_to_revert' === $reverted->get_error_code()
								? sprintf(
									'"%s" is not set in wp-config.php by your host, so there is nothing to revert to. Set it to the value you want with `wp xspeed objcache set %s <value>`.',
									$key,
									$key
								)
								: $reverted->get_error_message()
						);
					}
					$foreign = $reverted;
				}

				$origin = \XSpeed\Settings_Manager::origins( self::SLUG )[ $key ] ?? array( 'source' => 'db' );
				\WP_CLI::success(
					$on
						? sprintf( '%s is now managed here. Set it with `wp xspeed objcache set %s <value>`.', $key, $key )
						: sprintf( '%s handed back to your host\'s %s.', $key, (string) $foreign )
				);
				return;
			case 'get':
				$key = $args[1] ?? '';
				if ( '' === $key || ! array_key_exists( $key, $this->settings_schema() ) ) {
					\WP_CLI::error( 'Unknown setting: ' . ( '' === $key ? '(none given)' : $key ) . '. Run `wp xspeed objcache status` for the list.' );
				}
				// get_public(), so a credential is never printed to a terminal
				// or captured in a CI log.
				$settings = \XSpeed\Settings_Manager::get_public( self::SLUG );
				\WP_CLI::log( $this->setting_for_display( $key, $settings[ $key ] ?? null ) );
				return;
			case 'set':
				$key = $args[1] ?? '';
				if ( '' === $key || ! array_key_exists( $key, $this->settings_schema() ) ) {
					\WP_CLI::error( 'Unknown setting: ' . ( '' === $key ? '(none given)' : $key ) . '. Run `wp xspeed objcache status` for the list.' );
				}
				if ( ! array_key_exists( 2, $args ) ) {
					\WP_CLI::error( 'No value given. Usage: wp xspeed objcache set <key> <value>' );
				}

				// Fail loudly rather than writing a row that get() will never
				// read back. A silent no-op is the worst outcome here: the
				// automation reports success and nothing changed. (#398)
				$locked = \XSpeed\Settings_Manager::locked_in_input( self::SLUG, array( $key => $args[2] ) );
				if ( isset( $locked[ $key ] ) ) {
					\WP_CLI::error(
						sprintf(
							'"%1$s" is defined in wp-config.php as %2$s, so it cannot be set here. Edit that constant, or run `wp xspeed objcache override %1$s` to manage it here instead.',
							$key,
							$locked[ $key ]
						)
					);
				}

				// The save would round 0.5 to a whole number or clamp 999 into
				// range and still print Success, so the value that runs is not
				// the one typed. Refuse it and say what is accepted.
				$spec = $this->settings_schema()[ $key ];
				if ( 'int' === ( $spec['type'] ?? '' ) ) {
					$typed = trim( (string) $args[2] );
					$min   = $spec['min'] ?? null;
					$max   = $spec['max'] ?? null;
					if ( ! preg_match( '/\A-?\d+\z/', $typed ) || ( null !== $min && (int) $typed < $min ) || ( null !== $max && (int) $typed > $max ) ) {
						\WP_CLI::error(
							sprintf(
								'"%1$s" takes a whole number%2$s, not %3$s. Nothing was saved.',
								$key,
								null !== $min && null !== $max ? sprintf( ' from %d to %d', $min, $max ) : '',
								$typed
							)
						);
					}
				}

				// The same test the panel and REST answer with: while the
				// cache is on, a connection value the server does not accept
				// is refused before it reaches the option row or wp-config.php.
				// MCP's run_command lands here too. (#692)
				// The password can travel with a new server in one call, or
				// a move to another server could never pass the check that
				// keeps the saved password off it (#1076).
				$changes = array( $key => $args[2] );
				if ( isset( $assoc['redis_password'] ) && 'redis_password' !== $key ) {
					$changes['redis_password'] = (string) $assoc['redis_password'];
				}
				$refusal = $this->settings_refusal( $changes );
				if ( null !== $refusal ) {
					\WP_CLI::error( $refusal->get_error_message() );
				}

				$this->update_settings( $changes );

				// Read back rather than echoing the input: coercion may have
				// clamped or rejected it, and reporting the input would claim a
				// write that did not land as typed.
				//
				// From the OPTION ROW, not get_public(): the save also rewrites
				// our wp-config block, but PHP has already defined those
				// constants for this request and cannot redefine them -- so
				// get_public() would resolve the constant and report the value
				// from BEFORE the write, making a successful save look ignored.
				// The row is what the next request's block was built from. (#398)
				$after = \XSpeed\Settings_Manager::get_public( self::SLUG, true );
				\WP_CLI::success( $key . ' = ' . $this->setting_for_display( $key, $after[ $key ] ?? null ) );
				return;
			case 'flush-log':
				$entries = Insights::recent_flushes( 20 );
				if ( ! $entries ) {
					\WP_CLI::log( 'No flushes recorded yet.' );
					return;
				}
				foreach ( $entries as $f ) {
					\WP_CLI::log(
						sprintf(
							'%s UTC  %-6s %-8s %s  by %s  via %s',
							gmdate( 'Y-m-d H:i:s', (int) $f['t'] ),
							$f['scope'],
							$f['vetoed'] ? 'vetoed' : ( $f['ok'] ? 'ok' : 'failed' ),
							'group' === $f['scope'] ? '[' . $f['group'] . ']' : '',
							$f['caller'],
							$f['cause']
						)
					);
					foreach ( (array) $f['trace'] as $frame ) {
						\WP_CLI::log( '    ' . $frame );
					}
				}
				return;
			case 'retry-sync':
				$result = self::retry_dropin();
				$result['ok'] ? \WP_CLI::success( $result['message'] ) : \WP_CLI::error( $result['message'] );
				return;
			case 'flush':
				if ( \XSpeed\Cache::object_cache_is_foreign() ) {
					$owner = \XSpeed\Cache::foreign_object_cache_owner();
					\WP_CLI::error( sprintf( 'Not flushed: the object cache in use belongs to %s. Flush it from that plugin.', '' !== $owner ? $owner : 'another plugin' ) );
				}
				if ( ! empty( $assoc['site'] ) && is_multisite() ) {
					$ok = \XSpeed\Cache::flush_object_cache( false );
					if ( ! $ok && '' !== \XSpeed\Cache::object_flush_refusal() ) {
						\WP_CLI::error( 'capability_required: ' . \XSpeed\Cache::object_flush_refusal() );
					}
					$ok ? \WP_CLI::success( sprintf( 'Flushed site %d.', get_current_blog_id() ) ) : \WP_CLI::error( 'Flush failed.' );
					return;
				}
				$ok = Object_Cache::flush();
				$ok ? \WP_CLI::success( 'Flushed.' ) : \WP_CLI::error( 'Flush failed.' );
				return;
			case 'snippet':
				\WP_CLI::log( Object_Cache::render_config_snippet( $this->get_settings() ) );
				return;
			case 'test':
				$t = Object_Cache::test_connection( Object_Cache_Takeover::connection( $this->get_settings() )['settings'] );
				$t['ok'] ? \WP_CLI::success( $t['message'] ) : \WP_CLI::error( $t['message'] );
				return;
			case 'enable':
				$r = Object_Cache::enable(
					$this->get_settings(),
					array( 'takeover' => ! empty( $assoc['takeover'] ) )
				);
				if ( ! $r['ok'] && ! empty( $r['needs_takeover'] ) && Object_Cache_Takeover::STRATEGY_REFUSE !== ( $r['owner']['strategy'] ?? '' ) ) {
					// This handler also answers MCP (through Cli_Bridge), where
					// the switch is an argument, not a flag.
					\WP_CLI::error( $r['message'] . ' To switch, run again with --takeover (MCP: takeover: true).' );
				}
				$r['ok'] ? \WP_CLI::success( $r['message'] ) : \WP_CLI::error( $r['message'] );
				return;
			case 'cleanup-previous':
				$r = Object_Cache_Takeover::cleanup_previous( array( 'confirm_unshared' => ! empty( $assoc['confirm-unshared'] ) ) );
				if ( ! $r['ok'] && 'needs_confirm' === ( $r['code'] ?? '' ) ) {
					\WP_CLI::error( $r['message'] . ' Run again with --confirm-unshared.' );
				}
				$r['ok'] ? \WP_CLI::success( $r['message'] ) : \WP_CLI::error( $r['message'] );
				return;
			case 'disable':
				// A restore that did not complete leaves xSpeed in place and
				// fails the command (exit 1) with the reason.
				$r = Object_Cache::disable( array( 'restore' => ! empty( $assoc['restore'] ) ) );
				$r['ok'] ? \WP_CLI::success( $r['message'] ) : \WP_CLI::error( $r['message'] );
				return;
			default:
				\WP_CLI::error( "Unknown action: $action" );
		}
	}

	/**
	 * Hit rate, memory and policy for `status`. Each line says where its
	 * number comes from, since a sampled ratio and a server counter differ.
	 *
	 * @return string[]
	 */
	private static function insight_lines(): array {
		$snap  = Insights::snapshot( 6 );
		$s     = $snap['summary'];
		$lines = array();
		$lines[] = sprintf(
			'hit rate:          %s',
			null === $s['ratio']
				? ( $snap['persistent'] ? 'no samples yet (about 1 request in ' . max( 1, (int) $snap['sample_rate'] ) . ' is sampled)' : 'n/a (not connected)' )
				: sprintf( '%.1f%% over the last 6 hours (%d sampled requests; per request %.2f ms in Redis, %.1f commands in %.1f round trips)', $s['ratio'], $s['samples'], $s['ms_per_request'], (float) $s['commands_per_request'], $s['calls_per_request'] )
		);
		$m = $snap['memory'];
		if ( is_array( $m ) ) {
			$per_hour = $snap['evictions']['per_hour'];
			$verdict  = Insights::eviction_verdict( $m, $per_hour );
			$lines[] = sprintf(
				'redis memory:      %s used, maxmemory %s, policy %s%s',
				size_format( $m['used'], 1 ),
				$m['max'] > 0 ? size_format( $m['max'], 1 ) : '0 (no limit)',
				'' !== $m['policy'] ? $m['policy'] : 'unknown',
				'good' === $verdict['status'] ? '' : '  [warning: ' . implode( ', ', $verdict['problems'] ) . ']'
			);
			$lines[] = sprintf(
				'redis keys:        %s in this database, %d evicted since start, %s',
				null === $m['keys'] ? '?' : (string) $m['keys'],
				$m['evicted'],
				null === $per_hour ? 'evicted in the last hour not known yet' : $per_hour . ' evicted in the last hour' . ( $snap['evictions']['minutes'] < 60 ? ' (readings cover ' . $snap['evictions']['minutes'] . ' min)' : '' )
			);
			$local    = Insights::is_local_host( Insights::redis_host() );
			$lines[]  = sprintf( 'latency limit:     %s ms (Redis %s)', number_format( Insights::latency_warn_ms( $local ), 0 ), $local ? 'on this server' : 'on another host' );
		}
		$cf = Insights::client_facts();
		if ( '' !== $cf['client'] ) {
			$cv      = Insights::client_verdict( $cf['client'], $cf['phpredis'], $cf['builtin_file'], $cf['our_file'], $cf['builtin_matches'] );
			$lines[] = sprintf(
				'client:            %s%s%s',
				$cf['client'],
				'phpredis' === $cf['client'] ? ' ' . $cf['phpredis'] : '',
				'good' === $cv['status'] ? '' : '  [warning: ' . implode( ', ', $cv['problems'] ) . ']'
			);
		}
		$last = Insights::recent_flushes( 1 );
		if ( $last ) {
			$lines[] = sprintf( 'last flush:        %s UTC, %s, by %s', gmdate( 'Y-m-d H:i:s', (int) $last[0]['t'] ), $last[0]['scope'], $last[0]['caller'] );
		}
		return $lines;
	}

	/**
	 * One setting as the CLI prints it. A secret reads "(set)" or "(not set)":
	 * the masked form is for the panel to echo back, and a terminal has no
	 * use for even its length. (#1024)
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Value from get_public(), so a secret is masked already.
	 */
	public function setting_for_display( string $key, $value ): string {
		$spec = $this->settings_schema()[ $key ] ?? null;
		if ( is_array( $spec ) && Settings_Manager::is_secret_field( $key, $spec ) ) {
			return Settings_Manager::secret_state( $value );
		}
		return self::scalar_for_display( $value );
	}

	/**
	 * Render one setting for a terminal. Bools read as true/false rather than
	 * 1/"", and an empty string is shown as (empty) so a blank line is never
	 * mistaken for a missing key.
	 *
	 * @param mixed $value Setting value, already masked if secret.
	 */
	private static function scalar_for_display( $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( null === $value ) {
			return '(unset)';
		}
		if ( is_array( $value ) ) {
			return (string) wp_json_encode( $value );
		}
		$value = (string) $value;
		return '' === $value ? '(empty)' : $value;
	}

	/**
	 * The object cache is on when OUR drop-in is installed and actually
	 * persisting -- not when a backend host is merely typed into the
	 * settings. `detect()` reads the running instance, so a drop-in that is
	 * installed but degraded (connected to nothing) correctly reports off
	 * rather than claiming a cache the site is not getting. (#363)
	 */
	public function is_active(): ?bool {
		$state = Object_Cache::detect();
		return ! empty( $state['persistent'] );
	}

	/**
	 * Our drop-in is installed and switched on but cannot reach its server
	 * (a refused or timed-out connection, the backoff after one, a failed
	 * login). The disable constants are a choice, not a fault. (#1071)
	 */
	public function fault(): ?string {
		$state = Object_Cache::detect();
		if ( ! empty( $state['persistent'] ) || empty( $state['drop_in_is_ours'] ) || '' !== $state['disabled_by'] || '' === $state['reason'] ) {
			return null;
		}
		return __( 'Not reachable', 'xspeed' );
	}

	/**
	 * Configured is not the same as working, and the difference is the whole
	 * point here -- a drop-in connected to nothing reports on to WordPress
	 * while persisting no data. Report what is actually happening.
	 */
	public function active_reason(): ?string {
		$state = Object_Cache::detect();
		if ( ! empty( $state['persistent'] ) ) {
			return __( 'The object cache drop-in is installed and storing data. This is measured from the running cache, not from the settings on this page.', 'xspeed' );
		}
		if ( '' !== $state['disabled_by'] ) {
			/* translators: %s: constant name. */
			return sprintf( __( '%s is set in wp-config.php, so the object cache stores nothing. Remove it to turn the cache back on.', 'xspeed' ), $state['disabled_by'] );
		}
		if ( ! empty( $state['degraded'] ) ) {
			return __( 'The drop-in is installed but is not storing anything, so this counts as off. Check the connection settings below.', 'xspeed' );
		}
		return __( 'No object cache is running. Entering a host below does not switch it on by itself -- the drop-in has to be installed and connect successfully.', 'xspeed' );
	}
}
