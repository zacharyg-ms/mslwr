<?php
/**
 * Plugin Name: Local Site Worktree Router
 * Description: Local-only Member Splash worktree routing for WordPress multisite blogs.
 * Version: 0.1.0
 * Author: OpenAI
 */

namespace MSPTLocalRouter;

if (!defined('ABSPATH')) {
    exit;
}

// Define MS_PLUGIN_DEV_HOST per-blog. MU plugins load after blog context is
// known but before regular plugins, so get_option() returns the right value.
if ( ! defined( 'MS_PLUGIN_DEV_HOST' ) ) {
    define( 'MS_PLUGIN_DEV_HOST', get_option( 'mslwr_vue_dev_host', 'https://vue-dev.msdev.com/' ) );
}

if (!class_exists(__NAMESPACE__ . '\\LocalSiteWorktreeRouter')) {
    class LocalSiteWorktreeRouter {
        private static ?self $instance = null;

        private const OPTION_BRANCH = 'mslwr_membersplash_branch';
        private const OPTION_WORKTREE_KEY = 'mslwr_membersplash_worktree_key';
        private const OPTION_ACTIVE_WORKTREE_KEY = 'mslwr_membersplash_active_worktree_key';
        private const OPTION_VUE_DEV_HOST = 'mslwr_vue_dev_host';
        private const AJAX_ACTION = 'mslwr-update';
        private const MENU_SLUG = 'mslwr';

        private const VUE_DEV_PORTS = [8080, 8091, 8092, 8093, 8094, 8095, 8096, 8097];
        private const VUE_DEV_HOSTS = [
            8080 => 'https://vue-dev.msdev.com/',
            8091 => 'https://vue-dev-1.msdev.com/',
            8092 => 'https://vue-dev-2.msdev.com/',
            8093 => 'https://vue-dev-3.msdev.com/',
            8094 => 'https://vue-dev-4.msdev.com/',
            8095 => 'https://vue-dev-5.msdev.com/',
            8096 => 'https://vue-dev-6.msdev.com/',
            8097 => 'https://vue-dev-7.msdev.com/',
        ];

        public static function get_instance(): self {
            if (!isset(self::$instance)) {
                self::$instance = new static();
            }

            add_action('init', [__CLASS__, 'init']);
            add_filter('site_option_active_sitewide_plugins', [__CLASS__, 'modify_sitewide_plugins'], 10, 3);
            add_filter('option_active_plugins', [__CLASS__, 'filter_active_plugins_for_blog'], 50);
            add_action('wp_ajax_' . self::AJAX_ACTION, [__CLASS__, 'update_settings']);
            add_action('admin_bar_menu', [__CLASS__, 'add_admin_bar_chip'], 100);
            add_action('wp_before_admin_bar_render', [__CLASS__, 'remove_legacy_admin_bar_chip'], 999);
            add_filter('plugin_row_meta', [__CLASS__, 'annotate_plugin_row_meta'], 10, 2);
            add_action('cli_init', [__CLASS__, 'register_cli_commands']);

            return self::$instance;
        }

        public static function init(): void {
            add_action('admin_menu', [__CLASS__, 'register_admin_menu_pages']);
            self::migrate_from_mslwt();
        }

        public static function register_admin_menu_pages(): void {
            add_submenu_page(
                'tools.php',
                'Local Site Worktree Router',
                'Local Worktree Router',
                'manage_network',
                self::MENU_SLUG,
                [__CLASS__, 'render_options_screen']
            );
        }

        public static function add_admin_bar_chip($adminBar): void {
            if (!is_admin_bar_showing() || !is_super_admin()) {
                return;
            }

            $branch = self::get_selected_branch_for_blog();
            if ($branch === '') {
                $branch = 'main';
            }

            $adminBar->add_node([
                'id' => 'mslwr-active-worktree',
                'title' => 'AWT: ' . esc_html($branch),
                'href' => admin_url('tools.php?page=' . self::MENU_SLUG),
                'meta' => [
                    'title' => 'Open Local Worktree Router',
                ],
            ]);
        }

        public static function remove_legacy_admin_bar_chip(): void {
            if (!is_admin_bar_showing() || !is_super_admin()) {
                return;
            }

            global $wp_admin_bar;
            if (isset($wp_admin_bar) && is_object($wp_admin_bar) && method_exists($wp_admin_bar, 'remove_node')) {
                $wp_admin_bar->remove_node('active-branch');
            }
        }

        public static function annotate_plugin_row_meta(array $links, string $plugin_file): array {
            if (!is_super_admin()) {
                return $links;
            }

            $is_worktree = (bool) preg_match('~^membersplash-wt-~', $plugin_file);
            $is_main     = ($plugin_file === self::ms_main_plugin_key());

            if (!$is_worktree && !$is_main) {
                return $links;
            }

            // Build map: plugin_key => list of site labels
            $assigned = [];
            if (function_exists('get_sites')) {
                foreach (get_sites(['number' => 0]) as $site) {
                    $blog_id = (int) $site->blog_id;
                    $key     = (string) get_blog_option($blog_id, self::OPTION_ACTIVE_WORKTREE_KEY, '');
                    $label   = untrailingslashit($site->domain . $site->path);
                    if ($key !== '') {
                        $assigned[$key][] = $label;
                    } else {
                        $assigned[self::ms_main_plugin_key()][] = $label;
                    }
                }
            }

            if ($is_worktree) {
                $slug   = (string) preg_replace('~^membersplash-wt-([^/]+)/.*$~', '$1', $plugin_file);
                $branch = self::get_worktree_branch_name(WP_CONTENT_DIR . '/plugins/membersplash-wt-' . $slug);
                if ($branch !== '') {
                    $links[] = 'Branch: <code style="font-size:11px;">' . esc_html($branch) . '</code>';
                }
            }

            $sites = $assigned[$plugin_file] ?? [];

            if ($sites) {
                $badges = array_map(static fn(string $s) => '<code style="font-size:11px;">' . esc_html($s) . '</code>', $sites);
                $links[] = 'Active on: ' . implode(' ', $badges);
            } elseif ($is_worktree) {
                $links[] = '<span style="opacity:.6;">No sites assigned</span>';
            }

            return $links;
        }

        public static function render_options_screen(): void {
            if (!is_super_admin()) {
                wp_die('Forbidden', 403);
            }

            $active_branch = self::get_selected_branch_for_blog();
            $branches = self::get_membersplash_branches_safe();
            if (!in_array($active_branch, $branches, true)) {
                $active_branch = 'main';
            }

            $nonce = wp_create_nonce(self::AJAX_ACTION);
            $existing_worktrees = self::get_existing_worktrees();
            $site_rows = self::get_site_assignments();
            $active_site = get_current_blog_id();

            $html = "<div class='wrap'>";
            $html .= "<h1>Local Site Worktree Router</h1>";
            $html .= "<p>This local-only tool lets each multisite blog run a different Member Splash worktree. It does not disable unrelated plugins and it does not use the old Lando-specific watcher flow.</p>";

            $html .= "<form id='mslwr_branch_form'>";
            $html .= "<input type='hidden' name='action' value='" . esc_attr(self::AJAX_ACTION) . "' />";
            $html .= "<input type='hidden' name='mslwr_nonce' value='" . esc_attr($nonce) . "' />";
            $html .= "<table class='widefat striped' style='max-width:1100px'>";

            // Port exhaustion warning
            $port_usage = self::get_ports_usage();
            if ($port_usage['free'] === 0) {
                $html .= '<tr><td colspan="2"><div class="notice notice-warning" style="margin:4px 0;"><p><strong>⚠ All ' . intval($port_usage['total']) . ' Vue dev server ports are in use.</strong> To free a port, delete an unneeded worktree or run "Clean Stale Worktrees".</p></div></td></tr>';
            }

            $html .= "<tr><th style='width:260px;'>Current Site</th><td>";
            $html .= '<strong>Blog ID:</strong> ' . esc_html((string) $active_site);
            $html .= ' &nbsp; <strong>URL:</strong> <code>' . esc_html(self::current_site_label()) . '</code>';
            $html .= "</td></tr>";

            $html .= "<tr><th>Branch</th><td>";
            $html .= "<select name='membersplash_branch' id='mslwr_branch_select' style='min-width:420px;'>";
            foreach ($branches as $branch) {
                $sel = selected($active_branch, $branch, false);
                $has_worktree = isset($existing_worktrees[$branch])
                    || file_exists(self::ms_worktree_dir_for_branch($branch) . '/membersplash.php');
                $label = $branch;
                if ($has_worktree) {
                    $label .= ' [worktree]';
                }
                $html .= "<option value='" . esc_attr($branch) . "' data-has-worktree='" . ($has_worktree ? '1' : '0') . "' {$sel}>" . esc_html($label) . "</option>";
            }
            $html .= "</select>";
            $html .= " <label style='margin-left:12px;'><input type='checkbox' id='mslwr_filter_wt' onchange='mslwrFilterWorktrees(this.checked)' /> Show only branches with worktrees</label>";
            $html .= "<p class='description' style='margin:8px 0 0 0;'>This selector lists local branches from the <code>membersplash</code> repo only. Worktrees live under <code>wp-content/plugins/membersplash-wt-*</code>. The main Member Splash plugin stays network-active; this tool swaps in a worktree only for the current site.</p>";
            $html .= "<p class='description' style='margin:6px 0 0 0;'>Vue dev mode uses one shared dev server. The last branch action here becomes the active Vue target for <code>vue-dev.ms.tools</code>.</p>";
            $html .= "</td></tr>";

            $html .= "<tr><th>New Branch</th><td>";
            $html .= "<input type='text' name='mslwr_new_branch' id='mslwr_new_branch' placeholder='feature/my-new-branch' style='min-width:340px;' />";
            $html .= " <button class='button' onclick='mslwrBranchCreate(event)'>Create Branch + Worktree</button>";
            $html .= "<p class='description' style='margin:6px 0 0 0;'>Fetches <code>origin/main</code>, creates branch from it, adds worktree, activates for this site.</p>";
            $html .= "</td></tr>";

            $html .= "<tr><th>Known Worktrees</th><td>";
            if ($existing_worktrees === []) {
                $html .= "<span class='description'>No worktrees found yet.</span>";
            } else {
                $html .= "<table class='widefat striped' style='max-width:760px; margin-top:8px;'><thead><tr><th>Branch</th><th>Folder</th><th>Commit</th><th>Dev Server</th></tr></thead><tbody>";
                // Pre-build port health map for dev server column
                $port_states = [];
                $state_file = WP_CONTENT_DIR . '/.mslwr-vue-state.json';
                if (file_exists($state_file)) {
                    $decoded = json_decode((string) file_get_contents($state_file), true);
                    if (is_array($decoded) && !empty($decoded['worktrees'])) {
                        foreach ($decoded['worktrees'] as $slug => $w) {
                            $port = (int) ($w['port'] ?? 0);
                            if ($port > 0) {
                                $alive = self::check_dev_server_port($port);
                                $port_states[$slug] = [
                                    'port'  => $port,
                                    'alive' => $alive,
                                ];
                            }
                        }
                    }
                }

                foreach ($existing_worktrees as $branch => $worktree_dir) {
                    $folder = basename($worktree_dir);
                    $slug = $folder; // folder name is the worktree slug
                    $commit_hash = self::get_worktree_commit_hash($worktree_dir);

                    // Dev server health indicator
                    if (isset($port_states[$slug])) {
                        $ps = $port_states[$slug];
                        if ($ps['alive']) {
                            $dev_cell = '<span style="color:#46b450;">●</span> :' . $ps['port'];
                        } else {
                            $dev_cell = '<span style="color:#dc3232;">○</span> :' . $ps['port'] . ' (down)';
                        }
                    } else {
                        $dev_cell = '<span style="opacity:.4;">—</span>';
                    }

                    $html .= '<tr>';
                    $html .= '<td><code>' . esc_html($branch) . '</code></td>';
                    $html .= '<td><code>' . esc_html($folder) . '</code></td>';
                    $html .= '<td>' . ($commit_hash !== '' ? '<code>' . esc_html($commit_hash) . '</code>' : '<span style="opacity:.6;">n/a</span>') . '</td>';
                    $html .= '<td>' . $dev_cell . '</td>';
                    $html .= '</tr>';
                }
                $html .= "</tbody></table>";
            }
            $html .= "</td></tr>";

            $html .= "<tr><th>Actions</th><td>";
            $html .= "<button class='button button-primary' onclick='mslwrBranchSave(event)'>Create Worktree + Activate</button> ";
            $html .= "<button class='button button-primary' onclick='mslwrBranchActivate(event)'>Activate Existing Worktree</button> ";
            $html .= "<button class='button' onclick='mslwrBranchRefresh(event)'>Refresh Worktree</button> ";
            $html .= "<button class='button' onclick='mslwrBranchSwitch(event)'>Switch To Main</button> ";
            $html .= "<button class='button' onclick='mslwrBranchClean(event)'>Delete Worktree + Use Main</button>";
            $html .= "<hr style='margin:12px 0;' />";
            $html .= "<button class='button' onclick='mslwrCleanStale(event)'>Clean Stale Worktrees</button> ";
            $html .= "<button class='button' onclick='mslwrResetAll(event)'>Reset All Sites to Main</button> ";
            $html .= "<button class='button' onclick='mslwrRefreshPorts(event)'>Refresh Port Status</button>";
            $html .= "<span id='mslwr_spinner' class='spinner' style='float:none; margin-left:8px;'></span>";
            $html .= "<div id='mslwr_msg' style='margin-top:10px;'></div>";
            $html .= "<p class='description' style='margin:8px 0 0 0;'>";
            $html .= "Create Worktree + Activate creates the selected worktree if needed and routes only this site to it.<br/>";
            $html .= "Activate Existing Worktree only changes the site assignment.<br/>";
            $html .= "Refresh Worktree fetches latest refs and hard-resets the selected worktree.<br/>";
            $html .= "Delete Worktree + Use Main removes the selected worktree from disk and routes this site back to the main plugin.";
            $html .= "</p>";
            $html .= "</td></tr>";

            $html .= "</table>";
            $html .= "</form>";

            $html .= "<h2 style='margin-top:28px;'>Network Site Assignments</h2>";
            if ($site_rows === []) {
                $html .= "<p>No sites found.</p>";
            } else {
                $html .= "<table class='widefat striped' style='max-width:1100px'><thead><tr><th>Blog ID</th><th>Site</th><th>Assigned Branch</th></tr></thead><tbody>";
                foreach ($site_rows as $row) {
                    $html .= '<tr' . ($row['blog_id'] === $active_site ? ' style="background:#f6f7f7;"' : '') . '>';
                    $html .= '<td>' . esc_html((string) $row['blog_id']) . '</td>';
                    $html .= '<td><code>' . esc_html($row['site']) . '</code></td>';
                    $html .= '<td><code>' . esc_html($row['branch']) . '</code></td>';
                    $html .= '</tr>';
                }
                $html .= "</tbody></table>";
            }

            $script = <<<'JS'
async function mslwrPost(extra = {}) {
  const spinner = document.getElementById('mslwr_spinner');
  const msg = document.getElementById('mslwr_msg');
  const form = document.getElementById('mslwr_branch_form');
  if (spinner) spinner.classList.add('is-active');
  if (msg) msg.innerHTML = '';

  const formData = new FormData(form);
  Object.keys(extra).forEach((key) => formData.append(key, extra[key]));

  try {
    const response = await fetch(ajaxurl, { method: 'POST', body: formData });
    const text = await response.text();
    if (msg) msg.innerHTML = text;
    return { ok: response.ok, text };
  } catch (error) {
    if (msg) msg.innerHTML = '<div class="notice notice-error"><p>' + (error?.message || error) + '</p></div>';
    return { ok: false, text: String(error?.message || error) };
  } finally {
    if (spinner) spinner.classList.remove('is-active');
  }
}

async function mslwrBranchSave(event) {
  event.preventDefault();
  const result = await mslwrPost({ mslwr_mode: 'branch_save' });
  if (!result.text.includes('notice-error')) window.location.reload();
}

async function mslwrBranchActivate(event) {
  event.preventDefault();
  const result = await mslwrPost({ mslwr_mode: 'branch_activate' });
  if (!result.text.includes('notice-error')) window.location.reload();
}

async function mslwrBranchRefresh(event) {
  event.preventDefault();
  const result = await mslwrPost({ mslwr_mode: 'branch_refresh' });
  if (!result.text.includes('notice-error')) window.location.reload();
}

async function mslwrBranchSwitch(event) {
  event.preventDefault();
  const result = await mslwrPost({ mslwr_mode: 'branch_switch_main' });
  if (!result.text.includes('notice-error')) window.location.reload();
}

async function mslwrBranchClean(event) {
  event.preventDefault();
  if (!confirm('This removes the selected worktree from disk and routes this site back to main. Continue?')) return;
  const result = await mslwrPost({ mslwr_mode: 'branch_clean' });
  if (!result.text.includes('notice-error')) window.location.reload();
}

async function mslwrCleanStale(event) {
  event.preventDefault();
  const result = await mslwrPost({ mslwr_mode: 'clean_stale' });
  if (!result.text.includes('notice-error')) window.location.reload();
}

async function mslwrResetAll(event) {
  event.preventDefault();
  if (!confirm('Reset ALL subsites back to the main plugin? Worktree dirs will be preserved on disk.')) return;
  const result = await mslwrPost({ mslwr_mode: 'reset_all_sites' });
  if (!result.text.includes('notice-error')) window.location.reload();
}

async function mslwrRefreshPorts(event) {
  event.preventDefault();
  const result = await mslwrPost({ mslwr_mode: 'check_ports' });
  window.location.reload();
}

async function mslwrBranchCreate(event) {
  event.preventDefault();
  const name = document.getElementById('mslwr_new_branch').value.trim();
  if (!name) {
    document.getElementById('mslwr_msg').innerHTML = '<div class="notice notice-error"><p>Enter a branch name.</p></div>';
    return;
  }
  const result = await mslwrPost({ mslwr_mode: 'branch_create', mslwr_new_branch: name });
  if (!result.text.includes('notice-error')) window.location.reload();
}

function mslwrFilterWorktrees(checked) {
  const select = document.getElementById('mslwr_branch_select');
  const options = select.querySelectorAll('option');
  options.forEach((opt) => {
    if (opt.value === 'main') return;
    if (checked && opt.dataset.hasWorktree !== '1') {
      opt.hidden = true;
      if (opt.selected) select.value = 'main';
    } else {
      opt.hidden = false;
    }
  });
}
JS;

            $html .= self::format_inline_javascript($script, true, false);
            $html .= "</div>";

            echo $html;
        }

        public static function update_settings(): void {
            if (!isset($_POST['action']) || $_POST['action'] !== self::AJAX_ACTION) {
                wp_die('Bad request', 400);
            }

            if (!is_super_admin()) {
                wp_die('Forbidden', 403);
            }

            $nonce = $_POST['mslwr_nonce'] ?? '';
            if (!wp_verify_nonce($nonce, self::AJAX_ACTION)) {
                wp_die('Invalid nonce', 403);
            }

            $mode = isset($_POST['mslwr_mode']) ? sanitize_text_field((string) $_POST['mslwr_mode']) : '';

            try {
                if ($mode === 'branch_create') {
                    $new_branch = isset($_POST['mslwr_new_branch']) ? sanitize_text_field((string) $_POST['mslwr_new_branch']) : '';
                    if ($new_branch === '' || $new_branch === 'main' || !preg_match('~^[a-zA-Z0-9/_.-]+$~', $new_branch)) {
                        echo '<div class="notice notice-error"><p>Invalid branch name.</p></div>';
                        wp_die();
                    }

                    if (self::local_ref_exists($new_branch)) {
                        echo '<div class="notice notice-error"><p>Branch <code>' . esc_html($new_branch) . '</code> already exists locally. Select it from the dropdown instead.</p></div>';
                        wp_die();
                    }

                    self::create_branch_from_main($new_branch);
                    self::ensure_membersplash_worktree($new_branch);
                    self::activate_worktree_for_current_blog($new_branch);
                    self::sync_vue_dev_target($new_branch);
                    echo '<div class="notice notice-success"><p>Created branch and worktree for <code>' . esc_html($new_branch) . '</code> and activated for this site.</p></div>';
                    echo self::local_build_notice();
                    wp_die();
                }

                if ($mode === 'branch_save') {
                    $branch = self::posted_branch();
                    if ($branch === 'main') {
                        self::switch_blog_to_main();
                        echo '<div class="notice notice-success"><p>Switched this site back to <code>main</code>.</p></div>';
                        wp_die();
                    }

                    self::ensure_membersplash_worktree($branch);
                    self::activate_worktree_for_current_blog($branch);
                    self::sync_vue_dev_target($branch);
                    echo '<div class="notice notice-success"><p>Created worktree and activated <code>' . esc_html($branch) . '</code> for this site.</p></div>';
                    echo self::local_build_notice();
                    wp_die();
                }

                if ($mode === 'branch_activate') {
                    $branch = self::posted_branch();
                    if ($branch === 'main') {
                        echo '<div class="notice notice-info"><p>Use "Switch To Main" to return to the main plugin.</p></div>';
                        wp_die();
                    }

                    $target = self::ms_worktree_dir_for_branch($branch);
                    if (!is_dir($target) || !file_exists($target . '/membersplash.php')) {
                        echo '<div class="notice notice-error"><p>No existing worktree found for <code>' . esc_html($branch) . '</code>.</p></div>';
                        wp_die();
                    }

                    self::activate_worktree_for_current_blog($branch);
                    self::sync_vue_dev_target($branch);
                    echo '<div class="notice notice-success"><p>Activated existing worktree for <code>' . esc_html($branch) . '</code>.</p></div>';
                    wp_die();
                }

                if ($mode === 'branch_refresh') {
                    $branch = self::posted_branch();
                    if ($branch === 'main') {
                        echo '<div class="notice notice-info"><p><code>main</code> is selected. Nothing to refresh.</p></div>';
                        wp_die();
                    }

                    self::refresh_membersplash_worktree($branch);
                    update_option(self::OPTION_BRANCH, $branch);
                    update_option(self::OPTION_WORKTREE_KEY, self::ms_worktree_plugin_key($branch));
                    self::flush_cache();
                    self::sync_vue_dev_target($branch);

                    echo '<div class="notice notice-success"><p>Refreshed worktree for <code>' . esc_html($branch) . '</code>.</p></div>';
                    echo self::local_build_notice();
                    wp_die();
                }

                if ($mode === 'branch_switch_main') {
                    self::switch_blog_to_main();
                    self::sync_vue_dev_target('main');
                    echo '<div class="notice notice-success"><p>Switched this site to <code>main</code>. Existing worktrees were preserved.</p></div>';
                    wp_die();
                }

                if ($mode === 'branch_clean') {
                    $branch = self::posted_branch();
                    if ($branch !== 'main') {
                        self::remove_from_vue_registry($branch);
                        self::remove_membersplash_worktree($branch);
                    }
                    self::switch_blog_to_main();
                    self::sync_vue_dev_target('main');
                    echo '<div class="notice notice-success"><p>Removed the selected worktree and routed this site back to <code>main</code>.</p></div>';
                    wp_die();
                }

                if ($mode === 'clean_stale') {
                    $state_removed = self::clean_stale_worktrees();
                    echo '<div class="notice notice-success"><p>Cleaned ' . intval($state_removed) . ' stale entries from state.</p></div>';
                    wp_die();
                }

                if ($mode === 'reset_all_sites') {
                    $count = self::reset_all_sites_to_main();
                    echo '<div class="notice notice-success"><p>Reset ' . intval($count) . ' sites back to <code>main</code>. Worktrees preserved on disk.</p></div>';
                    wp_die();
                }

                if ($mode === 'check_ports') {
                    $usage = self::get_ports_usage();
                    echo json_encode($usage);
                    wp_die();
                }

                if ($mode === 'build_vue') {
                    $branch = self::posted_branch();
                    $msg = self::trigger_vue_build($branch);
                    echo '<div class="notice notice-info"><p>' . esc_html($msg) . '</p></div>';
                    wp_die();
                }

                wp_die('Unknown mode', 400);
            } catch (\Throwable $e) {
                self::dbg('AJAX error: ' . $e->getMessage());
                echo '<div class="notice notice-error"><p><strong>Error:</strong> ' . esc_html($e->getMessage()) . '</p></div>';
                wp_die();
            }
        }

        public static function filter_active_plugins_for_blog(mixed $plugins): array {
            $worktree_key = self::get_active_worktree_key_for_blog();
            if ($worktree_key === '') {
                return is_array($plugins) ? $plugins : [];
            }

            if (!is_array($plugins)) {
                $plugins = [];
            }

            $worktree_file = WP_CONTENT_DIR . '/plugins/' . $worktree_key;
            if (!file_exists($worktree_file)) {
                delete_option(self::OPTION_ACTIVE_WORKTREE_KEY);
                update_option(self::OPTION_BRANCH, 'main');
                update_option(self::OPTION_WORKTREE_KEY, '');
                self::dbg('Cleared missing active worktree for blog ' . self::resolve_blog_id() . ': ' . $worktree_key);
                return $plugins;
            }

            if (!in_array($worktree_key, $plugins, true)) {
                $plugins[] = $worktree_key;
            }

            return $plugins;
        }

        public static function modify_sitewide_plugins(array $value, string $option, int $network_id): array {
            $blog_id = self::resolve_blog_id();
            if ($blog_id <= 0) {
                return $value;
            }

            $active_worktree_key = get_blog_option($blog_id, self::OPTION_ACTIVE_WORKTREE_KEY, '');
            if (!is_string($active_worktree_key) || $active_worktree_key === '') {
                return $value;
            }

            $worktree_file = WP_CONTENT_DIR . '/plugins/' . $active_worktree_key;
            if (!file_exists($worktree_file)) {
                delete_blog_option($blog_id, self::OPTION_ACTIVE_WORKTREE_KEY);
                update_blog_option($blog_id, self::OPTION_BRANCH, 'main');
                update_blog_option($blog_id, self::OPTION_WORKTREE_KEY, '');
                self::dbg('Cleared missing site worktree for blog ' . $blog_id . ': ' . $active_worktree_key);
                return $value;
            }

            unset($value[self::ms_main_plugin_key()]);
            return $value;
        }

        private static function posted_branch(): string {
            $branch = isset($_POST['membersplash_branch']) ? sanitize_text_field((string) $_POST['membersplash_branch']) : 'main';
            return self::validate_branch_or_default($branch);
        }

        private static function get_selected_branch_for_blog(): string {
            $branch = get_option(self::OPTION_BRANCH, 'main');
            return is_string($branch) && $branch !== '' ? $branch : 'main';
        }

        private static function get_active_worktree_key_for_blog(): string {
            $key = get_option(self::OPTION_ACTIVE_WORKTREE_KEY, '');
            return is_string($key) ? $key : '';
        }

        private static function current_site_label(): string {
            $site = get_site(get_current_blog_id());
            if (!$site) {
                return 'unknown';
            }

            return untrailingslashit($site->domain . $site->path);
        }

        private static function activate_worktree_for_current_blog(string $branch): void {
            $worktree_key = self::ms_worktree_plugin_key($branch);
            update_option(self::OPTION_BRANCH, $branch);
            update_option(self::OPTION_WORKTREE_KEY, $worktree_key);
            update_option(self::OPTION_ACTIVE_WORKTREE_KEY, $worktree_key);
            self::flush_cache();
        }

        private static function switch_blog_to_main(): void {
            delete_option(self::OPTION_ACTIVE_WORKTREE_KEY);
            update_option(self::OPTION_BRANCH, 'main');
            update_option(self::OPTION_WORKTREE_KEY, '');
            update_option(self::OPTION_VUE_DEV_HOST, 'https://vue-dev.msdev.com/');
            self::flush_cache();
        }

        private static function flush_cache(): void {
            if (function_exists('wp_cache_flush')) {
                wp_cache_flush();
            }
        }

        private static function get_existing_worktrees(): array {
            $worktrees = [];
            foreach (glob(WP_CONTENT_DIR . '/plugins/membersplash-wt-*', GLOB_ONLYDIR) ?: [] as $dir) {
                if (!file_exists($dir . '/membersplash.php')) {
                    continue;
                }
                $folder = basename($dir);
                $branch = self::get_worktree_branch_name($dir);
                if ($branch === '') {
                    $branch = (string) preg_replace('~^membersplash-wt-~', '', $folder);
                }
                $worktrees[$branch] = $dir;
            }

            ksort($worktrees);
            return $worktrees;
        }

        private static function get_worktree_branch_name(string $worktree_dir): string {
            if (!is_dir($worktree_dir)) {
                return '';
            }

            $headRef = self::get_head_ref_name($worktree_dir);
            if ($headRef !== '' && str_starts_with($headRef, 'refs/heads/')) {
                return substr($headRef, strlen('refs/heads/'));
            }

            $code = 0;
            $branch = self::run_cmd_status('git -C ' . escapeshellarg($worktree_dir) . ' branch --show-current', $code);
            return $code === 0 ? trim((string) $branch) : '';
        }

        private static function get_site_assignments(): array {
            if (!function_exists('get_sites')) {
                return [];
            }

            $rows = [];
            foreach (get_sites(['number' => 0]) as $site) {
                $blog_id = (int) $site->blog_id;
                $rows[] = [
                    'blog_id' => $blog_id,
                    'site' => untrailingslashit($site->domain . $site->path),
                    'branch' => (string) get_blog_option($blog_id, self::OPTION_BRANCH, 'main'),
                    'active_key' => (string) get_blog_option($blog_id, self::OPTION_ACTIVE_WORKTREE_KEY, ''),
                ];
            }

            return $rows;
        }

        private static function ms_main_plugin_key(): string {
            return 'membersplash/membersplash.php';
        }

        private static function ms_repo_dir(): string {
            return WP_CONTENT_DIR . '/plugins/membersplash';
        }

        private static function ms_worktree_dir_for_branch(string $branch): string {
            return WP_CONTENT_DIR . '/plugins/membersplash-wt-' . self::branch_to_slug($branch);
        }

        private static function ms_worktree_plugin_key(string $branch): string {
            return 'membersplash-wt-' . self::branch_to_slug($branch) . '/membersplash.php';
        }

        private static function branch_to_slug(string $branch): string {
            $slug = preg_replace('~[^a-zA-Z0-9._/-]+~', '-', $branch);
            $slug = str_replace('/', '-', (string) $slug);
            $slug = trim((string) $slug, '-');
            return $slug !== '' ? $slug : 'unknown';
        }

        private static function validate_branch_or_default(string $branch): string {
            if ($branch === 'main') {
                return 'main';
            }

            $branches = self::get_membersplash_branches_safe();
            return in_array($branch, $branches, true) ? $branch : 'main';
        }

        private static function get_membersplash_branches_safe(): array {
            $branches = ['main'];

            $repo = self::ms_repo_dir();
            if (!is_dir($repo)) {
                return $branches;
            }

            foreach (self::get_git_refs_from_filesystem($repo) as $branch) {
                if ($branch === '' || $branch === 'main' || str_starts_with($branch, 'built/')) {
                    continue;
                }

                $branches[] = $branch;
            }

            $branches = array_values(array_unique($branches));
            usort($branches, static function (string $a, string $b): int {
                if ($a === 'main') {
                    return -1;
                }
                if ($b === 'main') {
                    return 1;
                }
                return strcmp($a, $b);
            });

            return $branches;
        }

        private static function get_git_refs_from_filesystem(string $repo): array {
            $gitDir = self::resolve_git_dir($repo);
            if ($gitDir === '' || !is_dir($gitDir)) {
                return [];
            }

            $refs = [];

            $headsDir = $gitDir . '/refs/heads';
            if (is_dir($headsDir)) {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($headsDir, \FilesystemIterator::SKIP_DOTS)
                );

                foreach ($iterator as $fileInfo) {
                    if (!$fileInfo->isFile()) {
                        continue;
                    }

                    $ref = ltrim(str_replace($headsDir, '', $fileInfo->getPathname()), '/');
                    if ($ref === '' || $ref === 'HEAD') {
                        continue;
                    }

                    $refs[] = $ref;
                }
            }

            $packedRefs = $gitDir . '/packed-refs';
            if (is_file($packedRefs)) {
                $contents = @file($packedRefs, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                if (is_array($contents)) {
                    foreach ($contents as $line) {
                        if ($line === '' || $line[0] === '#' || $line[0] === '^') {
                            continue;
                        }

                        $parts = preg_split('/\s+/', trim($line), 2);
                        if (!is_array($parts) || count($parts) !== 2) {
                            continue;
                        }

                        $ref = $parts[1];
                        if (str_starts_with($ref, 'refs/heads/')) {
                            $refs[] = substr($ref, strlen('refs/heads/'));
                        }
                    }
                }
            }

            return array_values(array_unique($refs));
        }

        private static function resolve_git_dir(string $repo): string {
            $dotGit = $repo . '/.git';
            if (is_dir($dotGit)) {
                return $dotGit;
            }

            if (!is_file($dotGit)) {
                return '';
            }

            $contents = @file_get_contents($dotGit);
            if (!is_string($contents) || !preg_match('/gitdir:\s*(.+)/i', $contents, $matches)) {
                return '';
            }

            $gitDir = trim((string) $matches[1]);
            if ($gitDir === '') {
                return '';
            }

            if ($gitDir[0] === '/') {
                return $gitDir;
            }

            return dirname($dotGit) . '/' . $gitDir;
        }

        private static function local_ref_exists(string $branch): bool {
            $repo = self::ms_repo_dir();
            if (!is_dir($repo)) {
                return false;
            }

            $code = 0;
            self::run_cmd_status('git -C ' . escapeshellarg($repo) . ' show-ref --verify --quiet ' . escapeshellarg('refs/heads/' . $branch), $code);
            return $code === 0;
        }

        private static function create_branch_from_main(string $branch): void {
            $repo = self::ms_repo_dir();
            if (!is_dir($repo)) {
                throw new \Exception('Repo not found: ' . $repo);
            }

            self::run_cmd('git -C ' . escapeshellarg($repo) . ' fetch origin main');
            self::run_cmd('git -C ' . escapeshellarg($repo) . ' branch ' . escapeshellarg($branch) . ' origin/main');
        }

        private static function ensure_membersplash_worktree(string $branch): string {
            if ($branch === 'main') {
                throw new \Exception('No worktree needed for main.');
            }

            $repo = self::ms_repo_dir();
            $target = self::ms_worktree_dir_for_branch($branch);

            if (!is_dir($repo)) {
                throw new \Exception('Membersplash repo not found at: ' . $repo);
            }

            if (is_dir($target) && file_exists($target . '/membersplash.php')) {
                return $target;
            }

            if (file_exists($target) && !is_dir($target)) {
                throw new \Exception('Worktree path exists but is not a directory: ' . $target);
            }

            $mainHead = self::get_head_ref_name($repo);
            if ($mainHead === 'refs/heads/' . $branch) {
                throw new \Exception(
                    'Branch "' . $branch . '" is already checked out in the main repo. '
                    . 'Switch the main repo to a different branch first, then try again.'
                );
            }

            if (self::local_ref_exists($branch)) {
                self::run_cmd('git -C ' . escapeshellarg($repo) . ' worktree add ' . escapeshellarg($target) . ' ' . escapeshellarg($branch));
            } else {
                throw new \Exception('Branch not found locally: ' . $branch);
            }

            self::copy_gitignored_env_files($repo, $target);
            self::relativize_worktree_paths($repo, $target);

            return $target;
        }

        private static function refresh_membersplash_worktree(string $branch): void {
            $repo = self::ms_repo_dir();
            $target = self::ms_worktree_dir_for_branch($branch);

            if (!is_dir($repo)) {
                throw new \Exception('Repo missing: ' . $repo);
            }
            if (!is_dir($target)) {
                throw new \Exception('Worktree missing: ' . $target);
            }

            if (!self::local_ref_exists($branch)) {
                throw new \Exception('Branch not found locally: ' . $branch);
            }

            self::run_cmd('git -C ' . escapeshellarg($target) . ' reset --hard ' . escapeshellarg($branch));
            self::run_cmd('git -C ' . escapeshellarg($target) . ' clean -fd');
            self::copy_gitignored_env_files($repo, $target);
        }

        private static function copy_gitignored_env_files(string $repo, string $target): void {
            foreach (['vue/.env.development'] as $rel) {
                $src = $repo . '/' . $rel;
                $dst = $target . '/' . $rel;
                if (!file_exists($src)) {
                    continue;
                }

                $dst_dir = dirname($dst);
                if (!is_dir($dst_dir)) {
                    continue;
                }

                @copy($src, $dst);
            }
        }

        private static function relativize_worktree_paths(string $repo, string $target): void {
            $worktree_name = basename($target);
            $repo_name = basename($repo);

            $dot_git = $target . '/.git';
            if (file_exists($dot_git) && !is_dir($dot_git)) {
                @file_put_contents($dot_git, 'gitdir: ../' . $repo_name . '/.git/worktrees/' . $worktree_name . "\n");
            }

            $gitdir_file = $repo . '/.git/worktrees/' . $worktree_name . '/gitdir';
            if (file_exists($gitdir_file)) {
                @file_put_contents($gitdir_file, '../../../../' . $worktree_name . '/.git' . "\n");
            }
        }

        private static function remove_membersplash_worktree(string $branch): void {
            $repo = self::ms_repo_dir();
            $target = self::ms_worktree_dir_for_branch($branch);

            if (!is_dir($repo)) {
                return;
            }
            if (!is_dir($target)) {
                try {
                    self::run_cmd('git -C ' . escapeshellarg($repo) . ' worktree prune');
                } catch (\Throwable $e) {
                }
                return;
            }

            try {
                self::run_cmd('git -C ' . escapeshellarg($repo) . ' worktree remove --force ' . escapeshellarg($target));
            } catch (\Throwable $e) {
                self::run_cmd('rm -rf ' . escapeshellarg($target));
            }

            try {
                self::run_cmd('git -C ' . escapeshellarg($repo) . ' worktree prune');
            } catch (\Throwable $e) {
            }

        }

        private static function get_worktree_commit_hash(string $worktree_dir): string {
            if (!is_dir($worktree_dir)) {
                return '';
            }

            $headHash = self::get_head_commit_hash($worktree_dir);
            if ($headHash !== '') {
                return substr($headHash, 0, 9);
            }

            $code = 0;
            $hash = self::run_cmd_status('git -C ' . escapeshellarg($worktree_dir) . ' rev-parse --short HEAD', $code);
            return $code === 0 ? trim((string) $hash) : '';
        }

        private static function get_head_ref_name(string $repo): string {
            $gitDir = self::resolve_git_dir($repo);
            if ($gitDir === '' || !is_dir($gitDir)) {
                return '';
            }

            $headFile = $gitDir . '/HEAD';
            if (!is_file($headFile)) {
                return '';
            }

            $head = trim((string) @file_get_contents($headFile));
            if ($head === '' || !str_starts_with($head, 'ref: ')) {
                return '';
            }

            return trim(substr($head, 5));
        }

        private static function get_head_commit_hash(string $repo): string {
            $gitDir = self::resolve_git_dir($repo);
            if ($gitDir === '' || !is_dir($gitDir)) {
                return '';
            }

            $headFile = $gitDir . '/HEAD';
            if (!is_file($headFile)) {
                return '';
            }

            $head = trim((string) @file_get_contents($headFile));
            if ($head === '') {
                return '';
            }

            if (!str_starts_with($head, 'ref: ')) {
                return preg_match('/^[a-f0-9]{40}$/i', $head) === 1 ? $head : '';
            }

            $ref = trim(substr($head, 5));
            if ($ref === '') {
                return '';
            }

            $refPath = $gitDir . '/' . $ref;
            if (is_file($refPath)) {
                $hash = trim((string) @file_get_contents($refPath));
                if (preg_match('/^[a-f0-9]{40}$/i', $hash) === 1) {
                    return $hash;
                }
            }

            $packedRefs = $gitDir . '/packed-refs';
            if (!is_file($packedRefs)) {
                return '';
            }

            $lines = @file($packedRefs, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (!is_array($lines)) {
                return '';
            }

            foreach ($lines as $line) {
                if ($line === '' || $line[0] === '#' || $line[0] === '^') {
                    continue;
                }

                $parts = preg_split('/\s+/', trim($line), 2);
                if (!is_array($parts) || count($parts) !== 2) {
                    continue;
                }

                if ($parts[1] === $ref && preg_match('/^[a-f0-9]{40}$/i', $parts[0]) === 1) {
                    return $parts[0];
                }
            }

            return '';
        }

        private static function local_build_notice(): string {
            return '<div class="notice notice-info"><p><strong>Vue note:</strong> each active worktree gets its own dev server (ports 8080–8084). Up to 5 can run simultaneously.</p></div>';
        }

        private static function sync_vue_dev_target(string $branch): void {
            $pluginDir = $branch === 'main' ? self::ms_repo_dir() : self::ms_worktree_dir_for_branch($branch);
            $vueDir    = $pluginDir . '/vue';

            if (!is_dir($pluginDir) || !is_dir($vueDir)) {
                return;
            }

            $wpContent    = rtrim(WP_CONTENT_DIR, '/') . '/';
            $relPluginDir = ltrim(str_replace($wpContent, '', $pluginDir), '/');
            $relVueDir    = ltrim(str_replace($wpContent, '', $vueDir), '/');
            $worktreeKey  = basename($pluginDir);

            $stateFile = WP_CONTENT_DIR . '/.mslwr-vue-state.json';
            $state     = ['worktrees' => [], 'timestamp' => time()];

            if (file_exists($stateFile)) {
                $decoded = json_decode((string) file_get_contents($stateFile), true);
                if (is_array($decoded) && isset($decoded['worktrees']) && is_array($decoded['worktrees'])) {
                    $state = $decoded;
                }
            }

            // Assign port: main always gets 8080, worktrees get next free slot in 8081–8084.
            if (isset($state['worktrees'][$worktreeKey]['port'])) {
                $port = (int) $state['worktrees'][$worktreeKey]['port'];
            } elseif ($worktreeKey === 'membersplash') {
                $port = 8080;
            } else {
                $usedPorts = array_column(array_values($state['worktrees']), 'port');
                $port      = null;
                foreach (self::VUE_DEV_PORTS as $candidate) {
                    if ($candidate !== 8080 && !in_array($candidate, $usedPorts, true)) {
                        $port = $candidate;
                        break;
                    }
                }
                if ($port === null) {
                    return; // all slots exhausted — no free port available
                }
            }

            $devHost = self::VUE_DEV_HOSTS[$port] ?? 'https://vue-dev.msdev.com/';

            $state['worktrees'][$worktreeKey] = [
                'plugin_dir' => $relPluginDir,
                'vue_dir'    => $relVueDir,
                'port'       => $port,
                'dev_host'   => $devHost,
            ];
            $state['timestamp'] = time();

            @file_put_contents($stateFile, wp_json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            update_option(self::OPTION_VUE_DEV_HOST, $devHost);
        }

        /**
         * Remove stale worktrees from state file — entries whose plugin dir
         * no longer exists on disk. Also prunes orphaned git worktree metadata.
         *
         * @return int Number of stale entries removed.
         */
        private static function clean_stale_worktrees(): int {
            $stateFile = WP_CONTENT_DIR . '/.mslwr-vue-state.json';
            if (!file_exists($stateFile)) {
                return 0;
            }

            $decoded = json_decode((string) file_get_contents($stateFile), true);
            if (!is_array($decoded) || empty($decoded['worktrees'])) {
                return 0;
            }

            $removed = 0;
            foreach ($decoded['worktrees'] as $slug => $w) {
                $pluginDir = WP_CONTENT_DIR . '/' . ltrim($w['plugin_dir'] ?? '', '/');
                if (!is_dir($pluginDir) || !file_exists($pluginDir . '/membersplash.php')) {
                    unset($decoded['worktrees'][$slug]);
                    $removed++;
                    self::dbg('Cleaned stale worktree from state: ' . $slug);
                }
            }

            if ($removed > 0) {
                $decoded['timestamp'] = time();
                @file_put_contents($stateFile, wp_json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                // Prune orphaned git worktree metadata
                $repo = self::ms_repo_dir();
                if (is_dir($repo)) {
                    $code = 0;
                    self::run_cmd_status('git -C ' . escapeshellarg($repo) . ' worktree prune', $code);
                }
            }

            return $removed;
        }


        /**
         * Reset all subsites back to the main plugin, preserving worktree dirs on disk.
         *
         * @return int Number of sites reset.
         */
        private static function reset_all_sites_to_main(): int {
            if (!function_exists('get_sites')) {
                return 0;
            }

            $count = 0;
            foreach (get_sites(['number' => 0]) as $site) {
                $blog_id = (int) $site->blog_id;
                $branch  = (string) get_blog_option($blog_id, self::OPTION_BRANCH, 'main');

                if ($branch !== 'main') {
                    switch_to_blog($blog_id);
                    delete_option(self::OPTION_ACTIVE_WORKTREE_KEY);
                    update_option(self::OPTION_BRANCH, 'main');
                    update_option(self::OPTION_WORKTREE_KEY, '');
                    update_option(self::OPTION_VUE_DEV_HOST, 'https://vue-dev.msdev.com/');
                    restore_current_blog();
                    $count++;
                }
            }

            if (function_exists('wp_cache_flush')) {
                wp_cache_flush();
            }

            return $count;
        }


        /**
         * Check if a Vue dev server is running on the given port.
         * Uses a lightweight fsockopen with short timeout.
         *
         * @return bool True if server responds.
         */
        private static function check_dev_server_port(int $port): bool {
            $conn = @fsockopen('localhost', $port, $errno, $errstr, 0.3);
            if (is_resource($conn)) {
                fclose($conn);
                return true;
            }
            return false;
        }


        /**
         * Get port usage summary from the Vue state file.
         *
         * @return array{total:int,used:int,ports:array}
         */
        private static function get_ports_usage(): array {
            $all_ports   = [8080, 8091, 8092, 8093, 8094, 8095, 8096, 8097];
            $stateFile   = WP_CONTENT_DIR . '/.mslwr-vue-state.json';
            $used_ports  = [];
            $worktrees   = [];

            if (file_exists($stateFile)) {
                $decoded = json_decode((string) file_get_contents($stateFile), true);
                if (is_array($decoded) && !empty($decoded['worktrees'])) {
                    foreach ($decoded['worktrees'] as $slug => $w) {
                        $port = (int) ($w['port'] ?? 0);
                        if ($port > 0) {
                            $used_ports[] = $port;
                            $worktrees[$slug] = [
                                'port'    => $port,
                                'alive'   => self::check_dev_server_port($port),
                                'dir_ok'  => is_dir(WP_CONTENT_DIR . '/' . ltrim($w['plugin_dir'] ?? '', '/')),
                            ];
                        }
                    }
                }
            }

            $free = array_values(array_diff($all_ports, $used_ports));

            return [
                'total'     => count($all_ports),
                'used'      => count($used_ports),
                'free'      => count($free),
                'free_list' => $free,
                'ports'     => $worktrees,
            ];
        }


        /**
         * Trigger a production Vue build for a worktree.
         * Writes a build trigger file that the node script picks up.
         *
         * @return string Status message.
         */
        private static function trigger_vue_build(string $branch): string {
            if ($branch === 'main') {
                $target = self::ms_repo_dir();
            } else {
                $target = self::ms_worktree_dir_for_branch($branch);
            }

            $vueDir = $target . '/vue';
            if (!is_dir($vueDir)) {
                return 'Vue directory not found: ' . $vueDir;
            }

            $triggerFile = WP_CONTENT_DIR . '/.mslwr-build-trigger.json';
            $trigger = [
                'branch'    => $branch,
                'vue_dir'   => $vueDir,
                'requested' => time(),
                'nonce'     => wp_hash('lwt-build-' . $branch . time()),
            ];

            @file_put_contents($triggerFile, wp_json_encode($trigger, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return 'Build triggered for ' . $branch . '. Run `docker compose logs node` to watch progress.';
        }


        private static function remove_from_vue_registry(string $branch): void {
            if ($branch === 'main') {
                return;
            }

            $pluginDir   = self::ms_worktree_dir_for_branch($branch);
            $worktreeKey = basename($pluginDir);
            $stateFile   = WP_CONTENT_DIR . '/.mslwr-vue-state.json';

            if (!file_exists($stateFile)) {
                return;
            }

            $decoded = json_decode((string) file_get_contents($stateFile), true);
            if (!is_array($decoded) || !isset($decoded['worktrees'][$worktreeKey])) {
                return;
            }

            unset($decoded['worktrees'][$worktreeKey]);
            $decoded['timestamp'] = time();

            @file_put_contents($stateFile, wp_json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        private static function run_cmd_status(string $cmd, int &$codeOut, array $env = []): string {
            $output = [];
            $code = 0;

            $homeDir = WP_CONTENT_DIR . '/.mslwr-home';
            if (!is_dir($homeDir)) {
                @mkdir($homeDir, 0755, true);
            }

            $gitConfig = $homeDir . '/.gitconfig';
            if (!file_exists($gitConfig)) {
                @file_put_contents($gitConfig, "[safe]\n\tdirectory = *\n");
            } else {
                $existing = @file_get_contents($gitConfig);
                if (is_string($existing) && strpos($existing, 'directory = *') === false) {
                    @file_put_contents($gitConfig, "\n[safe]\n\tdirectory = *\n", FILE_APPEND);
                }
            }

            $env['HOME'] = $homeDir;
            $env['GIT_CONFIG_GLOBAL'] = $gitConfig;

            if (preg_match('/^\s*git\s+/i', $cmd) === 1) {
                $cmd = preg_replace('/^\s*git\s+/i', "git -c safe.directory='*' ", $cmd, 1);
            }

            $envPrefix = '';
            foreach ($env as $key => $value) {
                $envPrefix .= $key . '=' . escapeshellarg((string) $value) . ' ';
            }

            exec($envPrefix . $cmd . ' 2>&1', $output, $code);
            $codeOut = $code;

            return implode("\n", $output);
        }

        private static function run_cmd(string $cmd, array $env = []): string {
            $code = 0;
            $out = self::run_cmd_status($cmd, $code, $env);
            if ($code !== 0) {
                throw new \Exception('Command failed (' . $code . '): ' . $cmd . "\n" . $out);
            }
            return $out;
        }

        public static function format_inline_javascript(string $script, bool $withTag = true, bool $withReady = true): string {
            $output = $withReady ? "jQuery(document).ready(function($){'use strict'; {$script} });" : $script;
            $output = "//<![CDATA[\n{$output}\n//]]>\n";
            return $withTag ? "<script type='text/javascript'>\n{$output}\n</script>" : $output;
        }

        private static function resolve_blog_id(): int {
            if (function_exists('get_current_blog_id')) {
                $id = (int) get_current_blog_id();
                if ($id > 0) {
                    return $id;
                }
            }

            if (isset($GLOBALS['blog_id'])) {
                $id = (int) $GLOBALS['blog_id'];
                if ($id > 0) {
                    return $id;
                }
            }

            if (isset($GLOBALS['current_blog']) && is_object($GLOBALS['current_blog']) && isset($GLOBALS['current_blog']->blog_id)) {
                $id = (int) $GLOBALS['current_blog']->blog_id;
                if ($id > 0) {
                    return $id;
                }
            }

            if (function_exists('get_blog_id_from_url')) {
                $host = isset($_SERVER['HTTP_HOST']) ? preg_replace('~:\\d+$~', '', (string) $_SERVER['HTTP_HOST']) : '';
                if ($host !== '') {
                    $id = (int) get_blog_id_from_url($host, '/');
                    if ($id > 0) {
                        return $id;
                    }
                }
            }

            return 0;
        }

        private static function dbg(string $message): void {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                @file_put_contents(WP_CONTENT_DIR . '/mslwr.log', date('c') . ' ' . $message . "\n", FILE_APPEND);
            }
        }

        // -------------------------------------------------------------------------
        // One-time migration from old lwr_* option keys to mslwr_*
        // -------------------------------------------------------------------------

        private static function migrate_from_mslwt(): void {
            static $done = false;
            if ($done) {
                return;
            }
            $done = true;

            if (!function_exists('get_sites')) {
                return;
            }

            $key_map = [
                'lwr_membersplash_branch'             => self::OPTION_BRANCH,
                'lwr_membersplash_worktree_key'        => self::OPTION_WORKTREE_KEY,
                'lwr_membersplash_active_worktree_key' => self::OPTION_ACTIVE_WORKTREE_KEY,
                'lwr_vue_dev_host'                     => self::OPTION_VUE_DEV_HOST,
                'lwt_membersplash_branch'              => self::OPTION_BRANCH,
                'lwt_membersplash_worktree_key'         => self::OPTION_WORKTREE_KEY,
                'lwt_membersplash_active_worktree_key'  => self::OPTION_ACTIVE_WORKTREE_KEY,
                'lwt_vue_dev_host'                      => self::OPTION_VUE_DEV_HOST,
            ];

            foreach (get_sites(['number' => 0]) as $site) {
                $blog_id = (int) $site->blog_id;
                foreach ($key_map as $old => $new) {
                    $old_val = get_blog_option($blog_id, $old, null);
                    if ($old_val === null) {
                        continue;
                    }
                    $new_val = get_blog_option($blog_id, $new, null);
                    if ($new_val === null || $new_val === '') {
                        update_blog_option($blog_id, $new, $old_val);
                    }
                    delete_blog_option($blog_id, $old);
                }
            }

            $old_state = WP_CONTENT_DIR . '/.lwr-vue-state.json';
            $int_state = WP_CONTENT_DIR . '/.lwt-vue-state.json';
            $new_state  = WP_CONTENT_DIR . '/.mslwr-vue-state.json';
            if (file_exists($old_state) && !file_exists($new_state)) {
                @rename($old_state, $new_state);
            }
            if (file_exists($int_state) && !file_exists($new_state)) {
                @rename($int_state, $new_state);
            }

            $old_home = WP_CONTENT_DIR . '/.lwr-home';
            $int_home  = WP_CONTENT_DIR . '/.lwt-home';
            $new_home  = WP_CONTENT_DIR . '/.mslwr-home';
            if (is_dir($old_home) && !is_dir($new_home)) {
                @rename($old_home, $new_home);
            }
            if (is_dir($int_home) && !is_dir($new_home)) {
                @rename($int_home, $new_home);
            }
        }

        // -------------------------------------------------------------------------
        // WP-CLI bridge — public entry points called by MSLWR_CLI_Commands
        // -------------------------------------------------------------------------

        public static function register_cli_commands(): void {
            if (!defined('WP_CLI') || !WP_CLI) {
                return;
            }
            \WP_CLI::add_command('mslwr', __NAMESPACE__ . '\\MSLWR_CLI_Commands');
        }

        public static function cli_get_sites(): array {
            return self::get_site_assignments();
        }

        public static function cli_get_worktrees(): array {
            return self::get_existing_worktrees();
        }

        public static function cli_action_create_branch(string $branch): void {
            if ($branch === '' || $branch === 'main' || !preg_match('~^[a-zA-Z0-9/_.-]+$~', $branch)) {
                throw new \InvalidArgumentException('Invalid branch name.');
            }
            if (self::local_ref_exists($branch)) {
                throw new \Exception("Branch '{$branch}' already exists locally. Use 'switch' instead.");
            }
            self::create_branch_from_main($branch);
            self::ensure_membersplash_worktree($branch);
            self::activate_worktree_for_current_blog($branch);
            self::sync_vue_dev_target($branch);
        }

        public static function cli_action_switch(string $branch): void {
            if ($branch === 'main') {
                self::switch_blog_to_main();
                self::sync_vue_dev_target('main');
                return;
            }
            if (!preg_match('~^[a-zA-Z0-9/_.-]+$~', $branch)) {
                throw new \InvalidArgumentException('Invalid branch name.');
            }
            self::ensure_membersplash_worktree($branch);
            self::activate_worktree_for_current_blog($branch);
            self::sync_vue_dev_target($branch);
        }

        public static function cli_action_activate(string $branch): void {
            if ($branch === '' || $branch === 'main') {
                throw new \InvalidArgumentException("Use 'wp lwt main' to route to main.");
            }
            if (!preg_match('~^[a-zA-Z0-9/_.-]+$~', $branch)) {
                throw new \InvalidArgumentException('Invalid branch name.');
            }
            $target = self::ms_worktree_dir_for_branch($branch);
            if (!is_dir($target) || !file_exists($target . '/membersplash.php')) {
                throw new \Exception("No existing worktree found for '{$branch}'.");
            }
            self::activate_worktree_for_current_blog($branch);
            self::sync_vue_dev_target($branch);
        }

        public static function cli_action_refresh(string $branch): void {
            if ($branch === '' || $branch === 'main') {
                throw new \InvalidArgumentException('Cannot refresh main.');
            }
            if (!preg_match('~^[a-zA-Z0-9/_.-]+$~', $branch)) {
                throw new \InvalidArgumentException('Invalid branch name.');
            }
            self::refresh_membersplash_worktree($branch);
            update_option(self::OPTION_BRANCH, $branch);
            update_option(self::OPTION_WORKTREE_KEY, self::ms_worktree_plugin_key($branch));
            self::flush_cache();
            self::sync_vue_dev_target($branch);
        }

        public static function cli_action_switch_main(): void {
            self::switch_blog_to_main();
            self::sync_vue_dev_target('main');
        }

        public static function cli_action_clean(string $branch): void {
            if (!preg_match('~^[a-zA-Z0-9/_.-]+$~', $branch)) {
                throw new \InvalidArgumentException('Invalid branch name.');
            }
            if ($branch !== 'main') {
                self::remove_from_vue_registry($branch);
                self::remove_membersplash_worktree($branch);
            }
            self::switch_blog_to_main();
            self::sync_vue_dev_target('main');
        }
    }
}

if (!class_exists(__NAMESPACE__ . '\\MSLWR_CLI_Commands')) {
    /**
     * Manage MemberSplash Local Worktree Router from the command line.
     *
     * ## EXAMPLES
     *
     *   # Show all site assignments
     *   wp lwt status
     *
     *   # Switch deepdive to a branch (creates worktree if needed)
     *   wp lwt switch feature/my-branch --url=deepdive.msdev.com
     *
     *   # Route deepdive back to main
     *   wp lwt main --url=deepdive.msdev.com
     */
    class MSLWR_CLI_Commands {

        /**
         * Show all network site → worktree assignments.
         *
         * ## EXAMPLES
         *
         *   wp lwt status
         *
         * @when after_wp_load
         */
        public function status( array $args, array $assoc_args ): void {
            $rows = LocalSiteWorktreeRouter::cli_get_sites();
            if ( empty( $rows ) ) {
                \WP_CLI::line( 'No sites found.' );
                return;
            }
            $items = array_map( static fn( $r ) => [
                'blog_id' => $r['blog_id'],
                'site'    => $r['site'],
                'branch'  => $r['branch'],
            ], $rows );
            \WP_CLI\Utils\format_items( 'table', $items, [ 'blog_id', 'site', 'branch' ] );
        }

        /**
         * List worktrees that exist on disk.
         *
         * ## EXAMPLES
         *
         *   wp lwt list
         *
         * @subcommand list
         * @when after_wp_load
         */
        public function list_worktrees( array $args, array $assoc_args ): void {
            $worktrees = LocalSiteWorktreeRouter::cli_get_worktrees();
            if ( empty( $worktrees ) ) {
                \WP_CLI::line( 'No worktrees found.' );
                return;
            }
            $items = [];
            foreach ( $worktrees as $branch => $dir ) {
                $items[] = [
                    'branch' => $branch,
                    'folder' => basename( $dir ),
                ];
            }
            \WP_CLI\Utils\format_items( 'table', $items, [ 'branch', 'folder' ] );
        }

        /**
         * Create a new branch from main, add a worktree, and activate it for the current site.
         *
         * ## OPTIONS
         *
         * <branch>
         * : New branch name (e.g. feature/my-thing).
         *
         * ## EXAMPLES
         *
         *   wp lwt create feature/my-thing --url=deepdive.msdev.com
         *
         * @when after_wp_load
         */
        public function create( array $args, array $assoc_args ): void {
            $branch = $args[0] ?? '';
            if ( $branch === '' ) {
                \WP_CLI::error( 'Branch name required.' );
            }
            try {
                LocalSiteWorktreeRouter::cli_action_create_branch( $branch );
                \WP_CLI::success( "Created branch and worktree for '{$branch}' and activated for this site." );
            } catch ( \Throwable $e ) {
                \WP_CLI::error( $e->getMessage() );
            }
        }

        /**
         * Create a worktree for an existing branch (if needed) and activate it for the current site.
         *
         * Use --url= to target a specific subsite. Pass 'main' to route the site back to main.
         *
         * ## OPTIONS
         *
         * <branch>
         * : Branch to switch to, or 'main'.
         *
         * ## EXAMPLES
         *
         *   wp lwt switch feature/my-branch --url=deepdive.msdev.com
         *   wp lwt switch main --url=deepdive.msdev.com
         *
         * @subcommand switch
         * @when after_wp_load
         */
        public function switch_worktree( array $args, array $assoc_args ): void {
            $branch = $args[0] ?? '';
            if ( $branch === '' ) {
                \WP_CLI::error( 'Branch name required.' );
            }
            try {
                LocalSiteWorktreeRouter::cli_action_switch( $branch );
                $msg = $branch === 'main' ? 'Switched this site to main.' : "Activated worktree '{$branch}' for this site.";
                \WP_CLI::success( $msg );
            } catch ( \Throwable $e ) {
                \WP_CLI::error( $e->getMessage() );
            }
        }

        /**
         * Activate an already-existing worktree for the current site (no git operations).
         *
         * ## OPTIONS
         *
         * <branch>
         * : Branch whose worktree to activate.
         *
         * ## EXAMPLES
         *
         *   wp lwt activate feature/my-branch --url=deepdive.msdev.com
         *
         * @when after_wp_load
         */
        public function activate( array $args, array $assoc_args ): void {
            $branch = $args[0] ?? '';
            if ( $branch === '' ) {
                \WP_CLI::error( 'Branch name required.' );
            }
            try {
                LocalSiteWorktreeRouter::cli_action_activate( $branch );
                \WP_CLI::success( "Activated existing worktree '{$branch}' for this site." );
            } catch ( \Throwable $e ) {
                \WP_CLI::error( $e->getMessage() );
            }
        }

        /**
         * Fetch latest refs and hard-reset a worktree to its branch tip.
         *
         * ## OPTIONS
         *
         * <branch>
         * : Branch whose worktree to refresh.
         *
         * ## EXAMPLES
         *
         *   wp lwt refresh feature/my-branch
         *
         * @when after_wp_load
         */
        public function refresh( array $args, array $assoc_args ): void {
            $branch = $args[0] ?? '';
            if ( $branch === '' ) {
                \WP_CLI::error( 'Branch name required.' );
            }
            try {
                LocalSiteWorktreeRouter::cli_action_refresh( $branch );
                \WP_CLI::success( "Refreshed worktree for '{$branch}'." );
            } catch ( \Throwable $e ) {
                \WP_CLI::error( $e->getMessage() );
            }
        }

        /**
         * Route the current site back to the main plugin (worktree stays on disk).
         *
         * ## EXAMPLES
         *
         *   wp lwt main --url=deepdive.msdev.com
         *
         * @when after_wp_load
         */
        public function main( array $args, array $assoc_args ): void {
            try {
                LocalSiteWorktreeRouter::cli_action_switch_main();
                \WP_CLI::success( 'Switched this site to main.' );
            } catch ( \Throwable $e ) {
                \WP_CLI::error( $e->getMessage() );
            }
        }

        /**
         * Delete a worktree from disk and route the current site back to main.
         *
         * ## OPTIONS
         *
         * <branch>
         * : Branch whose worktree to delete.
         *
         * [--yes]
         * : Skip the confirmation prompt.
         *
         * ## EXAMPLES
         *
         *   wp lwt delete feature/my-branch --url=deepdive.msdev.com --yes
         *
         * @when after_wp_load
         */
        public function delete( array $args, array $assoc_args ): void {
            $branch = $args[0] ?? '';
            if ( $branch === '' ) {
                \WP_CLI::error( 'Branch name required.' );
            }
            \WP_CLI::confirm( "Delete worktree for '{$branch}' and route this site to main?", $assoc_args );
            try {
                LocalSiteWorktreeRouter::cli_action_clean( $branch );
                \WP_CLI::success( "Deleted worktree for '{$branch}' and routed this site to main." );
            } catch ( \Throwable $e ) {
                \WP_CLI::error( $e->getMessage() );
            }
        }

        /**
         * Remove stale worktree entries from the Vue state file.
         * Entry is stale if its plugin directory no longer exists on disk.
         *
         * ## EXAMPLES
         *
         *   wp lwt clean-stale
         *
         * @subcommand clean-stale
         * @when after_wp_load
         */
        public function clean_stale( array $args, array $assoc_args ): void {
            $removed = LocalSiteWorktreeRouter::clean_stale_worktrees();
            if ( $removed > 0 ) {
                \WP_CLI::success( "Cleaned {$removed} stale worktree(s) from state." );
            } else {
                \WP_CLI::line( 'No stale worktrees found.' );
            }
        }

        /**
         * Reset ALL subsites back to the main plugin.
         * Worktree directories are preserved on disk.
         *
         * ## EXAMPLES
         *
         *   wp lwt reset-all
         *
         * @subcommand reset-all
         * @when after_wp_load
         */
        public function reset_all( array $args, array $assoc_args ): void {
            \WP_CLI::confirm( 'Reset ALL subsites back to main? Worktree dirs will be preserved.', $assoc_args );
            $count = LocalSiteWorktreeRouter::reset_all_sites_to_main();
            \WP_CLI::success( "Reset {$count} site(s) back to main." );
        }

        /**
         * Trigger a production Vue build for a worktree.
         * Writes a build trigger file that the node-build script picks up.
         *
         * ## OPTIONS
         *
         * <branch>
         * : Branch to build Vue for (e.g. feature/my-thing, or 'main').
         *
         * ## EXAMPLES
         *
         *   wp lwt build feature/my-thing
         *
         * @when after_wp_load
         */
        public function build( array $args, array $assoc_args ): void {
            $branch = $args[0] ?? '';
            if ( $branch === '' ) {
                \WP_CLI::error( 'Branch name required.' );
            }
            $msg = LocalSiteWorktreeRouter::trigger_vue_build( $branch );
            \WP_CLI::line( $msg );
        }
    }
}

LocalSiteWorktreeRouter::get_instance();
