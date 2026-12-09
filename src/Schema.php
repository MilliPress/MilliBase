<?php
/**
 * Parses a declarative PHP settings array into defaults, JSON schema, and client config.
 *
 * @package MilliBase
 * @author  Philipp Wellmer <hello@millipress.com>
 */

namespace MilliBase;

use MilliBase\Fields\FieldInterface;

/**
 * Handles the declarative schema: extracts defaults from field definitions,
 * generates JSON schema for show_in_rest, and generates client-safe config.
 *
 * @since 1.0.0
 */
final class Schema {

	/**
	 * Map of field type identifier → handler class for schema dispatch.
	 *
	 * @since 2.3.0
	 * @var array<string, class-string<FieldInterface>>
	 */
	private const FIELD_HANDLERS = array(
		'text'       => Fields\Text::class,
		'number'     => Fields\Number::class,
		'select'     => Fields\Select::class,
		'toggle'     => Fields\Toggle::class,
		'color'      => Fields\Color::class,
		'code'       => Fields\Code::class,
		'password'   => Fields\Password::class,
		'key'        => Fields\Password::class,
		'token-list' => Fields\TokenList::class,
		'unit'       => Fields\Unit::class,
	);

	/**
	 * The full configuration array.
	 *
	 * @since 1.0.0
	 * @var array<string, mixed>
	 */
	private array $config;

	/**
	 * Cached defaults extracted from field definitions.
	 *
	 * @since 1.0.0
	 * @var array<string, array<string, mixed>>|null
	 */
	private ?array $defaults = null;

	/**
	 * Cached field-by-key index (dot-notation key → field definition).
	 *
	 * @since 2.3.0
	 * @var array<string, array<string, mixed>>|null
	 */
	private ?array $field_index = null;

	/**
	 * Cached field-type handler instances, keyed by type identifier.
	 *
	 * @since 2.3.0
	 * @var array<string, FieldInterface>
	 */
	private array $handler_cache = array();

	/**
	 * Create a new Schema instance.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $config The full settings configuration array.
	 */
	public function __construct( array $config ) {
		$config['tabs'] = $this->normalize_tabs( is_array( $config['tabs'] ?? null ) ? $config['tabs'] : array() );
		$this->config   = $config;
	}

	/**
	 * Extract default settings from all field definitions in the schema.
	 *
	 * Returns a nested array keyed by module (from dot-notation field keys).
	 * Results are cached after the first call.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_defaults(): array {
		if ( null !== $this->defaults ) {
			return $this->defaults;
		}

		$defaults = array();

		foreach ( $this->get_all_fields() as $field ) {
			if ( ! isset( $field['key'] ) || ! is_string( $field['key'] ) ) {
				continue;
			}

			// Buttons have no default value.
			if ( ( $field['type'] ?? '' ) === 'button' ) {
				continue;
			}

			$parts = explode( '.', $field['key'] );
			if ( count( $parts ) < 2 ) {
				continue;
			}

			$module = $parts[0];
			$key    = $parts[1];

			// Internal keys starting with an underscore are presentation-only.
			if ( str_starts_with( $key, '_' ) ) {
				continue;
			}

			if ( ! isset( $defaults[ $module ] ) ) {
				$defaults[ $module ] = array();
			}

			$defaults[ $module ][ $key ] = $field['default'] ?? null;
		}

		// Extract active-toggle defaults from sections (field defaults take precedence).
		foreach ( $this->get_all_sections() as $section ) {
			$toggle = $this->normalize_active( $section['active'] ?? null );
			if ( ! $toggle ) {
				continue;
			}

			$parts = explode( '.', $toggle['key'] );
			if ( count( $parts ) < 2 ) {
				continue;
			}

			$module = $parts[0];
			$key    = $parts[1];

			if ( ! isset( $defaults[ $module ] ) ) {
				$defaults[ $module ] = array();
			}

			// Field defaults take precedence over toggle defaults.
			if ( ! array_key_exists( $key, $defaults[ $module ] ) ) {
				$defaults[ $module ][ $key ] = $toggle['default'];
			}
		}

		$this->defaults = $defaults;
		return $defaults;
	}

	/**
	 * Generate a JSON schema for WordPress register_setting() show_in_rest.
	 *
	 * When $defaults is null, uses schema-extracted defaults (UI fields only).
	 * Pass full defaults (including non-UI fields) to generate a complete schema.
	 *
	 * UI fields delegate to their field-type handler (e.g. `enum` for select,
	 * `minimum`/`maximum` for number); non-UI defaults fall back to PHP-type inference.
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Delegates to field-type handlers for UI fields.
	 *
	 * @param array<string, array<string, mixed>>|null $defaults Optional defaults to generate schema from.
	 *
	 * @return array<string, mixed>
	 */
	public function get_rest_schema( ?array $defaults = null ): array {
		if ( null === $defaults ) {
			$defaults = $this->get_defaults();
		}
		$index  = $this->get_field_index();
		$schema = array(
			'type'       => 'object',
			'properties' => array(),
		);

		foreach ( $defaults as $module_key => $module_settings ) {
			$module_schema = array(
				'type'       => 'object',
				'properties' => array(),
			);

			foreach ( $module_settings as $key => $value ) {
				$field    = $index[ "{$module_key}.{$key}" ] ?? null;
				$property = array( 'type' => $this->php_type_to_json( $value ) );

				if ( null !== $field ) {
					$handler = $this->handler( is_string( $field['type'] ?? null ) ? $field['type'] : '' );
					if ( null !== $handler ) {
						$property = $handler->get_schema( $field );
					}
				}

				// When the default is null, the registered schema must also
				// accept null — otherwise WP REST validates the stored value
				// and `prepare_value()` returns null for the entire option,
				// breaking every consumer that reads it. JSON Schema permits
				// an array of types for exactly this case.
				if ( null === $value ) {
					$type             = $property['type'] ?? 'string';
					$property['type'] = is_array( $type ) ? array_merge( $type, array( 'null' ) ) : array( $type, 'null' );
				}

				$module_schema['properties'][ $key ] = $property;
			}

			$schema['properties'][ $module_key ] = $module_schema;
		}

		return $schema;
	}

	/**
	 * Sanitize a settings payload before it's written to the database.
	 *
	 * Dispatches each known field through its handler, runs `sanitize_text_field()`
	 * on strings without a handler (e.g. non-UI defaults declared via `defaults`),
	 * and drops keys not declared in the schema.
	 *
	 * Pass the full defaults (including non-UI keys) when wiring this as a
	 * `sanitize_callback` — see {@see Manager::register_settings()}.
	 *
	 * @since 2.3.0
	 *
	 * @param mixed                                    $values   The raw value to be persisted.
	 * @param array<string, array<string, mixed>>|null $defaults Optional full defaults to use as the key allow-list.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function sanitize( $values, ?array $defaults = null ): array {
		if ( ! is_array( $values ) ) {
			return array();
		}

		if ( null === $defaults ) {
			$defaults = $this->get_defaults();
		}
		$index = $this->get_field_index();
		$clean = array();

		foreach ( $values as $module => $module_values ) {
			if ( ! isset( $defaults[ $module ] ) || ! is_array( $module_values ) ) {
				continue;
			}

			$clean[ $module ] = array();

			foreach ( $module_values as $key => $raw ) {
				if ( ! array_key_exists( $key, $defaults[ $module ] ) ) {
					continue;
				}

				$field = $index[ "{$module}.{$key}" ] ?? null;

				if ( null !== $field ) {
					$handler = $this->handler( is_string( $field['type'] ?? null ) ? $field['type'] : '' );
					if ( null !== $handler ) {
						$clean[ $module ][ $key ] = $handler->sanitize( $raw, $field );
						continue;
					}
				}

				if ( is_string( $raw ) && function_exists( 'sanitize_text_field' ) ) {
					$clean[ $module ][ $key ] = sanitize_text_field( $raw );
				} else {
					$clean[ $module ][ $key ] = $raw;
				}
			}
		}

		return $clean;
	}

	/**
	 * Validate a payload against the fields' `pattern` constraints (full-match,
	 * like the HTML attribute). Never rewrites a value: failures are reported
	 * so the caller can reject the write. Empty strings pass; a field's
	 * `pattern_message` overrides the message.
	 *
	 * @since 2.10.0
	 * @since 2.11.2 Checks numbers and booleans as the string they are stored as.
	 *
	 * @param mixed $values The payload about to be persisted.
	 *
	 * @return array<string, string> Messages keyed by dot-notation field key; empty when valid.
	 */
	public function validate( $values ): array {
		if ( ! is_array( $values ) ) {
			return array();
		}

		$errors = array();

		foreach ( $this->get_field_index() as $key => $field ) {
			$pattern = $field['pattern'] ?? null;
			if ( ! is_string( $pattern ) || '' === $pattern ) {
				continue;
			}

			list( $module, $name ) = array_pad( explode( '.', $key, 2 ), 2, '' );

			$module_values = $values[ $module ] ?? null;
			$value         = is_array( $module_values ) ? ( $module_values[ $name ] ?? null ) : null;
			$value         = is_scalar( $value ) ? (string) $value : '';
			if ( '' === $value ) {
				continue;
			}

			if ( 1 === preg_match( self::full_match_regex( $pattern ), $value ) ) {
				continue;
			}

			$message = $field['pattern_message'] ?? null;
			$label   = is_string( $field['label'] ?? null ) && '' !== $field['label'] ? $field['label'] : $key;

			$errors[ $key ] = is_string( $message ) && '' !== $message
				? $message
				/* translators: %s: field label. */
				: sprintf( __( '%s contains characters that are not allowed.', 'millibase' ), $label );
		}

		return $errors;
	}

	/**
	 * Delimit and anchor a `pattern`, using a delimiter absent from it.
	 *
	 * @since 2.10.0
	 *
	 * @param string $pattern The field's `pattern` value.
	 *
	 * @return string
	 */
	private static function full_match_regex( string $pattern ): string {
		$delimiter = '/';
		foreach ( array( '/', '#', '~', '%', '@' ) as $candidate ) {
			if ( false === strpos( $pattern, $candidate ) ) {
				$delimiter = $candidate;
				break;
			}
		}

		return $delimiter . '^(?:' . $pattern . ')$' . $delimiter . 'u';
	}

	/**
	 * Resolve a field-type handler instance, with caching.
	 *
	 * @since 2.3.0
	 *
	 * @param string $type The field type identifier (e.g. 'text', 'number').
	 *
	 * @return FieldInterface|null The handler, or null for unknown types.
	 */
	private function handler( string $type ): ?FieldInterface {
		if ( ! isset( self::FIELD_HANDLERS[ $type ] ) ) {
			return null;
		}

		if ( ! isset( $this->handler_cache[ $type ] ) ) {
			$class                        = self::FIELD_HANDLERS[ $type ];
			$this->handler_cache[ $type ] = new $class();
		}

		return $this->handler_cache[ $type ];
	}

	/**
	 * Build (or return cached) index of fields keyed by their dot-notation key.
	 *
	 * @since 2.3.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function get_field_index(): array {
		if ( null !== $this->field_index ) {
			return $this->field_index;
		}

		$index = array();
		foreach ( $this->get_all_fields() as $field ) {
			if ( isset( $field['key'] ) && is_string( $field['key'] ) ) {
				$index[ $field['key'] ] = $field;
			}
		}

		$this->field_index = $index;
		return $this->field_index;
	}

	/**
	 * Generate the client-safe configuration for the React UI.
	 *
	 * Strips PHP callbacks and server-only properties. Sections declaring a
	 * `capability` the current user lacks are omitted (render/REST only —
	 * defaults stay viewer-agnostic, see {@see get_defaults()}).
	 *
	 * @since 1.0.0
	 * @since 2.6.0 Honors a per-section `capability`.
	 *
	 * @return array<string, mixed>
	 */
	public function to_client_array(): array {
		$tabs = array();

		$config_tabs = is_array( $this->config['tabs'] ?? null ) ? $this->config['tabs'] : array();
		foreach ( $config_tabs as $tab ) {
			if ( ! is_array( $tab ) ) {
				continue;
			}

			$client_tab = array(
				'name'  => $tab['name'] ?? '',
				'title' => $tab['title'] ?? '',
			);

			if ( isset( $tab['type'] ) ) {
				$client_tab['type'] = $tab['type'];
			}

			if ( isset( $tab['component'] ) ) {
				$client_tab['component'] = $tab['component'];
			}

			if ( ! empty( $tab['accordion'] ) ) {
				$client_tab['accordion'] = true;
			}

			if ( isset( $tab['intro'] ) && is_string( $tab['intro'] ) ) {
				$client_tab['intro'] = $this->sanitize_intro( $tab['intro'] );
			}

			if ( isset( $tab['sections'] ) && is_array( $tab['sections'] ) ) {
				$client_tab['sections'] = array();

				foreach ( $tab['sections'] as $section ) {
					if ( ! is_array( $section ) ) {
						continue;
					}

					if (
						isset( $section['capability'] )
						&& is_string( $section['capability'] )
						&& ! current_user_can( $section['capability'] )
					) {
						continue;
					}

					$client_section = array(
						'id'    => $section['id'] ?? '',
						'title' => $section['title'] ?? '',
						'open'  => $section['open']
						?? ( isset( $section['status'] ) ? 'error' : true ),
					);

					if ( isset( $section['icon'] ) ) {
						$client_section['icon'] = $section['icon'];
					}

					if ( isset( $section['group'] ) && is_string( $section['group'] ) ) {
						$client_section['group'] = $section['group'];
					}

					if ( isset( $section['status'] ) ) {
						$client_section['status'] = $section['status'];
					}

					if ( isset( $section['intro'] ) && is_string( $section['intro'] ) ) {
						$client_section['intro'] = $this->sanitize_intro( $section['intro'] );
					}

					$badge = $this->normalize_badge( $section['badge'] ?? null );
					if ( $badge ) {
						$client_section['badge'] = $badge;
					}

					$active = $this->normalize_active( $section['active'] ?? null );
					if ( $active ) {
						$client_section['active'] = $active;
					}

					if ( isset( $section['fields'] ) && is_array( $section['fields'] ) ) {
						$client_section['fields'] = array();

						foreach ( $section['fields'] as $field ) {
							if ( ! is_array( $field ) ) {
								continue;
							}

							/** @var array<string, mixed> $field */
							$client_field = $this->field_to_client( $field );
							if ( $client_field ) {
								$client_section['fields'][] = $client_field;
							}
						}
					}

					$client_tab['sections'][] = $client_section;
				}
			}

			$tabs[] = $client_tab;
		}

		return array(
			'tabs'     => $tabs,
			'defaults' => $this->get_defaults(),
		);
	}

	/**
	 * Get all fields from all tabs and sections (flattened).
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_all_fields(): array {
		$fields = array();

		$config_tabs = is_array( $this->config['tabs'] ?? null ) ? $this->config['tabs'] : array();
		foreach ( $config_tabs as $tab ) {
			if ( ! is_array( $tab ) || ! isset( $tab['sections'] ) || ! is_array( $tab['sections'] ) ) {
				continue;
			}
			foreach ( $tab['sections'] as $section ) {
				if ( ! is_array( $section ) || ! isset( $section['fields'] ) || ! is_array( $section['fields'] ) ) {
					continue;
				}
				foreach ( $section['fields'] as $field ) {
					if ( ! is_array( $field ) ) {
						continue;
					}
					/** @var array<string, mixed> $field */
					$fields[] = $field;
				}
			}
		}

		return $fields;
	}

	/**
	 * Collect dot-notation keys of fields flagged to survive a full reset.
	 *
	 * A field opts in with `'preserve' => true`; {@see Settings::reset()} reads
	 * this list to re-store those values after deleting the option.
	 *
	 * @since 2.6.4
	 *
	 * @return array<int, string>
	 */
	public function get_preserved_keys(): array {
		$keys = array();

		foreach ( $this->get_all_fields() as $field ) {
			if ( empty( $field['preserve'] ) || ! isset( $field['key'] ) || ! is_string( $field['key'] ) ) {
				continue;
			}
			$keys[] = $field['key'];
		}

		return $keys;
	}

	/**
	 * Build the per-field partial-mask map for stored secrets.
	 *
	 * Collects `type: 'key'` fields whose storage key denotes an encrypted (enc_)
	 * value, keyed by dot-notation "module.key". A field's optional `mask`
	 * configures the reveal: absent → defaults; `array{first:n,last:m}` → custom
	 * amounts; `'full'` → field is omitted from the map so
	 * {@see Settings::redact_secrets()} falls back to a full bullet mask;
	 * `'structured'` (or any array with `'structured' => true`) → preserves
	 * non-alphanumeric chars (dashes, slashes, colons) in the masked middle so
	 * the rendered placeholder keeps the input's visual shape. Consumed at the
	 * REST boundary.
	 *
	 * @since 2.6.0
	 *
	 * @return array<string, array{first:int, last:int, structured:bool}>
	 */
	public function get_secret_mask_map(): array {
		$map = array();

		foreach ( $this->get_all_fields() as $field ) {
			if ( ( $field['type'] ?? null ) !== 'key' || ! isset( $field['key'] ) || ! is_string( $field['key'] ) ) {
				continue;
			}

			$parts = explode( '.', $field['key'] );
			if ( count( $parts ) < 2 || strpos( $parts[1], 'enc_' ) !== 0 ) {
				continue;
			}

			$config = Settings::normalize_mask_config( $field['mask'] ?? null );
			if ( null === $config ) {
				continue;
			}

			$map[ $field['key'] ] = $config;
		}

		return $map;
	}

	/**
	 * Get all sections from all tabs (flattened).
	 *
	 * @since 1.1.0
	 *
	 * @return array<int, array<int|string, mixed>>
	 */
	public function get_all_sections(): array {
		$sections = array();

		$config_tabs = is_array( $this->config['tabs'] ?? null ) ? $this->config['tabs'] : array();
		foreach ( $config_tabs as $tab ) {
			if ( ! is_array( $tab ) || ! isset( $tab['sections'] ) || ! is_array( $tab['sections'] ) ) {
				continue;
			}
			foreach ( $tab['sections'] as $section ) {
				if ( is_array( $section ) ) {
					$sections[] = $section;
				}
			}
		}

		return $sections;
	}

	/**
	 * Normalize an active-toggle configuration into a standard array form.
	 *
	 * Accepts either a string shorthand ('module.key') or an array
	 * with 'key', optional 'default', and optional 'lock' condition.
	 * Returns null for invalid input.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $active The active-toggle configuration.
	 *
	 * @return array{key: string, default: bool, lock?: array<int|string, mixed>}|null
	 */
	public function normalize_active( $active ): ?array {
		if ( is_string( $active ) && '' !== $active ) {
			return array(
				'key'     => $active,
				'default' => false,
			);
		}

		if ( is_array( $active ) && isset( $active['key'] ) && is_string( $active['key'] ) && '' !== $active['key'] ) {
			$normalized = array(
				'key'     => $active['key'],
				'default' => (bool) ( $active['default'] ?? false ),
			);
			// Pass a `lock` condition through to the client, where it gates
			// the header toggle's editability (same syntax as field `lock`).
			if ( isset( $active['lock'] ) && is_array( $active['lock'] ) ) {
				$normalized['lock'] = $active['lock'];
			}
			return $normalized;
		}

		return null;
	}

	/**
	 * Sanitize an intro string for the client.
	 *
	 * Strings containing markup are reduced to a limited inline-HTML
	 * allowlist; plain text and component names pass through untouched.
	 *
	 * @since 2.7.0
	 *
	 * @param string $intro The intro string from the schema.
	 *
	 * @return string
	 */
	private function sanitize_intro( string $intro ): string {
		if ( false === strpos( $intro, '<' ) ) {
			return $intro;
		}

		return wp_kses(
			$intro,
			array(
				'p'      => array(),
				'br'     => array(),
				'strong' => array(),
				'em'     => array(),
				'code'   => array(),
				'a'      => array(
					'href'   => true,
					'target' => true,
					'rel'    => true,
				),
				'ul'     => array(),
				'ol'     => array(),
				'li'     => array(),
			)
		);
	}

	/**
	 * Normalize a section badge definition to `label` + `tone`.
	 *
	 * Accepts a plain string label or an array with `label` and an
	 * optional `tone`; unknown tones fall back to `info`.
	 *
	 * @since 2.7.0
	 *
	 * @param mixed $badge The badge definition from the schema.
	 *
	 * @return array{label: string, tone: string}|null
	 */
	private function normalize_badge( $badge ): ?array {
		if ( is_string( $badge ) ) {
			$badge = array( 'label' => $badge );
		}

		if ( ! is_array( $badge ) || ! is_string( $badge['label'] ?? null ) || '' === $badge['label'] ) {
			return null;
		}

		$tone = $badge['tone'] ?? '';

		return array(
			'label' => $badge['label'],
			'tone'  => in_array( $tone, array( 'info', 'warning', 'ok', 'error' ), true ) ? $tone : 'info',
		);
	}

	/**
	 * Convert a field definition to a client-safe array.
	 *
	 * Copies only whitelisted properties to prevent leaking server-side
	 * configuration (e.g. callbacks, validation rules) to the client.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $field The field definition.
	 *
	 * @return array<string, mixed>|null
	 */
	private function field_to_client( array $field ): ?array {
		if ( ! isset( $field['key'], $field['type'] ) ) {
			return null;
		}

		$client = array(
			'key'   => $field['key'],
			'type'  => $field['type'],
			'label' => $field['label'] ?? '',
		);

		// Copy through safe properties.
		$safe_keys = array(
			'tooltip',
			'help',
			'placeholder',
			'default',
			'min',
			'max',
			'units',
			'save',
			'options',
			'disabled',
			'rows',
			'language',
			'inline',
			'width',
			'show',
			'hide',
			'lock',
			// Button-specific.
			'action',
			'variant',
			'size',
			'isDestructive',
			'icon',
			'confirm',
		);

		foreach ( $safe_keys as $safe_key ) {
			if ( isset( $field[ $safe_key ] ) ) {
				$client[ $safe_key ] = $field[ $safe_key ];
			}
		}

		return $client;
	}

	/**
	 * Map a PHP value to a JSON schema type string.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value The PHP value.
	 *
	 * @return string The JSON schema type.
	 */
	private function php_type_to_json( $value ): string {
		if ( is_bool( $value ) ) {
			return 'boolean';
		}
		if ( is_int( $value ) ) {
			return 'integer';
		}
		if ( is_float( $value ) ) {
			return 'number';
		}
		if ( is_array( $value ) ) {
			return 'array';
		}
		return 'string';
	}

	/**
	 * Default tab position when a tab does not declare one.
	 *
	 * Matches the header menu-item convention: lower renders first, ties
	 * keep definition order.
	 *
	 * @since 2.6.9
	 */
	private const DEFAULT_TAB_POSITION = 10;

	/**
	 * Normalize tabs into an associative array keyed by tab name, and
	 * sections within each tab keyed by section id.
	 *
	 * When multiple tabs share the same name, the last one wins. This
	 * allows add-on plugins to override tabs or individual sections via
	 * the `{$slug}_schema` filter.
	 *
	 * Tabs are ordered by their optional numeric `position` (default 10,
	 * lower first); ties keep definition order. Extensions can slot their
	 * tabs declaratively.
	 *
	 * @since 1.1.0
	 * @since 2.6.9 Sorts tabs by `position`.
	 *
	 * @param array<array-key, mixed> $tabs The tabs array (numeric or associative).
	 *
	 * @return array<string, array<string, mixed>> Tabs keyed by name.
	 */
	private function normalize_tabs( array $tabs ): array {
		$keyed = array();

		foreach ( $tabs as $tab ) {
			if ( ! is_array( $tab ) || empty( $tab['name'] ) || ! is_string( $tab['name'] ) ) {
				continue;
			}

			$name = $tab['name'];

			// Normalize incoming sections to be keyed by id.
			$incoming_sections = array();
			if ( isset( $tab['sections'] ) && is_array( $tab['sections'] ) ) {
				foreach ( $tab['sections'] as $section ) {
					if ( ! is_array( $section ) || empty( $section['id'] ) || ! is_string( $section['id'] ) ) {
						continue;
					}
					$incoming_sections[ $section['id'] ] = $section;
				}
			}

			if ( isset( $keyed[ $name ] ) && empty( $tab['replace'] ) ) {
				$existing_sections = $keyed[ $name ]['sections'];
				$tab['sections']   = array_replace( $existing_sections, $incoming_sections );
				$keyed[ $name ]    = array_replace( $keyed[ $name ], $tab );
			} else {
				unset( $tab['replace'] );
				$tab['sections'] = $incoming_sections;
				$keyed[ $name ]  = $tab;
			}
		}

		$definition_order = array_flip( array_keys( $keyed ) );

		uasort(
			$keyed,
			static function ( array $a, array $b ) use ( $definition_order ): int {
				$pa = is_numeric( $a['position'] ?? null ) ? (float) $a['position'] : self::DEFAULT_TAB_POSITION;
				$pb = is_numeric( $b['position'] ?? null ) ? (float) $b['position'] : self::DEFAULT_TAB_POSITION;

				if ( $pa !== $pb ) {
					return $pa <=> $pb;
				}

				return $definition_order[ $a['name'] ] <=> $definition_order[ $b['name'] ];
			}
		);

		return $keyed;
	}
}
