<?php
/**
 * Finggu ACS Admin — v2.1.2
 * Settings: topic, provider toggle, both API keys, run now, log.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'Finggu_ACS_Admin' ) ) {
    class Finggu_ACS_Admin {

        public function __construct() {
            add_action( 'admin_menu', array( $this, 'finggu_acs_menu' ) );
            add_action( 'admin_init', array( $this, 'finggu_acs_handle_post' ) );
        }

        public function finggu_acs_menu() {
            add_menu_page( 'Auto-Content Scout', 'Content Scout', 'manage_options',
                'finggu-acs', array( $this, 'finggu_acs_page' ), 'dashicons-edit-page', 56 );
        }

        public function finggu_acs_handle_post() {
            if ( ! isset( $_POST['finggu_acs_nonce'] ) ) return;
            if ( ! current_user_can( 'manage_options' ) ) return;
            if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['finggu_acs_nonce'] ) ), 'finggu_acs_action' ) ) return;

            if ( isset( $_POST['finggu_acs_save'] ) ) {
                $existing = get_option( 'finggu_acs_options', array() );
                update_option( 'finggu_acs_options', array(
                    'topic'         => isset($_POST['topic']) ? sanitize_text_field( wp_unslash( $_POST['topic'] ) ) : '',
                    'topic_source'  => isset($_POST['topic_source']) ? sanitize_key( wp_unslash( $_POST['topic_source'] ) ) : 'manual',
                    'provider'      => isset($_POST['provider']) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : 'gemini',
                    'grok_key'    => isset($_POST['grok_key']) ? sanitize_text_field( wp_unslash( $_POST['grok_key'] ) ) : (isset($existing['grok_key']) ? $existing['grok_key'] : ''),
                    'gem_key'     => isset($_POST['gem_key']) ? sanitize_text_field( wp_unslash( $_POST['gem_key'] ) ) : (isset($existing['gem_key']) ? $existing['gem_key'] : ''),
                    'or_key'      => isset($_POST['or_key']) ? sanitize_text_field( wp_unslash( $_POST['or_key'] ) ) : (isset($existing['or_key']) ? $existing['or_key'] : ''),
                    'or_model'    => isset($_POST['or_model']) ? sanitize_text_field( wp_unslash( $_POST['or_model'] ) ) : 'google/gemma-3-27b-it:free',
                    'daily_limit' => isset($_POST['daily_limit']) ? absint( $_POST['daily_limit'] ) : 8,
                    'status'      => isset($_POST['status']) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : 'publish',
                    'author'      => isset($_POST['author']) ? absint( $_POST['author'] ) : 1,
                ) );
                if ( function_exists( 'finggu_acs_schedule_cron' ) ) {
                    finggu_acs_schedule_cron();
                }
                add_settings_error( 'finggu_acs', 'saved', '✅ Settings saved and cron scheduled.', 'updated' );
            }

            if ( isset( $_POST['finggu_acs_run'] ) ) {
                if ( function_exists( 'finggu_acs_run' ) ) {
                    finggu_acs_run();
                }
                add_settings_error( 'finggu_acs', 'run', 'Run complete — check the log below.', 'updated' );
            }

            if ( isset( $_POST['finggu_acs_clear'] ) ) {
                update_option( 'finggu_acs_log', array() );
                add_settings_error( 'finggu_acs', 'cleared', 'Log cleared.', 'updated' );
            }
        }

        public function finggu_acs_page() {
            if ( ! current_user_can( 'manage_options' ) ) return;
            $opts     = get_option( 'finggu_acs_options', array() );
            $log      = array_reverse( get_option( 'finggu_acs_log', array() ) );
            $next     = wp_next_scheduled( 'finggu_acs_cron' );
            $provider = isset($opts['provider']) ? $opts['provider'] : 'gemini';
            settings_errors( 'finggu_acs' );
            ?>
            <div class="wrap" style="max-width:800px">
                <h1 style="margin-bottom:4px">🔎 Auto-Content Scout <small style="font-size:13px;color:#888">v2.1 by Finggu</small></h1>
                <p style="color:#666;margin-top:0">AI writes blog posts → WordPress publishes automatically.</p>

                <!-- Cron status -->
                <?php if ( $next ): ?>
                <p style="background:#edfce8;border:1px solid #7dd67a;padding:8px 14px;border-radius:6px;display:inline-block;margin-bottom:16px">
                    ✅ Cron active — next auto-run: <strong><?php echo esc_html( date( 'd M Y H:i:s', $next ) ); ?></strong>
                </p>
                <?php else: ?>
                <p style="background:#fff3cd;border:1px solid #ffc107;padding:8px 14px;border-radius:6px;display:inline-block;margin-bottom:16px">
                    ⚠️ Cron not scheduled — save settings to activate.
                </p>
                <?php endif; ?>

                <form method="post">
                    <?php wp_nonce_field( 'finggu_acs_action', 'finggu_acs_nonce' ); ?>

                    <table class="form-table" style="background:#fff;border:1px solid #ddd;border-radius:8px;padding:10px">

                        <!-- Topic Mode -->
                        <tr>
                            <th style="width:160px">Topic discovery</th>
                            <td>
                                <label style="margin-right:20px;cursor:pointer">
                                    <input type="radio" name="topic_source" value="manual" <?php checked( isset($opts['topic_source']) ? $opts['topic_source'] : 'manual', 'manual' ); ?> onclick="document.getElementById('manual_topic_row').style.display='table-row'" />
                                    <strong>Manual</strong> (Use your keyword below)
                                </label>
                                <label style="cursor:pointer">
                                    <input type="radio" name="topic_source" value="auto" <?php checked( isset($opts['topic_source']) ? $opts['topic_source'] : 'manual', 'auto' ); ?> onclick="document.getElementById('manual_topic_row').style.display='none'" />
                                    <strong>Auto Scout (Trending)</strong> <span style="color:#10b981;font-weight:bold;font-size:11px">HOT — discovers trends on Reddit/GitHub</span>
                                </label>
                            </td>
                        </tr>

                        <!-- Topic -->
                        <tr id="manual_topic_row" style="<?php echo (isset($opts['topic_source']) && $opts['topic_source'] === 'auto') ? 'display:none' : ''; ?>">
                            <th><label for="topic">Manual Topic / Keyword</label></th>
                            <td>
                                <input type="text" id="topic" name="topic" class="regular-text"
                                    value="<?php echo esc_attr( isset($opts['topic']) ? $opts['topic'] : '' ); ?>"
                                    placeholder="e.g. cloud computing trends" style="width:100%" />
                                <p class="description">Only used if "Manual" mode is selected above.</p>
                            </td>
                        </tr>

                        <!-- Provider toggle -->
                        <tr>
                            <th>AI Provider</th>
                            <td>
                                <label style="margin-right:20px;cursor:pointer">
                                    <input type="radio" name="provider" value="gemini" <?php checked( $provider, 'gemini' ); ?> />
                                    <strong>Google Gemini</strong> <span style="color:#2563eb;font-size:12px;font-weight:bold">(Free — 1.5/2.0 Flash)</span>
                                </label>
                                <br><br>
                                <label style="margin-right:20px;cursor:pointer">
                                    <input type="radio" name="provider" value="openrouter" <?php checked( $provider, 'openrouter' ); ?> />
                                    <strong>OpenRouter</strong> <span style="color:#8b5cf6;font-size:12px;font-weight:bold">(High Reliability — Has FREE models)</span>
                                </label>
                                <br><br>
                                <label style="cursor:pointer">
                                    <input type="radio" name="provider" value="grok" <?php checked( $provider, 'grok' ); ?> />
                                    <strong>xAI Grok</strong> <span style="color:#dc2626;font-size:12px">(Paid only)</span>
                                </label>
                            </td>
                        </tr>

                        <!-- Gemini key -->
                        <tr>
                            <th><label for="gem_key">Gemini API Key</label></th>
                            <td>
                                <input type="password" id="gem_key" name="gem_key" class="regular-text"
                                    value="<?php echo esc_attr( isset($opts['gem_key']) ? $opts['gem_key'] : '' ); ?>"
                                    placeholder="AIza..." style="width:100%" autocomplete="new-password" />
                                <p class="description">
                                    Free at <a href="https://aistudio.google.com/app/apikey" target="_blank">aistudio.google.com</a> — 1,500 requests/day free.
                                    <?php
                                    $gmodel = get_option( 'finggu_acs_gemini_model', '' );
                                    if ( $gmodel ) echo '<strong> Working model: ' . esc_html( $gmodel ) . '</strong>';
                                    ?>
                                </p>
                            </td>
                        </tr>

                        <!-- Grok key -->
                        <tr>
                            <th><label for="grok_key">xAI Grok API Key</label></th>
                            <td>
                                <input type="password" id="grok_key" name="grok_key" class="regular-text"
                                    value="<?php echo esc_attr( isset($opts['grok_key']) ? $opts['grok_key'] : '' ); ?>"
                                    placeholder="xai-..." style="width:100%" autocomplete="new-password" />
                                <p class="description">
                                    From <a href="https://console.x.ai" target="_blank">console.x.ai</a>.
                                </p>
                            </td>
                        </tr>

                        <!-- OpenRouter key -->
                        <tr style="background: #fdf2ff;">
                            <th><label for="or_key">OpenRouter API Key</label></th>
                            <td>
                                <input type="password" id="or_key" name="or_key" class="regular-text"
                                    value="<?php echo esc_attr( isset($opts['or_key']) ? $opts['or_key'] : '' ); ?>"
                                    placeholder="sk-or-v1-..." style="width:100%" autocomplete="new-password" />
                                <p class="description">
                                    Get a key at <a href="https://openrouter.ai/keys" target="_blank">openrouter.ai</a>. Use free models to avoid costs.
                                </p>
                            </td>
                        </tr>

                        <tr style="background: #fdf2ff;">
                            <th><label for="or_model">OpenRouter Model</label></th>
                            <td>
                                <input type="text" id="or_model" name="or_model" class="regular-text"
                                    value="<?php echo esc_attr( isset($opts['or_model']) ? $opts['or_model'] : 'stepfun/step-3.5-flash:free' ); ?>"
                                    placeholder="e.g. stepfun/step-3.5-flash:free" style="width:100%" />
                                <p class="description">
                                    Current verified free models (Copy & Paste): <br>
                                    <code>stepfun/step-3.5-flash:free</code> (Fast & Reliable)<br>
                                    <code>qwen/qwen2.5-72b-instruct:free</code> (High Quality)<br>
                                    <code>nvidia/nemotron-3-super-120b-a12b:free</code> (Detailed)
                                </p>
                            </td>
                        </tr>

                        <!-- Posts per day -->
                        <tr>
                            <th><label for="daily_limit">Posts per day</label></th>
                            <td>
                                <select id="daily_limit" name="daily_limit">
                                    <?php 
                                    $current_limit = isset($opts['daily_limit']) ? $opts['daily_limit'] : 8;
                                    foreach ( array(2,4,6,8) as $v ): ?>
                                        <option value="<?php echo $v ?>" <?php selected( $current_limit, $v ) ?>><?php echo $v ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <span class="description"> — cron fires every 3h, max 8 posts/day naturally</span>
                            </td>
                        </tr>

                        <!-- Post status -->
                        <tr>
                            <th><label for="status">Post Status</label></th>
                            <td>
                                <select id="status" name="status">
                                    <?php $current_status = isset($opts['status']) ? $opts['status'] : 'publish'; ?>
                                    <option value="publish" <?php selected( $current_status, 'publish' ) ?>>Publish immediately</option>
                                    <option value="draft"   <?php selected( $current_status, 'draft'   ) ?>>Save as Draft (recommended first)</option>
                                </select>
                            </td>
                        </tr>

                        <!-- Author -->
                        <tr>
                            <th><label for="author">Post Author</label></th>
                            <td><?php 
                            $current_author = isset($opts['author']) ? $opts['author'] : get_current_user_id();
                            wp_dropdown_users( array( 'name' => 'author', 'id' => 'author', 'selected' => $current_author, 'who' => 'authors' ) ); 
                            ?></td>
                        </tr>

                    </table>

                    <!-- Action buttons -->
                    <div style="margin-top:16px;display:flex;gap:10px;flex-wrap:wrap">
                        <button type="submit" name="finggu_acs_save" class="button button-primary" style="height:38px;padding:0 20px">💾 Save Settings</button>
                        <button type="submit" name="finggu_acs_run"  class="button" style="height:38px;padding:0 20px;background:#1d6f42;color:#fff;border-color:#1d6f42">▶ Run Now</button>
                        <button type="submit" name="finggu_acs_clear" class="button button-secondary" style="height:38px">🗑 Clear Log</button>
                    </div>
                </form>

                <!-- cPanel cron instructions -->
                <div style="margin-top:28px;background:#fff8e1;border:1px solid #ffc107;border-radius:8px;padding:18px 22px">
                    <h2 style="margin:0 0 8px;font-size:1rem">⏰ Enable Automatic Posting — Add this in cPanel → Cron Jobs</h2>
                    <p style="margin:0 0 8px;color:#555;font-size:13px">WordPress cron only fires on page visits. Add this server cron to guarantee automatic posts:</p>
                    <code style="display:block;background:#1e1e1e;color:#6fcf97;padding:10px 14px;border-radius:6px;font-size:12px;word-break:break-all">wget -q -O /dev/null "https://<?php echo esc_html( isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'yoursite.com' ); ?>/wp-cron.php?doing_wp_cron" 2>&1</code>
                    <p style="margin:6px 0 0;color:#888;font-size:12px">Set interval: every 30 minutes (*/30 * * * *)</p>
                </div>

                <!-- Log -->
                <h2 style="margin-top:28px;margin-bottom:8px">📋 Activity Log</h2>
                <div style="background:#1e1e1e;color:#d4d4d4;font-family:monospace;font-size:13px;padding:16px;border-radius:8px;max-height:400px;overflow-y:auto">
                    <?php if ( empty( $log ) ): ?>
                        <span style="color:#666">No entries yet. Click ▶ Run Now to test.</span>
                    <?php else: ?>
                        <?php foreach ( $log as $line ):
                            $col = '#d4d4d4';
                            if ( strpos( $line, 'SUCCESS' )  !== false ) $col = '#6fcf97';
                            elseif ( strpos( $line, 'ERROR' ) !== false || strpos( $line, 'STOP' ) !== false ) $col = '#f87171';
                            elseif ( strpos( $line, 'Trying' ) !== false || strpos( $line, 'Grok' ) !== false || strpos( $line, 'Gemini' ) !== false ) $col = '#fbbf24';
                        ?>
                            <div style="color:<?php echo esc_attr($col) ?>;padding:2px 0;border-bottom:1px solid #2d2d2d"><?php echo esc_html( $line ) ?></div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
            <?php
        }
    }
}
