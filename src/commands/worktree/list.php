<?php
namespace StellarWP\Slic;

// Get current stack context
$stack_id = slic_current_stack();
if (!$stack_id) {
    echo "Error: No stack found. Run 'slic here' first.\n";
    exit(1);
}

$stack_state = slic_stacks_get($stack_id);
$target = $stack_state['target'] ?? null;

if (!$target) {
    echo "Error: No target set. Run 'slic use <plugin|theme>' first.\n";
    exit(1);
}

// The current stack can be one a loaded target names; only the loaded stack's settings are already set up.
$loaded_stack = slic_loaded_stack();

// Get base stack
$base_stack_id = slic_stacks_get_base_stack_id($stack_id);
$base_state = slic_stacks_get($base_stack_id);

echo "Worktree Status for Target: $target\n";
echo str_repeat('=', 60) . "\n\n";

echo "Base Stack: $base_stack_id\n";
echo "  Target: $target\n";
echo "  Status: " . (slic_stack_is_running($base_stack_id, $loaded_stack) ? 'running' : 'stopped') . "\n";
echo "  XDebug Port: " . (slic_stack_xdebug_settings($base_stack_id, $loaded_stack)['XDP'] ?? $base_state['xdebug_port']) . "\n";
echo "\n";

// Show git worktrees
$target_path = slic_worktree_target_path($target);
if (is_dir($target_path . '/.git')) {
    echo "Git Worktrees (from git worktree list):\n";
    echo str_repeat('-', 60) . "\n";
    $original_cwd = getcwd();
    chdir($target_path);
    passthru('git worktree list');
    chdir($original_cwd);
    echo "\n";
}

// Show slic worktree stacks
$worktrees = slic_stacks_get_worktrees($base_stack_id);

if (empty($worktrees)) {
    echo "No slic worktree stacks registered.\n";
    echo "\nTo create a worktree:\n";
    echo "  slic worktree add <branch-name>\n";
    exit(0);
}

echo "Slic Worktree Stacks:\n";
echo str_repeat('-', 60) . "\n";

foreach ($worktrees as $wt_stack_id => $wt_state) {
    echo "  {$wt_state['worktree_dir']}/\n";
    echo "    Branch: {$wt_state['worktree_branch']}\n";
    echo "    Path: {$wt_state['worktree_full_path']}\n";
    echo "    Status: " . (slic_stack_is_running($wt_stack_id, $loaded_stack) ? 'running' : 'stopped') . "\n";
    echo "    XDebug Port: " . (slic_stack_xdebug_settings($wt_stack_id, $loaded_stack)['XDP'] ?? $wt_state['xdebug_port']) . "\n";
    echo "    Project: {$wt_state['project_name']}\n";
    echo "\n";
}

echo "Total worktrees: " . count($worktrees) . "\n";
