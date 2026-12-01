<?php
/**
 * Provides functions to fetch information and interact with the current project.
 */

namespace StellarWP\Slic;

function get_project_type() {
	$plugins_dir = realpath( getenv( 'SLIC_PLUGINS_DIR' ) );
	$themes_dir  = realpath( getenv( 'SLIC_THEMES_DIR' ) );
	$here_dir    = realpath( getenv( 'SLIC_HERE_DIR' ) );
	$is_plugin   = $here_dir === $plugins_dir;
	$is_theme    = $here_dir === $themes_dir;
	if ( ! ( $is_plugin || $is_theme ) ) {
		return 'site';
	}

	return $is_theme ? 'theme' : 'plugin';
}

/**
 * Returns the WordPress content type for a target.
 *
 * Resolution is target-aware: explicit site targets resolve to site, existing plugin directories resolve to plugin,
 * existing theme directories resolve to theme, and legacy plugins-directory mode falls back to plugin for unresolved
 * targets.
 *
 * @param string|null $target The target to resolve. Defaults to the current slic target.
 *
 * @return string The resolved target content type: 'site', 'plugin', or 'theme'.
 */
function get_target_content_type( $target = null ) {
	$target = $target ?: slic_target();

	if ( empty( $target ) ) {
		return get_project_type();
	}

	if ( 'site' === $target ) {
		return 'site';
	}

	$base_target = explode( '/', $target )[0];
	$is_plugin   = is_dir( slic_plugins_dir( $base_target ) );
	$is_theme    = is_dir( slic_themes_dir( $base_target ) );

	if ( $is_plugin && $is_theme ) {
		echo magenta( "Ambiguous target '{$base_target}' exists as both a plugin and a theme." . PHP_EOL );
		exit( 1 );
	}

	if ( $is_plugin ) {
		return 'plugin';
	}

	if ( $is_theme ) {
		return 'theme';
	}

	$here_dir    = realpath( getenv( 'SLIC_HERE_DIR' ) );
	$plugins_dir = realpath( getenv( 'SLIC_PLUGINS_DIR' ) );

	// Backwards compatibility: in legacy plugins-directory mode, unresolved targets are plugins.
	if ( $here_dir && $plugins_dir && $here_dir === $plugins_dir ) {
		return 'plugin';
	}

	echo magenta( "Unable to resolve target '{$target}' as a plugin, theme, or site." . PHP_EOL );
	exit( 1 );
}

/**
 * Returns whether a target can be resolved without exiting: resolving one that is missing, or that is both a plugin and
 * a theme, exits.
 *
 * @param string $target The target, with or without a subdirectory.
 *
 * @return bool Whether the target is `site`, or is either a plugin or a theme.
 */
function slic_target_is_resolvable( $target ) {
	$base_target = explode( '/', $target )[0];

	return 'site' === $target || ( is_dir( slic_plugins_dir( $base_target ) ) xor is_dir( slic_themes_dir( $base_target ) ) );
}

/**
 * Returns the local filesystem path for a target.
 *
 * @param string|null $target   The target to resolve. Defaults to the current slic target.
 * @param string|null $stack_id The stack whose files to resolve the target in. Defaults to the current stack.
 *
 * @return string The local target path.
 */
function get_project_local_path( $target = null, $stack_id = null ) {
	$target = $target ?: slic_target();

	if ( empty( $target ) ) {
		switch ( get_project_type() ) {
			case 'plugin':
				return slic_plugins_dir();
			case 'theme':
				return slic_themes_dir();
			default:
				return realpath( getenv( 'SLIC_HERE_DIR' ) );
		}
	}

	// A worktree stack mounts its worktree over the target, so the target's files are the worktree's.
	$stack_id = $stack_id ?: slic_current_stack();
	if ( $stack_id && slic_stacks_is_worktree( $stack_id ) ) {
		$stack = slic_stacks_get( $stack_id );
		$parts = explode( '/', $target, 2 );

		if ( isset( $stack['worktree_full_path'], $stack['worktree_target'] ) && $parts[0] === $stack['worktree_target'] ) {
			return $stack['worktree_full_path'] . ( isset( $parts[1] ) ? '/' . $parts[1] : '' );
		}
	}

	switch ( get_target_content_type( $target ) ) {
		case 'plugin':
			return slic_plugins_dir( $target );
		case 'theme':
			return slic_themes_dir( $target );
		case 'site':
			return realpath( getenv( 'SLIC_HERE_DIR' ) ) ?: slic_wp_dir();
	}
}

/**
 * Returns the container path for a target.
 *
 * @param string|null $target The target to resolve. Defaults to the current slic target.
 *
 * @return string The container target path.
 */
function get_project_container_path( $target = null ) {
	$target      = $target ?: slic_target();
	$content_dir = getenv( 'SLIC_WP_CONTENT_CONTAINER_DIR' ) ?: '/var/www/html/wp-content';

	if ( empty( $target ) ) {
		switch ( get_project_type() ) {
			case 'plugin':
				return $content_dir . '/plugins';
			case 'theme':
				return $content_dir . '/themes';
			default:
				return '/var/www/html';
		}
	}

	switch ( get_target_content_type( $target ) ) {
		case 'plugin':
			return $content_dir . '/plugins/' . $target;
		case 'theme':
			return $content_dir . '/themes/' . $target;
		case 'site':
			return '/var/www/html';
	}
}

/**
 * Returns the .slicrc file as an array.
 *
 * @param string $project_root_path The path to the project root.
 *
 * @return array<string,mixed> The .slicrc file as an array.
 */
function project_get_slic_json( $project_root_path ) {
	if ( ! $project_root_path ) {
		return [];
	}

	if ( ! file_exists( $project_root_path . '/slic.json' ) ) {
		return [];
	}

	$slic_json = file_get_contents( $project_root_path . '/slic.json' );
	$slic_json = json_decode( $slic_json, true, 512, JSON_THROW_ON_ERROR );

	return $slic_json;
}

/**
 * Applies the .slicrc and/or composer.json file to the current environment.
 *
 * @param string $project_root_path The path to the project root.
 */
function project_apply_config( $project_root_path ) {
	$config = project_read_config( $project_root_path );

	if ( null !== $config ) {
		project_apply_php_version( ...$config );
	}
}

/**
 * Reads a project's .env.slic.local, slic.json and composer.json files, reporting the ones that cannot be parsed.
 *
 * @param string $project_root_path The path to the project root.
 *
 * @return array{0: string, 1: array<string,mixed>|null, 2: array<string,mixed>|null}|null The .env.slic.local
 *                                  contents, slic.json and composer.json, or null if they could not be read.
 */
function project_read_config( $project_root_path ) {
	if ( ! $project_root_path ) {
		return null;
	}

	$has_error = false;

	$slic_env_local = '';
	if ( file_exists( $project_root_path . '/.env.slic.local' ) ) {
		$slic_env_local = file_get_contents( $project_root_path . '/.env.slic.local' );
	}

	try {
		$slic_json = project_get_slic_json( $project_root_path );
	} catch ( \Exception $e ) {
		$has_error = true;
		echo colorize( PHP_EOL .
			sprintf(
				"❌ <red>Error parsing slic.json file in %s: %s</red>",
				$project_root_path,
				$e->getMessage()
			) . PHP_EOL );
	}

	try {
		$composer_json = project_get_composer( $project_root_path );
	} catch ( \Exception $e ) {
		$has_error = true;
		echo colorize( PHP_EOL .
			sprintf(
				"❌ <red>Error parsing composer.json file in %s: %s</red>",
				$project_root_path,
				$e->getMessage()
			) . PHP_EOL );
	}

	if ( $has_error ) {
		echo red( PHP_EOL .
		          "Could not properly read your project's PHP requirements. Resolve the errors and try again."
		          . PHP_EOL
		);

		return null;
	}

	return [ $slic_env_local, $slic_json, $composer_json ];
}

/**
 * Returns the PHP version a project selects in its slic.json or, failing that, in its composer.json.
 *
 * @param array<string,mixed>|null $slic_json     The slic.json file as an array.
 * @param array<string,mixed>|null $composer_json The composer.json file as an array.
 *
 * @return string|null The PHP version, or null if the project selects none.
 */
function project_get_php_version( $slic_json, $composer_json ) {
	return normalize_php_version( $slic_json['phpVersion'] ?? project_get_composer_php_version( $composer_json ) );
}

/**
 * Returns the composer.json file as an array.
 *
 * @param string $project_root_path The path to the project root.
 *
 * @return array<string,mixed> The composer.json file as an array.
 */
function project_get_composer( $project_root_path ) {
	if ( ! file_exists( $project_root_path . '/composer.json' ) ) {
		return null;
	}

	$composer_json = file_get_contents( $project_root_path . '/composer.json' );
	$composer_json = json_decode( $composer_json, true, 512, JSON_THROW_ON_ERROR );

	return $composer_json;
}

/**
 * Returns a slic-usable PHP version from the composer.json file.
 *
 * The PHP version is grabbed from config.platform.php if present and converted to a x.y format
 * if it is not already. If the PHP version is less than 7.4, then null is returned.
 *
 * @param array<string,mixed> $composer_json The composer.json file as an array.
 *
 * @return string|null The PHP version specified in the composer.json file or null if not found.
 */
function project_get_composer_php_version( $composer_json ) {
	if ( ! $composer_json ) {
		return null;
	}

	if ( empty( $composer_json['config']['platform']['php'] ) ) {
		return null;
	}

	$php_version = normalize_php_version( $composer_json['config']['platform']['php'] );

	if ( $php_version && version_compare( $php_version, '7.4', '<' ) ) {
		return null;
	}

	return $php_version;
}

/**
 * Display the PHP version and the reason it's being used.
 *
 * @param string $version The PHP version.
 * @param string $reason The reason message.
 * @param string $icon The icon type.
 *
 * @return void
 */
function project_show_php_version_message( $version, $reason, $icon = 'info' ) {
	$selected_icon = [
		'info'    => 'ℹ',
		'success' => '✓',
		'warning' => '⚠',
		'switch'  => '↻',
	][ $icon ] ?? '';

	echo colorize( "<yellow>$selected_icon</yellow> PHP <yellow>$version</yellow> ($reason)" . PHP_EOL );
}

/**
 * Get the recommended PHP version for a project to display.
 *
 * @param string $version The PHP version the project recommends.
 *
 * @return string The colorized message to display.
 */
function project_recommends_php_version_message( $version ) {
	return colorize( "<yellow>⚠</yellow> Project recommends: <yellow>$version</yellow>" . PHP_EOL );
}

/**
 * Maybe show a PHP project version mismatch.
 *
 * @param string $effective_version The effective PHP version.
 * @param string $project_version The project's recommended PHP version.
 *
 * @return void
 */
function project_maybe_show_version_mismatch_message( $effective_version, $project_version ) {
	if ( $project_version && $project_version !== $effective_version ) {
		echo project_recommends_php_version_message( $project_version );
	}
}

/**
 * Applies a specific PHP version when running `slic use` or automatically trys to detect the version
 * to use based the version in the project's slic.json, and if that's not available, the value from
 * the composer.json's config.platform.php.
 *
 * @param string $slic_env_local The .env.slic.local file as a string.
 * @param array<string,mixed> $slic_json The .slic.json file as an array.
 * @param array<string,mixed> $composer_json The composer.json file as an array.
 */
function project_apply_php_version( $slic_env_local, $slic_json, $composer_json ) {
	$effective       = normalize_php_version( getenv( 'SLIC_PHP_VERSION' ) );
	$cli_override    = normalize_php_version( getenv( 'SLIC_PHP_CLI_VERSION' ) );
	$is_staged       = getenv( 'SLIC_PHP_VERSION_STAGED' ) === '1';
	$project_version = project_get_php_version( $slic_json, $composer_json );

	// SLIC_PHP_VERSION passed via the command line, e.g. SLIC_PHP_VERSION=8.4 slic use <project>.
	if ( $cli_override ) {
		project_show_php_version_message( $cli_override, 'CLI override - temporary', 'switch' );
		project_maybe_show_version_mismatch_message( $cli_override, $project_version );
		slic_set_php_version( $cli_override );

		return;
	}

	// `slic php-version set X.Y --skip-rebuild` was previously run and `slic use` is now being run.
	if ( $is_staged ) {
		project_show_php_version_message( $effective, 'using staged version', 'success' );
		project_maybe_show_version_mismatch_message( $effective, $project_version );
		slic_set_php_version( $effective );
		slic_clear_staged_php_flag();

		return;
	}

	// Check if the project's .env.slic.local has an explicit PHP version override.
	// Keep in mind, if this is a different project than the one that was previously used, the previous project's .env.slic.local has been loaded!
	if ( $slic_env_local && preg_match( '/SLIC_PHP_VERSION=([^\n]+)/m', $slic_env_local, $matches ) ) {
		$local = normalize_php_version( trim( $matches[1] ) );

		project_show_php_version_message( $local, 'from project\'s .env.slic.local', 'switch' );
		project_maybe_show_version_mismatch_message( $local, $project_version );
		slic_set_php_version( $local );

		return;
	}

	// Switch to the PHP version auto-detected from slic.json or composer.json.
	if ( $project_version && $project_version !== $effective ) {
		project_show_php_version_message( $project_version, 'auto-detected from project', 'success' );
		slic_set_php_version( $project_version );

		return;
	}

	// Switch to the PHP version detected from the env file of the stack slic loaded, if any.
	$stack_id = slic_loaded_stack();
	if ( $stack_id !== null ) {
		$stack_env_file       = slic_stacks_get_state_file( $stack_id );
		$stack_env_file_lines = read_env_file( $stack_env_file );

		if ( isset( $stack_env_file_lines['SLIC_PHP_VERSION'] ) ) {
			$local = normalize_php_version( $stack_env_file_lines['SLIC_PHP_VERSION'] );

			if ( $local && $local !== $effective ) {
				project_show_php_version_message( $local, 'from stack\'s file', 'switch' );
				project_maybe_show_version_mismatch_message( $local, $project_version );
				slic_set_php_version( $local );
			}
		}
	}
}
