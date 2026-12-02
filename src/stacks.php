<?php
/**
 * Stack registry and management functions for multi-stack support.
 */

namespace StellarWP\Slic;

/**
 * Returns the path to the stack registry file.
 *
 * @return string The absolute path to the .env.slic.stacks file.
 */
function slic_stacks_registry_file() {
	return dirname(__DIR__) . '/.env.slic.stacks';
}

/**
 * Returns an array of all registered stacks.
 *
 * @return array<string,array> Array of stacks indexed by stack_id.
 */
function slic_stacks_list() {
	$registry_file = slic_stacks_registry_file();

	if (!file_exists($registry_file)) {
		return [];
	}

	$content = file_get_contents($registry_file);
	if ($content === false) {
		return [];
	}

	$stacks = json_decode($content, true);
	if (!is_array($stacks)) {
		return [];
	}

	return $stacks;
}

/**
 * Registers a new stack in the registry (thread-safe).
 * Uses file locking to prevent race conditions during concurrent stack registration.
 *
 * @param string $stack_id The stack identifier (full directory path).
 * @param array $state The stack state data.
 * @return bool True on success, false on failure.
 */
function slic_stacks_register($stack_id, array $state) {
	return slic_stacks_with_lock(function() use ($stack_id, $state) {
		return slic_stacks_register_locked($stack_id, $state);
	});
}

/**
 * Registers a new stack in the registry; the caller must hold the registry lock, as `slic_stacks_with_lock()` gives it.
 *
 * @param string $stack_id The stack identifier (full directory path).
 * @param array $state The stack state data.
 * @return bool True on success, false on failure.
 */
function slic_stacks_register_locked($stack_id, array $state) {
	$stacks = slic_stacks_list();

	// Validate base stack exists for worktrees
	if (!empty($state['is_worktree']) && !empty($state['base_stack_id'])) {
		if (!isset($stacks[$state['base_stack_id']])) {
			echo "Error: Base stack not found: {$state['base_stack_id']}\n";
			return false;
		}
	}

	// Allocate XDebug port if not provided (CRITICAL: inside lock)
	if (!isset($state['xdebug_port'])) {
		$state['xdebug_port'] = slic_stacks_xdebug_port($stack_id);
	}

	$state['xdebug_key'] = slic_stacks_xdebug_server_name($stack_id);

	$stacks[$stack_id] = array_merge([
		'created_at' => date('c'),
		'status' => 'created',
	], $state);

	return slic_stacks_write_registry($stacks);
}

/**
 * Writes the state file of a worktree stack, taking the WordPress, plugins, themes and container content directories from its base stack.
 *
 * @param string $worktree_stack_id The worktree stack identifier.
 * @param string $base_stack_id The base stack identifier.
 * @param string $target The target the worktree is a checkout of.
 * @param string $worktree_full_path The path to the worktree directory.
 * @return string The path to the written state file.
 */
function slic_stacks_write_worktree_state_file($worktree_stack_id, $base_stack_id, $target, $worktree_full_path) {
	$base_state_file = slic_stacks_get_state_file($base_stack_id);
	$base_env = is_file($base_state_file) ? read_env_file($base_state_file) : [];
	$state_file = slic_stacks_get_state_file($worktree_stack_id);

	$state = [
		'SLIC_HERE_DIR' => $base_stack_id,
		'SLIC_WP_DIR' => $base_env['SLIC_WP_DIR'] ?? getenv('SLIC_WP_DIR'),
		'SLIC_PLUGINS_DIR' => $base_env['SLIC_PLUGINS_DIR'] ?? getenv('SLIC_PLUGINS_DIR'),
		'SLIC_THEMES_DIR' => $base_env['SLIC_THEMES_DIR'] ?? getenv('SLIC_THEMES_DIR'),
		'SLIC_WP_CONTENT_CONTAINER_DIR' => $base_env['SLIC_WP_CONTENT_CONTAINER_DIR'] ?? getenv('SLIC_WP_CONTENT_CONTAINER_DIR'),
		'SLIC_CURRENT_PROJECT' => $target,
	];

	// A Composer cache set on the base stack with `slic composer-cache set` applies to its worktrees too.
	foreach (['COMPOSER_CACHE_DIR', 'SLIC_BASE_COMPOSER_CACHE_DIR', 'SLIC_COMPOSER_CACHE_IS_EXPLICIT'] as $key) {
		if (isset($base_env[$key])) {
			$state[$key] = $base_env[$key];
		}
	}

	// The worktree uses the subdirectory of the target the base stack uses, as set with `slic use <target>/<subdir>`.
	if (($base_env['SLIC_CURRENT_PROJECT'] ?? null) === $target) {
		foreach (['SLIC_CURRENT_PROJECT_SUBDIR', 'SLIC_CURRENT_PROJECT_RELATIVE_PATH', 'SLIC_CURRENT_PROJECT_CONTAINER_PATH'] as $key) {
			if (isset($base_env[$key])) {
				$state[$key] = $base_env[$key];
			}
		}
	}

	// Run on the PHP version the worktree's checkout selects, as `slic use` would; its .env.slic.local still overrides it on every run.
	$subdir = $state['SLIC_CURRENT_PROJECT_SUBDIR'] ?? '';
	$config = project_read_config($worktree_full_path . ($subdir ? "/{$subdir}" : ''));
	$php_version = null === $config ? null : project_get_php_version($config[1], $config[2]);
	if ($php_version) {
		$state['SLIC_PHP_VERSION'] = $php_version;
	}

	write_env_file($state_file, $state);

	return $state_file;
}

/**
 * Unregisters a stack from the registry (thread-safe).
 * Uses file locking to prevent race conditions during concurrent stack operations.
 *
 * This function automatically cleans up associated state files (.env.slic.run.<hash>)
 * when unregistering stacks. This ensures consistent cleanup regardless of which
 * code path triggers unregistration.
 *
 * @param string $stack_id The stack identifier to remove.
 * @return bool True on success, false on failure.
 */
function slic_stacks_unregister($stack_id) {
	return slic_stacks_with_lock(function() use ($stack_id) {
		$stacks = slic_stacks_list();

		if (!isset($stacks[$stack_id])) {
			return true; // Already not registered
		}

		// Check if this is a base stack with worktrees
		if (!slic_stacks_is_worktree($stack_id)) {
			$worktrees = slic_stacks_get_worktrees($stack_id);
			if (!empty($worktrees)) {
				echo "Warning: Stack has " . count($worktrees) . " worktree(s). ";
				echo "Remove them from this stack first:\n";

				foreach ($worktrees as $wt_id => $wt_state) {
					echo "  slic worktree remove " . escapeshellarg($wt_state['worktree_branch'] ?? $wt_state['worktree_dir']) . "\n";
				}

				return false;
			}
		}

		unset($stacks[$stack_id]);
		if (!slic_stacks_write_registry($stacks)) {
			return false;
		}

		// Its settings go once it is unregistered, so a failed registry write leaves the stack whole.
		$state_file = slic_stacks_get_state_file($stack_id);
		if (file_exists($state_file) && !@unlink($state_file)) {
			// The stack is unregistered all the same; `slic here` would merge a file left behind into the next one.
			echo "Warning: could not delete {$state_file}. Delete it, or registering this stack again brings back its old settings.\n";
		}
		// Its `.lock` stays: deleted while a `slic use` holds it, the next `slic use` would lock a new file alongside it.

		return true;
	});
}

/**
 * Gets the state of a specific stack.
 *
 * @param string $stack_id The stack identifier.
 * @return array|null The stack state or null if not found.
 */
function slic_stacks_get($stack_id) {
	$stacks = slic_stacks_list();
	return $stacks[$stack_id] ?? null;
}

/**
 * Updates the state of an existing stack.
 *
 * @param string $stack_id The stack identifier.
 * @param array $state The new state data (will be merged with existing).
 * @return bool True on success, false on failure.
 */
function slic_stacks_update($stack_id, array $state) {
	return slic_stacks_with_lock(function() use ($stack_id, $state) {
		$stacks = slic_stacks_list();

		if (!isset($stacks[$stack_id])) {
			return false;
		}

		$stacks[$stack_id] = array_merge($stacks[$stack_id], $state);

		return slic_stacks_write_registry($stacks);
	});
}

/**
 * Writes the stacks registry to disk with atomic file operations.
 * Prevents race conditions when multiple slic processes run concurrently.
 *
 * @param array $stacks The stacks data to write.
 * @return bool True on success, false on failure.
 */
function slic_stacks_write_registry(array $stacks) {
	$registry_file = slic_stacks_registry_file();
	$temp_file = $registry_file . '.tmp.' . getmypid();

	// Encode JSON
	$json = json_encode($stacks, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
	if ($json === false) {
		echo "Error encoding registry: " . json_last_error_msg() . "\n";
		return false;
	}

	// Write to temporary file
	$result = file_put_contents($temp_file, $json);
	if ($result === false) {
		return false;
	}

	// Atomic rename (overwrites registry file)
	if (!rename($temp_file, $registry_file)) {
		@unlink($temp_file);
		return false;
	}

	return true;
}

/**
 * Acquires an exclusive lock on the registry file for atomic read-modify-write operations.
 * Executes the provided callback while holding the lock to prevent race conditions.
 *
 * @param callable $callback Function to execute with locked registry.
 * @return mixed Result of callback.
 * @throws \RuntimeException If lock cannot be acquired.
 */
function slic_stacks_with_lock(callable $callback) {
	$registry_file = slic_stacks_registry_file();
	$lock_file = $registry_file . '.lock';

	// Create lock file if it doesn't exist
	if (!file_exists($lock_file)) {
		if (@touch($lock_file) === false) {
			throw new \RuntimeException("Cannot create lock file: $lock_file (check permissions)");
		}
	}

	$lock_handle = fopen($lock_file, 'c');
	if ($lock_handle === false) {
		throw new \RuntimeException("Cannot open lock file: $lock_file");
	}

	try {
		// Acquire exclusive lock with timeout
		$attempts = 0;
		$max_attempts = 50; // 5 seconds total

		while (!flock($lock_handle, LOCK_EX | LOCK_NB)) {
			if ($attempts++ >= $max_attempts) {
				throw new \RuntimeException(
					"Cannot acquire lock on registry after 5 seconds. " .
					"Another slic process may be running; wait for it to finish, then try again."
				);
			}
			usleep(100000); // 100ms
		}

		// Execute callback with lock held
		$result = $callback();

		// Release lock
		flock($lock_handle, LOCK_UN);

		return $result;
	} finally {
		fclose($lock_handle);
	}
}

/**
 * Returns whether a path is a directory or inside it.
 *
 * @param string $path    The path to check.
 * @param string $dir     The directory to check the path against.
 * @param bool   $windows Whether to read the paths as Windows paths; defaults to the current OS.
 *
 * @return bool Whether the path is the directory or inside it.
 */
function slic_stacks_path_is_within($path, $dir, $windows = DIRECTORY_SEPARATOR === '\\') {
	// Only Windows paths use backslashes as separators; on POSIX a backslash is a filename character.
	if ($windows) {
		$path = str_replace('\\', '/', $path);
		$dir  = str_replace('\\', '/', $dir);
	}
	// Trailing slashes prevent partial matches, e.g. /foo and /foobar.
	$path = rtrim($path, '/') . '/';
	$dir  = rtrim($dir, '/') . '/';

	return strpos($path, $dir) === 0;
}

/**
 * Resolves the stack ID from the current working directory.
 * Uses prioritized resolution to prefer worktree stacks over base stacks.
 *
 * Resolution priority:
 * 1. CWD is within a worktree stack directory (checked FIRST)
 * 2. CWD is within a base stack directory, the nearest one first
 *
 * @return string|null The stack ID or null if not found.
 */
function slic_stacks_resolve_from_cwd() {
	$cwd = getcwd();

	if ($cwd === false || $cwd === '') {
		return null;
	}

	$stacks = slic_stacks_list();

	// Normalize CWD for comparison
	$cwd_real = realpath($cwd);
	if ($cwd_real === false) {
		// Path doesn't exist or realpath failed, use original
		$cwd_real = $cwd;
	}

	// PRIORITY 1: Exact match with worktree stacks (check FIRST)
	// This ensures worktrees take precedence over base stacks
	foreach ($stacks as $stack_id => $state) {
		if (slic_stacks_is_worktree($stack_id)) {
			$worktree_path = $state['worktree_full_path'] ?? null;

			if ($worktree_path) {
				$worktree_real = realpath($worktree_path);
				if ($worktree_real === false) {
					// realpath failed, use original path
					$worktree_real = $worktree_path;
				}

				if (slic_stacks_path_is_within($cwd_real, $worktree_real)) {
					return $stack_id;
				}
			}
		}
	}

	// PRIORITY 2: CWD is within a base stack directory; with nested stacks, the nearest one wins
	$nearest_stack_id = null;
	$nearest_length = -1;
	foreach ($stacks as $stack_id => $state) {
		if (!slic_stacks_is_worktree($stack_id)) {
			$stack_real = realpath($stack_id);
			if ($stack_real === false) {
				// realpath failed, use original stack_id
				$stack_real = $stack_id;
			}

			if (slic_stacks_path_is_within($cwd_real, $stack_real) && strlen($stack_real) > $nearest_length) {
				$nearest_stack_id = $stack_id;
				$nearest_length = strlen($stack_real);
			}
		}
	}

	return $nearest_stack_id;
}

/**
 * Resolves a stack ID from a given path.
 * Supports ~ expansion, stack IDs with @ format, and finds matching stack by exact or parent directory match.
 * Prioritizes worktree stacks over base stacks when the path points to a worktree directory.
 *
 * @param string $path The path to resolve (can be a filesystem path or a stack ID with @).
 * @return string|null The stack ID or null if not found.
 */
function slic_stacks_resolve_from_path($path) {
	// Expand ~ to home directory
	if (strpos($path, '~') === 0) {
		$home = getenv('HOME');
		if ($home === false) {
			$home = getenv('USERPROFILE'); // Windows fallback
		}
		if ($home !== false) {
			$path = $home . substr($path, 1);
		}
	}

	// Check if this is already a stack ID with @ format
	if (strpos($path, '@') !== false) {
		$stacks = slic_stacks_list();
		// If it's a registered stack ID, return it as-is
		if (isset($stacks[$path])) {
			return $path;
		}
		// IDs are stored with a real base path, so a relative one, as `./@feature` or `../plugins@feature`, is normalised first.
		$at        = strrpos($path, '@');
		$real_base = realpath(substr($path, 0, $at));
		if ($real_base !== false && isset($stacks[$real_base . substr($path, $at)])) {
			return $real_base . substr($path, $at);
		}
		// Not a registered stack ID and not an existing path whose name contains @, treat as invalid
		if (!file_exists($path)) {
			return null;
		}
	}

	$stacks = slic_stacks_list();

	// A path that does not exist names only itself: a registered stack whose directory is gone, or nothing.
	$real_path = realpath($path);
	if ($real_path === false) {
		return isset($stacks[$path]) ? $path : null;
	}
	$path = $real_path;

	// PRIORITY 1: Check if this path is a worktree directory (exact match)
	// This ensures worktree stacks take precedence over base stacks
	foreach ($stacks as $stack_id => $state) {
		if (slic_stacks_is_worktree($stack_id)) {
			$worktree_path = $state['worktree_full_path'] ?? null;
			if ($worktree_path) {
				$worktree_real = realpath($worktree_path);
				if ($worktree_real !== false && $worktree_real === $path) {
					return $stack_id;
				}
			}
		}
	}

	// PRIORITY 2: Try exact match with base stacks
	if (isset($stacks[$path])) {
		return $path;
	}

	// PRIORITY 3: Check if path is within a worktree directory
	foreach ($stacks as $stack_id => $state) {
		if (slic_stacks_is_worktree($stack_id)) {
			$worktree_path = $state['worktree_full_path'] ?? null;
			if ($worktree_path) {
				$worktree_real = realpath($worktree_path);
				if ($worktree_real !== false) {
					if (slic_stacks_path_is_within($path, $worktree_real)) {
						return $stack_id;
					}
				}
			}
		}
	}

	// PRIORITY 4: Find the nearest stack by checking parent directories
	$current_path = $path;
	while ($current_path !== dirname($current_path)) {
		// Check worktrees first
		foreach ($stacks as $stack_id => $state) {
			if (slic_stacks_is_worktree($stack_id)) {
				$worktree_path = $state['worktree_full_path'] ?? null;
				if ($worktree_path) {
					$worktree_real = realpath($worktree_path);
					if ($worktree_real !== false && $worktree_real === $current_path) {
						return $stack_id;
					}
				}
			}
		}
		// Then check base stacks
		if (isset($stacks[$current_path])) {
			return $current_path;
		}
		$current_path = dirname($current_path);
	}

	return null;
}

/**
 * Generates a Docker Compose project name for a stack.
 * Uses a hash of the stack ID to ensure uniqueness and avoid special characters.
 *
 * @param string $stack_id The stack identifier.
 * @return string The project name.
 */
function slic_stacks_get_project_name($stack_id) {
	// Use first 8 characters of MD5 hash for a short, unique identifier
	$hash = substr(md5($stack_id), 0, 8);
	return 'slic_' . $hash;
}

/**
 * Gets the state file path for a specific stack.
 *
 * @param string $stack_id The stack identifier.
 * @return string The absolute path to the stack's state file.
 */
function slic_stacks_get_state_file($stack_id) {
	$hash = substr(md5($stack_id), 0, 8);
	return dirname(__DIR__) . '/.env.slic.run.' . $hash;
}

/**
 * Allocates an XDebug port for a stack, ensuring no conflicts with other stacks.
 *
 * This function uses a two-phase allocation strategy:
 * 1. Attempts to use a deterministic hash-based port (preferred for consistency)
 * 2. If collision detected, finds the next available port in the range
 *
 * Port range: 49000-59000 (10,000 possible unique ports)
 * - Avoids well-known ports (< 1024)
 * - Avoids common service ports (3306, 6379, 8080, etc.)
 * - Avoids Docker's ephemeral port range (32768-65535)
 * - Provides 10,000 possible unique ports
 *
 * Conflict Detection:
 * - Checks all registered stacks for existing port allocations
 * - Excludes current stack from conflict check (allows re-initialization)
 * - Linear search for next available port if preferred port is taken
 *
 * Edge Cases Handled:
 * - Stack re-initialization: Excluded from its own conflict check
 * - Port exhaustion: Falls back to preferred port (should never happen with 10k ports)
 * - Missing xdebug_port in state: Safely ignored during conflict check
 *
 * @param string $stack_id The stack identifier (absolute path).
 * @return int The allocated XDebug port number (49000-59000).
 */
function slic_stacks_xdebug_port($stack_id) {
	$min_port = 49000;
	$max_port = 59000;

	// Try deterministic port first (hash-based for consistency)
	$hash = substr(md5($stack_id), 0, 8);
	$hash_decimal = hexdec($hash);
	$port_range = $max_port - $min_port + 1;
	$preferred_port = $min_port + ($hash_decimal % $port_range);

	// Check if port is available across all registered stacks
	$stacks = slic_stacks_list();
	$used_ports = [];
	foreach ($stacks as $sid => $state) {
		// Exclude current stack from conflict check (allows re-initialization)
		if ($sid !== $stack_id && !empty($state['xdebug_port'])) {
			$used_ports[] = $state['xdebug_port'];
		}
	}

	// Convert to hash set for O(1) lookups
	$used_ports_set = array_flip($used_ports);

	// Return preferred port if available
	if (!isset($used_ports_set[$preferred_port])) {
		return $preferred_port;
	}

	// Collision detected - find next available port
	for ($port = $min_port; $port <= $max_port; $port++) {
		if (!isset($used_ports_set[$port])) {
			return $port;
		}
	}

	// Fallback (should never happen with 10,000 ports available)
	return $preferred_port;
}

/**
 * Generates a deterministic XDebug server name for a stack based on its path.
 *
 * The server name is used by IDEs to identify debugging sessions and match
 * path mappings. Each stack needs a unique server name.
 *
 * The key is built using the XDK configuration env var as root.
 *
 * Format: "{key_root:-slic}_{hash}" where hash is the first 8 characters of MD5
 * Example: "slic_a7f3c891"
 *
 * @param string      $stack_id The stack identifier (absolute path).
 * @param string|null $key_root The key root, as a target's .env.slic.local sets it; null reads it from slic's own files.
 * @return string The XDebug server name.
 */
function slic_stacks_xdebug_server_name($stack_id, $key_root = null) {
	// Use the same hash approach as project names for consistency
	$hash = substr(md5($stack_id), 0, 8);

	// Read XDK root from config files, not from getenv() which may be
	// overwritten by xdebug_setup_env_vars() with a full stack-specific key
	// (e.g. "slic_a1dc6067") instead of just the root "slic".
	if (null === $key_root) {
		$root = dirname(__DIR__);
		$config = read_env_file($root . '/.env.slic');
		if (file_exists($root . '/.env.slic.local')) {
			$config = array_merge($config, read_env_file($root . '/.env.slic.local'));
		}
		$key_root = $config['XDK'] ?? 'slic';
	}

	return $key_root . '_' . $hash;
}

/**
 * Counts the number of registered stacks.
 *
 * @return int The number of stacks.
 */
function slic_stacks_count() {
	return count(slic_stacks_list());
}

/**
 * Gets the stack ID of the single stack if only one exists, null otherwise.
 *
 * @return string|null The single stack's ID or null.
 */
function slic_stacks_get_single_id() {
	$stacks = slic_stacks_list();

	if (count($stacks) !== 1) {
		return null;
	}

	reset($stacks);
	return key($stacks);
}

/**
 * Reads actual port assignments from Docker for a running stack.
 *
 * @param string $stack_id The stack identifier.
 * @return array|null Array with the keys 'wp', 'mysql' and 'redis' of the running services, or null if none is.
 */
function slic_stacks_read_ports_from_docker($stack_id) {
	$project_name = slic_stacks_get_project_name($stack_id);

	// Check if containers are actually running
	$check_command = docker_command() . " ps -q -f label=com.docker.compose.project='$project_name' 2>/dev/null";
	$check_command_output = shell_exec( $check_command );
	$container_ids = $check_command_output ? trim( $check_command_output ) : '';

	if (empty($container_ids)) {
		// Containers not running
		return null;
	}

	$ports = [];

	// Map service names to port numbers we need to extract
	$service_map = [
		'wordpress' => ['wp', 80],
		'db' => ['mysql', 3306],
		'redis' => ['redis', 6379],
	];

	foreach ($service_map as $service_name => $info) {
		list($port_key, $container_port) = $info;

		// Get the container ID for this service
		$get_id_command = docker_command() . " ps -q -f label=com.docker.compose.project='$project_name' " .
		                  "-f label=com.docker.compose.service=$service_name 2>/dev/null";
		$service_id = trim((string) shell_exec($get_id_command));

		if (empty($service_id)) {
			continue;
		}

		// Docker prints one mapping per host address, e.g. `0.0.0.0:32768`, `127.0.0.1:32768` or `[::]:32768`.
		$port_command = docker_command() . " port $service_id $container_port 2>/dev/null";
		$mappings = explode("\n", trim((string) shell_exec($port_command)));
		$host_port = substr((string) strrchr($mappings[0], ':'), 1);

		if (!empty($host_port) && is_numeric($host_port)) {
			$ports[$port_key] = (int)$host_port;
		}
	}

	// A service that is not running, such as Redis, has no port.
	return $ports ?: null;
}

/**
 * Checks if a stack's containers are currently running.
 * Uses caching to avoid repeated Docker calls within a single execution.
 *
 * @param string $stack_id The stack identifier.
 * @return bool True if containers are running, false otherwise.
 */
function slic_stacks_is_running($stack_id) {
	// Cache to avoid repeated Docker calls in a single execution
	static $cache = [];

	if (isset($cache[$stack_id])) {
		return $cache[$stack_id];
	}

	$project_name = slic_stacks_get_project_name($stack_id);

	// Add timeout protection to prevent hanging on slow Docker
	// Use timeout command if available (2 seconds)
	$timeout_prefix = '';
	if (shell_exec('command -v timeout 2>/dev/null')) {
		$timeout_prefix = 'timeout 2 ';
	}

	// Check if containers are actually running
    $check_command = "{$timeout_prefix}" . docker_command() . " ps -q -f label=com.docker.compose.project='$project_name' 2>/dev/null";
    $check_command_output = shell_exec($check_command);
	$container_ids = $check_command_output ? trim($check_command_output) : null;

	$is_running = !empty($container_ids);
	$cache[$stack_id] = $is_running;

	return $is_running;
}

/**
 * Returns whether a stack's containers run, asking Docker with that stack's settings.
 *
 * @param string      $stack_id      The stack.
 * @param string|null $current_stack The stack slic runs in.
 *
 * @return bool Whether the stack's containers run.
 */
function slic_stack_is_running( $stack_id, $current_stack ) {
	// Each stack is always looked up in its own environment, so slic_stacks_is_running() caches the right answer.
	return slic_stack_in_environment( $stack_id, $current_stack, static function () use ( $stack_id ) {
		return slic_stacks_is_running( $stack_id );
	} );
}

/**
 * Returns the XDebug port and key a stack's containers get: one the user set wins over the stack's own.
 *
 * @param string      $stack_id      The stack.
 * @param string|null $current_stack The stack slic runs in.
 *
 * @return array{XDP?: string, XDK?: string} The stack's XDebug port and key.
 */
function slic_stack_xdebug_settings( $stack_id, $current_stack ) {
	// The current stack's target was loaded with its settings; another stack's target must be found in its own.
	$target_path = slic_stack_in_environment( $stack_id, $current_stack, static function ( $target_path ) {
		return $target_path;
	} );

	return xdebug_get_env_vars( $stack_id, $target_path );
}

/**
 * Runs a callback in a stack's environment, set up as slic sets it up when it runs in that stack.
 *
 * Another stack can reach Docker through its own settings, as a `DOCKER_CONTEXT` in its target's `.env.slic.local`.
 *
 * @param string      $stack_id      The stack.
 * @param string|null $current_stack The stack slic runs in, whose environment is already set up.
 * @param callable    $callback      Called with null in the current stack, else with the directory whose
 *                                   `.env.slic.local` the stack loads, or an empty string if it cannot be found.
 *
 * @return mixed What the callback returns.
 */
function slic_stack_in_environment( $stack_id, $current_stack, callable $callback ) {
	if ( $stack_id === $current_stack ) {
		return $callback( null );
	}

	$stack_env = [];
	foreach ( array_filter( [ root( '/.env.slic.run' ), slic_stacks_get_state_file( $stack_id ) ], 'is_file' ) as $run_file ) {
		$stack_env = array_merge( $stack_env, read_env_file( $run_file ) );
	}

	return slic_stacks_in_environment( $stack_env, $stack_id, $callback );
}

/**
 * Ensures a stack has port assignments, reading them from Docker when its containers are running.
 * Updates the registry when the ports Docker reports have changed; otherwise falls back to the stored ports.
 *
 * @param string $stack_id The stack identifier.
 * @return bool True if ports are available, false otherwise.
 */
function slic_stacks_ensure_ports($stack_id) {
	$stack = slic_stacks_get($stack_id);

	if (null === $stack) {
		return false;
	}

	// Docker assigns new host ports whenever the containers are recreated, so read them first
	$ports = slic_stacks_read_ports_from_docker($stack_id);

	if (null !== $ports) {
		// Update the registry with the actual ports
		if (($stack['ports'] ?? null) !== $ports) {
			slic_stacks_update($stack_id, ['ports' => $ports]);
		}
		return true;
	}

	// Containers not running: fall back to the last ports Docker assigned, if any
	return !empty($stack['ports']) && is_array($stack['ports']);
}

/**
 * Checks if a stack ID represents a worktree.
 *
 * @param string $stack_id The stack identifier.
 * @return bool True if worktree.
 */
function slic_stacks_is_worktree($stack_id) {
	if (strpos($stack_id, '@') === false) {
		return false;
	}

	// A base stack's own path can contain @, so trust the registry for registered stacks.
	$stacks = slic_stacks_list();
	if (isset($stacks[$stack_id])) {
		return !empty($stacks[$stack_id]['is_worktree']);
	}

	return !is_dir($stack_id);
}

/**
 * Gets all worktree stacks for a base stack.
 *
 * @param string $base_stack_id The base stack identifier.
 * @return array Array of worktree stacks.
 */
function slic_stacks_get_worktrees($base_stack_id) {
	$stacks = slic_stacks_list();
	$worktrees = [];

	foreach ($stacks as $stack_id => $state) {
		if (!empty($state['is_worktree']) &&
			!empty($state['base_stack_id']) &&
			$state['base_stack_id'] === $base_stack_id) {
			$worktrees[$stack_id] = $state;
		}
	}

	return $worktrees;
}

/**
 * Parses a worktree stack ID into components.
 *
 * @param string $stack_id The stack identifier.
 * @return array|null Array with 'base_path' and 'worktree_dir', or null if not a worktree.
 */
function slic_stacks_parse_worktree_id($stack_id) {
	if (!slic_stacks_is_worktree($stack_id)) {
		return null;
	}

	// A base path can contain @, a worktree directory name cannot: split on the last @.
	$at = strrpos($stack_id, '@');
	$parts = [substr($stack_id, 0, $at), substr($stack_id, $at + 1)];

	// Validate that both components are non-empty
	if (empty($parts[0]) || empty($parts[1])) {
		return null; // Both base path and worktree directory are required
	}

	return [
		'base_path' => $parts[0],
		'worktree_dir' => $parts[1],
	];
}

/**
 * Gets the base stack ID for a given stack (base or worktree).
 *
 * @param string $stack_id The stack identifier.
 * @return string The base stack ID.
 */
function slic_stacks_get_base_stack_id($stack_id) {
	// Validate input
	if (!is_string($stack_id) || $stack_id === '') {
		return '';
	}

	$parsed = slic_stacks_parse_worktree_id($stack_id);
	return $parsed ? $parsed['base_path'] : $stack_id;
}

/**
 * Detects if a path is an unregistered git worktree.
 * Checks if the .git file (not directory) contains gitdir: reference,
 * which indicates a git worktree. Attempts to match against registered
 * base stacks to provide worktree metadata.
 *
 * @param string $path The path to check.
 * @return array|null Worktree metadata or null if not a worktree.
 */
function slic_stacks_detect_worktree($path) {
	// Start from the root of the git checkout the path is in, so a worktree is detected from its subdirectories too.
	while (!file_exists($path . '/.git') && dirname($path) !== $path) {
		$path = dirname($path);
	}

	$git_file = $path . '/.git';

	// Check if .git is a FILE (not directory) - indicates worktree
	if (!is_file($git_file)) {
		return null;
	}

	// Read .git file content
	$git_content = @file_get_contents($git_file);
	if ($git_content === false) {
		return null;
	}

	// Check for gitdir reference (worktree marker)
	if (strpos($git_content, 'gitdir:') !== 0) {
		return null; // Could be a submodule or other git construct
	}

	// This is a git worktree - try to find the base stack
	$parent_dir = dirname($path);
	$dir_name = basename($path);

	require_once __DIR__ . '/worktree-utils.php';

	// Look for registered base stacks whose plugins or themes directory is the parent directory
	$stacks = slic_stacks_list();
	$parent_real = realpath($parent_dir);
	foreach ($stacks as $stack_id => $state) {
		// Skip existing worktrees
		if (slic_stacks_is_worktree($stack_id) || $parent_real === false) {
			continue;
		}

		$state_file = slic_stacks_get_state_file($stack_id);
		$stack_env = is_file($state_file) ? read_env_file($state_file) : [];
		$content_dirs = array_filter([$stack_env['SLIC_PLUGINS_DIR'] ?? null, $stack_env['SLIC_THEMES_DIR'] ?? null]);
		if (!in_array($parent_real, array_map('realpath', $content_dirs), true)) {
			continue;
		}

		// A worktree that is already registered needs no detection
		if (isset($stacks[$stack_id . '@' . $dir_name])) {
			return null;
		}

		// Check if directory name matches pattern: {target}-{branch-slug}
		// A sibling such as a submodule or another repository's worktree can share the prefix: ask the target's git.
		$target = $state['target'] ?? null;
		if ($target && strpos($dir_name, $target . '-') === 0 && ($existing = slic_worktree_is_existing($parent_dir . '/' . $target, $path))) {
			// The branch git lists for the worktree: an inherited GIT_DIR would make `git -C` read the base checkout's HEAD.
			// A detached HEAD has no branch.
			$current_branch = $existing['branch'] ?? 'HEAD';

			return [
				'base_stack_id' => $stack_id,
				'target' => $target,
				'dir_name' => $dir_name,
				'parent_dir' => $parent_dir,
				'full_path' => $path,
				'branch' => $current_branch,
			];
		}
	}

	return null;
}

/**
 * Migrates legacy .env.slic.run file to new stack system.
 * This ensures backward compatibility for existing slic installations.
 * Exits if the migration fails, so the command cannot register a stack before the next run retries it.
 *
 * @return bool True if migration was performed, false if there was nothing to migrate.
 */
function slic_stacks_migrate_legacy() {
	$root_dir = dirname( __DIR__ );
	$legacy_run_file = $root_dir . '/.env.slic.run';
	$registry_file = slic_stacks_registry_file();

	// If registry already exists or legacy file doesn't exist, no migration needed
	if ( file_exists( $registry_file ) || ! file_exists( $legacy_run_file ) ) {
		return false;
	}

	require_once __DIR__ . '/utils.php';
	$backup_file = $legacy_run_file . '.backup';

	/*
	 * Any registry marks the migration done, so every step runs under the registry lock, which throws before anything
	 * changed if it cannot be had, and the stack is registered last. A step that fails stops this command before it can
	 * register another stack, so the next run retries. write_env_file() exits when it cannot write.
	 */
	$migrated = slic_stacks_with_lock( static function () use ( $root_dir, $legacy_run_file, $backup_file, $registry_file ) {
		// Another slic process can have migrated while this one waited for the lock.
		if ( file_exists( $registry_file ) ) {
			return null;
		}

		/*
		 * slic 2.x writes no backup: one is the 2.x settings of an earlier attempt that stopped after rewriting
		 * .env.slic.run. The copy is renamed into place only once complete, so a copy cut short is never taken for one.
		 */
		if ( ! is_file( $backup_file ) && ! ( @copy( $legacy_run_file, $backup_file . '.tmp' ) && @rename( $backup_file . '.tmp', $backup_file ) ) ) {
			echo magenta( "Could not back up .env.slic.run to .env.slic.run.backup. Fix that and run slic again to migrate it." . PHP_EOL );
			exit( 1 );
		}
		$legacy_env = read_env_file( $backup_file );

		// The stack ID is the directory `slic here` ran in; older files only have the plugins directory.
		$stack_id = ( $legacy_env['SLIC_HERE_DIR'] ?? '' ) ?: ( $legacy_env['SLIC_PLUGINS_DIR'] ?? '' ) ?: $root_dir . '/_plugins';

		$stack_state = [
			'stack_id'     => $stack_id,
			'project_name' => slic_stacks_get_project_name( $stack_id ),
			'state_file'   => basename( slic_stacks_get_state_file( $stack_id ) ),
			'xdebug_port'  => slic_stacks_xdebug_port( $stack_id ),
			'xdebug_key'   => slic_stacks_xdebug_server_name( $stack_id ),
			// Ports are Docker-assigned and read from Docker once the stack is running.
			'ports'        => null,
			'target'       => $legacy_env['SLIC_CURRENT_PROJECT'] ?? null,
			'created_at'   => date( 'c' ),
			'status'       => 'migrated',
		];

		// The settings `debug` and `composer set-version` write to .env.slic.run for all stacks stay there.
		$global_keys = array_flip( [ 'CLI_VERBOSITY', 'SLIC_COMPOSER_VERSION' ] );
		$state_file  = slic_stacks_get_state_file( $stack_id );
		// A 2.x that recorded no build version built the images: writing the state file must not record this version's build.
		if ( ! is_file( $root_dir . '/.build-version' ) && false === @file_put_contents( $root_dir . '/.build-version', '0.0.1' ) ) {
			echo magenta( "Could not write {$root_dir}/.build-version. Fix that and run slic again to migrate .env.slic.run." . PHP_EOL );
			exit( 1 );
		}
		write_env_file( $state_file, array_diff_key( $legacy_env, $global_keys ) );
		write_env_file( $legacy_run_file, array_intersect_key( read_env_file( $legacy_run_file ), $global_keys ) );

		if ( ! slic_stacks_register_locked( $stack_id, $stack_state ) ) {
			// Put the 2.x settings back for the next run to migrate.
			@copy( $backup_file, $legacy_run_file );
			@unlink( $state_file );
			echo magenta( "Could not register the migrated stack. Run slic again to migrate .env.slic.run." . PHP_EOL );
			exit( 1 );
		}

		return [ $legacy_env, $stack_id ];
	} );

	if ( null === $migrated ) {
		return false;
	}
	[ $legacy_env, $stack_id ] = $migrated;

	echo colorize( PHP_EOL . "<yellow>✓ Migrated existing slic configuration to multi-stack format.</yellow>" . PHP_EOL );
	echo colorize( "Your previous configuration has been backed up to .env.slic.run.backup" . PHP_EOL . PHP_EOL );

	// Rewriting a custom Docker endpoint into another command misreads one setting or another: show the settings instead.
	$docker_settings = slic_stacks_in_environment( $legacy_env, $stack_id, static function ( $target_path ) {
		// A target's Docker config directory is not loaded, as it can name executables Docker runs: read it only to show it.
		$target_env      = '' !== $target_path && is_file( $target_path . '/.env.slic.local' ) ? read_env_file( $target_path . '/.env.slic.local' ) : [];
		$docker_settings = [];
		foreach ( [ 'SLIC_DOCKER_COMPOSE_BIN', 'SLIC_DOCKER_BIN', 'DOCKER_HOST', 'DOCKER_CONTEXT', 'DOCKER_CONFIG', 'DOCKER_TLS', 'DOCKER_TLS_VERIFY', 'DOCKER_CERT_PATH' ] as $key ) {
			// Only the endpoint settings of the target are loaded: the rest, as its Compose command, are read from its file.
			$value = $target_env[ $key ] ?? (string) getenv( $key );
			if ( '' !== $value && ! ( 'SLIC_DOCKER_BIN' === $key && 'docker' === $value ) ) {
				$docker_settings[] = "  {$key}={$value}" . PHP_EOL;
			}
		}

		return $docker_settings;
	} );
	// Docker has no record of which Compose project is the 2.x one, so slic does not guess: it says how to find and remove it.
	$notice = "<yellow>slic 3.0 runs each stack as its own Compose project, so it leaves any slic 2.x containers as they are.</yellow>" . PHP_EOL
		. 'List the Compose containers, named after their project, with:' . PHP_EOL
		. '  docker ps -a --filter label=com.docker.compose.project' . PHP_EOL
		. 'and remove the slic 2.x ones, keeping their volumes, with:' . PHP_EOL
		. '  docker rm -f <container ID> [<container ID> ...]' . PHP_EOL
		. ( $docker_settings
			? 'slic 2.x reached Docker with these settings, so run the commands on that same Docker endpoint:' . PHP_EOL . implode( '', $docker_settings )
			: '' )
		. PHP_EOL;
	echo colorize( $notice );

	return true;
}

/**
 * Returns the settings that choose the Docker endpoint a stack runs on.
 *
 * @return string[] The environment variable names.
 */
function slic_docker_endpoint_keys() {
	return [ 'DOCKER_HOST', 'DOCKER_CONTEXT', 'DOCKER_TLS', 'DOCKER_TLS_VERIFY', 'DOCKER_CERT_PATH' ];
}

/**
 * Records in a stack's state file the Docker endpoint its containers are created on, so it is torn down there.
 *
 * Exits if the stack's containers were created on another endpoint than the current one.
 *
 * @param string $stack_id The stack.
 * @param bool   $creates  Whether the command creates the stack's containers: only then is the endpoint recorded.
 */
function slic_stacks_record_docker_endpoint( $stack_id, $creates = true ) {
	$state_file = slic_stacks_get_state_file( $stack_id );
	$recorded   = slic_stacks_recorded_docker_endpoint( $stack_id );
	// A stack reset keeps its registration but not its state file: the record creates it again.
	if ( null === slic_stacks_get( $stack_id ) || ( ! $recorded && ! $creates ) ) {
		return;
	}

	$endpoint = slic_docker_current_endpoint();
	if ( null === $endpoint ) {
		echo magenta( 'slic could not tell which Docker endpoint this command would use: with no DOCKER_HOST set, Docker did not say which context it uses or which host that context points at. Check that `docker context show` prints the context you mean to use and `docker context inspect` its host, then run the command again.' . PHP_EOL );
		exit( 1 );
	}
	$current = $endpoint;
	if ( $recorded && ! isset( $recorded['SLIC_STARTED_DOCKER_CONFIG'] ) ) {
		// Earlier 3.0.0 builds recorded the raw variables, with no Docker config directory: compare such a record with them.
		$current = [];
		foreach ( slic_docker_endpoint_keys() as $key ) {
			$current["SLIC_STARTED_{$key}"] = (string) getenv( $key );
		}
		ksort( $current );
	}
	if ( $recorded && ! isset( $recorded['SLIC_STARTED_DOCKER_CONTEXT_HOST'] ) ) {
		// Earlier builds recorded no host for the context.
		unset( $current['SLIC_STARTED_DOCKER_CONTEXT_HOST'] );
	}
	ksort( $recorded );
	if ( $recorded === $current ) {
		return;
	}

	// Its containers may still run on the recorded endpoint: recording this one would leave them there when it is torn down.
	if ( $recorded ) {
		echo magenta( 'This stack\'s containers were created on another Docker endpoint (' . slic_stacks_describe_docker_endpoint( $recorded ) . '): bring them down there before running this command again. ' . slic_stacks_docker_endpoint_advice() . PHP_EOL );
		exit( 1 );
	}

	write_env_file( $state_file, $endpoint, true );
}

/**
 * Returns the Docker endpoint Compose would use now, keyed as slic records it.
 *
 * @return array<string,string>|null DOCKER_HOST and its TLS settings, the Docker config directory, empty for the default
 *                                   one, the context Docker resolves and the host it points at, keyed
 *                                   `SLIC_STARTED_<setting>`; null when, with no DOCKER_HOST set, Docker does not say which
 *                                   context it resolves or which host that context points at.
 */
function slic_docker_current_endpoint() {
	$endpoint = [];
	foreach ( array_merge( slic_docker_endpoint_keys(), [ 'DOCKER_CONFIG' ] ) as $key ) {
		$endpoint["SLIC_STARTED_{$key}"] = (string) getenv( $key );
	}
	$endpoint['SLIC_STARTED_DOCKER_CONFIG'] = slic_docker_config_dir( $endpoint['SLIC_STARTED_DOCKER_CONFIG'] );

	// A `--context` the Compose command passes outranks DOCKER_HOST: that context, not the host, is where the containers go,
	// so teardown must reach it even when it runs without that Compose command.
	$compose_names_context = (bool) preg_grep( '/^(--context(=|$)|-c)/', docker_binary_argv() );
	if ( $compose_names_context ) {
		$endpoint['SLIC_STARTED_DOCKER_HOST'] = '';
	}

	// No variable shows the context `docker context use` stored in the Docker config: ask Docker which one it resolves,
	// through the `docker --context <name>` a Compose command such as `docker --context <name> compose` runs on.
	$docker = docker_command();
	exec( $docker . ' context show 2>/dev/null', $output, $status );
	if ( 0 === $status && '' !== trim( $output[0] ?? '' ) ) {
		$endpoint['SLIC_STARTED_DOCKER_CONTEXT'] = trim( $output[0] );
	} elseif ( '' === $endpoint['SLIC_STARTED_DOCKER_HOST'] ) {
		// Neither a context nor a host names the endpoint.
		return null;
	}

	// `docker context update` can point a context at another daemon: the host it points at names the endpoint too.
	$endpoint['SLIC_STARTED_DOCKER_CONTEXT_HOST'] = $endpoint['SLIC_STARTED_DOCKER_HOST'];
	if ( '' === $endpoint['SLIC_STARTED_DOCKER_HOST'] ) {
		exec( $docker . ' context inspect ' . escapeshellarg( $endpoint['SLIC_STARTED_DOCKER_CONTEXT'] ) . ' --format ' . escapeshellarg( '{{.Endpoints.docker.Host}}' ) . ' 2>/dev/null', $host, $status );
		$endpoint['SLIC_STARTED_DOCKER_CONTEXT_HOST'] = 0 === $status ? trim( $host[0] ?? '' ) : '';
		if ( '' === $endpoint['SLIC_STARTED_DOCKER_CONTEXT_HOST'] ) {
			return null;
		}
	}
	ksort( $endpoint );

	return $endpoint;
}

/**
 * Describes a recorded Docker endpoint by the settings that name it.
 *
 * @param array<string,string> $recorded The recorded endpoint settings, keyed `SLIC_STARTED_<setting>`.
 *
 * @return string The endpoint's settings, or "the default one".
 */
function slic_stacks_describe_docker_endpoint( array $recorded ) {
	$settings = [];
	foreach ( array_filter( $recorded, 'strlen' ) as $key => $value ) {
		$settings[] = substr( $key, strlen( 'SLIC_STARTED_' ) ) . "={$value}";
	}

	return implode( ' ', $settings ) ?: 'the default one';
}

/**
 * Says how to stop a stack whose containers may still be on its recorded Docker endpoint.
 *
 * @return string The advice.
 */
function slic_stacks_docker_endpoint_advice() {
	return 'Run `slic stop` once that endpoint can be reached; if it is gone for good, `slic stop --forget-endpoint` (or `slic stack stop [<stack>|all] --forget-endpoint`) forgets it when the stack cannot be brought down there.';
}

/**
 * Forgets the Docker endpoint recorded for a stack, without bringing anything down there.
 *
 * @param string $stack_id The stack.
 */
function slic_stacks_forget_docker_endpoint( $stack_id ) {
	$recorded = slic_stacks_recorded_docker_endpoint( $stack_id );
	if ( $recorded ) {
		$state_file = slic_stacks_get_state_file( $stack_id );
		write_env_file( $state_file, array_diff_key( read_env_file( $state_file ), $recorded ) );
	}
}

/**
 * Returns the Docker endpoint recorded for a stack: none once the stack was brought down.
 *
 * @param string $stack_id The stack.
 *
 * @return array<string,string> The recorded endpoint settings, keyed `SLIC_STARTED_<setting>`.
 */
function slic_stacks_recorded_docker_endpoint( $stack_id ) {
	$state_file = slic_stacks_get_state_file( $stack_id );
	$keys       = [];
	foreach ( array_merge( slic_docker_endpoint_keys(), [ 'DOCKER_CONFIG', 'DOCKER_CONTEXT_HOST' ] ) as $key ) {
		$keys["SLIC_STARTED_{$key}"] = true;
	}

	$recorded = is_file( $state_file ) ? array_intersect_key( read_env_file( $state_file ), $keys ) : [];
	if ( isset( $recorded['SLIC_STARTED_DOCKER_CONFIG'] ) ) {
		$recorded['SLIC_STARTED_DOCKER_CONFIG'] = slic_docker_config_dir( $recorded['SLIC_STARTED_DOCKER_CONFIG'] );
	}

	return $recorded;
}

/**
 * Whether a path is in the directories of a registered stack: its own, its plugins, themes and WordPress directories,
 * or its worktree, where the checkouts its targets are in live.
 *
 * @param string $path The path, resolved.
 *
 * @return bool Whether the path is in a stack's directories.
 */
function slic_stacks_path_is_in_a_stack( $path ) {
	foreach ( slic_stacks_list() as $stack_id => $state ) {
		$state_file = slic_stacks_get_state_file( $stack_id );
		$env        = is_file( $state_file ) ? read_env_file( $state_file ) : [];
		$dirs       = [ $stack_id, $state['worktree_full_path'] ?? '', $env['SLIC_PLUGINS_DIR'] ?? '', $env['SLIC_THEMES_DIR'] ?? '', $env['SLIC_WP_DIR'] ?? '' ];
		foreach ( array_filter( $dirs ) as $dir ) {
			if ( slic_stacks_path_is_within( $path, realpath( $dir ) ?: $dir ) ) {
				return true;
			}
		}
	}

	return false;
}

/**
 * Returns a Docker config directory as one name for it: resolved when it exists, empty for Docker's default `~/.docker`.
 *
 * @param string $dir The DOCKER_CONFIG value; empty for the default directory.
 *
 * @return string The directory, or an empty string for the default one.
 */
function slic_docker_config_dir( $dir ) {
	$dir     = '' === $dir ? '' : ( realpath( $dir ) ?: rtrim( $dir, '/' . DIRECTORY_SEPARATOR ) );
	$default = getenv( 'HOME' ) . '/.docker';

	return in_array( $dir, [ $default, realpath( $default ) ], true ) ? '' : $dir;
}

/**
 * Runs a callback in the environment slic runs a stack in, set up as setup_slic_env() does, then restores this one.
 *
 * The .env files load in setup_slic_env()'s order: the root `.env.slic` and `.env.slic.local`, the stack's run settings,
 * with the target-overridable mounts put back to the stack's own, then the Docker endpoint settings of the `.env.slic.local`
 * of the stack's target, the only ones the stack is inspected with.
 *
 * @param array<string,string> $stack_env The stack's run settings: `.env.slic.run` and the stack's state file, in order.
 * @param string               $stack_id  The stack.
 * @param callable             $callback  Called with the directory whose `.env.slic.local` was loaded: the target's, or
 *                                        with no target the plugins, themes or site directory; an empty string if that
 *                                        cannot be found, as a target that is missing or both a plugin and a theme.
 *
 * @return mixed What the callback returns.
 */
function slic_stacks_in_environment( array $stack_env, $stack_id, callable $callback ) {
	$root_dir  = dirname( __DIR__ );
	$saved_env = getenv();

	// Start from the environment slic started with, so no setting of the stack it runs in carries over.
	slic_restore_initial_environment();

	load_env_file( $root_dir . '/.env.slic' );
	if ( is_file( $root_dir . '/.env.slic.local' ) ) {
		load_env_file( $root_dir . '/.env.slic.local' );
	}
	$configured_mounts = [];
	foreach ( slic_target_mount_base_keys() as $key => $base_key ) {
		$configured_mounts[ $key ] = getenv( $key );
	}
	$configured_mounts['COMPOSER_CACHE_DIR'] = $configured_mounts['COMPOSER_CACHE_DIR'] ?: cache( '/composer' );
	foreach ( $stack_env as $key => $value ) {
		putenv( "{$key}={$value}" );
	}
	slic_restore_target_mounts( $stack_env, $configured_mounts );

	$target       = getenv( 'SLIC_CURRENT_PROJECT' );
	$target_found = ! $target || slic_target_is_resolvable( $target );
	if ( $target_found && slic_here_is_site() && $target ) {
		slic_site_target_environment( $target );
	}
	$target_path = $target_found ? (string) get_project_local_path( null, $stack_id ) : '';
	if ( '' === $target_path || ! is_dir( $target_path ) ) {
		$target_path = '';
	} elseif ( is_file( $target_path . '/.env.slic.local' ) ) {
		// Another checkout's file only says how to reach Docker: what slic runs, as PATH, the Docker binaries or the Docker
		// config directory, whose plugins and hooks Docker runs, stays slic's own.
		$docker_endpoint_keys = array_flip( slic_docker_endpoint_keys() );
		foreach ( array_intersect_key( read_env_file( $target_path . '/.env.slic.local' ), $docker_endpoint_keys ) as $key => $value ) {
			putenv( "{$key}={$value}" );
		}
	}

	$result = $callback( $target_path );

	foreach ( array_diff_key( getenv(), $saved_env ) as $key => $value ) {
		putenv( $key );
	}
	foreach ( $saved_env as $key => $value ) {
		putenv( "{$key}={$value}" );
	}

	return $result;
}
