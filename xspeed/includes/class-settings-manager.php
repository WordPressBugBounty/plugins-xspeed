<?php
/**
 * Settings_Manager — per-module typed settings storage, validation, and
 * versioned migrations.
 *
 * Storage layout: one wp_option per module under the key
 * `xspeed_module_<slug>`. The option value is an associative array that
 * also carries a `_version` field (the module VERSION at the time of last
 * write) so migrations know what schema produced the stored data.
 *
 * The pre-Module v1 settings (the global cache_enabled / minify_* /
 * gzip_enabled / cache_expiry / excluded_urls) keep living in
 * `xspeed_options` under the existing Settings class — Settings_Manager
 * does not touch them. When v1 features are refactored into Modules,
 * they'll migrate from `xspeed_options` to their per-module options as
 * part of that PR.
 *
 * @package XSpeed
 */

namespace XSpeed;

defined( 'ABSPATH' ) || exit;

final class Settings_Manager {

	public const OPTION_PREFIX = 'xspeed_module_';

	/**
	 * Modules whose saved settings are written into files every site of a
	 * network shares: the object cache connection into wp-config.php (or its
	 * sidecar) and the drop-in, compression and browser-cache rules into the
	 * root .htaccess. On multisite an MCP call needs a network administrator
	 * to change them (#1057).
	 */
	public const NETWORK_SHARED_MODULES = array( 'object-cache', 'gzip', 'browser-cache' );

	/**
	 * NETWORK_SHARED_MODULES plus any module an add-on says writes a shared
	 * file, such as another compression block in the root .htaccess. (#1081)
	 *
	 * @return string[]
	 */
	public static function network_shared_modules(): array {
		$extra = function_exists( 'apply_filters' ) ? apply_filters( 'xspeed_network_shared_modules', array() ) : array();
		$extra = is_array( $extra ) ? array_map( 'strval', $extra ) : array();
		return array_values( array_unique( array_merge( self::NETWORK_SHARED_MODULES, $extra ) ) );
	}

	/**
	 * Marker prefixing a secret value that has been encrypted at rest. A stored
	 * value without this prefix is legacy plaintext (or empty) and is read back
	 * verbatim — so the encryption rollout is lazy and non-destructive.
	 */
	private const SECRET_CIPHER_PREFIX = 'xsenc:v1:';

	/**
	 * Bullet run embedded in a masked secret hint. Also the write-preserve
	 * sentinel: an incoming value containing it (or an empty string) is treated
	 * as "the client is echoing the mask, keep the stored secret" — so saving an
	 * unrelated field on the same panel never wipes the credential. (#115)
	 */
	public const SECRET_MASK_BULLETS = '••••';

	/**
	 * Read settings for a module slug. Returns defaults merged with stored
	 * values + the schema applied (unknown keys stripped). Always safe to
	 * call before activation — returns pure defaults if nothing is stored.
	 */
	public static function get( string $slug ): array {
		$module = Module_Registry::get( $slug );
		if ( ! $module ) {
			return array();
		}
		$plan   = self::read_plan( $slug, $module );
		$stored = get_option( self::option_key( $slug ), array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$merged = array_merge( $plan['defaults'], $stored );

		// Strip keys not in schema; coerce types to what the schema declares.
		$clean = array();
		foreach ( $plan['fields'] as $key => $field ) {
			$spec = $field['spec'];
			// A field whose value is pinned by a wp-config.php constant reads
			// back from that constant, whatever the option row says. This is
			// the single resolution point every consumer -- module, REST, CLI,
			// MCP, and Pro via its own Settings_Manager::get() calls -- passes
			// through, so status, test and enable can never disagree with what
			// the drop-in actually connected to. (#398)
			$constant = $field['constant'];
			/*
			 * A define xSpeed wrote holds the settings from the last save that
			 * could write wp-config.php. When a later save could only reach
			 * the module's external store (the object cache sidecar), that
			 * store is newer. Showing the old define here made the panel read
			 * 1 after the admin saved 5, and its next save wrote 1 back
			 * (QA round 4 on #993). Somebody else's define is still final.
			 */
			if ( null !== $constant && $field['self_written'] && self::external_source_may_answer( $slug ) ) {
				$external = apply_filters( 'xspeed_setting_external_source', null, $slug, $key, $spec );
				if ( null !== $external ) {
					$clean[ $key ] = self::coerce( $external, $spec );
					continue;
				}
			}
			if ( null !== $constant ) {
				$clean[ $key ] = $field['constant_value'];
				continue;
			}
			// An add-on holding this field at a value while one of its own
			// settings is on. A constant still wins: the host's word is final.
			$managed = self::managed( $slug, $key );
			if ( null !== $managed ) {
				$clean[ $key ] = self::coerce( $managed['value'], $spec );
				continue;
			}
			/*
			 * A module whose runtime reads its config before WordPress loads
			 * may keep it OUTSIDE the option row -- the object cache writes a
			 * sidecar when wp-config.php is read-only. Ask for that value
			 * before falling back to the row, or the panel reports the stored
			 * settings while the drop-in runs on the sidecar's. (#398)
			 */
			$external = self::external_source_may_answer( $slug ) ? apply_filters( 'xspeed_setting_external_source', null, $slug, $key, $spec ) : null;
			if ( null !== $external ) {
				$clean[ $key ] = self::coerce( $external, $spec );
				continue;
			}

			$clean[ $key ] = array_key_exists( $key, $merged )
				? self::coerce( $merged[ $key ], $spec )
				: ( $spec['default'] ?? null );
		}

		// Carry through any out-of-schema keys the module explicitly preserves
		// (e.g. the REST-cache route `rules` array) so a schema-driven save
		// doesn't silently drop them. (FBS-82408)
		foreach ( $plan['preserved'] as $key ) {
			if ( array_key_exists( $key, $stored ) ) {
				$clean[ $key ] = $stored[ $key ];
			}
		}

		return $clean;
	}

	/**
	 * One PLAIN_FIELDS field of $slug as get() answers it, read from the
	 * stored row without building the module's read plan. Null when this
	 * read cannot vouch for get()'s answer; the caller then calls get().
	 *
	 * @param string $slug Module slug.
	 * @param string $key  Field key.
	 * @return bool|array|null The field's value, or null to call get().
	 */
	public static function plain_field( string $slug, string $key ) {
		$values = self::plain_fields( $slug, array( $key ) );
		return null === $values ? null : $values[ $key ];
	}

	/**
	 * Whether every field in $keys reads empty in get( $slug ), as
	 * plain_fields() tells it. False when one is set or cannot be told.
	 *
	 * @param string   $slug Module slug.
	 * @param string[] $keys PLAIN_FIELDS field keys.
	 */
	public static function plain_fields_empty( string $slug, array $keys ): bool {
		$values = self::plain_fields( $slug, $keys );
		if ( null === $values ) {
			return false;
		}
		foreach ( $values as $value ) {
			if ( ! empty( $value ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * PLAIN_FIELDS fields of $slug as get() answers them, read from the
	 * stored row without building the module's read plan. Null when this
	 * read cannot vouch for get()'s answer for every one of them.
	 *
	 * An init boot that only asks whether its feature is on built the whole
	 * plan for that one answer: the schema, its defaults and a coerced value
	 * for every field, 20 to 90 µs a module on each page view (#1028).
	 *
	 * The answer is get()'s by construction. A PLAIN_FIELDS field has no
	 * constant, gate or global, so no host define or override can pin it,
	 * and its listed default is the schema's (SettingsPlainFieldsTest). That
	 * leaves the add-on hold, the external source, a preserved key and the
	 * row. This declines while either filter could answer, while an `all`
	 * callback watches every filter (get() would call it), or while the
	 * module preserves the key raw, and reads the row through the same
	 * get_option() call as get(), so a network or autoload filter on the row
	 * reaches both alike. Migrations have run on the row by then: they run
	 * before the module boots.
	 *
	 * @param string   $slug Module slug.
	 * @param string[] $keys PLAIN_FIELDS field keys.
	 * @return array<string,bool|array>|null Values by key, or null to call get().
	 */
	public static function plain_fields( string $slug, array $keys ): ?array {
		$module = Module_Registry::get( $slug );
		if ( ! $module || array() === $module::PLAIN_FIELDS ) {
			return null;
		}
		return self::read_plain_fields( $slug, $keys, $module::PLAIN_FIELDS, $module::MANAGED_SETTINGS, $module->preserved_keys() );
	}

	/**
	 * Whether a module not built yet would find every one of $plain's fields
	 * empty, as plain_fields_empty() tells it, so its boot can wait (#1180).
	 *
	 * The caller spells out the module's PLAIN_FIELDS for these keys, as the
	 * class lists them, so the class need not load to read them
	 * (DeferredModuleHooksTest keeps the two equal). False whenever
	 * plain_fields() would not vouch for the answer, and while a migration
	 * newer than the stored row is pending, since plain_fields() reads a
	 * migrated row.
	 *
	 * @param string              $slug     Module slug.
	 * @param array<string,mixed> $plain    Field key => the default PLAIN_FIELDS lists.
	 * @param string              $migrated The module's newest migration, or ''.
	 * @param bool                $row      Whether the module seeds its row when
	 *                                      it has none, so only a stored row
	 *                                      can answer.
	 * @param string[]            $stored_on Keys outside PLAIN_FIELDS that the
	 *                                      module turns on from the stored row
	 *                                      (Module::STORED_SWITCHES).
	 */
	public static function declared_fields_empty( string $slug, array $plain, string $migrated = '', bool $row = false, array $stored_on = array() ): bool {
		$stored = get_option( self::option_key( $slug ), null );
		if ( null === $stored ) {
			if ( $row ) {
				return false;
			}
		} elseif ( '' !== $migrated ) {
			$from = is_array( $stored ) && isset( $stored['_version'] ) ? (string) $stored['_version'] : '0.0.0';
			if ( version_compare( $from, $migrated, '<' ) ) {
				return false;
			}
		}
		$values = self::read_plain_fields( $slug, array_keys( $plain ), $plain, true, array() );
		if ( null === $values ) {
			return false;
		}
		foreach ( $values as $value ) {
			if ( ! empty( $value ) ) {
				return false;
			}
		}
		foreach ( $stored_on as $key ) {
			if ( is_array( $stored ) && ! empty( $stored[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * plain_fields() for a module described by its PLAIN_FIELDS, its
	 * MANAGED_SETTINGS and its preserved keys.
	 *
	 * @param string              $slug      Module slug.
	 * @param string[]            $keys      Field keys.
	 * @param array<string,mixed> $plain     The module's PLAIN_FIELDS.
	 * @param bool                $managed   The module's MANAGED_SETTINGS.
	 * @param string[]            $preserved The module's preserved keys.
	 * @return array<string,bool|array>|null
	 */
	private static function read_plain_fields( string $slug, array $keys, array $plain, bool $managed, array $preserved ): ?array {
		self::watch_writes();
		global $wp_filter;
		if ( ! is_array( $wp_filter ) || isset( $wp_filter['all'] ) ) {
			return null;
		}
		if ( $managed && has_filter( 'xspeed_setting_managed' ) ) {
			return null;
		}
		if ( has_filter( 'xspeed_setting_external_source' ) && self::external_source_may_answer( $slug ) ) {
			return null;
		}
		$stored = get_option( self::option_key( $slug ), array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$out = array();
		foreach ( $keys as $key ) {
			if ( ! array_key_exists( $key, $plain ) || in_array( $key, $preserved, true ) ) {
				return null;
			}
			$default = $plain[ $key ];
			$has     = array_key_exists( $key, $stored );
			if ( null === $default ) {
				// A bool whose default is worked out at run time: only a
				// stored value answers for it.
				if ( ! $has ) {
					return null;
				}
				$out[ $key ] = (bool) $stored[ $key ];
				continue;
			}
			$value = $has ? $stored[ $key ] : $default;
			if ( is_bool( $default ) ) {
				$out[ $key ] = (bool) $value;
				continue;
			}
			$out[ $key ] = is_array( $value ) ? array_values( array_filter( $value, 'is_scalar' ) ) : $default;
		}
		return $out;
	}

	/**
	 * Callbacks on `xspeed_setting_external_source` that answer for one
	 * module only, by WordPress's callback id.
	 *
	 * @var array<string,string>
	 */
	private static array $scoped_sources = array();

	/**
	 * Hook a callback on `xspeed_setting_external_source` that answers for
	 * one module and hands every other module's value back unchanged.
	 *
	 * Every field read runs that filter. Free's own callbacks answer for the
	 * object cache and the privacy module only, yet they ran for each of the
	 * 90-odd fields a page reads, about 0.1 ms a page (#1028). A callback
	 * hooked here is still an ordinary filter callback, so priorities,
	 * remove_filter() and add-on callbacks work as before; it is only left
	 * out of reads of other modules while nothing else is hooked.
	 *
	 * @param string   $slug     The one module the callback answers for.
	 * @param callable $callback Called as ( $value, $slug, $key ), and must
	 *                           return $value for any other slug.
	 */
	public static function add_external_source( string $slug, callable $callback, int $priority = 10 ): void {
		add_filter( 'xspeed_setting_external_source', $callback, $priority, 3 );
		if ( function_exists( '_wp_filter_build_unique_id' ) ) {
			self::$scoped_sources[ _wp_filter_build_unique_id( 'xspeed_setting_external_source', $callback, $priority ) ] = $slug;
		}
	}

	/**
	 * Whether reading $slug's fields has to run `xspeed_setting_external_source`.
	 *
	 * False only when WordPress's own hook object holds nothing but callbacks
	 * from add_external_source() for other modules, and no `all` callback
	 * watches every filter. Those callbacks return the value they get for
	 * any other module, so the filter would answer null for every field.
	 */
	private static function external_source_may_answer( string $slug ): bool {
		global $wp_filter;
		if ( ! is_array( $wp_filter ) || isset( $wp_filter['all'] ) || empty( self::$scoped_sources ) ) {
			return true;
		}
		$hook = $wp_filter['xspeed_setting_external_source'] ?? null;
		if ( ! $hook instanceof \WP_Hook || ! is_array( $hook->callbacks ) ) {
			return true;
		}
		// Asked once per field, so the answer is kept while the callbacks
		// are the same array: an unchanged array compares in constant time.
		$seen = self::$ask_memo;
		if ( null !== $seen && $seen['slug'] === $slug && $seen['scoped'] === self::$scoped_sources && $seen['callbacks'] === $hook->callbacks ) {
			return $seen['ask'];
		}
		$ask = false;
		foreach ( $hook->callbacks as $callbacks ) {
			foreach ( (array) $callbacks as $id => $unused ) {
				if ( ! isset( self::$scoped_sources[ $id ] ) || $slug === self::$scoped_sources[ $id ] ) {
					$ask = true;
					break 2;
				}
			}
		}
		self::$ask_memo = array(
			'slug'      => $slug,
			'scoped'    => self::$scoped_sources,
			'callbacks' => $hook->callbacks,
			'ask'       => $ask,
		);
		return $ask;
	}

	/** @var array{slug:string,scoped:array,callbacks:array,ask:bool}|null The last external_source_may_answer() answer. */
	private static ?array $ask_memo = null;

	/**
	 * The parts of a get() that do not depend on the option row or on the
	 * add-on filters: the schema, its defaults, and which constant pins each
	 * field with the value it gives.
	 *
	 * A page view reads the same module's settings dozens of times, and each
	 * read built the schema, translated its labels and resolved the
	 * constants of every field again: about 0.2 ms a read, 25-45 reads a page
	 * (#1028). The row, the managed filter and the external source are still
	 * read on every call, because an add-on may change its answer without
	 * writing anything.
	 */
	private static function read_plan( string $slug, Module $module ): array {
		$key = self::memo_key( $slug, $module );
		if ( null !== $key && isset( self::$memo[ $slug ] ) && self::memo_holds( self::$memo[ $slug ], $key ) ) {
			return self::$memo[ $slug ]['plan'];
		}
		$schema    = self::runtime_schema( $module );
		$fields    = array();
		$self      = null;
		$overrides = get_option( self::OVERRIDE_OPTION, array() );
		foreach ( $schema as $field => $spec ) {
			$constant = self::effective_constant_in( $overrides, $slug, $field, $spec );
			if ( null !== $constant && null === $self ) {
				$self = self::self_written_constants();
			}
			$fields[ $field ] = array(
				'spec'           => $spec,
				'constant'       => $constant,
				'self_written'   => null !== $constant && in_array( $constant, $self, true ),
				'constant_value' => null !== $constant ? self::coerce( self::constant_value( $field, $constant, $spec ), $spec ) : null,
			);
		}
		$plan = array(
			'defaults'  => self::defaults_from_schema( $schema ),
			'fields'    => $fields,
			'preserved' => $module->preserved_keys(),
		);
		if ( null !== $key ) {
			$key['inputs']       = self::schema_inputs( $schema );
			$key['plan']         = $plan;
			self::$memo[ $slug ] = $key;
		}
		return $plan;
	}

	/**
	 * The module's schema for reading values, built without translating
	 * xSpeed's strings.
	 *
	 * A read plan uses a field's type, default, bounds, options and
	 * constants, never its label or description, yet building the schema
	 * translated every label and description of the module: about 200
	 * strings a page view, and the first one loads the text domain (#1028).
	 * While the schema is built, `xspeed` answers with the untranslated
	 * string, the way it does on a site in English, and the domain loaded
	 * before (if any) is put back afterwards. No Free default, option
	 * or constant is translated (SettingsRuntimeSchemaTest checks every
	 * module); the panels, REST, CLI and MCP keep calling settings_schema()
	 * and get their labels translated as before.
	 */
	private static function runtime_schema( Module $module ): array {
		global $l10n;
		if ( ! class_exists( 'NOOP_Translations', false ) ) {
			return $module->settings_schema();
		}
		if ( ! is_array( $l10n ) ) {
			$l10n = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress's translations global; only our own domain is swapped, and put back below.
		}
		$had    = array_key_exists( 'xspeed', $l10n );
		$loaded = $had ? $l10n['xspeed'] : null;
		// WordPress stores a missing domain as a reference to one shared
		// NOOP_Translations; unset first so the swap cannot write through it.
		unset( $l10n['xspeed'] );
		$untranslated   = new \NOOP_Translations();
		$l10n['xspeed'] = $untranslated; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- see above.
		try {
			return $module->settings_schema();
		} finally {
			// Something in the schema may have loaded the domain itself;
			// that load stays.
			if ( isset( $l10n['xspeed'] ) && $untranslated === $l10n['xspeed'] ) {
				if ( $had ) {
					$l10n['xspeed'] = $loaded; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- see above.
				} else {
					unset( $l10n['xspeed'] );
				}
			}
		}
	}

	/**
	 * read_plan() results for this request, by module slug. An entry is
	 * reused only while everything the plan read is unchanged: the module
	 * object, the blog, the override list, the callbacks on the filters
	 * constant resolution runs, every constant and global the schema names,
	 * and no option written since.
	 *
	 * @var array<string,array>
	 */
	private static array $memo = array();

	/** Bumped by every option write in this request. */
	private static int $generation = 0;

	private static bool $watching = false;

	/** The filters constant resolution runs, whose callbacks are part of the memo key. */
	private const MEMO_FILTERS = array( 'xspeed_constant_gate_value', 'xspeed_self_written_constants' );

	/** Drop every memoized read plan. */
	public static function forget_memo(): void {
		self::$memo = array();
		++self::$generation;
	}

	/**
	 * What a memoized read plan must match, or null when this slug is never
	 * memoized.
	 *
	 * The object cache module is left out: which constant wins there depends
	 * on the sidecar file, which a save in this request rewrites without an
	 * option write.
	 */
	private static function memo_key( string $slug, Module $module ): ?array {
		if ( 'object-cache' === $slug || ! self::writes_reach_memo() ) {
			return null;
		}
		global $wp_filter;
		$filters = array();
		foreach ( self::MEMO_FILTERS as $name ) {
			$hook             = $wp_filter[ $name ] ?? null;
			// The callbacks array itself: an unchanged one is the same array
			// and compares in constant time, where listing its ids cost a
			// few microseconds a read.
			$filters[ $name ] = is_object( $hook ) && isset( $hook->callbacks ) ? (array) $hook->callbacks : array();
		}
		return array(
			'module'     => $module,
			'generation' => self::$generation,
			'blog'       => function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0,
			'overrides'  => get_option( self::OVERRIDE_OPTION, array() ),
			'filters'    => $filters,
		);
	}

	/** Hooks whose firing drops the memo. */
	private const MEMO_RESETS = array( 'added_option', 'updated_option', 'deleted_option', 'add_site_option', 'update_site_option', 'delete_site_option', 'switch_blog', 'xspeed_settings_saved' );

	/**
	 * Whether an option write in this request drops the memo.
	 *
	 * A schema can take a default from another option (Critical CSS decides
	 * a fresh install from earlier Pro options), so a plan is only safe to
	 * keep while every option write reaches forget_memo(). Where the write
	 * hooks are not WordPress's own, or someone removed ours, nothing is
	 * memoized.
	 */
	private static function writes_reach_memo(): bool {
		global $wp_filter;
		self::watch_writes();
		foreach ( array( 'added_option', 'updated_option', 'deleted_option' ) as $hook ) {
			$registered = $wp_filter[ $hook ] ?? null;
			if ( ! is_object( $registered ) || ! method_exists( $registered, 'has_filter' )
				|| false === $registered->has_filter( $hook, array( self::class, 'forget_memo' ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Hook forget_memo() on every write that drops the memo, once a request.
	 * plain_fields() does it too: it stands in for what was the request's
	 * first get(), and these hooks have always been in place from then on.
	 */
	private static function watch_writes(): void {
		if ( ! self::$watching && function_exists( 'add_action' ) ) {
			self::$watching = true;
			foreach ( self::MEMO_RESETS as $hook ) {
				add_action( $hook, array( self::class, 'forget_memo' ), 10, 0 );
			}
		}
	}

	/** Does a memo entry still answer for the inputs in $key? */
	private static function memo_holds( array $entry, array $key ): bool {
		foreach ( array( 'generation', 'blog', 'overrides', 'filters' ) as $field ) {
			if ( $entry[ $field ] !== $key[ $field ] ) {
				return false;
			}
		}
		return $entry['module'] === $key['module'] && $entry['inputs'] === self::read_inputs( array_keys( $entry['inputs']['constants'] ), array_keys( $entry['inputs']['globals'] ) );
	}

	/**
	 * The constants and globals a schema can resolve a field from, with
	 * their current values.
	 */
	private static function schema_inputs( array $schema ): array {
		$constants = array();
		$globals   = array();
		foreach ( $schema as $spec ) {
			if ( ! is_array( $spec ) ) {
				continue;
			}
			foreach ( (array) ( $spec['constants'] ?? array() ) as $name ) {
				if ( is_string( $name ) && '' !== $name ) {
					$constants[ $name ] = true;
				}
			}
			foreach ( (array) ( $spec['constants_when'] ?? array() ) as $gate ) {
				if ( is_array( $gate ) && is_string( $gate['constant'] ?? null ) && '' !== $gate['constant'] ) {
					$constants[ $gate['constant'] ] = true;
				}
			}
			$var = is_array( $spec['global_source'] ?? null ) ? ( $spec['global_source']['var'] ?? '' ) : '';
			if ( is_string( $var ) && '' !== $var ) {
				$globals[ $var ] = true;
			}
		}
		return self::read_inputs( array_keys( $constants ), array_keys( $globals ) );
	}

	/**
	 * @param string[] $constants Constant names.
	 * @param string[] $globals   Global variable names.
	 */
	private static function read_inputs( array $constants, array $globals ): array {
		$out = array( 'constants' => array(), 'globals' => array() );
		foreach ( $constants as $name ) {
			$out['constants'][ $name ] = defined( $name ) ? array( constant( $name ) ) : null;
		}
		foreach ( $globals as $name ) {
			$out['globals'][ $name ] = array_key_exists( $name, $GLOBALS ) ? array( $GLOBALS[ $name ] ) : null;
		}
		return $out;
	}

	/**
	 * The value an add-on holds this field at, or null when it holds none.
	 *
	 * An add-on can make one of its own settings depend on a Free setting:
	 * Cloudflare keeping a copy per device only works while the page cache
	 * keeps one too. While that add-on setting is on, the add-on answers
	 * `xspeed_setting_managed` for the Free field. The field then reads back
	 * the add-on's value everywhere, shows read-only in the panel, and refuses
	 * writes (REST, MCP and CLI refuse a different value; update() drops it).
	 * The customer's own stored value is never touched, so it is what
	 * the site runs on again the moment the add-on stops answering, including
	 * when the add-on is deactivated.
	 *
	 * The add-on must hook the filter before Free's modules boot (plugins_loaded
	 * priority 20), and answer the same way for the whole request. Free
	 * reconciles device-keyed artifacts at boot, and an answer that changes
	 * between boot and a later read looks like a settings flip.
	 * Modules declaring `MANAGED_SETTINGS = false` cannot be held: their early runtime
	 * reads a separate store that cannot resolve this filter.
	 *
	 * @return array{value:mixed,by:string}|null
	 */
	public static function managed( string $slug, string $key ): ?array {
		$module = Module_Registry::get( $slug );
		// Early readers cannot run this filter, so their stores cannot carry a temporary hold.
		if ( $module && ! $module::MANAGED_SETTINGS ) {
			return null;
		}
		/**
		 * Filter: xspeed_setting_managed
		 *
		 * Hold a module setting at a value while an add-on setting needs it.
		 * Answer `array( 'value' => mixed, 'by' => string )`, where `by` names
		 * the setting that holds it, as the customer reads it (the panel
		 * shows "Set by <by>"). Return the incoming value for every field you
		 * do not hold. An answer without a non-empty `by` or without a
		 * `value` key is ignored.
		 *
		 * @param array|null $managed Null, or another add-on's answer.
		 * @param string     $slug    Module slug.
		 * @param string     $key     Field key.
		 */
		$managed = apply_filters( 'xspeed_setting_managed', null, $slug, $key );
		if ( ! is_array( $managed ) || ! array_key_exists( 'value', $managed ) ) {
			return null;
		}
		$by = isset( $managed['by'] ) && is_string( $managed['by'] ) ? trim( $managed['by'] ) : '';
		if ( '' === $by ) {
			return null;
		}
		return array(
			'value' => $managed['value'],
			'by'    => $by,
		);
	}

	/**
	 * A raw settings row with the managed values for the named fields laid on.
	 *
	 * For readers that skip get() because they run where the module registry
	 * may not exist yet, the cache serve path among them. They name the
	 * fields they read, since without the schema there is no field list.
	 * Values are not coerced: the raw row is not coerced either.
	 *
	 * @param array<string,mixed> $opts The stored row.
	 * @param string[]            $keys Fields to resolve.
	 * @return array<string,mixed>
	 */
	public static function with_managed( string $slug, array $opts, array $keys ): array {
		foreach ( $keys as $key ) {
			$managed = self::managed( $slug, $key );
			if ( null !== $managed ) {
				$opts[ $key ] = $managed['value'];
			}
		}
		return $opts;
	}

	/**
	 * The subset of an incoming patch that tries to change a managed field.
	 *
	 * Same rules as locked_in_input(): an echo of the value in force is not
	 * a write (the panel posts every field it drew), and only a different
	 * value counts.
	 *
	 * @param array<string,mixed> $input Proposed settings patch.
	 * @return array<string,string> Field key => what manages it.
	 */
	public static function managed_in_input( string $slug, array $input ): array {
		$module = Module_Registry::get( $slug );
		if ( ! $module ) {
			return array();
		}
		$resolved = null;
		$public   = null;
		$hits     = array();
		foreach ( $module->settings_schema() as $key => $spec ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$managed = self::managed( $slug, $key );
			if ( null === $managed ) {
				continue;
			}
			$resolved    = $resolved ?? self::get( $slug );
			$public      = $public ?? self::get_public( $slug );
			[ $coerced ] = self::validate_field( $input[ $key ], $spec );
			$submitted   = $input[ $key ];
			$echoes      = ( $coerced === ( $resolved[ $key ] ?? null ) )
				|| ( is_string( $submitted ) && $submitted === ( $public[ $key ] ?? null ) )
				|| ( self::is_secret_field( $key, $spec ) && is_string( $submitted ) && self::is_masked_secret( $submitted ) );
			if ( ! $echoes ) {
				$hits[ $key ] = $managed['by'];
			}
		}
		return $hits;
	}

	/**
	 * The constant that pins a field's value, or null when none is defined.
	 *
	 * A field opts in by declaring `constants` in its schema spec -- an ordered
	 * list of constant names, most specific first (our own `XSPEED_*` before a
	 * community convention like `WP_REDIS_*`). The first DEFINED name wins.
	 *
	 * `defined()` is the whole test, deliberately: a constant defined as an
	 * empty string is an answer ("this server has no auth"), not an absence.
	 * Falling through to the DB there would silently re-introduce a credential
	 * the operator removed on purpose. (#398)
	 *
	 * @param array $spec Field spec from settings_schema().
	 * @return string|null Winning constant name, or null.
	 */
	public static function constant_source( array $spec ): ?string {
		// A field can also be pinned by a wp-config.php GLOBAL rather than a
		// constant -- $memcached_servers is the de-facto standard for Memcached
		// the way WP_REDIS_* is for Redis, and hosts write it. It is checked
		// first because a site that sets it means it; `global_source` names the
		// variable and the element to read. (#398)
		$global = self::global_source( $spec );
		if ( null !== $global ) {
			return $global;
		}

		$pair_only = (array) ( $spec['constants_pair_only'] ?? array() );
		foreach ( (array) ( $spec['constants'] ?? array() ) as $name ) {
			if ( ! is_string( $name ) || '' === $name || ! defined( $name ) ) {
				continue;
			}
			// Named in `constants_pair_only`, this constant answers for the
			// field ONLY in its array form, where it carries both halves of a
			// credential. A username field reading a plain-string
			// WP_REDIS_PASSWORD would otherwise authenticate with the password
			// as the username.
			if ( in_array( $name, $pair_only, true ) && ! is_array( constant( $name ) ) ) {
				continue;
			}
			/*
			 * A legacy name kept only for backward compatibility, valid while
			 * another constant holds a particular value. XSPEED_OC_PORT used to
			 * serve BOTH backends; Memcached fields still read it so an install
			 * configured before the split keeps working -- but only when
			 * Memcached is actually the backend, or a Redis site would show the
			 * Redis port in its Memcached field. (#398)
			 */
			$when = (array) ( $spec['constants_when'] ?? array() );
			if ( isset( $when[ $name ] ) ) {
				$gate = $when[ $name ];
				$on   = $gate['constant'] ?? '';
				/*
				 * Resolved through the same filter the rest of the module uses,
				 * not `defined()` alone: on a host where wp-config.php is
				 * read-only the backend lives in the sidecar and no constant is
				 * defined at all. Reading only the constant there rejected the
				 * legacy name, so the panel showed the default host while the
				 * drop-in -- which does consult the sidecar -- used the real
				 * one. Panel and runtime disagreeing is the bug this change
				 * exists to remove. (#398)
				 */
				$actual = defined( $on ) ? constant( $on ) : null;

				/**
				 * Filter: xspeed_constant_gate_value
				 *
				 * @param mixed  $actual Value of the gating constant, or null.
				 * @param string $on     Gating constant name.
				 */
				$actual = apply_filters( 'xspeed_constant_gate_value', $actual, $on );
				$want   = $gate['is'] ?? null;
				/*
				 * `case_insensitive` is for gates on another plugin's
				 * convention that is read that way at its source: Redis
				 * Object Cache matches WP_REDIS_SCHEME with strcasecmp(), so
				 * `UNIX` is a socket there and has to be one here. (#566)
				 */
				$match = ! empty( $gate['case_insensitive'] ) && is_string( $actual ) && is_string( $want )
					? 0 === strcasecmp( $actual, $want )
					: $actual === $want;
				if ( ! $match ) {
					continue;
				}
			}
			return $name;
		}
		return null;
	}

	/**
	 * The wp-config.php GLOBAL pinning this field, as a display name, or null.
	 *
	 * Declared as `global_source => [ 'var' => 'memcached_servers', 'path' =>
	 * [ 0, 0 ] ]` — the variable name plus the path to the element this field
	 * reads. Returned in `$var` form ("$memcached_servers") because that is
	 * what the panel shows and what the reader types into a search box.
	 *
	 * Memcached has no constant convention the way Redis has WP_REDIS_*; the
	 * global IS the convention, used by W3TC and the Memcached Object Cache
	 * drop-in alike, and hosts write it. Without this the drop-in honoured it
	 * while the panel did not -- the same two-truths bug this change closes
	 * for Redis. (#398)
	 */
	public static function global_source( array $spec ): ?string {
		$decl = $spec['global_source'] ?? null;
		if ( ! is_array( $decl ) || empty( $decl['var'] ) ) {
			return null;
		}
		return null === self::global_value( $spec ) ? null : '$' . (string) $decl['var'];
	}

	/**
	 * The value a `global_source` field resolves to, or null when the global is
	 * absent or does not carry the declared path.
	 *
	 * @return mixed|null
	 */
	private static function global_value( array $spec ) {
		$decl = $spec['global_source'] ?? null;
		if ( ! is_array( $decl ) || empty( $decl['var'] ) ) {
			return null;
		}
		$var = (string) $decl['var'];
		if ( ! array_key_exists( $var, $GLOBALS ) ) {
			return null;
		}
		$value = $GLOBALS[ $var ];

		/*
		 * A `reader` names a function that knows the global's real shape, for a
		 * convention a fixed path cannot express. $memcached_servers ships in
		 * two forms -- a [host, port] pair and a "host:port" string under a
		 * `default` key -- and walking `[0][0]` reads the second as the whole
		 * string, or misses it entirely. The drop-in has to answer identically,
		 * so both call the same function rather than each carrying a walker.
		 * (#398)
		 */
		$reader = $decl['reader'] ?? null;
		if ( null !== $reader ) {
			if ( ! is_callable( $reader ) ) {
				return null;
			}
			$slot = (int) ( $decl['slot'] ?? 0 );
			$pair = $reader( $value );
			return is_array( $pair ) && isset( $pair[ $slot ] ) ? $pair[ $slot ] : null;
		}

		foreach ( (array) ( $decl['path'] ?? array() ) as $step ) {
			if ( ! is_array( $value ) || ! array_key_exists( $step, $value ) ) {
				return null;
			}
			$value = $value[ $step ];
		}
		// An array here means the path did not reach a scalar -- a malformed
		// $memcached_servers, say. Treat it as absent rather than coercing it
		// to the string "Array" the way the Redis password bug once did.
		return is_array( $value ) ? null : $value;
	}

	/**
	 * The constant that EFFECTIVELY pins a field, or null.
	 *
	 * `constant_source()` answers "is a constant defined for this field";
	 * this answers "does that constant still win", which is the question every
	 * caller actually has. They differ for one reason: an admin can
	 * deliberately override a pinned field (DESIGN.md §24.36), after which the
	 * constant is shadowed by our own and the field behaves normally again.
	 *
	 * Read/lock/refuse paths all go through here, so an override cannot be
	 * honoured in one place and ignored in another. (#398)
	 *
	 * @param string $slug Module slug.
	 * @param string $key  Field key.
	 * @param array  $spec Field spec from settings_schema().
	 */
	public static function effective_constant( string $slug, string $key, array $spec ): ?string {
		return self::effective_constant_in( get_option( self::OVERRIDE_OPTION, array() ), $slug, $key, $spec );
	}

	/**
	 * effective_constant() against an override list the caller already read.
	 *
	 * read_plan() resolves every field of a schema in one go. Reading the
	 * list once for the whole schema instead of once per field took about
	 * 220 option reads off every uncached page (#1028).
	 *
	 * @param mixed  $overrides The stored override list.
	 * @param string $slug      Module slug.
	 * @param string $key       Field key.
	 * @param array  $spec      Field spec from settings_schema().
	 */
	private static function effective_constant_in( $overrides, string $slug, string $key, array $spec ): ?string {
		if ( self::is_overridden_in( $overrides, $slug, $key ) ) {
			return null;
		}

		/*
		 * A HOST define outranks one we wrote ourselves, whatever order the
		 * schema lists them in. Ours is not a lock -- it is only where the
		 * drop-in can read the option row -- so letting it win meant a host
		 * that added or ROTATED a define after we had written ours was ignored
		 * for good, with nothing on screen to say so. The site kept using our
		 * stale snapshot until someone happened to save in the panel.
		 *
		 * Deliberate overrides are unaffected: is_overridden() has already
		 * returned above, which is the one case where an admin has asked for
		 * our value to win. (#398)
		 */
		$constant = self::constant_source( $spec );
		if ( null !== $constant && in_array( $constant, self::self_written_constants(), true ) ) {
			$foreign = self::foreign_constant( $slug, $key );
			if ( null !== $foreign ) {
				return $foreign;
			}
		}
		return $constant;
	}

	/**
	 * Option key holding the fields an admin deliberately took back from
	 * wp-config.php. Kept OUTSIDE the module's settings row so a schema-driven
	 * save can never drop it, and so it survives a module version migration.
	 */
	private const OVERRIDE_OPTION = 'xspeed_overridden_constants';

	/**
	 * True while update() is settling overrides at the end of a save.
	 *
	 * A save PROMOTES an overridden field: the typed value is written into the
	 * module's own constants and the override then lifts. That lift fires
	 * `xspeed_setting_override_changed` like any other, so a listener that
	 * rewrites config on a revert would run here too -- resolving the host's
	 * constant again and erasing the define the save had just written, undoing
	 * the edit with a success message on screen. Listeners check this to tell
	 * "handed back to the host" from "promoted into our own block". (#398)
	 *
	 * Keyed by module slug, never a single global: saving module A must not
	 * silence a revert that A's own save handler performs on module B. A bare
	 * flag would swallow it as a promotion and leave our define in place --
	 * the panel-revert no-op, reintroduced through a side door.
	 *
	 * @var array<string,bool>
	 */
	private static array $promoting = array();

	/** @see self::$promoting */
	public static function is_promoting( string $slug ): bool {
		return ! empty( self::$promoting[ $slug ] );
	}

	/**
	 * Has an admin deliberately overridden this constant-pinned field?
	 *
	 * Overriding is a considered act: the panel states that the host set the
	 * value and that overriding shadows their future changes, and only then
	 * unlocks the field (DESIGN.md §24.36). Once taken, the field behaves like
	 * any other -- editable, stored in the option row, and exempt from the
	 * enable() guard that otherwise protects a host's define. (#398)
	 */
	public static function is_overridden( string $slug, string $key ): bool {
		return self::is_overridden_in( get_option( self::OVERRIDE_OPTION, array() ), $slug, $key );
	}

	/**
	 * is_overridden() against an override list the caller already read.
	 *
	 * @param mixed  $all  The stored override list.
	 * @param string $slug Module slug.
	 * @param string $key  Field key.
	 */
	private static function is_overridden_in( $all, string $slug, string $key ): bool {
		if ( ! is_array( $all ) || ! in_array( $key, (array) ( $all[ $slug ] ?? array() ), true ) ) {
			return false;
		}

		// An override only means something while a FOREIGN constant is actually
		// pinning the field. Two ways the entry goes stale, both silent:
		//
		//  - The host removes their define. There is nothing left to override,
		//    and a lingering entry would disable the lock the moment they put
		//    it back -- the field would stay editable with nothing on screen
		//    saying why.
		//  - enable() writes our own XSPEED_OC_* copy of the admin's value. If
		//    that counted as "still overriding", Revert would hand the field to
		//    our own snapshot instead of back to the host, and the row would
		//    name a constant xSpeed wrote rather than the one being displaced.
		//
		// So the override is scoped to a foreign constant being present. (#398)
		return null !== self::foreign_constant( $slug, $key );
	}

	/**
	 * The constant pinning this field that xSpeed did not write itself.
	 *
	 * Our own `XSPEED_*` defines are ours to rewrite and never something an
	 * admin needs protecting from; only somebody else's define -- the host's
	 * `WP_REDIS_*` -- is what an override displaces. (#398)
	 */
	public static function foreign_constant( string $slug, string $key ): ?string {
		$module = Module_Registry::get( $slug );
		if ( ! $module ) {
			return null;
		}
		// Only the field's constants are read, and read_plan() asks this for
		// each pinned field: no labels to translate.
		$spec = self::runtime_schema( $module )[ $key ] ?? null;
		if ( ! is_array( $spec ) ) {
			return null;
		}
		$ours = self::self_written_constants();
		foreach ( (array) ( $spec['constants'] ?? array() ) as $name ) {
			/*
			 * Ownership is decided by WHERE the define sits, not by its name --
			 * the same rule our_constants() implements. Skipping every
			 * `XSPEED_*` by prefix got the hand-pasted case backwards: a user
			 * who pastes our snippet themselves owns those defines, and
			 * treating them as ours let wp_config_block() emit a SECOND define
			 * of the same constant inside our block. PHP then warns
			 * "already defined" on every request, the user's value wins because
			 * it came first, and the panel shows ours. (#398)
			 */
			if ( ! is_string( $name ) || in_array( $name, $ours, true ) ) {
				continue;
			}
			/*
			 * WP_CACHE_KEY_SALT is not a foreign authority to displace ours
			 * (#430). Unlike WP_REDIS_PREFIX, it is not a host declaration of
			 * the cache namespace -- it is WordPress's own cache-uniqueness
			 * salt, present on nearly every install and usually random. Treating
			 * it as one made effective_constant() prefer a random WordPress salt
			 * over the correct XSPEED_OC_SALT that xCloud writes beside it, so
			 * every write landed outside the ACL namespace (NOPERM). Mirrors the
			 * drop-in's salt resolution so panel and runtime agree.
			 */
			if ( 'WP_CACHE_KEY_SALT' === $name ) {
				continue;
			}
			$single = self::constant_source( array( 'constants' => array( $name ) ) + $spec );
			if ( null !== $single ) {
				return $single;
			}
		}
		return null;
	}

	/**
	 * Is this field listed in the override option, regardless of whether a
	 * constant is currently pinning it?
	 *
	 * `is_overridden()` asks the question callers usually mean -- "is this
	 * override doing anything right now" -- which is false once the constant
	 * it displaced is gone. This is the raw list membership, for the two places
	 * that manage the list itself.
	 */
	private static function has_override_entry( string $slug, string $key ): bool {
		$all = get_option( self::OVERRIDE_OPTION, array() );
		return is_array( $all ) && in_array( $key, (array) ( $all[ $slug ] ?? array() ), true );
	}

	/**
	 * Every overridden field for a module.
	 *
	 * @return string[]
	 */
	public static function overridden_keys( string $slug ): array {
		$all = get_option( self::OVERRIDE_OPTION, array() );
		if ( ! is_array( $all ) ) {
			return array();
		}
		return array_values( array_filter( (array) ( $all[ $slug ] ?? array() ), 'is_string' ) );
	}

	/**
	 * Take a pinned field back, or hand it to the constant again.
	 *
	 * Reverting deliberately leaves the stored value in place: the constant
	 * outranks it the moment the override lifts, so the row is inert, and
	 * keeping it means a second override does not start from a blank box.
	 *
	 * @param bool $on True to override, false to revert.
	 */
	public static function set_override( string $slug, string $key, bool $on ): void {
		$module = Module_Registry::get( $slug );
		if ( ! $module || ! array_key_exists( $key, $module->settings_schema() ) ) {
			return;
		}
		// Backstop for callers that did not ask configure_refusal() first.
		// Only taking a field over is gated: dropping the entry is also how a
		// save promotes its own values, and revert() checks for itself. (#920)
		if ( $on && null !== self::configure_refusal( $slug, $key ) ) {
			return;
		}
		// Seed the option row from the value currently in force, BEFORE the
		// override lifts. Without this the field falls back to its schema
		// default the moment it unlocks -- so an admin who took the field over
		// to tweak the host would find it silently reset to 127.0.0.1, and a
		// save would write that. Take-over means "carry on from here", not
		// "start again". Skipped when a row already exists, so a second
		// override still resumes from what was last typed. (#398)
		if ( $on && ! self::has_override_entry( $slug, $key ) ) {
			$stored = get_option( self::option_key( $slug ), array() );
			if ( ! is_array( $stored ) ) {
				$stored = array();
			}
			if ( ! array_key_exists( $key, $stored ) ) {
				$spec     = $module->settings_schema()[ $key ];
				$constant = self::constant_source( $spec );
				if ( null !== $constant ) {
					$stored[ $key ] = self::coerce( self::constant_value( $key, $constant, $spec ), $spec );
					if ( 'secret' === ( $spec['type'] ?? '' ) ) {
						$stored[ $key ] = self::encrypt_for_storage( (string) $stored[ $key ] );
					}
					// Stamp the version this row was written against. Without it
					// run_migrations() sees a row with no `_version`, reads that
					// as 0.0.0, and replays EVERY migration over data that never
					// held a pre-migration shape -- a seed is not an upgrade.
					if ( ! isset( $stored['_version'] ) ) {
						$stored['_version'] = $module->version();
					}
					update_option( self::option_key( $slug ), $stored );
				}
			}
		}

		$all = get_option( self::OVERRIDE_OPTION, array() );
		if ( ! is_array( $all ) ) {
			$all = array();
		}
		$keys = array_values( array_filter( (array) ( $all[ $slug ] ?? array() ), 'is_string' ) );

		if ( $on ) {
			if ( ! in_array( $key, $keys, true ) ) {
				$keys[] = $key;
			}
		} else {
			$keys = array_values( array_diff( $keys, array( $key ) ) );
		}

		if ( empty( $keys ) ) {
			unset( $all[ $slug ] );
		} else {
			$all[ $slug ] = $keys;
		}
		update_option( self::OVERRIDE_OPTION, $all );

		/**
		 * A field's ownership just changed hands.
		 *
		 * A module that writes its own constants into wp-config.php has to act
		 * here, or a revert is a dead end: Object_Cache's enable() emits the
		 * admin's overridden value as XSPEED_OC_*, which outranks the host's
		 * define, so dropping the override entry alone leaves the field pinned
		 * to our stale snapshot with no route back. The listener rewrites its
		 * block from the settings as they now resolve. (#398)
		 *
		 * @param string $slug Module slug.
		 * @param string $key  Field key.
		 * @param bool   $on   True when taken over, false when handed back.
		 */
		do_action( 'xspeed_setting_override_changed', $slug, $key, $on );
	}

	/**
	 * Hand a field back to the host's constant, completely.
	 *
	 * `set_override( ..., false )` only drops the override entry, which is
	 * enough when the constant that pinned the field is someone else's. It is
	 * NOT enough once we have written our own define: ours outranks the host's,
	 * so the field keeps our stale value, a later credential rotation is
	 * ignored for good, and the panel's "you can revert at any time" is a lie.
	 * The CLI already did the full hand-back inline; REST did not, so the
	 * button in the panel was a no-op on exactly the sites this matters on.
	 * One implementation, both callers. (#398)
	 *
	 * Returns the host constant the field was handed back to, or a WP_Error
	 * when there is nothing to hand it back TO -- reverting onto our own define
	 * would rewrite the same value into our own block and report success over a
	 * no-op, which is the behaviour this replaces.
	 *
	 * @return string|\WP_Error Foreign constant name, or an error.
	 */
	public static function revert( string $slug, string $key ) {
		$refusal = self::configure_refusal( $slug, $key );
		if ( null !== $refusal ) {
			return $refusal;
		}
		$module = Module_Registry::get( $slug );
		if ( ! $module || ! array_key_exists( $key, $module->settings_schema() ) ) {
			return new \WP_Error(
				'xspeed_unknown_setting',
				sprintf(
					/* translators: %s: setting key. */
					__( 'Unknown setting: %s', 'xspeed' ),
					$key
				),
				array( 'status' => 400 )
			);
		}

		$foreign = self::foreign_constant( $slug, $key );
		if ( null === $foreign ) {
			return new \WP_Error(
				'xspeed_nothing_to_revert',
				sprintf(
					/* translators: %s: setting key. */
					__( '"%s" is not set in wp-config.php by your host, so there is nothing to revert to. Set it to the value you want instead.', 'xspeed' ),
					$key
				),
				array( 'status' => 409 )
			);
		}

		self::set_override( $slug, $key, false );

		/*
		 * Drop our stored value as well as the override entry. Leaving the row
		 * in place is what kept our define being re-emitted on the next block
		 * write, so the field never actually returned to the host. The
		 * `xspeed_setting_override_changed` action fired by set_override() is
		 * what rewrites the block from the settings as they now resolve.
		 */
		$row = get_option( self::option_key( $slug ), array() );
		if ( is_array( $row ) && array_key_exists( $key, $row ) ) {
			unset( $row[ $key ] );
			update_option( self::option_key( $slug ), $row );
		}

		return $foreign;
	}

	/**
	 * A constant's value as this field should read it.
	 *
	 * Almost always the constant verbatim. The exception is a constant that
	 * carries a credential PAIR in one define -- managed hosts provisioning
	 * Redis ACL users ship
	 *
	 *     define( 'WP_REDIS_PASSWORD', array( 'acl_user', 's3cret' ) );
	 *
	 * and casting that to string yields "Array" plus a notice, so the site
	 * authenticates with garbage. A field says which half it wants by
	 * declaring `constant_pair => 'user'|'password'`; the split is positional
	 * so an associative pair works too. Declared in the schema rather than
	 * keyed off field names, so the next module with a paired credential
	 * inherits it. (#398)
	 *
	 * @param string $key      Schema field key (for context in filters).
	 * @param string $constant Winning constant name.
	 * @param array  $spec     Field spec from settings_schema().
	 * @return mixed
	 */
	private static function constant_value( string $key, string $constant, array $spec ) {
		// A `$`-prefixed source is a wp-config global, not a constant.
		$value = 0 === strpos( $constant, '$' )
			? self::global_value( $spec )
			: constant( $constant );
		/*
		 * A constant whose value is not the field's value as it stands: an
		 * array such as WP_REDIS_SSL_CONTEXT, or a name such as
		 * WP_REDIS_CLUSTER whose presence means a setting. The field names a
		 * reader that takes the constant's name and value; the drop-in calls
		 * the same reader, so the panel and the runtime agree. (#938)
		 */
		if ( isset( $spec['constant_reader'] ) && is_callable( $spec['constant_reader'] ) && 0 !== strpos( $constant, '$' ) ) {
			return call_user_func( $spec['constant_reader'], $constant, $value );
		}
		$part  = $spec['constant_pair'] ?? '';

		if ( ! is_array( $value ) || ( 'user' !== $part && 'password' !== $part ) ) {
			return $value;
		}

		// Only scalars: a nested array would stringify to "Array" plus a PHP
		// warning, so the site would authenticate with that literal. Dropping
		// non-scalars means a malformed define reads as absent rather than as
		// a wrong credential.
		$parts = array_values( array_filter( $value, 'is_scalar' ) );
		if ( 'user' === $part ) {
			// A one-element array is a password with no ACL user.
			return count( $parts ) > 1 ? (string) $parts[0] : '';
		}
		return (string) ( count( $parts ) > 1 ? $parts[1] : ( $parts[0] ?? '' ) );
	}

	/**
	 * Where each of a module's settings actually came from.
	 *
	 * Returns one entry per schema field:
	 *   [ 'source' => 'constant'|'db'|'default', 'constant' => ?string ]
	 *
	 * One map feeds every surface that has to be honest about provenance --
	 * the panel's read-only indicator, `wp xspeed objcache status`, and the
	 * refusal message when a write targets a pinned field -- so they cannot
	 * drift apart. (#398)
	 *
	 * @return array<string,array{source:string,constant:?string}>
	 */
	/**
	 * Constant names xSpeed wrote itself, as opposed to ones the host defined.
	 *
	 * Ownership is decided by WHERE the define sits -- inside our fenced block
	 * in wp-config.php, or anywhere else -- never by its name. A user who
	 * pastes our snippet by hand ends up with `XSPEED_OC_*` defines that are
	 * theirs, not ours, and must not be silently rewritten.
	 *
	 * Filterable so a module that owns constants can answer for itself without
	 * this class having to know about it.
	 *
	 * @return string[]
	 */
	/**
	 * The constant that BLOCKS writing this field, or null when it is writable.
	 *
	 * Same resolution as effective_constant(), minus the constants xSpeed
	 * wrote itself: those are this plugin's own storage, so a save rewrites
	 * them rather than being refused. Only a define somebody else put in
	 * wp-config.php makes a field read-only.
	 *
	 * Read paths keep using effective_constant() -- what the site RUNS on is
	 * the winning constant either way; this only answers "may the panel write
	 * here". (#398)
	 *
	 * @param array $spec Field spec from settings_schema().
	 */
	public static function write_blocking_constant( string $slug, string $key, array $spec ): ?string {
		$constant = self::effective_constant( $slug, $key, $spec );
		if ( null === $constant ) {
			return null;
		}
		return in_array( $constant, self::self_written_constants(), true ) ? null : $constant;
	}

	public static function self_written_constants(): array {
		$names = array();
		if ( class_exists( '\\XSpeed\\Object_Cache' ) ) {
			$names = \XSpeed\Object_Cache::our_constants();
		}

		/**
		 * Filter: xspeed_self_written_constants
		 *
		 * @param string[] $names Constant names xSpeed wrote into wp-config.php.
		 */
		return (array) apply_filters( 'xspeed_self_written_constants', $names );
	}

	public static function origins( string $slug ): array {
		$module = Module_Registry::get( $slug );
		if ( ! $module ) {
			return array();
		}
		$stored = get_option( self::option_key( $slug ), array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$origins = array();
		$ours    = self::self_written_constants();
		foreach ( $module->settings_schema() as $key => $spec ) {
			$constant = self::effective_constant( $slug, $key, $spec );
			/*
			 * A constant WE wrote is not a lock. It is this module's own
			 * storage -- wp-config.php is simply where the drop-in can read it
			 * before WordPress loads -- so the field stays editable and saving
			 * rewrites it.
			 *
			 * Reporting it as 'constant' is what made enabling the object cache
			 * lock its own settings screen, tell the user seven fields were
			 * "set in wp-config.php" when they had never opened that file, and
			 * leave the take-it-back control unable to unlock anything. (#398)
			 */
			if ( null !== $constant && in_array( $constant, $ours, true ) ) {
				$origins[ $key ] = array(
					'source'     => 'db',
					'constant'   => null,
					'overriding' => self::foreign_constant( $slug, $key ),
				);
				continue;
			}
			if ( null !== $constant ) {
				$origins[ $key ] = array(
					'source'     => 'constant',
					'constant'   => $constant,
					'overriding' => null,
				);
				continue;
			}
			$managed = self::managed( $slug, $key );
			if ( null !== $managed ) {
				$origins[ $key ] = array(
					'source'     => 'managed',
					'constant'   => null,
					'overriding' => null,
					'managed_by' => $managed['by'],
				);
				continue;
			}
			// An overridden field reports its real source -- the option row --
			// but still names the constant it is shadowing, so the panel can
			// say WHAT is being overridden and offer to hand it back. Without
			// this the row is indistinguishable from a field no constant ever
			// touched. (#398)
			$origins[ $key ] = array(
				'source'     => array_key_exists( $key, $stored ) ? 'db' : 'default',
				'constant'   => null,
				'overriding' => self::foreign_constant( $slug, $key ),
			);
		}
		return $origins;
	}

	/**
	 * Field keys this module cannot persist because a constant pins them.
	 *
	 * @return string[]
	 */
	public static function locked_keys( string $slug ): array {
		$module = Module_Registry::get( $slug );
		if ( ! $module ) {
			return array();
		}
		$locked = array();
		foreach ( $module->settings_schema() as $key => $spec ) {
			if ( null !== self::write_blocking_constant( $slug, $key, $spec ) ) {
				$locked[] = $key;
			}
		}
		return $locked;
	}

	/**
	 * The subset of an incoming patch that targets constant-pinned fields.
	 *
	 * Callers use this to fail loudly. Writing such a key would persist a row
	 * that get() will never read back -- the worst outcome for an automation,
	 * which reports success and changes nothing. (#398)
	 *
	 * Only a key whose submitted value DIFFERS from the resolved one counts. The
	 * dashboard saves a panel by posting every field it rendered, so a pinned
	 * field rides along in the patch on every save; treating that echo as an
	 * attempted write would 409 the whole request and make the panel
	 * unsaveable on exactly the host-provisioned site this feature exists for.
	 * An echo of the effective value asks for no change, so it is allowed
	 * through and dropped harmlessly by update(). (#398)
	 *
	 * @param array<string,mixed> $input Proposed settings patch.
	 * @return array<string,string> Field key => winning constant name.
	 */
	public static function locked_in_input( string $slug, array $input ): array {
		$module = Module_Registry::get( $slug );
		if ( ! $module ) {
			return array();
		}
		$resolved = self::get( $slug );
		$public   = self::get_public( $slug );
		$hits     = array();
		foreach ( $module->settings_schema() as $key => $spec ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$constant = self::write_blocking_constant( $slug, $key, $spec );
			if ( null === $constant ) {
				continue;
			}

			// Compare against the coerced form, so 6379 and "6379" from a JSON
			// body agree, and against the MASKED form too: a secret's effective
			// value never leaves the server, so the client can only ever echo
			// the mask it was given.
			[ $coerced ] = self::validate_field( $input[ $key ], $spec );
			$submitted   = $input[ $key ];
			$echoes      = ( $coerced === ( $resolved[ $key ] ?? null ) )
				|| ( is_string( $submitted ) && $submitted === ( $public[ $key ] ?? null ) )
				|| ( self::is_secret_field( $key, $spec ) && is_string( $submitted ) && self::is_masked_secret( $submitted ) );

			if ( ! $echoes ) {
				$hits[ $key ] = $constant;
			}
		}
		return $hits;
	}

	/**
	 * Validate input against the module's schema, merge over stored values,
	 * and persist. Returns the final clean array. Unknown keys are stripped
	 * silently. Out-of-range / wrong-type values fall back to the previous
	 * stored value (or default).
	 */
	public static function update( string $slug, array $input ): array {
		$module = Module_Registry::get( $slug );
		if ( ! $module ) {
			return array();
		}
		$schema  = $module->settings_schema();
		$current = self::get( $slug );
		// The row as stored, for the fields an add-on manages: get() reports
		// the managed value, and the row must keep the customer's own.
		$raw = get_option( self::option_key( $slug ), array() );
		$raw = is_array( $raw ) ? $raw : array();

		// An MCP agent must not silently rewrite credentials OR the connection
		// that decides which backend WordPress trusts — repointing the
		// Cloudflare or object-cache backend at an attacker endpoint — unless the
		// connection was explicitly granted the `configure` scope. #116 gated
		// only secret-typed fields, which let a write-only token change the Redis
		// host/port/database and repoint the cache; is_configure_field() closes
		// that by covering the connection fields too. Stripped here so every
		// write path (the update_settings tool AND run_command → CLI) is covered
		// at one choke point. The tool handler surfaces the refusal. (#116, #920)
		if ( self::mcp_write_blocked() ) {
			foreach ( $schema as $key => $spec ) {
				if ( self::is_configure_field( $key, $spec ) ) {
					unset( $input[ $key ] );
				}
			}
		}

		// Backstop for a write path that did not run save()'s `network` check:
		// these settings land in files every site of the network reads.
		if ( ! self::network_write_allowed( $slug ) ) {
			$input = array();
		}

		// Consent belongs to the site owner. An MCP call, whatever its scope,
		// may withdraw it but never grant it: switching usage analytics on
		// sends data off the site on the owner's behalf. Same choke point, so
		// update_settings, `settings update` and any later route are covered.
		foreach ( self::consent_grants_in( $slug, $input ) as $key ) {
			unset( $input[ $key ] );
		}

		// What get_public() hid. A client that sends back the hidden form (a
		// settings export imported again) is echoing, not setting a value.
		$hidden = array();
		if ( method_exists( $module, 'redact_public' ) ) {
			foreach ( self::get_public( $slug ) as $key => $shown ) {
				if ( is_string( $shown ) && array_key_exists( $key, $current ) && is_scalar( $current[ $key ] ) && $shown !== (string) $current[ $key ] ) {
					$hidden[ $key ] = $shown;
				}
			}
		}

		$clean = $current;
		foreach ( $schema as $key => $spec ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			if ( isset( $hidden[ $key ] ) && is_string( $input[ $key ] ) && $hidden[ $key ] === $input[ $key ] && '' !== $input[ $key ] ) {
				continue;
			}
			// A constant pins this field, so the write cannot take effect. Drop
			// it rather than storing a row get() will never read. REST and CLI
			// call locked_in_input() first and refuse the request outright with
			// the constant's name; this is the choke-point backstop for any
			// caller that reaches update() directly. (#398)
			if ( null !== self::write_blocking_constant( $slug, $key, $spec ) ) {
				continue;
			}
			// Held by an add-on: the write cannot take effect while it is.
			// REST and CLI refuse it first (managed_in_input()); this is the
			// backstop for callers that reach update() directly.
			if ( null !== self::managed( $slug, $key ) ) {
				continue;
			}
			// A secret field whose incoming value is the masked placeholder means
			// the client is echoing back what get_public() sent, not setting a new
			// credential — keep the stored value so an unrelated save on the same
			// panel never wipes the key. An empty value is NOT a mask echo: it's a
			// deliberate clear and flows through to remove the credential. (#115)
			if ( self::is_secret_field( $key, $spec ) && self::is_masked_secret( (string) $input[ $key ] ) ) {
				continue;
			}
			[ $value, $valid ] = self::validate_field( $input[ $key ], $spec );
			if ( $valid ) {
				$clean[ $key ] = $value;
			}
			// Invalid → keep $current[$key]. We do not throw; REST layer can
			// add its own strict-mode validation that 400s on invalid input.
		}

		// Carry through out-of-schema keys the module explicitly preserves when
		// they arrive in the INPUT — not only when already stored. Otherwise a
		// caller that routes through update() to SET a preserved key (e.g. a
		// migration/profile writing `mobile_separate_review`) has it silently
		// stripped, because it isn't in $current yet. (FBS-83144)
		$stored_only = $module->stored_only_keys();
		foreach ( $module->preserved_keys() as $key ) {
			if ( array_key_exists( $key, $input ) && ! in_array( $key, $stored_only, true ) ) {
				$clean[ $key ] = $input[ $key ];
			}
		}

		// Change annotation (issue #45): every real mutation — from the UI,
		// REST, CLI, or an MCP agent — lands in the activity log with the
		// old→new diff and its source channel, so the dashboard can tell the
		// causal story ("expiry raised → hit ratio climbed").
		//
		// $clean holds plaintext secrets (carried from $current, which get()
		// decrypts, or freshly validated). Log + diff BEFORE encrypting, so the
		// change annotation compares like-for-like (log_changes redacts secret
		// values by key anyway). The encrypted copy is persisted below. (#115)
		//
		// Pass the FULL schema, not just its keys — log_changes() needs each
		// field's `label` to write "Disable Dashicons on Frontend" instead of
		// `disable_dashicons_frontend`. The schema was already in scope here
		// and was simply being discarded. (#88)
		self::log_changes( $slug, $current, $clean, $schema );

		// Encrypt at rest ONLY fields explicitly typed `secret`. This must match
		// coerce(), which decrypts only for `type === 'secret'` — encrypting a
		// merely name-matched `string` field (a credential a module author typed
		// as string) would store ciphertext that the string coercer then hands
		// back verbatim, breaking the engine. Such fields are still masked and
		// write-preserved via the broader is_secret_field() (masking a plaintext
		// is always safe); they just aren't encrypted until retyped to `secret`.
		$stored = $clean;
		foreach ( $schema as $key => $spec ) {
			// A constant-pinned field never enters the option row. $clean carries
			// its resolved value so the engine and the activity diff see the real
			// config, but persisting it would copy a wp-config credential into the
			// database -- exactly what sourcing it from a constant avoids -- and
			// leave a stale row behind if the constant later changes. (#398)
			if ( null !== self::write_blocking_constant( $slug, $key, $spec ) ) {
				unset( $stored[ $key ] );
				continue;
			}
			// A managed field keeps whatever the customer stored, or stays
			// absent. Writing the managed value would leave the field held
			// after the add-on lets go.
			if ( null !== self::managed( $slug, $key ) ) {
				if ( array_key_exists( $key, $raw ) ) {
					$stored[ $key ] = $raw[ $key ];
				} else {
					unset( $stored[ $key ] );
				}
				continue;
			}
			if ( 'secret' === ( $spec['type'] ?? '' ) ) {
				$stored[ $key ] = self::encrypt_for_storage( (string) ( $stored[ $key ] ?? '' ) );
			}
		}
		$stored['_version'] = $module->version();
		update_option( self::option_key( $slug ), $stored );

		/**
		 * Settings for this module were just saved.
		 *
		 * A module whose runtime reads the config before WordPress loads --
		 * the object-cache drop-in does -- mirrors the saved values into its
		 * own store HERE, so the panel, the CLI and the runtime cannot
		 * disagree. Without this a save reported success while the drop-in
		 * kept using the previous value. (#398)
		 *
		 * @param string              $slug  Module slug.
		 * @param array<string,mixed> $clean The settings as persisted.
		 */
		do_action( 'xspeed_settings_saved', $slug, $clean );

		// An override is a single edit, not a new permanent home for the value.
		// The admin unlocked the field, typed, and saved; the value now belongs
		// in wp-config.php beside the one it displaced, and the field goes back
		// to being locked -- reading OUR constant instead of the host's.
		//
		// Lifting it here rather than leaving it standing is what keeps the
		// model honest. A standing override means the option row is the source
		// of truth for that field, and a row cannot be read by the drop-in,
		// which loads before WordPress. Promote to a constant and the panel,
		// the CLI and the runtime agree again. (#398)
		$settled = array();
		foreach ( array_keys( $input ) as $key ) {
			if ( isset( $schema[ $key ] ) && self::is_overridden( $slug, $key ) ) {
				$settled[ $key ] = $clean[ $key ] ?? null;
			}
		}
		if ( ! empty( $settled ) ) {
			/**
			 * Overridden fields were just saved and are about to re-lock.
			 *
			 * A module that owns constants in wp-config.php writes them HERE,
			 * while the values are still to hand -- once the override lifts,
			 * get() reads the displaced constant again and the typed value is
			 * gone. Passed explicitly for that reason rather than left to be
			 * re-read. (#398)
			 *
			 * @param string              $slug   Module slug.
			 * @param array<string,mixed> $values Field key => value just saved.
			 */
			do_action( 'xspeed_settings_promote_to_config', $slug, $settled );

			// Flagged so an override_changed listener can tell this lift --
			// which promotes the value into our own block -- from a genuine
			// hand-back to the host. See self::$promoting.
			self::$promoting[ $slug ] = true;
			try {
				foreach ( array_keys( $settled ) as $key ) {
					self::set_override( $slug, $key, false );
				}
			} finally {
				unset( self::$promoting[ $slug ] );
			}

			// Keep the saved values in the option row for THIS request. The
			// constant the module just wrote is in wp-config.php but not
			// defined in the running process -- constants are read at boot --
			// so get() would resolve back to the displaced value and hand the
			// caller a response showing the change had not happened. The row is
			// inert from the next request on, when the new constant loads and
			// outranks it. (#398)
			$row = get_option( self::option_key( $slug ), array() );
			if ( is_array( $row ) ) {
				$carry = $settled;
				foreach ( array_keys( $carry ) as $key ) {
					// Same encryption the main persist path applies -- this row
					// is short-lived but it is still the options table.
					if ( 'secret' === ( $schema[ $key ]['type'] ?? '' ) ) {
						$carry[ $key ] = self::encrypt_for_storage( (string) $carry[ $key ] );
					}
				}
				update_option( self::option_key( $slug ), array_merge( $row, $carry ) );
			}
		}

		// Return the PUBLIC view: real non-secret values, masked secrets. This
		// is the REST/CLI/MCP response, so it must never carry credentials. (#115)
		return self::get_public( $slug );
	}

	/**
	 * The public, safe-to-serialize view of a module's settings: identical to
	 * get() except every secret field is replaced by a masked hint (first/last
	 * few chars, never the middle). This is what the REST GET handler, the MCP
	 * read tools, and the dashboard bootstrap payload return — get() itself
	 * stays plaintext for the engine.
	 *
	 * @return array<string,mixed>
	 */
	/**
	 * Settings as stored, with schema defaults filled in and constants ignored.
	 *
	 * The read-back companion to get(): same shape, but it never lets a
	 * constant outrank the option row. See get_public()'s `$stored_only`.
	 *
	 * Public because any caller that has WRITTEN in this request needs it: our
	 * block has been rewritten but PHP cannot redefine the constants already
	 * loaded, so the resolved read still returns the pre-save value. The object
	 * cache's write probe rechecks against this for exactly that reason. (#398)
	 *
	 * @return array<string,mixed>
	 */
	/**
	 * Only the fields the module's option row holds, coerced and with secrets
	 * decrypted. Nothing is filled in from constants or defaults, so a field
	 * a host define supplies is absent here.
	 *
	 * @param string $slug Module slug.
	 * @return array<string,mixed>
	 */
	public static function stored_row( string $slug ): array {
		$module = Module_Registry::get( $slug );
		if ( ! $module ) {
			return array();
		}
		$stored = get_option( self::option_key( $slug ), array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$out = array();
		foreach ( $module->settings_schema() as $key => $spec ) {
			if ( array_key_exists( $key, $stored ) ) {
				$out[ $key ] = self::coerce( $stored[ $key ], $spec );
			}
		}
		return $out;
	}

	public static function stored_with_defaults( string $slug ): array {
		$module = Module_Registry::get( $slug );
		if ( ! $module ) {
			return array();
		}
		$stored = get_option( self::option_key( $slug ), array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$out = array();
		foreach ( $module->settings_schema() as $key => $spec ) {
			if ( array_key_exists( $key, $stored ) ) {
				$out[ $key ] = self::coerce( $stored[ $key ], $spec );
				continue;
			}
			/*
			 * Not in the row. For a field a HOST constant pins that is the
			 * normal state -- update() strips those before writing -- and the
			 * schema default would be a lie (an empty password for a field the
			 * site authenticates with). Report the effective value there.
			 */
			$constant    = self::effective_constant( $slug, $key, $spec );
			$out[ $key ] = null !== $constant
				? self::constant_value( $key, $constant, $spec )
				: ( $spec['default'] ?? null );
		}

		// Same carry-through get() does, so a caller asking for the stored
		// state does not silently lose a module's out-of-schema keys.
		foreach ( $module->preserved_keys() as $key ) {
			if ( array_key_exists( $key, $stored ) ) {
				$out[ $key ] = $stored[ $key ];
			}
		}
		return $out;
	}

	public static function get_public( string $slug, bool $stored_only = false ): array {
		$module = Module_Registry::get( $slug );
		if ( ! $module ) {
			return array();
		}
		/*
		 * `$stored_only` answers "what did we just persist", not "what is the
		 * site running on". A caller that has written in THIS request needs it:
		 * the save also rewrites our wp-config block, but the constants for
		 * this request are already defined and PHP cannot redefine them, so the
		 * normal read would resolve the pre-write constant and report the save
		 * as a no-op. (#398)
		 */
		$settings = $stored_only ? self::stored_with_defaults( $slug ) : self::get( $slug );
		foreach ( $module->settings_schema() as $key => $spec ) {
			if ( self::is_secret_field( $key, $spec ) && array_key_exists( $key, $settings ) ) {
				$settings[ $key ] = self::mask_secret_value( (string) $settings[ $key ] );
			}
		}

		/*
		 * Preserved keys are carried through by `get()` and have no schema, so
		 * this loop never saw them — a module preserving a credential would
		 * print it here in full. The MCP module preserves its pairing token,
		 * which is what made that concrete.
		 *
		 * Matched by NAME, since a key with no spec has no declared type. A
		 * scalar only: `mask_secret_value` takes a string, and a preserved key
		 * can hold an array (the REST-cache `rules`), which is not a secret
		 * and must not be flattened into one.
		 */
		foreach ( $module->preserved_keys() as $key ) {
			if ( array_key_exists( $key, $settings ) && is_scalar( $settings[ $key ] ) && self::is_secret_key( $key ) ) {
				$settings[ $key ] = self::mask_secret_value( (string) $settings[ $key ] );
			}
		}

		// A module may hide more for the user asking: a salt, or the shared
		// server from a site administrator of a network. (#1130)
		if ( method_exists( $module, 'redact_public' ) ) {
			$settings = (array) $module->redact_public( $settings );
		}

		return $settings;
	}

	/**
	 * Record changed schema fields as one activity event. No-op when
	 * nothing actually changed (idempotent re-saves stay silent).
	 *
	 * @param string $slug   Module slug.
	 * @param array  $before Settings before the write.
	 * @param array  $after  Settings after the write.
	 * @param array  $schema Full settings schema — used for each field's label.
	 */
	private static function log_changes( string $slug, array $before, array $after, array $schema ): void {
		if ( ! class_exists( '\\XSpeed\\Activity_Log' ) ) {
			return;
		}
		$diffs = array();
		foreach ( array_keys( $schema ) as $key ) {
			$old = $before[ $key ] ?? null;
			$new = $after[ $key ] ?? null;
			if ( $old === $new ) {
				continue;
			}

			// The schema already declares a human label for every field — the
			// same one rendered a few inches away on the settings screen. The
			// feed used the raw storage key instead, so users read
			// `disable_dashicons_frontend` rather than "Disable Dashicons on
			// Frontend". Fall back to the key when a schema has no label, so
			// an entry is never blank. (#88)
			$label = isset( $schema[ $key ]['label'] ) && is_string( $schema[ $key ]['label'] ) && '' !== $schema[ $key ]['label']
				? $schema[ $key ]['label']
				: $key;

			if ( self::is_redacted_key( $key ) ) {
				// Never record the value itself — the annotation is served to
				// the dashboard by the trend endpoints, so anything written
				// here is readable by any user who can load the dashboard.
				$diffs[] = sprintf( '%s changed', $label );
				continue;
			}
			$diffs[] = sprintf( '%s %s→%s', $label, self::describe_value( $old ), self::describe_value( $new ) );
		}
		if ( empty( $diffs ) ) {
			return;
		}
		Activity_Log::record(
			'settings_changed',
			sprintf( '%s: %s (via %s)', self::module_label( $slug ), implode( ', ', array_slice( $diffs, 0, 5 ) ), self::source_channel() )
		);
	}

	/**
	 * A module's display name for the activity feed, e.g. `gzip` →
	 * "Compression".
	 *
	 * Resolved through the module registry rather than a lookup table here,
	 * so Pro modules (feed-cache, search-cache, …) get their labels from the
	 * same path — Pro persists through this class and contributes no logging
	 * code of its own.
	 *
	 * Falls back to the raw slug when the module isn't registered or declares
	 * no label; an entry is never blank.
	 */
	private static function module_label( string $slug ): string {
		if ( ! class_exists( '\\XSpeed\\Module_Registry' ) ) {
			return $slug;
		}
		$module = Module_Registry::get( $slug );
		if ( ! $module ) {
			return $slug;
		}
		$meta = $module->ui_metadata();
		return ( isset( $meta['label'] ) && is_string( $meta['label'] ) && '' !== $meta['label'] )
			? $meta['label']
			: $slug;
	}

	/**
	 * Setting keys whose VALUE must never reach the activity log. The log is
	 * surfaced by the dashboard trend endpoints, so anything recorded here is
	 * readable by any user who can load the dashboard.
	 *
	 * Matched on the key name rather than the value, because a credential is
	 * indistinguishable from an ordinary string once it's been stringified.
	 * Pure — unit-tested.
	 *
	 * @param string $key Schema key, e.g. 'api_token'.
	 */
	public static function is_secret_key( string $key ): bool {
		// `license_key` is matched explicitly: the pattern requires `api_key`
		// rather than a bare `key` so that `key_prefix` (an ordinary,
		// useful-to-see setting) isn't swallowed, which left a real license
		// key printing in plaintext.
		return 1 === preg_match( '/(token|password|secret|api_key|license_key|passwd|private_key|credential)/i', $key );
	}

	/**
	 * Setting keys whose value is withheld from the activity feed.
	 *
	 * Secrets (above) plus infrastructure IDENTIFIERS. `redis_password` was
	 * correctly redacted while `redis_user`, `redis_host` and `key_prefix`
	 * were written out in full — and the feed is served to any user who can
	 * load the dashboard, not just admins (see the trend endpoints).
	 *
	 * A Redis hostname and username are most of a credential, and they
	 * describe internal infrastructure that has no business being readable by
	 * a subscriber. The feed's job — "this setting changed, when, and by
	 * whom" — is served without printing the value. (#88)
	 *
	 * Deliberately matched on the key NAME: once stringified, a hostname is
	 * indistinguishable from any other short string. Pure — unit-tested.
	 *
	 * @param string $key Schema key, e.g. 'redis_host'.
	 */
	public static function is_redacted_key( string $key ): bool {
		if ( self::is_secret_key( $key ) ) {
			return true;
		}

		// Deliberately an explicit list rather than a broad word match. A
		// pattern like /(host|user|prefix|port)/ also swallows
		// `bypass_user_agents`, `preconnect_hosts` and `excluded_urls` —
		// ordinary user-facing settings whose values are exactly what makes
		// the feed useful. Over-redacting is a quieter failure than leaking,
		// but it is still a failure.
		//
		// Scoped to connection details and account identifiers. A new backend
		// or provider setting must be added here consciously — see the
		// schema-coverage test that walks every registered module and fails
		// on an unreviewed key.
		$identifiers = array(
			// Object-cache backends.
			'redis_host',
			'redis_port',
			'redis_user',
			'redis_socket',
			'redis_database',
			'memcached_host',
			'memcached_port',
			'memcached_user',
			// Server lists and node names can carry a login inside the URL
			// (tls://user:pass@host), and the TLS paths name files on the
			// server. (#1065)
			'redis_servers',
			'redis_sentinel_service',
			'redis_tls_ca',
			'redis_tls_cert',
			'redis_tls_key',
			'key_prefix',
			// Cloudflare. The same reasoning that withholds redis_user /
			// redis_host applies at least as strongly here: an account email
			// plus a full Zone ID together identify the account and the exact
			// zone. api_token / api_key are already covered by
			// is_secret_key(); these two were the gap.
			'email',
			'zone_id',
		);

		/**
		 * Setting keys whose value is withheld from the activity feed.
		 *
		 * @param string[] $identifiers Keys to redact, on top of is_secret_key().
		 */
		$identifiers = (array) apply_filters( 'xspeed_activity_redacted_keys', $identifiers );

		return in_array( strtolower( $key ), array_map( 'strtolower', $identifiers ), true );
	}

	/**
	 * Whether a schema field holds credential material. A field is secret when
	 * it declares `type => 'secret'` (the explicit, preferred marker) OR its key
	 * name matches the credential pattern (is_secret_key) — the backstop that
	 * catches a credential a module author forgot to type, so a leak can't open
	 * just because a field was declared `string`.
	 *
	 * @param string $key  Schema field key.
	 * @param array  $spec Field spec from settings_schema().
	 */
	/**
	 * Consent fields this input would switch ON during an MCP call.
	 *
	 * A field is a consent field when its schema says `'consent' => true`.
	 * Empty outside an MCP dispatch: the dashboard and real wp-cli are the
	 * owner's own hands.
	 *
	 * @param string              $slug  Module slug.
	 * @param array<string,mixed> $input Incoming values.
	 * @return string[]
	 */
	public static function consent_grants_in( string $slug, array $input ): array {
		if ( ! class_exists( '\\XSpeed\\Modules\\Mcp\\Mcp_Tools' ) || ! \XSpeed\Modules\Mcp\Mcp_Tools::in_dispatch() ) {
			return array();
		}
		$module = Module_Registry::get( $slug );
		if ( ! $module ) {
			return array();
		}
		$out = array();
		foreach ( $module->settings_schema() as $key => $spec ) {
			if ( ! empty( $spec['consent'] ) && array_key_exists( $key, $input ) && ! empty( $input[ $key ] ) && 'false' !== $input[ $key ] && '0' !== $input[ $key ] ) {
				$out[] = (string) $key;
			}
		}
		return $out;
	}

	/**
	 * Every stored secret this site holds, decrypted, so a reply that is
	 * about to leave through MCP or the CLI bridge can be scrubbed of them
	 * whatever printed them: each secret field of every module, a preserved
	 * key named like a credential, and a password written inside a server
	 * URL. The output paths mask these already; this is the backstop for
	 * one that forgets, as the object-cache snippet did. (#1065)
	 *
	 * @param int $min Shortest value returned; a shorter one would blank
	 *                 ordinary words out of a reply.
	 * @return string[] Longest first.
	 */
	public static function stored_secret_values( int $min = 6 ): array {
		$found = array();
		foreach ( Module_Registry::all() as $module ) {
			$schema = $module->settings_schema();
			if ( empty( $schema ) ) {
				continue;
			}
			$settings = self::get( $module->slug() );
			foreach ( $schema as $key => $spec ) {
				$value = $settings[ $key ] ?? null;
				if ( ! is_scalar( $value ) || '' === (string) $value ) {
					continue;
				}
				if ( self::is_secret_field( (string) $key, (array) $spec ) ) {
					$found[] = (string) $value;
				} elseif ( is_string( $value ) ) {
					$found = array_merge( $found, self::url_passwords( $value ) );
				}
			}
			foreach ( $module->preserved_keys() as $key ) {
				if ( isset( $settings[ $key ] ) && is_scalar( $settings[ $key ] ) && self::is_secret_key( (string) $key ) ) {
					$found[] = (string) $settings[ $key ];
				}
			}
		}

		$found = array_values(
			array_unique(
				array_filter(
					array_map( 'trim', $found ),
					static function ( string $value ) use ( $min ): bool {
						return strlen( $value ) >= $min && ! self::is_masked_secret( $value );
					}
				)
			)
		);
		usort(
			$found,
			static function ( string $a, string $b ): int {
				return strlen( $b ) <=> strlen( $a );
			}
		);
		return $found;
	}

	/**
	 * The passwords written inside a URL-shaped value: the userinfo of
	 * `scheme://user:pass@host` and a `password=` query value. Pure.
	 *
	 * @param string $value A setting value, possibly several URLs.
	 * @return string[]
	 */
	public static function url_passwords( string $value ): array {
		$found = array();
		if ( false === strpos( $value, '@' ) && false === stripos( $value, 'pass' ) && false === stripos( $value, 'auth=' ) ) {
			return $found;
		}
		if ( preg_match_all( '#(?:^|[\s,;"\'\[]|://)([^\s,;"\'/@:]*):([^\s,;"\'/@]+)@#', $value, $m ) ) {
			$found = array_merge( $found, $m[2] );
		}
		if ( preg_match_all( '/[?&](?:password|pass|auth)=([^&\s,;"\']+)/i', $value, $m ) ) {
			$found = array_merge( $found, array_map( 'rawurldecode', $m[1] ), $m[1] );
		}
		return $found;
	}

	public static function is_secret_field( string $key, array $spec ): bool {
		return ( ( $spec['type'] ?? '' ) === 'secret' ) || self::is_secret_key( $key );
	}

	/**
	 * Whether a schema field needs the `configure` scope to write, separate
	 * from secret masking. A field marked `'configure' => true` decides which
	 * backend the site trusts (connection host/port/backend) or which key
	 * namespace it reads — changing it is an infrastructure change, not an
	 * everyday write, so a default read-write MCP connection must not. A secret
	 * field is always configure-gated too, so the password case stays covered
	 * even if a schema omits the flag. (#920)
	 */
	public static function is_configure_field( string $key, array $spec ): bool {
		return ! empty( $spec['configure'] ) || self::is_secret_field( $key, $spec );
	}

	/**
	 * The refusal for an MCP call without `configure` that would change which
	 * value of a configure field is in force, or null when it may go ahead.
	 *
	 * Override and revert never pass through update(), so its strip does not
	 * see them, yet each one switches a connection field between the host's
	 * wp-config.php value and ours: a write-only token could swap the Redis
	 * host that way. (#920)
	 */
	public static function configure_refusal( string $slug, string $key ): ?\WP_Error {
		if ( ! self::mcp_write_blocked() ) {
			return null;
		}
		$module = Module_Registry::get( $slug );
		$spec   = $module ? ( $module->settings_schema()[ $key ] ?? null ) : null;
		if ( ! is_array( $spec ) || ! self::is_configure_field( $key, $spec ) ) {
			return null;
		}
		return new \WP_Error(
			'xspeed_mcp_configure_required',
			sprintf(
				/* translators: 1: setting key, 2: module slug. */
				__( 'Changing who sets "%1$s" on "%2$s" needs the "configure" scope, which is off by default. Do this in the xSpeed dashboard or with WP-CLI on the server. An MCP client gets this scope only if it asks for "configure" by name when it connects and an admin approves it.', 'xspeed' ),
				$key,
				$slug
			),
			array( 'status' => 403 )
		);
	}

	/**
	 * The subset of $input keys that need `configure` for this module's schema.
	 * Used by the MCP update_settings tool to name exactly which fields it
	 * refused. Returns [] for an unknown module.
	 *
	 * @param string              $slug  Module slug.
	 * @param array<string,mixed> $input Proposed settings patch.
	 * @return string[]
	 */
	public static function configure_keys_in( string $slug, array $input ): array {
		$module = Module_Registry::get( $slug );
		if ( ! $module ) {
			return array();
		}
		$schema = $module->settings_schema();
		$out    = array();
		foreach ( $input as $key => $value ) {
			if ( isset( $schema[ $key ] ) && self::is_configure_field( $key, $schema[ $key ] ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * The subset of $input keys that are secret fields for this module's schema.
	 * Used by the MCP update_settings tool to name exactly which fields it
	 * refused. Returns [] for an unknown module.
	 *
	 * @param string              $slug  Module slug.
	 * @param array<string,mixed> $input Proposed settings patch.
	 * @return string[]
	 */
	public static function secret_keys_in( string $slug, array $input ): array {
		$module = Module_Registry::get( $slug );
		if ( ! $module ) {
			return array();
		}
		$schema = $module->settings_schema();
		$out    = array();
		foreach ( $input as $key => $value ) {
			if ( isset( $schema[ $key ] ) && self::is_secret_field( $key, $schema[ $key ] ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * Classify an input payload against a module's schema WITHOUT writing
	 * anything: which keys would be applied, which are unknown, and which are
	 * in-schema but carry a value the validator rejects.
	 *
	 * update() walks the SCHEMA rather than the input, so a key with no schema
	 * entry is never iterated — never written, never mentioned. And an
	 * in-schema key whose value fails validation is dropped deliberately
	 * ("REST layer can add its own strict-mode validation"), which CLI and MCP
	 * never traverse. Both therefore reported success over a write that did
	 * not happen; the realistic case is an agent sending
	 * `cache_enabled` to the `cache` module — a no-op reported as done. (#206)
	 *
	 * Pure: no side effects, so callers can decide to refuse BEFORE writing.
	 * update()'s own signature is deliberately unchanged — a dozen callers
	 * depend on it returning the settings array.
	 *
	 * @param string              $slug  Module slug.
	 * @param array<string,mixed> $input Proposed values.
	 * @return array{applied:string[],unknown:string[],invalid:string[]}
	 */
	public static function inspect_input( string $slug, array $input ): array {
		$out = array(
			'applied' => array(),
			'unknown' => array(),
			'invalid' => array(),
			// Keys a wp-config.php constant pins, so update() will drop them.
			// Reported here rather than only in the REST/CLI guards, because
			// every other caller -- the MCP update_settings tool above all --
			// reaches update() directly and would otherwise report a success
			// over a write that changed nothing. (#398)
			'locked'  => array(),
		);

		$module = Module_Registry::get( $slug );
		if ( ! $module ) {
			// Unknown module: the caller reports that separately, and every key
			// is by definition unapplied.
			$out['unknown'] = array_keys( $input );
			return $out;
		}

		$schema    = $module->settings_schema();
		$preserved = $module->preserved_keys();

		foreach ( $input as $key => $value ) {
			// Out-of-schema keys a module explicitly preserves are written
			// verbatim by update(), so they count as applied, not unknown.
			if ( in_array( $key, $preserved, true ) ) {
				$out['applied'][] = $key;
				continue;
			}
			if ( ! isset( $schema[ $key ] ) ) {
				$out['unknown'][] = $key;
				continue;
			}
			$spec = $schema[ $key ];
			// A masked secret echo is a deliberate "keep what's stored", not a
			// failed write — update() skips it by design, so don't report it.
			if ( self::is_secret_field( $key, $spec ) && self::is_masked_secret( (string) $value ) ) {
				$out['applied'][] = $key;
				continue;
			}
			[ $coerced, $valid ] = self::validate_field( $value, $spec );
			// Pinned by a constant. An echo of the value already in effect asks
			// for no change, so it is not reported -- only a genuine attempt to
			// set something different.
			if ( null !== self::write_blocking_constant( $slug, $key, $spec ) ) {
				$resolved = self::get( $slug );
				if ( $coerced !== ( $resolved[ $key ] ?? null ) ) {
					$out['locked'][] = $key;
					continue;
				}
				$out['applied'][] = $key;
				continue;
			}
			if ( $valid ) {
				$out['applied'][] = $key;
			} else {
				$out['invalid'][] = $key;
			}
		}

		return $out;
	}

	/**
	 * Check a settings patch and write it: changes to one or more modules,
	 * keyed by module slug.
	 *
	 * Each settings surface (the CLI `settings update`, the MCP
	 * `update_settings` tool, the REST saves) used to run its own copy of the
	 * same checks. They now pass a policy here instead. The policy names the
	 * checks a surface runs and their order, so each surface keeps the checks,
	 * the order and therefore the error it reported before. save() produces no
	 * text a person reads: it returns a code and the data for each module, and
	 * the surface words the message as it always has.
	 *
	 * Policy keys:
	 * - `mode`: `strict` runs every check on every module before any write and
	 *   writes nothing if one fails. `lenient` checks and writes each module on
	 *   its own.
	 * - `checks`: the checks to run, in order. `reachable` (the module exists
	 *   and is not hidden as a locked Pro module), `conflict` (no field
	 *   is turned from off to on whose feature key, from
	 *   Conflict_Registry::feature_for(), an active plugin refuses),
	 *   `secrets` (the patch holds
	 *   no credential field), `consent` (an MCP call grants no consent
	 *   field), `license` (the module is not licence-locked), `blocked` (a
	 *   write that turns the module on, while another module has taken over
	 *   from it), `constant` (no field pinned by wp-config.php is changed,
	 *   with an echo of the value in effect allowed), `managed` (no field held
	 *   by another setting is changed, echoes allowed), `inspect` (unknown,
	 *   invalid or pinned keys, as `refuse` lists) and `module` (the
	 *   module's own Module::settings_refusal(), such as Object Cache's Redis
	 *   login test).
	 * - `license_log`: the Activity Log message for a licence refusal, with one
	 *   `%s` for the slug, or '' to log nothing.
	 * - `refuse`: which `inspect` findings refuse the module: `unknown`,
	 *   `invalid`, `locked`.
	 * - `keep_echoes`: an invalid value equal to the one in effect asks for no
	 *   change, so `inspect` does not count it (#464).
	 * - `write`: `update` writes with update(). `module` writes with
	 *   Module::update_settings(), which carries the silent licence gate.
	 * - `instances`: module slug => Module, for a caller that is itself the
	 *   module (a REST handler). The licence check and a `module` write use
	 *   that object instead of the registry's.
	 *
	 * Every write goes through update(), directly or through the module, so
	 * the credential backstop for MCP (#116), encryption, preserved keys, the
	 * change log and `xspeed_settings_saved` all apply as before.
	 *
	 * @param array<string,array<string,mixed>> $patch  Module slug => values.
	 * @param array<string,mixed>               $policy See above.
	 * @return array{ok:bool,modules:array<string,array{ok:bool,code:string,data:array<string,mixed>,written:bool,settings:array<string,mixed>}>}
	 */
	public static function save( array $patch, array $policy ): array {
		$policy = array_merge(
			array(
				'mode'        => 'strict',
				'checks'      => array(),
				'license_log' => '',
				'refuse'      => array(),
				'keep_echoes' => false,
				'write'       => 'update',
				'instances'   => array(),
			),
			$policy
		);

		$results = array();
		foreach ( $patch as $slug => $values ) {
			$slug    = (string) $slug;
			$values  = is_array( $values ) ? $values : array();
			$refusal = self::check_module( $slug, $values, $policy );

			$results[ $slug ] = array(
				'ok'       => null === $refusal,
				'code'     => null === $refusal ? '' : $refusal['code'],
				'data'     => null === $refusal ? array() : $refusal['data'],
				'written'  => false,
				'settings' => array(),
			);
			if ( null === $refusal && 'lenient' === $policy['mode'] ) {
				$results[ $slug ]['settings'] = self::write_module( $slug, $values, $policy );
				$results[ $slug ]['written']  = true;
			}
		}

		$ok = ! in_array( false, array_column( $results, 'ok' ), true );

		if ( 'strict' === $policy['mode'] && $ok ) {
			foreach ( $patch as $slug => $values ) {
				$slug = (string) $slug;

				$results[ $slug ]['settings'] = self::write_module( $slug, is_array( $values ) ? $values : array(), $policy );
				$results[ $slug ]['written']  = true;
			}
		}

		return array(
			'ok'      => $ok,
			'modules' => $results,
		);
	}

	/**
	 * Whether input from a surface is a settings patch: a non-empty object of
	 * module slug => a non-empty object of setting keys. An empty or list
	 * value would pass save() as a module that changes nothing, so a
	 * malformed request would report success.
	 *
	 * @param mixed $patch Decoded input.
	 */
	public static function is_patch( $patch ): bool {
		if ( ! is_array( $patch ) || empty( $patch ) ) {
			return false;
		}
		foreach ( $patch as $slug => $values ) {
			if ( ! is_string( $slug ) || ! is_array( $values ) || empty( $values ) || array_values( $values ) === $values ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a write only switches a module off.
	 *
	 * The licence gate keeps paid work closed once the licence ends, but
	 * switching a Pro module off must stay reachable, or a site whose licence
	 * lapsed with a module on could not turn it off from the dashboard, REST,
	 * the CLI or MCP. So a write passes the gate when it sets `enabled` to
	 * false and changes nothing else: every other key must equal what is in
	 * effect now, as a panel posting its whole object back sends it. A masked
	 * secret echo keeps the stored secret, so it changes nothing either.
	 *
	 * Only false, 0, "0" and "false" count as off. A module with no `enabled`
	 * setting has no switch, so nothing it is sent counts.
	 *
	 * @param string              $slug   Module slug.
	 * @param array<string,mixed> $values Proposed values.
	 */
	public static function only_switches_off( string $slug, array $values ): bool {
		if ( ! array_key_exists( 'enabled', $values ) || ! in_array( $values['enabled'], array( false, 0, '0', 'false' ), true ) ) {
			return false;
		}
		$module = Module_Registry::get( $slug );
		if ( ! $module ) {
			return false;
		}
		$schema = $module->settings_schema();
		if ( ! isset( $schema['enabled'] ) ) {
			return false;
		}

		$current = self::get( $slug );
		foreach ( $values as $key => $value ) {
			$key = (string) $key;
			if ( 'enabled' === $key ) {
				continue;
			}
			$spec = $schema[ $key ] ?? null;
			if ( ! is_array( $spec ) || ! array_key_exists( $key, $current ) ) {
				return false;
			}
			if ( is_string( $value ) && self::is_secret_field( $key, $spec ) && self::is_masked_secret( $value ) ) {
				continue;
			}
			if ( $value !== $current[ $key ] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a settings surface may write these values to this module.
	 *
	 * is_reachable(), except that a registered module locked for want of a
	 * licence can still be switched off (only_switches_off()). Every other
	 * write to it reads as an unknown module, as before.
	 *
	 * @param string              $slug   Module slug.
	 * @param array<string,mixed> $values Proposed values.
	 */
	public static function is_reachable_for_write( string $slug, array $values ): bool {
		if ( self::is_reachable( $slug ) ) {
			return true;
		}
		return isset( Module_Registry::available()[ $slug ] ) && self::only_switches_off( $slug, $values );
	}

	/**
	 * Whether a settings surface may read or write this module.
	 *
	 * Registration is not enough. Module_Registry::available() only asks
	 * whether Pro is LOADED (Tier_Registry::pro_active() checks the
	 * XSPEED_PRO_API constant), not whether it is LICENSED, so on a site with
	 * Pro installed and the licence lapsed every Pro module was enumerable,
	 * readable and writable while the dashboard showed it locked. (QA M2)
	 *
	 * The licence answer lives in Pro, which Free must not reference by name,
	 * so it comes through the `xspeed_module_descriptor` filter Pro's own
	 * descriptor gate uses. NOT `xspeed_pro_licensed`: Pro only ever APPLIES
	 * that one as an override and nothing listens to it, so gating on it
	 * passed everything. With Pro absent the filter is unhooked and the
	 * default stands.
	 *
	 * `license` is exempt for the same reason Pro exempts it: locking the
	 * licence module on an unlicensed site would remove the only place the
	 * problem can be fixed.
	 *
	 * @param string $slug Module slug.
	 */
	public static function is_reachable( string $slug ): bool {
		$module = Module_Registry::available()[ $slug ] ?? null;
		if ( ! $module ) {
			return false;
		}
		if ( Module::TIER_PRO !== $module->tier() || 'license' === $slug ) {
			return true;
		}

		// Ask the SAME question the dashboard asks: Pro sets
		// `locked => 'license'` on every Pro entry when the licence is
		// inactive. Reusing that keeps one definition of "locked" instead of a
		// second one in Free that can drift from the panel. (QA M2)
		$entry = apply_filters(
			'xspeed_module_descriptor',
			array(
				'slug' => $slug,
				'tier' => $module->tier(),
			),
			$module
		);

		return empty( $entry['locked'] );
	}

	/**
	 * The invalid keys in a save that ask for a change.
	 *
	 * A panel posts its whole settings object back. A value that echoes what
	 * is already in effect asks for no change, so it is never the reason a
	 * save is refused, even if the schema would not accept it as new input.
	 * (#464)
	 *
	 * @param string              $slug   Module slug.
	 * @param array<string,mixed> $input  Proposed values.
	 * @param string[]            $invalid Keys inspect_input() found invalid.
	 * @return string[]
	 */
	public static function invalid_changes( string $slug, array $input, array $invalid ): array {
		if ( empty( $invalid ) ) {
			return array();
		}
		$current = self::get( $slug );
		$out     = array();
		foreach ( $invalid as $key ) {
			if ( array_key_exists( $key, $current ) && $input[ $key ] === $current[ $key ] ) {
				continue;
			}
			$out[] = $key;
		}
		return $out;
	}

	/**
	 * Run the policy's checks on one module, in order.
	 *
	 * @param array<string,mixed> $values Proposed values.
	 * @param array<string,mixed> $policy save() policy.
	 * @return array{code:string,data:array<string,mixed>}|null Null when every check passes.
	 */
	private static function check_module( string $slug, array $values, array $policy ): ?array {
		foreach ( (array) $policy['checks'] as $check ) {
			switch ( $check ) {
				case 'reachable':
					if ( ! self::is_reachable_for_write( $slug, $values ) ) {
						return array(
							'code' => 'unknown_module',
							'data' => array(),
						);
					}
					break;

				case 'conflict':
					// Only turning a feature on is refused. A panel posts its
					// whole object back, so a field already on is resent with
					// every unrelated change and asks for no change. (#464)
					$current = self::get( $slug );
					foreach ( $values as $field => $value ) {
						$feature = Conflict_Registry::feature_for( $slug, (string) $field );
						if ( null === $feature || ! filter_var( $value, FILTER_VALIDATE_BOOLEAN ) ) {
							continue;
						}
						if ( filter_var( $current[ $field ] ?? false, FILTER_VALIDATE_BOOLEAN ) ) {
							continue;
						}
						$reason = Conflict_Registry::why_blocked( $slug, $feature );
						if ( null !== $reason ) {
							return array(
								'code' => 'conflict',
								'data' => array(
									'reason' => $reason,
									'field'  => (string) $field,
								),
							);
						}
					}
					break;

				case 'secrets':
					$fields = self::secret_keys_in( $slug, $values );
					if ( ! empty( $fields ) ) {
						return array(
							'code' => 'secret_fields',
							'data' => array( 'fields' => $fields ),
						);
					}
					break;

				// MCP without the `configure` scope: secret fields AND the
				// connection fields that decide which backend the site trusts.
				// The CLI keeps the narrower `secrets` check, since an admin
				// at a shell may repoint the cache. (#920)
				case 'configure':
					$fields = self::configure_keys_in( $slug, $values );
					if ( ! empty( $fields ) ) {
						return array(
							'code' => 'configure_fields',
							'data' => array( 'fields' => $fields ),
						);
					}
					break;

				case 'license':
					$module = $policy['instances'][ $slug ] ?? Module_Registry::get( $slug );
					// Switching the module off stays open after the licence
					// ends; turning it on or changing anything else does not.
					if ( $module && $module->is_license_locked() && ! self::only_switches_off( $slug, $values ) ) {
						if ( '' !== (string) $policy['license_log'] ) {
							Activity_Log::record(
								'license_write_refused',
								sprintf( (string) $policy['license_log'], $slug ),
								Activity_Log::WARN
							);
						}
						return array(
							'code' => 'license_locked',
							'data' => array(),
						);
					}
					break;

				case 'network':
					if ( ! self::network_write_allowed( $slug ) ) {
						return array(
							'code' => 'network_shared',
							'data' => array(),
						);
					}
					break;

				case 'consent':
					$fields = self::consent_grants_in( $slug, $values );
					if ( ! empty( $fields ) ) {
						return array(
							'code' => 'consent_grant',
							'data' => array( 'fields' => $fields ),
						);
					}
					break;

				case 'blocked':
					$module = $policy['instances'][ $slug ] ?? Module_Registry::get( $slug );
					$reason = ( $module && ! empty( $values['enabled'] ) ) ? $module->blocked_by() : null;
					if ( null !== $reason ) {
						return array(
							'code' => 'blocked',
							'data' => array( 'reason' => $reason ),
						);
					}
					break;

				case 'managed':
					$fields = self::managed_in_input( $slug, $values );
					if ( ! empty( $fields ) ) {
						return array(
							'code' => 'managed',
							'data' => array( 'fields' => $fields ),
						);
					}
					break;

				case 'constant':
					$fields = self::locked_in_input( $slug, $values );
					if ( ! empty( $fields ) ) {
						return array(
							'code' => 'constant_locked',
							'data' => array( 'fields' => $fields ),
						);
					}
					break;

				case 'inspect':
					$report = self::inspect_input( $slug, $values );
					if ( ! empty( $policy['keep_echoes'] ) ) {
						$report['invalid'] = self::invalid_changes( $slug, $values, $report['invalid'] );
					}
					foreach ( (array) $policy['refuse'] as $finding ) {
						if ( ! empty( $report[ $finding ] ) ) {
							return array(
								'code' => 'refused',
								'data' => $report,
							);
						}
					}
					break;

				case 'module':
					// The module's own refusal, such as Object Cache testing a
					// changed Redis login before it is stored (#700).
					$module = $policy['instances'][ $slug ] ?? Module_Registry::get( $slug );
					$error  = $module ? $module->settings_refusal( $values ) : null;
					if ( $error instanceof \WP_Error ) {
						return array(
							'code' => 'module_refused',
							'data' => array( 'error' => $error ),
						);
					}
					break;
			}
		}
		return null;
	}

	/**
	 * Write one module that passed its checks.
	 *
	 * @param array<string,mixed> $values Values to write.
	 * @param array<string,mixed> $policy save() policy.
	 * @return array<string,mixed> What the write returned: the public view.
	 */
	private static function write_module( string $slug, array $values, array $policy ): array {
		if ( 'module' === $policy['write'] ) {
			$module = $policy['instances'][ $slug ] ?? Module_Registry::get( $slug );
			return $module ? $module->update_settings( $values ) : array();
		}
		return self::update( $slug, $values );
	}

	/**
	 * Where a key the caller asked for actually lives, when it isn't in the
	 * module's schema. Turns "unknown key" into a pointer.
	 *
	 * `cache_enabled` is the case worth naming: it is deliberately outside the
	 * cache module's schema because it drives the drop-in install, so the most
	 * natural command an agent issues to turn caching on is a silent no-op.
	 * (#206)
	 *
	 * @param string $key Rejected input key.
	 * @return string Human-readable hint, or '' when there's nothing useful.
	 */
	public static function hint_for_unknown_key( string $key ): string {
		$hints = array(
			'cache_enabled' => 'page caching is not a module setting — it installs the drop-in. Use the dashboard toggle, the REST route /xspeed/v1/cache/toggle, or the MCP `toggle_cache` tool.',
			'gzip_enabled'  => 'this moved to the `gzip` module — try `--values=\'{"enabled":true}\'` against module `gzip`.',
		);
		return $hints[ $key ] ?? '';
	}

	/**
	 * Schema keys closest to a rejected key, so a typo gets a pointer rather
	 * than a bare refusal. Levenshtein over the schema, nearest three. (#206)
	 *
	 * @param string $slug Module slug.
	 * @param string $key  Rejected input key.
	 * @return string[] Suggested key names, nearest first.
	 */
	public static function did_you_mean( string $slug, string $key ): array {
		$module = Module_Registry::get( $slug );
		if ( ! $module ) {
			return array();
		}
		$scored = array();
		foreach ( array_keys( $module->settings_schema() ) as $candidate ) {
			$distance = levenshtein( $key, (string) $candidate );
			// Only near-misses: beyond a third of the key's length it's a
			// different word, and listing it would be noise.
			if ( $distance <= max( 3, (int) floor( strlen( $key ) / 3 ) ) ) {
				$scored[ (string) $candidate ] = $distance;
			}
		}
		asort( $scored );
		return array_slice( array_keys( $scored ), 0, 3 );
	}

	/**
	 * What a stored secret looks like outside the engine: eight bullets when
	 * one is set, '' when not. No character of the secret is shown, whatever
	 * its length. The last 4 still gave away part of a short password, in
	 * terminal history, CI logs and support pastes. (#937, #1024)
	 *
	 * The bullets are also the write-preserve sentinel is_masked_secret()
	 * recognises, so a panel echoing them back keeps the stored secret.
	 */
	public static function mask_secret_value( string $value ): string {
		return '' === $value ? '' : str_repeat( '•', 8 );
	}

	/**
	 * A secret's value in words for a terminal: "(set)" or "(not set)".
	 *
	 * @param mixed $value The masked value get_public() returned.
	 */
	public static function secret_state( $value ): string {
		return ( is_string( $value ) && '' !== $value ) ? '(set)' : '(not set)';
	}

	/**
	 * Whether an incoming write value is the masked placeholder the client is
	 * echoing back, rather than a real new secret — i.e. it still carries the
	 * mask bullets. A genuine credential never contains the bullet run, so this
	 * can't swallow a real key. update() uses it to keep the stored secret.
	 *
	 * An EMPTY string is NOT a mask echo — it's a deliberate clear, so it flows
	 * through to storage and removes the credential. The dashboard always
	 * re-sends the masked hint (with bullets) on an unrelated save, never an
	 * empty string, so this still can't wipe a key by accident. (#115, QA B7)
	 */
	public static function is_masked_secret( string $value ): bool {
		return false !== strpos( $value, self::SECRET_MASK_BULLETS );
	}

	/**
	 * Encrypt a plaintext secret for storage. Idempotent: an already-encrypted
	 * value (carrying the marker) is returned unchanged, so module migrations
	 * can call this over existing rows without double-wrapping. Empty stays
	 * empty. Used by update() and by the per-module encrypt-on-upgrade
	 * migrations. (#115)
	 */
	public static function encrypt_for_storage( string $value ): string {
		if ( '' === $value || 0 === strpos( $value, self::SECRET_CIPHER_PREFIX ) ) {
			return $value;
		}
		return self::encrypt( $value );
	}

	/**
	 * Reverse encrypt_for_storage() for a secret kept outside the settings
	 * schema (the Hub's grant key). A value without the marker comes back
	 * unchanged, so a caller that requires encryption compares the two.
	 */
	public static function decrypt_from_storage( string $stored ): string {
		return self::decrypt( $stored );
	}

	/**
	 * 32-byte encryption key derived from this site's WordPress salts, so the
	 * ciphertext is bound to the install and never stored alongside the data.
	 * Rotating the salts makes existing secrets undecryptable — decrypt() then
	 * returns '' (treated as "unset", the user re-enters the key) rather than
	 * fataling. Uses AUTH_KEY + SECURE_AUTH_SALT, falling back to wp_salt().
	 */
	private static function secret_key(): string {
		$material = '';
		if ( defined( 'AUTH_KEY' ) ) {
			$material .= (string) AUTH_KEY;
		}
		if ( defined( 'SECURE_AUTH_SALT' ) ) {
			$material .= (string) SECURE_AUTH_SALT;
		}
		if ( '' === $material && function_exists( 'wp_salt' ) ) {
			$material = (string) wp_salt( 'secure_auth' );
		}
		return sodium_crypto_generichash( 'xspeed-secret-v1|' . $material, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/**
	 * Authenticated-encrypt a non-empty plaintext with libsodium's secretbox
	 * (XSalsa20-Poly1305). The random nonce is prepended to the ciphertext and
	 * the whole thing base64'd behind the version marker. libsodium ships in
	 * PHP core from 7.2 (our floor is 7.4); if it were somehow unavailable we
	 * store plaintext rather than fatal — masking on read still applies.
	 */
	private static function encrypt( string $plain ): string {
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return $plain;
		}
		try {
			$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = sodium_crypto_secretbox( $plain, $nonce, self::secret_key() );
		} catch ( \Throwable $e ) {
			return $plain;
		}
		return self::SECRET_CIPHER_PREFIX . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- transport encoding for ciphertext, not obfuscation.
	}

	/**
	 * Reverse encrypt(). A value without the marker is legacy plaintext (or
	 * empty) and is returned as-is — the encryption rollout is lazy, so reads
	 * keep working before the first re-save. A marked value that fails to
	 * decrypt (salts rotated, row tampered) returns '' so the caller behaves as
	 * "no credential set", never a fatal.
	 */
	private static function decrypt( string $stored ): string {
		if ( 0 !== strpos( $stored, self::SECRET_CIPHER_PREFIX ) ) {
			return $stored;
		}
		if ( ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, strlen( self::SECRET_CIPHER_PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding our own ciphertext envelope.
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		try {
			$plain = sodium_crypto_secretbox_open( $cipher, $nonce, self::secret_key() );
		} catch ( \Throwable $e ) {
			return '';
		}
		return ( false === $plain ) ? '' : $plain;
	}

	/**
	 * Whether the current write is an MCP write that may NOT touch secret
	 * fields — i.e. it came in over MCP and the connection lacks the `configure`
	 * grant. Keeps credential writes off the default MCP surface (#116). Guarded
	 * by class_exists so Settings_Manager never hard-depends on the MCP module.
	 */
	/**
	 * Whether the call now running may change this module's settings. False
	 * on multisite for an MCP call, or a signed-in user's own request to
	 * xSpeed, made for someone who is not a network administrator, on a
	 * module in network_shared_modules().
	 *
	 * @param string $slug Module slug.
	 */
	public static function network_write_allowed( string $slug ): bool {
		if ( ! in_array( $slug, self::network_shared_modules(), true ) || ! class_exists( '\\XSpeed\\Modules\\Mcp\\Mcp_Principal' ) ) {
			return true;
		}
		return \XSpeed\Modules\Mcp\Mcp_Principal::may_reach_network();
	}

	private static function mcp_write_blocked(): bool {
		if ( ! class_exists( '\\XSpeed\\Modules\\Mcp\\Mcp_Tools' ) ) {
			return false;
		}
		return \XSpeed\Modules\Mcp\Mcp_Tools::in_dispatch()
			&& ! \XSpeed\Modules\Mcp\Mcp_Tools::can_configure();
	}

	/** Compact human form of a setting value for the change log. */
	private static function describe_value( $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'on' : 'off';
		}
		if ( is_array( $value ) ) {
			return count( $value ) . ' item' . ( 1 === count( $value ) ? '' : 's' );
		}
		if ( null === $value ) {
			return '—';
		}
		$str = (string) $value;
		return strlen( $str ) > 40 ? substr( $str, 0, 39 ) . '…' : $str;
	}

	/**
	 * Which surface performed this write. MCP is detected via the tool
	 * dispatcher's in-flight flag; the dashboard UI writes through REST.
	 */
	private static function source_channel(): string {
		if ( class_exists( '\\XSpeed\\Modules\\Mcp\\Mcp_Tools' ) && \XSpeed\Modules\Mcp\Mcp_Tools::in_dispatch() ) {
			return 'mcp';
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'dashboard';
		}
		return 'admin';
	}

	/**
	 * Run any pending schema migrations for a module. Called by
	 * Module_Registry before boot(). Idempotent — migrations only run once
	 * per version bump because we persist `_version` after each successful
	 * migration step.
	 */
	public static function run_migrations( Module $module ): void {
		$migrations = $module->migrations();
		if ( empty( $migrations ) ) {
			return;
		}
		$option_key = self::option_key( $module->slug() );
		$stored     = get_option( $option_key, null );
		if ( null === $stored ) {
			return; // fresh install — no data to migrate.
		}
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$from = isset( $stored['_version'] ) ? (string) $stored['_version'] : '0.0.0';

		// This runs for every module on every request, and almost always
		// finds nothing to do: only sort and walk the list when a step is
		// newer than the stored version (#1028).
		$pending = false;
		foreach ( $migrations as $target => $unused ) {
			if ( version_compare( $from, (string) $target, '<' ) ) {
				$pending = true;
				break;
			}
		}
		if ( ! $pending ) {
			return;
		}

		// Sort migrations by version ascending.
		uksort(
			$migrations,
			static function ( $a, $b ) {
				return version_compare( (string) $a, (string) $b );
			}
		);

		$dirty = false;
		foreach ( $migrations as $target => $callable ) {
			$target = (string) $target;
			if ( version_compare( $from, $target, '>=' ) ) {
				continue;
			}
			$migrated = call_user_func( $callable, $stored );
			if ( is_array( $migrated ) ) {
				$stored             = $migrated;
				$stored['_version'] = $target;
				$from               = $target;
				$dirty              = true;
			}
		}

		if ( $dirty ) {
			update_option( $option_key, $stored );
		}
	}

	/**
	 * Coerce a stored value to the schema's declared type — used on read
	 * to defend against options edited by hand or imported across versions.
	 */
	private static function coerce( $value, array $spec ) {
		$type = $spec['type'] ?? 'string';
		switch ( $type ) {
			case 'bool':
				return (bool) $value;
			case 'int':
				$v = (int) $value;
				if ( isset( $spec['min'] ) ) {
					$v = max( (int) $spec['min'], $v );
				}
				if ( isset( $spec['max'] ) ) {
					$v = min( (int) $spec['max'], $v );
				}
				return $v;
			case 'enum':
				return in_array( $value, $spec['options'] ?? array(), true )
					? $value
					: ( $spec['default'] ?? null );
			case 'list':
				if ( ! is_array( $value ) ) {
					return $spec['default'] ?? array();
				}
				return array_values( array_filter( $value, 'is_scalar' ) );
			case 'url':
				// A deliberately-cleared URL must read back as empty, not snap
				// to the schema default — `?:` swallowed the empty string and
				// resurrected the default on every read. (#197)
				if ( '' === trim( (string) $value ) ) {
					return '';
				}
				$url = esc_url_raw( (string) $value );
				if ( ! empty( $spec['endpoint'] ) && ! self::is_endpoint_url( $url ) ) {
					// A hand-edited or pre-validation stored value that can't
					// be called reads back as empty, so consumers see "no
					// endpoint configured" instead of silently failing on it.
					return $spec['default'] ?? '';
				}
				return $url ?: ( $spec['default'] ?? '' );
			case 'media':
				// Media-library image URL. Empty is a valid "no image" state.
				// esc_url_raw alone lets through any safe URL (…/evil.txt,
				// non-images) which then renders as a broken <img>; require it
				// to look like an image and drop anything else to empty.
				$media = esc_url_raw( (string) $value );
				return ( '' === $media || self::is_image_url( $media ) ) ? $media : '';
			case 'secret':
				// A credential (API token, password, …). Stored encrypted at
				// rest (SECRET_CIPHER_PREFIX). Reading decrypts to plaintext so
				// the engine — Cloudflare purge, Redis auth — gets the real
				// value; the masking that keeps it out of REST/MCP/dashboard
				// payloads happens later, at the output boundary (get_public),
				// never here. Legacy unencrypted values pass straight through.
				return self::decrypt( (string) $value );
			case 'string':
			default:
				// A `raw` string is used as a name, not shown as text: the Redis
				// key prefix. Escaping it turned a `<` in WP_CACHE_KEY_SALT into
				// `&lt;`, so PHP read and flushed keys under one prefix while the
				// drop-in wrote them under another. Writes validate it instead
				// (raw_text_is_safe()). (#1029)
				if ( ! empty( $spec['raw'] ) && is_scalar( $value ) ) {
					return (string) $value;
				}
				return sanitize_text_field( (string) $value );
		}
	}

	/**
	 * Whether a `raw` string can be stored and written to wp-config.php as
	 * typed: valid UTF-8 on one line, with no tab or other control character.
	 * Everything else, `<`, `&`, quotes and spaces included, is kept as it is.
	 */
	public static function raw_text_is_safe( string $value ): bool {
		return 1 !== preg_match( '/[\x00-\x1F\x7F]/', $value )
			&& ( '' === $value || 1 === preg_match( '//u', $value ) );
	}

	/**
	 * The value update() would store for one field, or null when the schema
	 * rejects it and update() would keep the value in effect.
	 *
	 * For a module that must judge a write before it is made, with the same
	 * coercion the write applies, such as Object Cache testing a changed
	 * connection. (#692)
	 *
	 * @param mixed $value Submitted value.
	 * @param array $spec  Field spec from settings_schema().
	 * @return mixed|null
	 */
	public static function validated_value( $value, array $spec ) {
		[ $coerced, $valid ] = self::validate_field( $value, $spec );
		return $valid ? $coerced : null;
	}

	/**
	 * A URL typed without a scheme, given https:// rather than the http://
	 * esc_url_raw() would add (#1140). People type `fonts.gstatic.com`; an
	 * http preconnect or font preload points at an origin the page never
	 * loads from, so the hint is wasted. `cdn.example.com:8443` was dropped
	 * outright, because esc_url_raw() read `cdn.example.com` as a scheme.
	 *
	 * Only a bare host (optionally with a port or path) changes. Anything
	 * with a scheme, including an explicit http:// and the unsafe ones
	 * esc_url_raw() then drops, and a protocol-relative or site path, is
	 * passed through untouched.
	 */
	private static function default_https( string $url ): string {
		$url = trim( $url );
		if ( '' === $url || '/' === $url[0] || '#' === $url[0] || '?' === $url[0] ) {
			return $url;
		}
		// `name:` is a scheme unless a digit follows the colon, which makes
		// it a port (`cdn.example.com:8443`).
		if ( preg_match( '/^[a-z][a-z0-9+.\-]*:(?!\d)/i', $url ) ) {
			return $url;
		}
		return 'https://' . $url;
	}

	/**
	 * Validate one field; returns [ coerced_value, was_valid ]. Distinct
	 * from coerce() because validate is strict (out-of-range int is
	 * INVALID) while coerce is forgiving (clamps to range).
	 */
	private static function validate_field( $value, array $spec ): array {
		$type = $spec['type'] ?? 'string';
		switch ( $type ) {
			case 'bool':
				// Strictly validate (don't blindly (bool)-cast). A plain cast
				// treated every non-empty string as true, so a client sending
				// the string "false" (or any junk text) silently ENABLED the
				// toggle. filter_var with FILTER_NULL_ON_FAILURE accepts the
				// real bool-ish forms (true/false, 1/0, "1"/"0", "true"/
				// "false", "yes"/"no", "on"/"off") and returns null for
				// anything else — which we report as invalid so the previous
				// stored value is kept, mirroring int/enum. (FBS-82158)
				$b = filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
				if ( null === $b ) {
					return array( null, false );
				}
				return array( $b, true );
			case 'int':
				if ( ! is_numeric( $value ) ) {
					return array( null, false );
				}
				$v = (int) $value;
				if ( isset( $spec['min'] ) && $v < (int) $spec['min'] ) {
					return array( null, false );
				}
				if ( isset( $spec['max'] ) && $v > (int) $spec['max'] ) {
					return array( null, false );
				}
				return array( $v, true );
			case 'enum':
				$ok = in_array( $value, $spec['options'] ?? array(), true );
				return array( $ok ? $value : null, $ok );
			case 'list':
				if ( ! is_array( $value ) ) {
					return array( null, false );
				}
				$item_type = $spec['item_type'] ?? 'string';
				$out       = array();
				foreach ( $value as $item ) {
					// Skip non-scalar items (e.g. a nested array). Casting one
					// with (string) emits an "Array to string conversion"
					// warning and stores the garbage literal "Array" — coerce()
					// already filters these via is_scalar; mirror it here.
					// (FBS-82172 Bug 4)
					if ( ! is_scalar( $item ) ) {
						continue;
					}
					if ( 'url' === $item_type ) {
						$u = esc_url_raw( self::default_https( (string) $item ) );
						if ( $u ) {
							$out[] = $u;
						}
					} elseif ( 'path' === $item_type ) {
						$out[] = self::sanitize_path_pattern( (string) $item );
					} else {
						$out[] = sanitize_text_field( (string) $item );
					}
				}
				return array( $out, true );
			case 'url':
				// Empty is a valid "cleared" state, not invalid input — same
				// as `media` below. Reporting it invalid made the previous
				// stored value stick, so clearing a URL field appeared to
				// "come back" a moment later when the save echo landed. (#197)
				if ( '' === trim( (string) $value ) ) {
					return array( '', true );
				}
				$u = esc_url_raw( self::default_https( (string) $value ) );
				if ( ! empty( $spec['endpoint'] ) && ! self::is_endpoint_url( $u ) ) {
					return array( null, false );
				}
				return array( $u, (bool) $u );
			case 'media':
				// Empty (cleared logo) is valid; any non-empty value must be a
				// safe URL after esc_url_raw AND look like an image, so a
				// non-image URL (…/evil.txt) is rejected rather than stored to
				// render as a broken <img>.
				$m = esc_url_raw( (string) $value );
				if ( '' === (string) $value ) {
					return array( '', true );
				}
				$ok = '' !== $m && self::is_image_url( $m );
				return array( $ok ? $m : '', $ok );
			case 'secret':
				// Validated like a string; encryption is applied uniformly in
				// update() after this returns, so a secret carried over from the
				// current stored value gets encrypted the same way a freshly
				// entered one does. Masked placeholders never reach here — update()
				// filters them out before validating. (#115)
				return array( sanitize_text_field( (string) $value ), true );
			case 'string':
			default:
				if ( ! empty( $spec['raw'] ) ) {
					if ( ! is_scalar( $value ) || ! self::raw_text_is_safe( (string) $value ) ) {
						return array( null, false );
					}
					return array( (string) $value, true );
				}
				return array( sanitize_text_field( (string) $value ), true );
		}
	}

	/**
	 * Whether a URL is something an HTTP client could actually call.
	 *
	 * `url` fields flagged `endpoint => true` in the schema hold URLs the
	 * plugin will POST to (a critical-CSS generator, an unused-CSS
	 * generator). esc_url_raw() alone is not enough for those:
	 * `nahid@wpdeveloper.com` — an email address pasted into the field —
	 * comes back as `http://nahid@wpdeveloper.com`, a syntactically valid
	 * URL whose userinfo is the whole address, and the feature then fails
	 * silently for as long as nobody rereads the field. Require a real
	 * http(s) scheme and a host, and refuse userinfo outright: no
	 * endpoint of ours authenticates that way, and accepting it is how
	 * that address survived in production. (xspeed-pro#77)
	 */
	public static function is_endpoint_url( string $url ): bool {
		if ( '' === $url ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return false;
		}
		if ( ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) ) {
			return false;
		}
		if ( '' === (string) ( $parts['host'] ?? '' ) ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		return true;
	}

	/**
	 * sanitize_text_field() for a URL path pattern, minus one step: it keeps
	 * percent-encoded octets.
	 *
	 * sanitize_text_field() deletes every `%XX`, so an excluded URL pasted as
	 * `/%e7%ac%ac%e5%8d%81/` (how WordPress spells a Chinese slug) was saved
	 * as `//`, and `/%e8%b3%bc%e7%89%a9%e8%bb%8a` as `/`, which "contains"-
	 * matches every page and turned the page cache off for the whole site.
	 * The `%` is swapped for a private-use character while the rest of
	 * sanitize_text_field() runs (tags, line breaks, invalid UTF-8), then
	 * swapped back.
	 *
	 * Escapes are stored in lower case, the spelling the page cache matches
	 * paths in. An entry copied from Chrome's address bar arrives as
	 * `/%E8%81%AF…/`; stored as typed, it never matched.
	 */
	private static function sanitize_path_pattern( string $value ): string {
		$mark  = "\u{E000}";
		$value = str_replace( $mark, '', $value );
		$value = str_replace( $mark, '%', sanitize_text_field( str_replace( '%', $mark, $value ) ) );
		return (string) preg_replace_callback(
			'/%[0-9a-fA-F]{2}/',
			static function ( array $m ): string {
				return strtolower( $m[0] );
			},
			$value
		);
	}

	/**
	 * Whether a URL looks like an image — used to gate `media` fields so a
	 * non-image URL can't be stored and later rendered as a broken <img>
	 * (e.g. the white-label brand logo, FBS-82222). Tests the path extension
	 * against the known image types (query/fragment tolerated). Not a content
	 * check — a cheap, deterministic guard that pairs with the front-end
	 * onError fallback; the Media Library picker already yields conforming
	 * http(s) upload URLs. (data: URIs are stripped by esc_url_raw upstream,
	 * since `data` isn't an allowed protocol, so they never reach here.)
	 */
	private static function is_image_url( string $url ): bool {
		$url = trim( $url );
		if ( '' === $url ) {
			return false;
		}
		// Drop the query string + fragment so ?ver=… / #frag don't defeat the
		// extension test (e.g. logo.webp?v=2). Plain string ops — no WP URL
		// parser dependency on this low-level coercion path.
		$path = (string) preg_replace( '/[?#].*$/', '', $url );
		return (bool) preg_match( '/\.(jpe?g|png|gif|svg|webp|avif|ico|bmp)$/i', $path );
	}

	private static function defaults_from_schema( array $schema ): array {
		$out = array();
		foreach ( $schema as $key => $spec ) {
			$out[ $key ] = $spec['default'] ?? null;
		}
		return $out;
	}

	private static function option_key( string $slug ): string {
		return self::OPTION_PREFIX . $slug;
	}
}
